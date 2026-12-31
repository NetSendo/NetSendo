<?php

namespace App\Services\Erasure;

use App\Events\PixelVisitorActive;
use App\Jobs\DispatchListWebhookJob;
use App\Jobs\DispatchWebhookJob;
use App\Jobs\ProcessCalendlyWebhook;
use App\Listeners\LeadScoringListener;
use App\Models\BrainOperatorTask;
use App\Models\BrainToolCall;
use App\Models\ErasureRequest;
use App\Models\Message;
use App\Models\Subscriber;
use App\Services\Brain\Operator\Enums\CallOutcome;
use App\Services\Brain\Operator\Enums\TaskStatus;
use App\Services\Brain\Operator\OperatorRunner;
use App\Services\Brain\Operator\PersonHashes;
use App\Services\Crm\CrmTaskExternalCleanup;
use App\Services\SubscriberErasureService;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Removes what logs, notifications and the like say about an erased person: those of the
 * account only, table by table, in batches.
 *
 * Before the tables, what ErasureScope::before() finds by the address alone goes, once.
 *
 * A row of a table is the person's when it names one of their old ids, or when it holds their
 * address (or, in webhook and API logs, their phone) and was written before the erasure.
 * What the operator of Brain keeps is encrypted and is found by the hash of the address.
 *
 * One batch is one transaction: it takes the entry's row, removes, adds to removed_counts
 * and moves the cursor, so a run can stop anywhere and two runs cannot count one row twice.
 */
class ContentSweep
{
    /** Steps that are not named after the table they sweep */
    private const NOT_TABLES = ['rows', 'exports', 'brain'];

    /** Ids of one batch */
    private const WINDOW = 5000;

    /** Rows of a batch read at once: a log row can hold hundreds of kilobytes */
    private const PIECE = 100;

    /** In this order. Failed jobs are last, to catch those that fail because of the erasure. */
    private const STEPS = [
        'rows', 'notifications', 'webhook_logs', 'api_request_logs', 'activity_logs', 'ai_execution_logs',
        'ai_brain_activity_logs', 'form_submissions', 'form_integrations', 'automation_rule_logs', 'crm_tasks',
        'campaign_audits', 'campaign_audit_issues', 'brain_connections',
        'brain_operator_tasks', 'brain_tool_calls',
        'sales_reaction_items',
        'page_visits', 'pixel_events', 'affiliate_clicks', 'exports', 'brain', 'failed_jobs',
    ];

    private int $requestId;

    private int $ownerId;

    /** @var array<int, int> the account owner and their team members */
    private array $userIds;

    private AddressMatcher $address;

    /** What matches by address or phone must have been written by then */
    private string $limit;

    /** The erasure was made before there was a register: its entry has a cutoff_at */
    private bool $earlier;

    private float $deadline;

    private ?PhoneMatcher $phones = null;

    /** @var array<string, mixed> the entry's sweep_state, as of the running batch */
    private array $state;

    /**
     * Works until the deadline, at least one batch.
     *
     * @param  array<string, mixed>  $state  the entry's sweep_state, with the defaults of the job
     * @param  float  $deadline  seconds since the epoch
     * @return array<string, mixed> the new state; its cursor says `done` when all is swept
     */
    public function run(ErasureRequest $request, array $state, float $deadline): array
    {
        $this->requestId = $request->id;
        $this->deadline = $deadline;
        $this->ownerId = $request->user_id;
        $this->userIds = app(SubscriberErasureService::class)->accountUserIds($request->user_id);
        $this->address = new AddressMatcher($request->email);
        $this->limit = ($request->cutoff_at ?? $request->completed_at)->format('Y-m-d H:i:s');
        $this->earlier = $request->cutoff_at !== null;
        $this->phones = null;

        while (! ($state['cursor']['done'] ?? false)) {
            $state = $this->batch($request->id, $state);

            if ($this->timeIsUp()) {
                break;
            }
        }

        return $state;
    }

    /** @return array<int, string> the tables swept one by one, which PersonalDataMap has to know */
    public static function tables(): array
    {
        return array_values(array_diff(self::STEPS, self::NOT_TABLES));
    }

    private function timeIsUp(): bool
    {
        return now()->getPreciseTimestamp(3) / 1000 >= $this->deadline;
    }

    /** How many conversations with Brain hold the address. Nothing in them is removed. */
    public static function brainMentions(int $ownerId, string $email): int
    {
        $address = new AddressMatcher($email);
        $userIds = app(SubscriberErasureService::class)->accountUserIds($ownerId);
        $found = [];

        $search = function (Builder $rows, array $columns, string $id) use ($address, &$found) {
            $rows->where(fn (Builder $any) => self::whereLike($any, $columns, $address->likePatterns()));

            foreach ($rows->cursor() as $row) {
                foreach ($columns as $column) {
                    if ($address->mentionedIn($row->$column)) {
                        $found[$row->$id] = true;
                    }
                }
            }
        };

        $conversations = DB::table('ai_conversations')->whereIn('user_id', $userIds)->pluck('id');

        foreach ($conversations->chunk(500) as $ids) {
            $search(DB::table('ai_conversations')->whereIn('id', $ids), ['title', 'summary', 'context'], 'id');
            $search(
                DB::table('ai_conversation_messages')->whereIn('ai_conversation_id', $ids),
                ['content', 'metadata', 'tool_calls', 'tool_results'],
                'ai_conversation_id',
            );
        }

        return count($found);
    }

    /**
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>
     */
    private function batch(int $requestId, array $state): array
    {
        $step = $state['cursor']['step'] ?? self::STEPS[0];

        // Files and conversations are read before the entry is locked
        $export = $step === 'exports' ? $this->nextExport($state['cursor']['after'] ?? '') : null;
        $found = $export !== null && $this->fileMentions($export);
        $mentions = $step === 'brain' ? self::brainMentions($this->ownerId, $this->address->email) : null;

        return DB::transaction(function () use ($requestId, $state, $step, $export, $found, $mentions) {
            $entry = ErasureRequest::whereKey($requestId)->lockForUpdate()->firstOrFail();

            // Another run has finished the clean-up
            if ($entry->logs_cleaned_at) {
                return ['cursor' => ['done' => true]] + $state;
            }

            $this->state = ($entry->sweep_state ?? []) + $state;

            // Another run has moved on meanwhile
            if ($this->state['cursor'] !== $state['cursor']) {
                return $this->state;
            }

            $removed = [];

            if ($step === 'exports') {
                if ($export === null) {
                    $this->state['cursor'] = $this->after($step);
                } else {
                    if ($found) {
                        $this->state['files'][] = [
                            'disk' => config('filesystems.default'), 'path' => $export, 'counted' => true,
                        ];
                    }

                    $this->state['cursor'] = ['step' => $step, 'after' => $export];
                }
            } elseif ($step === 'brain') {
                $entry->brain_mentions = $mentions;
                $this->state['cursor'] = $this->after($step);
            } elseif ($step === 'rows') {
                $removed = $this->removeRows();
                $this->state['cursor'] = $this->after($step);
            } else {
                $removed = $this->sweepWindow($step);
            }

            if ($removed = array_filter($removed)) {
                $counts = $entry->removed_counts ?? [];

                foreach ($removed as $area => $count) {
                    $counts[$area] = ($counts[$area] ?? 0) + $count;
                }

                $entry->removed_counts = $counts;
            }

            $entry->sweep_state = $this->state;
            $entry->save();

            return $this->state;
        }, 3);
    }

    /**
     * What is found by the address alone, and what of it has to be removed outside the
     * database or helps to search the logs.
     *
     * @return array<string, int> what was removed, by area
     */
    private function removeRows(): array
    {
        $scope = ErasureScope::before($this->ownerId, $this->address->email, Carbon::parse($this->limit), $this->earlier);
        // Read before the delete: afterwards the rows that say it are gone
        $left = $scope->leftovers();

        foreach (['task_ids', 'message_ids', 'registration_ids', 'phones'] as $key) {
            if ($left[$key]) {
                $this->state[$key] = array_values(array_unique([...$this->state[$key] ?? [], ...$left[$key]]));
            }
        }

        $this->state['files'] = [...$this->state['files'] ?? [], ...$left['files']];
        $this->removeLater($left['outside']);

        return $scope->delete();
    }

    /** @param  array<int, array<string, int|string|null>>  $links  to calendar events and meetings */
    private function removeLater(array $links): void
    {
        if (! $links) {
            return;
        }

        $this->state['outside'] = [...$this->state['outside'] ?? [], ...$links];
        // A fresh round, so that the new links get all their tries
        $this->state['attempts'] = 0;
        $this->state['retry_at'] = 0;
    }

    /** @return array<string, mixed> the cursor at the start of the next step */
    private function after(string $step): array
    {
        $next = self::STEPS[array_search($step, self::STEPS) + 1] ?? null;

        return $next ? ['step' => $next] : ['done' => true];
    }

    /**
     * One window of primary keys of one table, up to the highest one there was at the start.
     *
     * @return array<string, int> what was removed, by area
     */
    private function sweepWindow(string $table): array
    {
        $cursor = $this->state['cursor'];
        $max = $cursor['max'] ?? DB::table($table)->max('id');

        if ($max === null) {
            $this->state['cursor'] = $this->after($table);

            return [];
        }

        $from = $cursor['after'] ?? DB::table($table)->min('id') - 1;
        $to = min($from + self::WINDOW, $max);

        [$columns, $candidates, $matches, $remove] = $this->rule($table);
        [$ids, $read] = $this->findRows($table, $from, $to, $columns, $candidates, $matches);

        $removed = $remove($ids);

        $this->state['cursor'] = $read >= $max ? $this->after($table) : ['step' => $table, 'after' => $read, 'max' => $max];

        return $removed;
    }

    /**
     * Reads the candidates of a window piece by piece and keeps only the ids, until the
     * window ends or the time is up.
     *
     * @param  array<int, string>  $columns  what $matches needs besides the id
     * @return array{Collection<int, int>, int} the matching ids, and the id the window was read up to
     */
    private function findRows(
        string $table,
        int $from,
        int $to,
        array $columns,
        Closure $candidates,
        Closure $matches,
    ): array {
        $ids = collect();

        do {
            $rows = DB::table($table)
                ->select(['id', ...$columns])
                ->where('id', '>', $from)
                ->where('id', '<=', $to)
                ->where($candidates)
                ->orderBy('id')
                ->limit(self::PIECE);

            // MySQL could take the index of user_id and read all of an account's rows for every window
            if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
                $rows->forceIndex('PRIMARY');
            }

            $rows = $rows->get();
            $ids = $ids->concat($rows->filter($matches)->pluck('id'));
            // A piece that is not full is the last one of the window
            $from = $rows->count() < self::PIECE ? $to : (int) $rows->last()->id;
        } while ($from < $to && ! $this->timeIsUp());

        return [$ids, $from];
    }

    /**
     * How one table is swept.
     *
     * @return array<int, mixed> the columns to read, and closures: what finds the candidates, what decides, what removes
     */
    private function rule(string $table): array
    {
        $users = $this->userIds;
        $ofUsers = fn (Builder $rows) => $rows->whereIn('user_id', $users);

        return match ($table) {
            'notifications' => $this->logRows($table, $ofUsers, ['title', 'message', 'data', 'action_url'], ids: [
                'data' => [
                    'contact_id' => $this->state['contact_ids'] ?? [],
                    'subscriber_id' => $this->state['subscriber_ids'] ?? [],
                    'task_id' => $this->state['task_ids'] ?? [],
                ],
            ]),
            'webhook_logs' => $this->logRows(
                $table,
                $ofUsers,
                ['url', 'payload', 'response_body', 'error_message'],
                phones: true,
                ids: [
                    'payload' => [
                        'data.subscriber_id' => $this->state['subscriber_ids'] ?? [],
                        'data.subscriber.id' => $this->state['subscriber_ids'] ?? [],
                    ],
                ],
            ),
            'api_request_logs' => $this->logRows(
                $table,
                $ofUsers,
                ['endpoint', 'request_body', 'response_body'],
                phones: true,
            ),
            'activity_logs' => $this->activityRows(),
            'ai_execution_logs' => $this->blankedRows($table, ['input_data', 'output_data', 'error_message']),
            'ai_brain_activity_logs' => $this->blankedRows($table, ['metadata']),
            // The answer of a form's webhook server can repeat what was sent to it
            'form_integrations' => $this->blankedRows(
                $table,
                ['last_error'],
                fn (Builder $rows) => $rows->whereIn('subscription_form_id', $this->accountIds('subscription_forms')),
                'last_triggered_at',
            ),
            'campaign_audits' => $this->blankedRows($table, ['ai_summary']),
            'campaign_audit_issues' => $this->auditIssueRows(),
            // The error is what an outside server answered. No column says when it was written
            'brain_connections' => $this->blankedRows($table, ['last_error']),
            'brain_operator_tasks', 'brain_tool_calls' => $this->operatorRows($table),
            // A subscriber's own rows went with the erasure, these name nobody
            'form_submissions' => $this->logRows(
                $table,
                $this->ownedBy('subscription_form_id', 'subscription_forms'),
                ['submission_data'],
                area: 'forms',
            ),
            'automation_rule_logs' => $this->logRows(
                $table,
                $this->ownedBy('automation_rule_id', 'automation_rules'),
                ['trigger_data', 'actions_executed', 'error_message'],
                date: 'executed_at',
            ),
            'crm_tasks' => $this->taskRows(),
            // A link with data sharing writes the address, name and phone into page addresses
            'page_visits' => $this->trackedRows($table, $ofUsers),
            'pixel_events' => $this->trackedRows($table, $ofUsers, ['custom_data']),
            'affiliate_clicks' => $this->clickRows(),
            'failed_jobs' => $this->failedJobRows(),
            'sales_reaction_items' => $this->reactionRows(),
        };
    }

    /** Rows of a child table whose parent belongs to the account and that name no subscriber */
    private function ownedBy(string $key, string $parents): Closure
    {
        $ids = $this->accountIds($parents);

        return fn (Builder $rows) => $rows->whereIn($key, $ids)->whereNull('subscriber_id');
    }

    /**
     * A table whose matching rows are deleted.
     *
     * @param  array<int, string>  $columns  where the address or phone may stand
     * @param  array<string, array<string, array<int, int>>>  $ids  column => key inside its JSON => the person's ids
     */
    private function logRows(
        string $table,
        Closure $account,
        array $columns,
        array $ids = [],
        bool $phones = false,
        string $area = 'logs',
        string $date = 'created_at',
    ): array {
        $phones = $phones ? $this->phones() : null;
        $ids = array_map(fn (array $keys) => array_filter($keys), $ids);

        return [
            [...$columns, $date],
            function (Builder $rows) use ($account, $columns, $ids, $phones) {
                $account($rows);
                $rows->where(function (Builder $any) use ($columns, $ids, $phones) {
                    self::whereLike($any, $columns, $this->address->likePatterns());

                    if ($phones) {
                        self::whereLike($any, $columns, $phones->likePatterns());
                    }

                    foreach ($ids as $column => $keys) {
                        foreach (array_keys($keys) as $key) {
                            // `data.subscriber.id` is found by "subscriber", `data.subscriber_id` by "subscriber_id"
                            $path = explode('.', $key);
                            $name = $path[1] ?? $path[0];
                            $any->orWhere($column, 'like', "%\"{$name}\"%");
                        }
                    }
                });
            },
            fn (object $row) => $this->namesById($row, $ids)
                || $this->writtenBefore($row->$date) && $this->mentions($row, $columns, $phones),
            fn (Collection $matched) => [$area => $this->delete($table, $matched)],
        ];
    }

    /** By the person's old ids whosever row it is, by address among the account's own. */
    private function activityRows(): array
    {
        $columns = ['properties'];
        $models = array_filter([
            Subscriber::class => $this->state['subscriber_ids'] ?? [],
            Message::class => $this->state['message_ids'] ?? [],
        ]);

        return [
            [...$columns, 'user_id', 'model_type', 'model_id', 'created_at'],
            fn (Builder $rows) => $rows->where(function (Builder $any) use ($columns, $models) {
                $any->where(fn (Builder $mine) => $mine->whereIn('user_id', $this->userIds)
                    ->where(fn (Builder $text) => self::whereLike($text, $columns, $this->address->likePatterns())));

                foreach ($models as $type => $ids) {
                    $any->orWhere(fn (Builder $one) => $one->where('model_type', $type)->whereIn('model_id', $ids));
                }
            }),
            fn (object $row) => in_array((int) $row->model_id, $models[$row->model_type ?? ''] ?? [], true)
                || in_array($row->user_id, $this->userIds)
                    && $this->writtenBefore($row->created_at) && $this->mentions($row, $columns),
            fn (Collection $matched) => ['logs' => $this->delete('activity_logs', $matched)],
        ];
    }

    /**
     * The items that were linked to the person, whose link the database has cleared by now,
     * and those of the account that hold the address.
     */
    private function reactionRows(): array
    {
        $columns = ['customer_email', 'customer_name', 'product_name'];
        $linked = $this->state['reaction_item_ids'] ?? [];

        return [
            [...$columns, 'created_at'],
            fn (Builder $rows) => $rows->whereIn('user_id', $this->userIds)->where(function (Builder $any) use ($columns, $linked) {
                $any->whereIn('id', $linked);
                self::whereLike($any, $columns, $this->address->likePatterns());
            }),
            fn (object $row) => in_array((int) $row->id, $linked, true)
                || $this->writtenBefore($row->created_at) && $this->mentions($row, $columns),
            fn (Collection $matched) => ['logs' => $this->delete('sales_reaction_items', $matched)],
        ];
    }

    /** Findings about a one-to-one mail of the person, and those that name their address */
    private function auditIssueRows(): array
    {
        $columns = ['message', 'recommendation', 'context'];
        $audits = $this->accountIds('campaign_audits');
        $mails = $this->state['message_ids'] ?? [];

        return [
            [...$columns, 'affected_type', 'affected_id', 'created_at'],
            function (Builder $rows) use ($columns, $audits, $mails) {
                $rows->whereIn('campaign_audit_id', $audits)->where(function (Builder $any) use ($columns, $mails) {
                    self::whereLike($any, $columns, $this->address->likePatterns());
                    $any->orWhere(fn (Builder $mail) => $mail->where('affected_type', 'message')
                        ->whereIn('affected_id', $mails));
                });
            },
            fn (object $row) => $row->affected_type === 'message' && in_array((int) $row->affected_id, $mails)
                || $this->writtenBefore($row->created_at) && $this->mentions($row, $columns),
            fn (Collection $matched) => ['logs' => $this->delete('campaign_audit_issues', $matched)],
        ];
    }

    /**
     * The row stays, for its token counts or its settings, without its text.
     *
     * @param  array<int, string>  $columns
     * @param  ?Closure  $account  narrows to the account's rows, for a table without user_id
     */
    private function blankedRows(string $table, array $columns, ?Closure $account = null, string $date = 'created_at'): array
    {
        $account ??= fn (Builder $rows) => $rows->whereIn('user_id', $this->userIds);

        return [
            [...$columns, $date],
            function (Builder $rows) use ($account, $columns) {
                $account($rows);
                $rows->where(fn (Builder $any) => self::whereLike($any, $columns, $this->address->likePatterns()));
            },
            fn (object $row) => $this->writtenBefore($row->$date) && $this->mentions($row, $columns),
            fn (Collection $matched) => ['logs' => DB::table($table)
                ->whereIn('id', $matched)
                ->update(array_fill_keys($columns, null))],
        ];
    }

    /**
     * The content of the operator is encrypted, so the person is found by the hash of their
     * address, or the row counts as naming everyone. It stays without its content. A task goes with
     * any of its calls, because its transcript repeats them. What still waited cannot go on.
     */
    private function operatorRows(string $table): array
    {
        $hash = PersonHashes::of($this->address->email);

        return [
            ['created_at'],
            fn (Builder $rows) => $rows->whereIn('user_id', $this->userIds)->where(
                fn (Builder $any) => $any->where('person_hashes', 'like', "%{$hash}%")
                    ->orWhere('person_hashes', 'like', '%"'.PersonHashes::EVERYONE.'"%'),
            ),
            fn (object $row) => $this->writtenBefore($row->created_at),
            function (Collection $matched) use ($table) {
                if ($table === 'brain_operator_tasks') {
                    return ['logs' => $this->emptyTasks($matched)];
                }

                // The tasks first: emptyTasks() locks them before any call is touched
                $tasks = $this->emptyTasks(BrainToolCall::whereKey($matched)->distinct()->pluck('brain_operator_task_id'));

                return ['logs' => $tasks + BrainToolCall::whereKey($matched)->update(BrainToolCall::withoutContent())];
            },
        ];
    }

    /**
     * Locks every task, finished ones too, before their calls, as the operator does. The other way
     * round the two can deadlock, and the result of a call that was made can be lost.
     *
     * @return int how many still had their content
     */
    private function emptyTasks(Collection $ids): int
    {
        BrainOperatorTask::whereKey($ids)->orderBy('id')->lockForUpdate()->get(['id', 'status'])
            ->filter(fn (BrainOperatorTask $task) => in_array($task->status, [TaskStatus::Running, TaskStatus::Waiting], true))
            ->each(fn (BrainOperatorTask $task) => app(OperatorRunner::class)->end($task, TaskStatus::Stopped, 'person_erased'));

        // A call of a task that is over can still be marked as waiting. The outcome is looked at here
        // and not in the locking read: by the index on it MySQL would lock calls of other tasks, in
        // the opposite order to a decision about them
        $waiting = BrainToolCall::whereIn('brain_operator_task_id', $ids)->orderBy('id')->lockForUpdate()->get(['id', 'outcome'])
            ->filter(fn (BrainToolCall $call) => $call->outcome === CallOutcome::Pending);
        BrainToolCall::whereKey($waiting->modelKeys())
            ->where('outcome', CallOutcome::Pending)
            ->update(['outcome' => CallOutcome::Expired]);

        return BrainOperatorTask::whereKey($ids)->whereNull('content_pruned_at')->update(BrainOperatorTask::withoutContent());
    }

    /**
     * A tracked page that is nobody's goes. One of another subscriber, who opened a forwarded
     * link, stays without the person in it.
     *
     * @param  array<int, string>  $data  JSON columns besides the addresses and title of the page
     */
    private function trackedRows(string $table, Closure $account, array $data = []): array
    {
        $urls = ['page_url', 'referrer'];
        $columns = [...$urls, 'page_title', ...$data];
        $phones = $this->phones();

        return [
            [...$columns, 'created_at'],
            function (Builder $rows) use ($account, $columns, $phones) {
                $account($rows);
                $rows->where(function (Builder $any) use ($columns, $phones) {
                    self::whereLike($any, $columns, $this->address->likePatterns());
                    self::whereLike($any, $columns, $phones->likePatterns());
                });
            },
            fn (object $row) => $this->writtenBefore($row->created_at) && $this->mentions($row, $columns, $phones),
            function (Collection $matched) use ($table, $columns, $urls, $data, $phones) {
                $removed = 0;

                foreach ($matched->chunk(self::PIECE) as $piece) {
                    [$nobodys, $others] = DB::table($table)->select(['id', 'subscriber_id', ...$columns])
                        ->whereIn('id', $piece)->lockForUpdate()->get()
                        ->partition(fn (object $row) => $row->subscriber_id === null);

                    foreach ($others as $row) {
                        $changes = $this->cutAddresses($row, $urls, $phones);

                        if ($this->holds($row->page_title, $phones)) {
                            $changes['page_title'] = '';
                        }

                        foreach ($data as $column) {
                            $entries = json_decode($row->$column ?? '', true);

                            if (is_array($entries) && ($kept = $this->cutEntries($entries, $phones)) !== $entries) {
                                $changes[$column] = json_encode($kept);
                            }
                        }

                        if ($changes) {
                            DB::table($table)->where('id', $row->id)->update($changes);
                        }
                    }

                    $removed += $this->delete($table, $nobodys->pluck('id')) + $others->count();
                }

                return ['tracking' => $removed];
            },
        ];
    }

    /** A click stays, a commission rests on it. */
    private function clickRows(): array
    {
        $columns = ['landing_url', 'referrer'];
        $offers = DB::table('affiliate_offers')
            ->whereIn('program_id', $this->accountIds('affiliate_programs'))->pluck('id')->all();
        $phones = $this->phones();

        return [
            [...$columns, 'created_at'],
            fn (Builder $rows) => $rows->whereIn('offer_id', $offers)->where(function (Builder $any) use ($columns, $phones) {
                self::whereLike($any, $columns, $this->address->likePatterns());
                self::whereLike($any, $columns, $phones->likePatterns());
            }),
            fn (object $row) => $this->writtenBefore($row->created_at) && $this->mentions($row, $columns, $phones),
            function (Collection $matched) use ($columns, $phones) {
                foreach ($matched->chunk(self::PIECE) as $piece) {
                    $rows = DB::table('affiliate_clicks')->select(['id', ...$columns])
                        ->whereIn('id', $piece)->lockForUpdate()->get();

                    foreach ($rows as $row) {
                        DB::table('affiliate_clicks')->where('id', $row->id)
                            ->update($this->cutAddresses($row, $columns, $phones));
                    }
                }

                return ['logs' => $matched->count()];
            },
        ];
    }

    private function holds(?string $text, PhoneMatcher $phones): bool
    {
        return $this->address->mentionedIn($text) || $phones->mentionedIn($text);
    }

    /**
     * The addresses that hold the person, without query and fragment. One that still holds
     * them then is emptied: page_url cannot be null.
     *
     * @param  array<int, string>  $columns
     * @return array<string, string> what changes
     */
    private function cutAddresses(object $row, array $columns, PhoneMatcher $phones): array
    {
        $changes = [];

        foreach ($columns as $column) {
            if ($this->holds($row->$column, $phones)) {
                $url = preg_split('/[?#]/', $row->$column)[0];
                $changes[$column] = $this->holds($url, $phones) ? '' : $url;
            }
        }

        return $changes;
    }

    /** Without the entries that hold the person, at any depth. */
    private function cutEntries(array $entries, PhoneMatcher $phones): array
    {
        $kept = [];

        foreach ($entries as $key => $value) {
            if (is_array($value)) {
                $value = $this->cutEntries($value, $phones);
            } elseif (is_scalar($value) && $this->holds((string) $value, $phones)) {
                continue;
            }

            $kept[$key] = $value;
        }

        return array_is_list($entries) ? array_values($kept) : $kept;
    }

    /**
     * A task that has neither a contact nor a deal and whose text holds the address is about
     * the person and goes, unless it names another address too: then only their address leaves
     * its texts. Any task that stays loses them from its guest list.
     */
    private function taskRows(): array
    {
        $guests = ['attendee_emails', 'attendees_data', 'conflict_data'];
        $texts = ['title', 'description', 'notes'];

        return [
            ['created_at'],
            fn (Builder $rows) => $rows->whereIn('user_id', $this->userIds)
                ->where(fn (Builder $any) => self::whereLike($any, [...$guests, ...$texts], $this->address->likePatterns())),
            fn (object $row) => $this->writtenBefore($row->created_at),
            function (Collection $matched) use ($guests, $texts) {
                // Read again with a lock: what stays is written back
                $tasks = DB::table('crm_tasks')->whereIn('id', $matched)->lockForUpdate()->get();
                $loose = fn (object $task) => $task->crm_contact_id === null && $task->crm_deal_id === null;

                [$aboutThem, $others] = $tasks->partition(fn (object $task) => $loose($task)
                    && $this->mentions($task, $texts)
                    && ! $this->namesSomeoneElse($task, [...$texts, ...$guests]));

                $this->removeLater(CrmTaskExternalCleanup::linksAmong($aboutThem->pluck('id')->all()));

                return [
                    'crm' => $this->delete('crm_tasks', $aboutThem->pluck('id')),
                    'logs' => $others->filter(
                        fn (object $task) => $this->cutFromTask($task, $loose($task) ? $texts : [], $guests),
                    )->count(),
                ];
            },
        ];
    }

    /** @param  array<int, string>  $columns */
    private function namesSomeoneElse(object $row, array $columns): bool
    {
        foreach ($columns as $column) {
            if ($this->address->namesSomeoneElse($row->$column)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<int, string>  $texts  none for a task with a contact or a deal
     * @param  array<int, string>  $lists  JSON lists of guests
     */
    private function cutFromTask(object $task, array $texts, array $lists): bool
    {
        $changes = [];

        foreach ($texts as $column) {
            if ($this->address->mentionedIn($task->$column)) {
                $changes[$column] = $this->address->replaceIn($task->$column);
            }
        }

        foreach ($lists as $column) {
            $stored = json_decode($task->$column ?? '', true);

            if (! is_array($stored)) {
                continue;
            }

            $kept = $this->address->cutFrom($stored);

            // A conflict holds both versions of the texts, and resolving it writes one back
            if ($texts && $column === 'conflict_data') {
                array_walk_recursive($kept, function (mixed &$value) {
                    if (is_string($value) && $this->address->mentionedIn($value)) {
                        $value = $this->address->replaceIn($value);
                    }
                });
            }

            if ($kept !== $stored) {
                $changes[$column] = json_encode($kept);
            }
        }

        if ($changes) {
            DB::table('crm_tasks')->where('id', $task->id)->update($changes);
        }

        return $changes !== [];
    }

    /**
     * A failed job is the person's when it carries one of their old ids, as a model or as the
     * subscriber of an event, or when it is the account's and holds their address or phone.
     */
    private function failedJobRows(): array
    {
        $models = [
            'Subscriber' => $this->state['subscriber_ids'] ?? [],
            'CrmContact' => $this->state['contact_ids'] ?? [],
            'CrmTask' => $this->state['task_ids'] ?? [],
            'WebinarRegistration' => $this->state['registration_ids'] ?? [],
        ];
        // The webhook jobs: the property that names the webhook or list, and the account's own
        $webhooks = [
            DispatchWebhookJob::class => ['webhookId', $this->accountIds('webhooks')],
            DispatchListWebhookJob::class => ['listId', $this->accountIds('contact_lists')],
        ];
        // Jobs that carry text instead: the property that says whose they are, and the account's own
        $texts = [
            ProcessCalendlyWebhook::class => ['integrationId', $this->accountIds('calendly_integrations')],
            PixelVisitorActive::class => ['userId', $this->userIds],
            LeadScoringListener::class => ['userId', $this->userIds],
        ];
        $phones = $this->phones();

        return [
            ['payload', 'failed_at'],
            fn (Builder $rows) => $rows->where(fn (Builder $any) => self::whereLike(
                $any,
                ['payload'],
                [
                    '%subscriber%', '%crmcontact%', '%crmtask%', '%webinarregistration%', '%webhookjob%',
                    '%calendlywebhook%', '%pixelvisitoractive%', '%leadscoring%',
                ],
            )),
            function (object $row) use ($models, $webhooks, $texts, $phones) {
                $payload = json_decode($row->payload, true);
                $command = (string) ($payload['data']['command'] ?? '');

                foreach ($models as $model => $ids) {
                    if (array_intersect($this->serializedIds($command, $model), $ids)) {
                        return true;
                    }
                }

                // Events like an opened mail name the subscriber by a number
                if (array_intersect($this->serializedNumbers($command, 'subscriberId'), $this->state['subscriber_ids'] ?? [])) {
                    return true;
                }

                $mentioned = fn () => $this->queuedBefore($payload['createdAt'] ?? null, $row->failed_at)
                    && ($this->address->mentionedIn($command) || $phones->mentionedIn($command));

                [$property, $own] = $texts[$payload['displayName'] ?? ''] ?? [null, []];

                if ($property && array_intersect($this->serializedNumbers($command, $property), $own) && $mentioned()) {
                    return true;
                }

                [$property, $own] = $webhooks[$payload['displayName'] ?? ''] ?? [null, []];

                // An encrypted command cannot be read
                if (! $property || ! str_starts_with($command, 'O:')) {
                    return false;
                }

                // No classes are built from what is stored. A damaged command only warns, and reads as nothing
                $job = (array) @unserialize($command, ['allowed_classes' => false]);

                if (! in_array($job[$property] ?? null, $own)) {
                    return false;
                }

                if ($this->namesSubscriber($job['data'] ?? [])) {
                    return true;
                }

                return $mentioned();
            },
            fn (Collection $matched) => ['logs' => $this->delete('failed_jobs', $matched)],
        ];
    }

    /** @return array<int, int> ids of the account's rows of a table with a user_id */
    private function accountIds(string $table): array
    {
        return DB::table($table)->whereIn('user_id', $this->userIds)->pluck('id')->all();
    }

    /** @param  array<string, mixed>  $data  of a webhook */
    private function namesSubscriber(array $data): bool
    {
        $subscriber = $data['subscriber'] ?? null;

        return collect([$data['subscriber_id'] ?? null, is_array($subscriber) ? $subscriber['id'] ?? null : null])
            ->contains(fn (mixed $id) => is_numeric($id) && in_array((int) $id, $this->state['subscriber_ids'] ?? []));
    }

    /** A job that does not say when it was queued is as old as its failure */
    private function queuedBefore(?int $queuedAt, string $failedAt): bool
    {
        return $queuedAt === null
            ? $this->writtenBefore($failedAt)
            : $queuedAt <= date_create($this->limit)->getTimestamp();
    }

    /** @return array<int, int> the numbers a serialised job holds under one property name */
    private function serializedNumbers(string $command, string $property): array
    {
        preg_match_all('/s:\d+:"'.$property.'";i:(\d+);/', $command, $found);

        return array_map('intval', $found[1]);
    }

    /**
     * The ids of one model in a serialised job: one model, or a collection of them.
     *
     * @return array<int, int>
     */
    private function serializedIds(string $command, string $model): array
    {
        preg_match_all(
            '/s:5:"class";s:\d+:"App\\\\Models\\\\'.$model.'";s:2:"id";(?:i:(\d+);|a:\d+:\{((?:i:\d+;i:\d+;)*)\})/',
            $command,
            $found,
        );
        preg_match_all('/i:\d+;i:(\d+);/', implode('', $found[2]), $listed);

        return array_map('intval', [...array_filter($found[1]), ...$listed[1]]);
    }

    /** @param  array<int, string>  $columns */
    private static function whereLike(Builder $rows, array $columns, array $patterns): void
    {
        foreach ($columns as $column) {
            foreach ($patterns as $pattern) {
                // LOWER because MySQL compares JSON with letter case
                $rows->orWhereRaw("LOWER({$column}) LIKE ?", [$pattern]);
            }
        }
    }

    /** @param  array<int, string>  $columns */
    private function mentions(object $row, array $columns, ?PhoneMatcher $phones = null): bool
    {
        foreach ($columns as $column) {
            if ($this->address->mentionedIn($row->$column) || $phones?->mentionedIn($row->$column)) {
                return true;
            }
        }

        return false;
    }

    /** @param  array<string, array<string, array<int, int>>>  $ids */
    private function namesById(object $row, array $ids): bool
    {
        foreach ($ids as $column => $keys) {
            $data = json_decode($row->$column ?? '', true);

            foreach ($keys as $key => $own) {
                $id = data_get($data, $key);

                if (is_numeric($id) && in_array((int) $id, $own)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function writtenBefore(?string $date): bool
    {
        return $date !== null && $date <= $this->limit;
    }

    /** @param  Collection<int, int>  $ids */
    private function delete(string $table, Collection $ids): int
    {
        return $ids->isEmpty() ? 0 : DB::table($table)->whereIn('id', $ids)->delete();
    }

    /**
     * The person's numbers that nobody else left in the account has: a shared number is
     * somebody else's too. Looked up once a run.
     */
    private function phones(): PhoneMatcher
    {
        return $this->phones ??= new PhoneMatcher(array_values(array_filter(
            $this->state['phones'] ?? [],
            fn (string $number) => ! $this->phoneInUse($number),
        )));
    }

    private function phoneInUse(string $number): bool
    {
        $pattern = (new PhoneMatcher([$number]))->likePatterns()[0];

        return collect([
            DB::table('subscribers')->whereIn('user_id', $this->userIds),
            DB::table('webinar_registrations')->whereIn(
                'webinar_id',
                DB::table('webinars')->whereIn('user_id', $this->userIds)->select('id'),
            ),
        ])->contains(fn (Builder $rows) => $rows->where('phone', 'like', $pattern)
            ->get(['phone', 'email'])
            // The person may have signed up again with the same number
            ->contains(fn (object $row) => PhoneMatcher::tail($row->phone) === PhoneMatcher::tail($number)
                && SubscriberErasureService::normaliseAddress((string) $row->email) !== $this->address->email));
    }

    /** The account's next export file written before the erasure, by name */
    private function nextExport(string $after): ?string
    {
        $listIds = DB::table('contact_lists')->whereIn('user_id', $this->userIds)->pluck('id')->flip();
        $limit = date_create($this->limit)->format('Y_m_d_His');

        return collect(Storage::files('exports'))
            ->filter(fn (string $path) => strcmp($path, $after) > 0
                && preg_match('#^exports/export_subscribers_(\d+)_(\d{4}(?:_\d\d){2}_\d{6})\.csv$#', $path, $name)
                && $listIds->has($name[1])
                && $name[2] <= $limit)
            ->sort(SORT_STRING)
            ->first();
    }

    private function fileMentions(string $path): bool
    {
        if (! $stream = Storage::readStream($path)) {
            Log::warning('An export could not be read while erasing a person', [
                'erasure_request_id' => $this->requestId, 'path' => $path,
            ]);

            return false;
        }

        try {
            while (($line = fgets($stream)) !== false) {
                if ($this->address->mentionedIn($line)) {
                    return true;
                }
            }

            return false;
        } finally {
            fclose($stream);
        }
    }
}

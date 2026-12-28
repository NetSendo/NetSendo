<?php

namespace App\Services\Erasure;

use App\Jobs\DispatchWebhookJob;
use App\Models\ErasureRequest;
use App\Models\Message;
use App\Models\Subscriber;
use App\Services\Crm\CrmTaskExternalCleanup;
use App\Services\SubscriberErasureService;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Removes what logs, notifications and the like say about an erased person: those of the
 * account only, table by table, in batches.
 *
 * A row is the person's when it names one of their old ids, or when it holds their address
 * (or, in webhook and API logs, their phone) and was written before the erasure.
 *
 * One batch is one transaction: it takes the entry's row, removes, adds to removed_counts
 * and moves the cursor, so a run can stop anywhere and two runs cannot count one row twice.
 */
class ContentSweep
{
    /** Ids of one batch */
    private const WINDOW = 5000;

    /** In this order. Failed jobs are last, to catch those that fail because of the erasure. */
    private const STEPS = [
        'notifications', 'webhook_logs', 'api_request_logs', 'activity_logs', 'ai_execution_logs',
        'ai_brain_activity_logs', 'form_submissions', 'automation_rule_logs', 'crm_tasks', 'exports',
        'brain', 'failed_jobs',
    ];

    private int $ownerId;

    /** @var array<int, int> the account owner and their team members */
    private array $userIds;

    private AddressMatcher $address;

    /** What matches by address or phone must have been written by then */
    private string $limit;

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
        $this->ownerId = $request->user_id;
        $this->userIds = app(SubscriberErasureService::class)->accountUserIds($request->user_id);
        $this->address = new AddressMatcher($request->email);
        $this->limit = ($request->cutoff_at ?? $request->completed_at)->format('Y-m-d H:i:s');
        $this->phones = null;

        while (! ($state['cursor']['done'] ?? false)) {
            $state = $this->batch($request->id, $state);

            if (now()->getPreciseTimestamp(3) / 1000 >= $deadline) {
                break;
            }
        }

        return $state;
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

        [$candidates, $matches, $remove] = $this->rule($table);

        $rows = DB::table($table)
            ->where('id', '>', $from)
            ->where('id', '<=', $to)
            ->where($candidates);

        // MySQL could take the index of user_id and read all of an account's rows for every window
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $rows->forceIndex('PRIMARY');
        }

        $removed = $remove($rows->get()->filter($matches));

        $this->state['cursor'] = $to >= $max ? $this->after($table) : ['step' => $table, 'after' => $to, 'max' => $max];

        return $removed;
    }

    /**
     * How one table is swept.
     *
     * @return array<int, Closure> what finds the candidates, what decides, what removes and counts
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
            'failed_jobs' => $this->failedJobRows(),
        };
    }

    /** Rows of a child table whose parent belongs to the account and that name no subscriber */
    private function ownedBy(string $key, string $parents): Closure
    {
        $ids = DB::table($parents)->whereIn('user_id', $this->userIds)->pluck('id')->all();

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
            fn (Collection $rows) => [$area => $this->delete($table, $rows)],
        ];
    }

    /** By the person's old ids whoever's row it is, by address among the account's own. */
    private function activityRows(): array
    {
        $columns = ['properties'];
        $models = array_filter([
            Subscriber::class => $this->state['subscriber_ids'] ?? [],
            Message::class => $this->state['message_ids'] ?? [],
        ]);

        return [
            fn (Builder $rows) => $rows->where(function (Builder $any) use ($columns, $models) {
                $any->where(fn (Builder $mine) => $mine->whereIn('user_id', $this->userIds)
                    ->where(fn (Builder $text) => self::whereLike($text, $columns, $this->address->likePatterns())));

                foreach ($models as $type => $ids) {
                    $any->orWhere(fn (Builder $one) => $one->where('model_type', $type)->whereIn('model_id', $ids));
                }
            }),
            fn (object $row) => in_array((int) $row->model_id, $models[$row->model_type] ?? [], true)
                || in_array($row->user_id, $this->userIds)
                    && $this->writtenBefore($row->created_at) && $this->mentions($row, $columns),
            fn (Collection $rows) => ['logs' => $this->delete('activity_logs', $rows)],
        ];
    }

    /**
     * The row stays for its token counts, without its text.
     *
     * @param  array<int, string>  $columns
     */
    private function blankedRows(string $table, array $columns): array
    {
        return [
            fn (Builder $rows) => $rows->whereIn('user_id', $this->userIds)
                ->where(fn (Builder $any) => self::whereLike($any, $columns, $this->address->likePatterns())),
            fn (object $row) => $this->writtenBefore($row->created_at) && $this->mentions($row, $columns),
            fn (Collection $rows) => ['logs' => DB::table($table)
                ->whereIn('id', $rows->pluck('id'))
                ->update(array_fill_keys($columns, null))],
        ];
    }

    /**
     * A task that has neither a contact nor a deal and whose text holds the address is about
     * the person and goes. Any other stays, without them on its guest list.
     */
    private function taskRows(): array
    {
        $guests = ['attendee_emails', 'attendees_data', 'conflict_data'];
        $texts = ['title', 'description', 'notes'];

        return [
            fn (Builder $rows) => $rows->whereIn('user_id', $this->userIds)
                ->where(fn (Builder $any) => self::whereLike($any, [...$guests, ...$texts], $this->address->likePatterns())),
            fn (object $row) => $this->writtenBefore($row->created_at),
            function (Collection $rows) use ($guests, $texts) {
                // Read again with a lock: the guest lists are written back
                $tasks = DB::table('crm_tasks')->whereIn('id', $rows->pluck('id'))->lockForUpdate()->get();

                [$aboutThem, $others] = $tasks->partition(fn (object $task) => $task->crm_contact_id === null
                    && $task->crm_deal_id === null && $this->mentions($task, $texts));

                if ($links = CrmTaskExternalCleanup::linksAmong($aboutThem->pluck('id')->all())) {
                    $this->state['outside'] = [...$this->state['outside'] ?? [], ...$links];
                    // A fresh round, so that the new links get all their tries
                    $this->state['attempts'] = 0;
                    $this->state['retry_at'] = 0;
                }

                return ['logs' => $this->delete('crm_tasks', $aboutThem)
                    + $others->filter(fn (object $task) => $this->cutGuest($task, $guests))->count()];
            },
        ];
    }

    /** @param  array<int, string>  $columns  JSON lists of guests */
    private function cutGuest(object $task, array $columns): bool
    {
        $changes = [];

        foreach ($columns as $column) {
            $guests = json_decode($task->$column ?? '', true);

            if (is_array($guests) && ($kept = $this->address->cutFrom($guests)) !== $guests) {
                $changes[$column] = json_encode($kept);
            }
        }

        if ($changes) {
            DB::table('crm_tasks')->where('id', $task->id)->update($changes);
        }

        return $changes !== [];
    }

    /**
     * A failed job carries the person as a model, by id, or is a webhook of the account
     * with their address in its data.
     */
    private function failedJobRows(): array
    {
        $models = [
            'Subscriber' => $this->state['subscriber_ids'] ?? [],
            'CrmContact' => $this->state['contact_ids'] ?? [],
        ];
        $webhookIds = DB::table('webhooks')->whereIn('user_id', $this->userIds)->pluck('id')->all();

        return [
            fn (Builder $rows) => $rows->where(fn (Builder $any) => self::whereLike(
                $any,
                ['payload'],
                ['%subscriber%', '%crmcontact%', '%dispatchwebhookjob%'],
            )),
            function (object $row) use ($models, $webhookIds) {
                $payload = json_decode($row->payload, true);
                $command = (string) ($payload['data']['command'] ?? '');

                foreach ($models as $model => $ids) {
                    if (array_intersect($this->serializedIds($command, $model), $ids)) {
                        return true;
                    }
                }

                return ($payload['displayName'] ?? null) === DispatchWebhookJob::class
                    && preg_match('/s:9:"webhookId";i:(\d+);/', $command, $webhook) === 1
                    && in_array((int) $webhook[1], $webhookIds)
                    && $this->writtenBefore($row->failed_at)
                    && $this->address->mentionedIn($command);
            },
            fn (Collection $rows) => ['logs' => $this->delete('failed_jobs', $rows)],
        ];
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

    private function delete(string $table, Collection $rows): int
    {
        return $rows->isEmpty() ? 0 : DB::table($table)->whereIn('id', $rows->pluck('id'))->delete();
    }

    /**
     * The person's numbers that nobody left in the account has: a shared number is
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
            ->pluck('phone')
            ->contains(fn (string $other) => PhoneMatcher::tail($other) === PhoneMatcher::tail($number)));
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
            Log::warning('An export could not be read while erasing a person', ['path' => $path]);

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

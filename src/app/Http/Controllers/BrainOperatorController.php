<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\FiltersByBrainProject;
use App\Licensing\Feature;
use App\Models\AiBrainSettings;
use App\Models\BrainOperatorSettings;
use App\Models\BrainOperatorTask;
use App\Models\BrainToolCall;
use App\Models\User;
use App\Services\Brain\Operator\CallPresenter;
use App\Services\Brain\Operator\DailyCounters;
use App\Services\Brain\Operator\Enums\CallOutcome;
use App\Services\Brain\Operator\Enums\OperatorMode;
use App\Services\Brain\Operator\Enums\TaskStatus;
use App\Services\Brain\Operator\OperatorAvailability;
use App\Services\Brain\Operator\OperatorDecisions;
use App\Services\Brain\Operator\OperatorRefused;
use App\Services\Brain\Operator\OperatorRunner;
use App\Services\Brain\Projects\ProjectDirectory;
use App\Services\LicenseService;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * How the account owner watches and steers Brain's own use of the connected tools (GOLD). Looking
 * at the state and stopping are open on SILVER; `brain.tools` and `licensed:brain_external_tools`
 * on the routes decide who gets in.
 */
class BrainOperatorController extends Controller
{
    use FiltersByBrainProject;

    /** What the owner may change, with the least and the most of each */
    private const LIMITS = [
        'daily_tasks' => [0, 10_000],
        'daily_sends' => [0, 10_000],
        'daily_changes' => [0, 10_000],
        'daily_irreversible' => [0, 10_000],
        'recipients_per_message' => [0, 10_000],
        'task_rounds' => [0, 10_000],
        'task_calls' => [0, 10_000],
        'task_minutes' => [0, 10_000],
        'task_tokens' => [10_000, 5_000_000],
    ];

    private const JOURNAL_PAGE = 25;

    public function __construct(
        private readonly OperatorAvailability $availability,
        private readonly CallPresenter $presenter,
    ) {}

    /** GET /brain/operator/state?project=<id>|none, which narrows the waiting calls only */
    public function state(Request $request, ProjectDirectory $projects): JsonResponse
    {
        return $this->stateOf($request->user(), $this->chosenProject($request, $projects));
    }

    /** PUT /brain/operator/settings */
    public function updateSettings(Request $request): JsonResponse
    {
        $rules = [];
        foreach (self::LIMITS as $key => [$min, $max]) {
            $rules["limits.{$key}"] = ['sometimes', 'integer', "between:{$min},{$max}"];
        }

        $input = $request->validate([
            'mode' => ['sometimes', Rule::enum(OperatorMode::class)],
            'confirm_auto' => 'accepted_if:mode,'.OperatorMode::Auto->value,
            // The keys are named, so that an unknown one is an error
            'limits' => 'sometimes|array:'.implode(',', array_keys(self::LIMITS)),
            ...$rules,
        ]);

        $settings = BrainOperatorSettings::forOwner($request->user()->id);
        $changes = [];

        if (isset($input['mode'])) {
            $changes['mode'] = $input['mode'];

            if ($input['mode'] === OperatorMode::Auto->value && $settings->mode() !== OperatorMode::Auto) {
                $changes['auto_enabled_at'] = now();
            }
        }

        if (! empty($input['limits'])) {
            $changes['limits'] = array_map(intval(...), $input['limits']) + ($settings->limits ?? []);
        }

        return $this->save($request->user(), $changes);
    }

    /** PUT /brain/operator/stop: the switch for every call to a connected tool */
    public function stop(Request $request, LicenseService $license): JsonResponse
    {
        $request->validate(['stopped' => 'required|boolean']);
        $stopped = $request->boolean('stopped');

        if (! $stopped) {
            $license->ensureAllows(Feature::BrainExternalTools);
        }

        return $this->save($request->user(), ['stopped' => $stopped]);
    }

    /** GET /brain/operator/tasks/{task} */
    public function task(Request $request, string $task): JsonResponse
    {
        return response()->json($this->presenter->task($this->ownTask($request, $task)));
    }

    /** POST /brain/operator/tasks/{task}/stop */
    public function stopTask(Request $request, OperatorRunner $runner, string $task): JsonResponse
    {
        $ended = $runner->end($this->ownTask($request, $task), TaskStatus::Stopped, 'by_owner', CallOutcome::Rejected);

        return response()->json($this->presenter->task($ended));
    }

    /** POST /brain/operator/calls/{call}/approve */
    public function approve(Request $request, OperatorDecisions $decisions, string $call): JsonResponse
    {
        $call = $this->ownCall($request, $call);

        return $this->deciding(fn () => $decisions->approve($call, $request->user()));
    }

    /** POST /brain/operator/calls/{call}/reject */
    public function reject(Request $request, OperatorDecisions $decisions, string $call): JsonResponse
    {
        $call = $this->ownCall($request, $call);
        $note = $request->validate(['note' => 'nullable|string|max:500'])['note'] ?? null;

        return $this->deciding(fn () => $decisions->reject($call, $request->user(), $note));
    }

    /** GET /brain/operator/calls: the journal, newest first */
    public function calls(Request $request, ProjectDirectory $projects): JsonResponse
    {
        $chosen = $this->chosenProject($request, $projects);
        $filters = $request->validate([
            'connection_id' => 'nullable|integer|min:1',
            'outcome' => ['nullable', Rule::enum(CallOutcome::class)],
        ]);

        return response()->json(
            $this->callsOf($request->user(), $chosen)
                ->when($filters['connection_id'] ?? null, fn ($query, $id) => $query->where('brain_connection_id', $id))
                ->when($filters['outcome'] ?? null, fn ($query, $outcome) => $query->where('outcome', $outcome))
                ->with(CallPresenter::RELATIONS)
                ->orderByDesc('id')
                ->paginate(self::JOURNAL_PAGE)
                ->withQueryString()
                ->through($this->presenter->preview(...)),
        );
    }

    /** GET /brain/operator/calls/{call}: one call with its whole result */
    public function call(Request $request, string $call): JsonResponse
    {
        return response()->json($this->presenter->card($this->ownCall($request, $call)));
    }

    private function stateOf(User $owner, ?int $chosen = null): JsonResponse
    {
        $settings = BrainOperatorSettings::forOwner($owner->id);
        $counters = app(DailyCounters::class);
        $reason = $this->availability->reason($owner, OperatorAvailability::PANEL_CHANNEL);
        $limits = array_keys(self::LIMITS);
        $counted = ['tasks', 'sends', 'changes', 'irreversible'];

        return response()->json([
            'mode' => $settings->mode()->value,
            'stopped' => $settings->isStopped(),
            'dry_run' => AiBrainSettings::getForUser($owner->id)->isDryRun(),
            'limits' => array_combine($limits, array_map($settings->limit(...), $limits)),
            'defaults' => array_map(intval(...), array_combine(
                $limits, array_map(fn (string $key) => config("netsendo.brain_tools.operator.{$key}"), $limits),
            )),
            'used_today' => array_combine($counted, array_map(fn (string $key) => $counters->used($owner->id, $key), $counted)),
            'pending' => $this->presenter->previews($this->callsOf($owner, $chosen)->where('outcome', CallOutcome::Pending)),
            'available' => $reason === null,
            'unavailable_reason' => $reason,
        ]);
    }

    /** @param  array<string, mixed>  $changes */
    private function save(User $owner, array $changes): JsonResponse
    {
        if ($changes !== []) {
            BrainOperatorSettings::updateOrCreate(['user_id' => $owner->id], $changes);
        }

        return $this->stateOf($owner);
    }

    /** @param  Closure(): BrainToolCall  $decide */
    private function deciding(Closure $decide): JsonResponse
    {
        try {
            $call = $decide();
        } catch (OperatorRefused $e) {
            $message = $e->reason === 'stopped' ? ['message' => __('brain.operator.decision.stopped')] : [];

            return response()->json(['reason' => $e->reason] + $message, match ($e->reason) {
                'not_owner', 'no_licence' => 403,
                'switched_off' => 404,
                default => 409,
            });
        }

        return response()->json([
            'call' => $this->presenter->card($call),
            'task' => $this->presenter->task($call->task),
        ]);
    }

    /**
     * @param  ?int  $chosen  as chosenProject() gives it: a call belongs to the project of its task
     * @return Builder<BrainToolCall>
     */
    private function callsOf(User $owner, ?int $chosen = null): Builder
    {
        return BrainToolCall::query()->where('user_id', $owner->id)
            ->when($chosen !== null, fn ($query) => $query->whereHas('task', fn ($task) => $this->ofChosenProject($task, $chosen)));
    }

    /** Another account's and a missing one look the same. */
    private function ownTask(Request $request, string $id): BrainOperatorTask
    {
        return BrainOperatorTask::where('user_id', $request->user()->id)->findOrFail($id);
    }

    private function ownCall(Request $request, string $id): BrainToolCall
    {
        return $this->callsOf($request->user())->findOrFail($id);
    }
}

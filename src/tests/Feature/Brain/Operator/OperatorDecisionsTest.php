<?php

namespace Tests\Feature\Brain\Operator;

use App\Jobs\ContinueOperatorTask;
use App\Models\BrainOperatorTask;
use App\Models\BrainToolCall;
use App\Models\Setting;
use App\Models\Subscriber;
use App\Models\SuppressionList;
use App\Models\User;
use App\Services\Brain\Operator\Enums\CallOutcome;
use App\Services\Brain\Operator\Enums\TaskStatus;
use App\Services\Brain\Operator\OperatorDecisions;
use App\Services\Brain\Operator\OperatorRefused;
use App\Services\Brain\Operator\OperatorRunner;
use App\Services\Brain\Tools\Enums\ToolLevel;
use App\Services\ErasureRequestService;
use App\Services\LicenseService;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Feature\Brain\Operator\Concerns\RunsOperatorTasks;
use Tests\TestCase;

/** The queue runs at once here: a decision that wakes the task finishes it. */
class OperatorDecisionsTest extends TestCase
{
    use RefreshDatabase, RunsOperatorTasks;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        $this->setUpOperator();
    }

    private function decisions(): OperatorDecisions
    {
        return app(OperatorDecisions::class);
    }

    /** @return list<BrainToolCall> the calls of a task that waits for the owner */
    private function waiting(string|array ...$calls): array
    {
        $this->model->then($this->calls(...($calls ?: [$this->mail()])));
        $task = $this->advance($this->start());
        $this->assertSame(TaskStatus::Waiting, $task->status);

        return $task->calls()->orderBy('id')->get()->all();
    }

    private function assertDecided(Closure $decide): void
    {
        try {
            $decide();
            $this->fail('The decision was taken a second time.');
        } catch (OperatorRefused $e) {
            $this->assertSame('already_decided', $e->reason);
        }
    }

    public function test_an_approval_makes_the_stored_call_and_wakes_the_task(): void
    {
        [$call] = $this->waiting();
        $this->model->then($this->says('Sent.'));

        $decided = $this->decisions()->approve($call, $this->owner);

        $this->assertSame([CallOutcome::Approved, $this->owner->id, 'Sent'], [$decided->outcome, $decided->decided_by, $decided->result]);
        $this->assertNotNull($decided->decided_at);
        $this->assertSame(['to' => 'anna@example.com', 'text' => 'Hello'], $this->gateway->calls[0]['arguments']);
        $this->assertSame([['Sent', false]], $this->results());
        $this->assertSame([TaskStatus::Completed, 1], [$call->task->fresh()->status, $call->task->fresh()->calls_count]);
    }

    public function test_the_second_of_two_approvals_makes_nothing(): void
    {
        [$call] = $this->waiting();
        $stale = $call->fresh();
        $this->model->then($this->says('Sent.'));

        // The second comes while the server still works on the first
        $this->gateway->during(fn () => $this->assertDecided(fn () => $this->decisions()->approve($stale, $this->owner)));
        $this->decisions()->approve($call, $this->owner);
        $this->assertDecided(fn () => $this->decisions()->approve($stale, $this->owner));
        $this->assertDecided(fn () => $this->decisions()->reject($stale, $this->owner));

        $this->assertSame(['send'], $this->made());
        $this->assertSame(CallOutcome::Approved, $call->fresh()->outcome);
    }

    public function test_the_task_waits_for_every_call(): void
    {
        [$first, $second] = $this->waiting($this->mail(), $this->mail('ewa@example.com'));

        $this->decisions()->approve($second, $this->owner);
        $this->assertSame(TaskStatus::Waiting, $first->task->fresh()->status);

        $this->model->then($this->says('One sent.'));
        $this->decisions()->reject($first, $this->owner, ' Not her ');

        $this->assertSame([['rejected by the owner: Not her', true], ['Sent', false]], $this->results());
        $this->assertSame([CallOutcome::Rejected, 'Not her'], [$first->fresh()->outcome, $first->fresh()->note]);
        $this->assertSame(['send'], $this->made());
        $this->assertSame(TaskStatus::Completed, $first->task->fresh()->status);
    }

    public function test_a_decision_during_the_run_does_not_leave_the_task_waiting(): void
    {
        $this->model->then($this->calls($this->mail(), 'list'), $this->says('Both done.'));
        $task = $this->start();
        $approved = false;
        $this->gateway->during(function () use ($task, &$approved) {
            if (! $approved) {
                $approved = true;
                $this->decisions()->approve($task->calls()->where('outcome', CallOutcome::Pending)->sole(), $this->owner);
            }
        });

        $this->assertSame(TaskStatus::Completed, $this->advance($task)->status);
        $this->assertEqualsCanonicalizing(['list', 'send'], $this->made());
        $this->assertSame([['Sent', false], ['Two messages', false]], $this->results());
    }

    public function test_a_decision_just_before_the_lock_is_released_is_not_lost(): void
    {
        $this->model->then($this->calls($this->mail()), $this->says('Sent.'));
        $task = $this->start();
        $done = false;
        // The save that makes the task wait is done, the lock of the run is still held
        BrainOperatorTask::saved(function (BrainOperatorTask $saved) use (&$done) {
            if (! $done && $saved->status === TaskStatus::Waiting) {
                $done = true;
                $this->decisions()->approve($saved->calls()->sole(), $this->owner);
            }
        });

        $this->assertSame(TaskStatus::Completed, $this->advance($task)->status);
        $this->assertSame(['send'], $this->made());
    }

    /** @return array<string, array{Closure(self): void, string}> */
    public static function changes(): array
    {
        return [
            'tool switched off' => [fn (self $t) => $t->send->update(['level' => ToolLevel::Off]), 'tool_off'],
            'connection paused' => [fn (self $t) => $t->connection->update(['paused_at' => now()]), 'tool_off'],
            'recipient blocked' => [function (self $t) {
                Subscriber::factory()->create(['user_id' => $t->owner->id, 'email' => 'anna@example.com']);
                SuppressionList::create(['user_id' => $t->owner->id, 'email' => 'anna@example.com', 'reason' => 'manual', 'suppressed_at' => now()]);
            }, 'recipient_blocked'],
            'daily limit' => [fn (self $t) => $t->settings(['limits' => ['daily_sends' => 0]]), 'daily_limit'],
            'limit of the task' => [fn (self $t) => $t->settings(['limits' => ['task_calls' => 0]]), 'task_limit'],
        ];
    }

    #[DataProvider('changes')]
    public function test_the_rules_are_checked_again_at_the_approval(Closure $change, string $reason): void
    {
        [$call] = $this->waiting();
        $change($this);
        $this->model->then($this->says('Not sent.'));

        $decided = $this->decisions()->approve($call, $this->owner);

        $this->assertSame([CallOutcome::Refused, $reason], [$decided->outcome, $decided->refusal_reason]);
        $this->assertTrue($decided->is_error);
        $this->assertSame([], $this->made());
        $this->assertSame(0, $call->task->fresh()->calls_count);
        $this->assertNotNull($call->task->fresh()->finished_at);
    }

    private function assertRefusedAsStopped(BrainToolCall $call): void
    {
        try {
            $this->decisions()->approve($call, $this->owner);
            $this->fail('The call was approved.');
        } catch (OperatorRefused $e) {
            $this->assertSame('stopped', $e->reason);
        }

        $call = $call->fresh();
        $this->assertSame([CallOutcome::Pending, null, null], [$call->outcome, $call->decided_at, $call->result]);
        $this->assertSame([TaskStatus::Waiting, 0], [$call->task->status, $call->task->calls_count]);
        $this->assertSame([], $this->made());
    }

    public function test_while_the_tools_are_stopped_a_request_is_kept(): void
    {
        [$call] = $this->waiting();
        $this->settings(['stopped' => true]);
        $this->assertRefusedAsStopped($call);

        $this->settings(['stopped' => false]);
        $this->model->then($this->says('Sent.'));

        $this->assertSame(CallOutcome::Approved, $this->decisions()->approve($call, $this->owner)->outcome);
        $this->assertSame(['send'], $this->made());
    }

    public function test_tools_stopped_while_the_approval_is_checked_keep_the_request(): void
    {
        [$call] = $this->waiting();
        BrainOperatorTask::retrieved(fn () => $this->settings(['stopped' => true]));

        $this->assertRefusedAsStopped($call);
    }

    public function test_a_request_can_be_rejected_while_the_tools_are_stopped(): void
    {
        [$call] = $this->waiting();
        $this->settings(['stopped' => true]);

        $this->assertSame(CallOutcome::Rejected, $this->decisions()->reject($call, $this->owner)->outcome);
        $this->assertSame([TaskStatus::Stopped, 'stopped'], [$call->task->fresh()->status, $call->task->fresh()->stop_reason]);
    }

    public function test_a_request_approved_under_simulation_makes_nothing(): void
    {
        [$call] = $this->waiting();
        $this->simulation();
        $this->model->then($this->says('Not sent, this is a simulation.'));

        $decided = $this->decisions()->approve($call, $this->owner);

        $this->assertSame([CallOutcome::DryRun, $this->owner->id, null], [$decided->outcome, $decided->decided_by, $decided->executed_at]);
        $this->assertSame([['dry run, not executed', false]], $this->results());
        $this->assertSame([], $this->made());
        $this->assertSame(TaskStatus::Completed, $call->task->fresh()->status);
    }

    public function test_an_approval_after_the_time_is_up_makes_nothing(): void
    {
        [$call] = $this->waiting();
        $this->model->then($this->says('Nobody answered.'));
        $this->travel(25)->hours();

        $this->assertSame(CallOutcome::Expired, $this->decisions()->approve($call, $this->owner)->outcome);
        $this->assertSame([], $this->made());
    }

    public function test_only_the_owner_decides(): void
    {
        [$call] = $this->waiting();
        $member = User::factory()->create(['admin_user_id' => $this->owner->id]);

        foreach ([User::factory()->create(), $member] as $user) {
            foreach (['approve', 'reject'] as $decision) {
                try {
                    $this->decisions()->$decision($call, $user);
                    $this->fail('Someone else decided.');
                } catch (OperatorRefused $e) {
                    $this->assertSame('not_owner', $e->reason);
                }
            }
        }

        $this->assertSame(CallOutcome::Pending, $call->fresh()->outcome);
        $this->assertSame([], $this->made());
    }

    public function test_a_task_that_is_over_takes_no_decision(): void
    {
        [$call] = $this->waiting();
        BrainOperatorTask::whereKey($call->brain_operator_task_id)->update(['status' => TaskStatus::Stopped]);

        $this->assertDecided(fn () => $this->decisions()->approve($call, $this->owner));
        $this->assertSame([], $this->made());
    }

    public function test_a_task_stopped_during_an_approved_call_stays_stopped(): void
    {
        [$call] = $this->waiting();
        $this->gateway->during(fn () => BrainOperatorTask::whereKey($call->brain_operator_task_id)
            ->update(['status' => TaskStatus::Stopped, 'stop_reason' => 'person_erased'] + BrainOperatorTask::withoutContent()));

        $this->assertNull($this->decisions()->approve($call, $this->owner)->result);

        $task = $call->task->fresh();
        $this->assertSame([TaskStatus::Stopped, 'person_erased', null], [$task->status, $task->stop_reason, $task->transcript]);
        $this->assertCount(1, $this->model->requests);
    }

    public function test_a_result_that_cannot_be_saved_ends_the_task(): void
    {
        [$first, $second] = $this->waiting($this->mail(), $this->mail('ewa@example.com'));
        BrainToolCall::updating(fn (BrainToolCall $call) => $call->executed_at && throw new RuntimeException('too long'));

        $this->decisions()->approve($first, $this->owner);

        $task = $first->task->fresh();
        $this->assertSame([TaskStatus::Failed, 'save_failed'], [$task->status, $task->stop_reason]);
        $this->assertSame(CallOutcome::Expired, $second->fresh()->outcome);
        $this->assertSame(['send'], $this->made());
    }

    public function test_the_task_goes_on_in_the_queue(): void
    {
        [$call] = $this->waiting();
        Queue::fake();

        $this->decisions()->reject($call, $this->owner);

        Queue::assertPushed(ContinueOperatorTask::class, fn (ContinueOperatorTask $job) => $job->taskId === $call->brain_operator_task_id);
        $this->assertSame(TaskStatus::Running, $call->task->fresh()->status);
    }

    /** @return array<string, array{Closure(self): void, string}> */
    public static function unavailable(): array
    {
        return [
            'switched off' => [fn (self $t) => config(['netsendo.brain_tools.enabled' => false]), 'switched_off'],
            'no licence' => [function (self $t) {
                Setting::where('key', 'like', 'license_%')->delete();
                $t->app->forgetInstance(LicenseService::class);
            }, 'no_licence'],
        ];
    }

    #[DataProvider('unavailable')]
    public function test_an_approval_needs_the_operator_and_a_rejection_does_not(Closure $change, string $reason): void
    {
        [$call] = $this->waiting();
        $change($this);

        try {
            $this->decisions()->approve($call, $this->owner);
            $this->fail('The call was approved.');
        } catch (OperatorRefused $e) {
            $this->assertSame($reason, $e->reason);
        }

        $this->assertSame(CallOutcome::Pending, $call->fresh()->outcome);
        $this->assertSame([], $this->made());

        $this->assertSame(CallOutcome::Rejected, $this->decisions()->reject($call, $this->owner)->outcome);
        $this->assertSame([TaskStatus::Stopped, $reason], [$call->task->fresh()->status, $call->task->fresh()->stop_reason]);
    }

    public function test_an_erasure_of_a_result_stops_the_call_that_waits_beside_it(): void
    {
        $this->gateway->answer('list', 'From: anna@example.com');
        [$send, $list] = $this->waiting($this->mail('office@example.com'), 'list');
        $person = Subscriber::factory()->create(['user_id' => $this->owner->id, 'email' => 'anna@example.com']);

        app(ErasureRequestService::class)->completeFromPanel($person, $this->owner);

        $task = $send->task->fresh();
        $this->assertSame([TaskStatus::Stopped, 'person_erased', null], [$task->status, $task->stop_reason, $task->transcript]);
        $this->assertNull($list->fresh()->result);
        $this->assertSame(CallOutcome::Expired, $send->fresh()->outcome);
        $this->assertDecided(fn () => $this->decisions()->approve($send, $this->owner));
        $this->assertSame(['list'], $this->made());
        $this->assertSame(__('brain.operator.ended.person_erased'), $this->conversation->messages()->sole()->content);
    }

    public function test_the_calls_of_a_task_the_owner_stops_count_as_declined(): void
    {
        [$first, $second] = $this->waiting($this->mail(), $this->mail('ewa@example.com'));

        app(OperatorRunner::class)->end($first->task, TaskStatus::Stopped, 'by_owner', CallOutcome::Rejected);

        foreach ([$first->fresh(), $second->fresh()] as $call) {
            $this->assertSame([CallOutcome::Rejected, 'task stopped by the owner'], [$call->outcome, $call->note]);
        }
        $this->assertSame([TaskStatus::Stopped, 'by_owner'], [$first->task->fresh()->status, $first->task->fresh()->stop_reason]);
        $this->assertSame([], $this->made());
    }

    public function test_a_decision_about_an_emptied_call_keeps_the_mark_of_the_erasure(): void
    {
        foreach ([
            [fn (BrainToolCall $call) => $this->decisions()->approve($call, $this->owner), CallOutcome::Expired],
            [fn (BrainToolCall $call) => $this->decisions()->reject($call, $this->owner, 'Not Anna'), CallOutcome::Rejected],
            [fn (BrainToolCall $call) => $this->decisions()->expire($call), CallOutcome::Expired],
        ] as [$decide, $outcome]) {
            [$call] = $this->waiting();
            BrainToolCall::whereKey($call->id)->update(BrainToolCall::withoutContent());

            $decided = $decide($call);

            $this->assertSame([$outcome, null, null], [$decided->outcome, $decided->result, $decided->note]);
            $this->assertNotNull($decided->content_pruned_at);
            $task = $call->task->fresh();
            $this->assertSame([TaskStatus::Stopped, 'person_erased', null], [$task->status, $task->stop_reason, $task->transcript]);
        }

        $this->assertSame([], $this->made());
    }

    /**
     * On MySQL an erasure can still read `pending` from its snapshot after the approval was
     * committed. SQLite has no such snapshot, so the call changes right after that read.
     */
    public function test_the_end_of_a_task_does_not_rewrite_a_call_that_was_just_approved(): void
    {
        [$call, $other] = $this->waiting($this->mail(), $this->mail('ewa@example.com'));
        $approved = false;
        $reads = [];
        DB::listen(function ($query) use ($call, &$approved, &$reads) {
            // Without the quotes, which differ from database to database
            $sql = str_replace(['"', '`'], '', $query->sql);

            if (! preg_match('/^select .* from brain_tool_calls /', $sql)) {
                return;
            }

            $reads[] = $sql;

            if (! $approved) {
                $approved = true;
                BrainToolCall::whereKey($call->id)->update(['outcome' => CallOutcome::Approved, 'executed_at' => now()]);
            }
        });

        DB::transaction(fn () => app(OperatorRunner::class)->end($call->task, TaskStatus::Stopped, 'person_erased'));

        $this->assertTrue($approved);
        // A locking read by the outcome would lock calls of other tasks as well
        $this->assertStringContainsString('where brain_tool_calls.brain_operator_task_id = ', $reads[0]);
        $this->assertStringNotContainsString('outcome', $reads[0]);
        $this->assertSame(CallOutcome::Approved, $call->fresh()->outcome);
        $this->assertNotNull($call->fresh()->executed_at);
        $this->assertSame(CallOutcome::Expired, $other->fresh()->outcome);
    }
}

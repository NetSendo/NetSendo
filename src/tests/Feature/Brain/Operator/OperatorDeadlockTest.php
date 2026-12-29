<?php

namespace Tests\Feature\Brain\Operator;

use App\Models\BrainOperatorTask;
use App\Models\BrainToolCall;
use App\Services\Brain\Operator\Enums\CallOutcome;
use App\Services\Brain\Operator\Enums\TaskStatus;
use App\Services\Brain\Operator\OperatorDecisions;
use App\Services\Brain\Operator\OperatorRunner;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Brain\Operator\Concerns\RunsOperatorTasks;
use Tests\TestCase;

/**
 * The database ends one of two transactions that wait for each other. Laravel repeats only an
 * outermost transaction, so these tests run without the one RefreshDatabase opens.
 */
class OperatorDeadlockTest extends TestCase
{
    use RefreshDatabase, RunsOperatorTasks;

    protected function setUp(): void
    {
        parent::setUp();

        DB::commit();
        Http::preventStrayRequests();
        $this->setUpOperator();
    }

    protected function tearDown(): void
    {
        // What was committed here must not reach the next test
        RefreshDatabaseState::$migrated = false;

        parent::tearDown();
    }

    /** @return array<string, array{Closure(BrainToolCall): bool}> */
    public static function writes(): array
    {
        return [
            'the decision' => [fn (BrainToolCall $call) => $call->outcome === CallOutcome::Approved && $call->executed_at === null],
            'the result' => [fn (BrainToolCall $call) => $call->executed_at !== null],
        ];
    }

    #[DataProvider('writes')]
    public function test_a_deadlock_loses_neither_a_decision_nor_the_trace_of_a_call(Closure $write): void
    {
        $this->model->then($this->calls($this->mail()), $this->says('Sent.'));
        $task = $this->advance($this->start());
        $deadlocks = 0;
        BrainToolCall::saved(function (BrainToolCall $call) use ($write, &$deadlocks) {
            if ($deadlocks < 2 && $write($call)) {
                $deadlocks++;
                throw new PDOException('Deadlock found when trying to get lock; try restarting transaction');
            }
        });

        $call = app(OperatorDecisions::class)->approve($task->calls()->sole(), $this->owner);

        $this->assertSame(2, $deadlocks);
        $this->assertSame([CallOutcome::Approved, 'Sent', false], [$call->outcome, $call->result, $call->is_error]);
        $this->assertNotNull($call->executed_at);
        $this->assertSame(['send'], $this->made());
        $this->assertSame([TaskStatus::Completed, 1], [$task->fresh()->status, $task->fresh()->calls_count]);
    }

    /** @param  class-string  $model  whose rows meet the deadlock, twice, when $write is true for them */
    private function deadlocks(string $model, Closure $write): Closure
    {
        $met = 0;
        $model::saved(function ($row) use ($write, &$met) {
            if ($met < 2 && $write($row)) {
                $met++;
                throw new PDOException('Deadlock found when trying to get lock; try restarting transaction');
            }
        });

        return function () use (&$met) {
            $this->assertSame(2, $met);
        };
    }

    private function waiting(): BrainToolCall
    {
        $this->model->then($this->calls($this->mail()));

        return $this->advance($this->start())->calls()->sole();
    }

    public function test_the_stop_of_the_owner_survives_a_deadlock(): void
    {
        $call = $this->waiting();
        $assertMet = $this->deadlocks(BrainToolCall::class, fn (BrainToolCall $row) => $row->note !== null);

        $task = app(OperatorRunner::class)->end($call->task, TaskStatus::Stopped, 'by_owner', CallOutcome::Rejected);

        $assertMet();
        $this->assertSame([TaskStatus::Stopped, 'by_owner'], [$task->status, $task->stop_reason]);
        $this->assertSame([CallOutcome::Rejected, 'task stopped by the owner'], [$call->fresh()->outcome, $call->fresh()->note]);
        $this->assertSame(__('brain.operator.ended.by_owner'), $this->conversation->messages()->sole()->content, 'Said once.');
    }

    public function test_a_task_goes_on_after_a_deadlock(): void
    {
        $call = $this->waiting();
        BrainToolCall::whereKey($call->id)->update(['outcome' => CallOutcome::Expired]);
        $this->model->then($this->says('Not sent.'));
        $assertMet = $this->deadlocks(
            BrainOperatorTask::class,
            fn (BrainOperatorTask $row) => $row->status === TaskStatus::Running && $row->wasChanged('status'),
        );

        app(OperatorDecisions::class)->resume($call->brain_operator_task_id);

        $assertMet();
        $this->assertSame(TaskStatus::Completed, $call->task->fresh()->status);
    }

    public function test_a_call_without_a_result_is_closed_after_a_deadlock(): void
    {
        $call = $this->waiting();
        BrainToolCall::whereKey($call->id)->update(['outcome' => CallOutcome::Approved]);
        $assertMet = $this->deadlocks(BrainToolCall::class, fn (BrainToolCall $row) => $row->result === 'No answer.');

        app(OperatorRunner::class)->closeCall($call, 'No answer.');

        $assertMet();
        $this->assertSame(['No answer.', true], [$call->fresh()->result, $call->fresh()->is_error]);
    }
}

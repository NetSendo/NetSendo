<?php

namespace Tests\Feature\Brain\Operator;

use App\Models\BrainToolCall;
use App\Services\Brain\Operator\Enums\CallOutcome;
use App\Services\Brain\Operator\Enums\TaskStatus;
use App\Services\Brain\Operator\OperatorDecisions;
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
}

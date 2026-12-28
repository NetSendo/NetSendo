<?php

namespace Tests\Feature\Brain\Operator;

use App\Models\BrainOperatorTask;
use App\Models\BrainToolCall;
use App\Services\Brain\Operator\Enums\CallOutcome;
use App\Services\Brain\Operator\Enums\TaskStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Brain\Operator\Concerns\RunsOperatorTasks;
use Tests\TestCase;

class OperatorTendTest extends TestCase
{
    use RefreshDatabase, RunsOperatorTasks;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        $this->setUpOperator();
    }

    private function tend(): void
    {
        $this->artisan('brain:operator-tend')->assertSuccessful();
    }

    private function waiting(): BrainOperatorTask
    {
        $this->model->then($this->calls($this->mail()));

        return $this->advance($this->start());
    }

    public function test_an_unanswered_call_expires_and_the_task_goes_on_without_it(): void
    {
        $task = $this->waiting();

        $this->travel(23)->hours();
        $this->tend();
        $this->assertSame(TaskStatus::Waiting, $task->fresh()->status);

        $this->travel(61)->minutes();
        $this->model->then($this->says('Nobody answered.'));
        $this->tend();

        $this->assertSame(CallOutcome::Expired, $task->calls()->sole()->outcome);
        $this->assertSame([['The owner did not decide in time. The call was not made.', true]], $this->results());
        $this->assertSame(TaskStatus::Completed, $task->fresh()->status);
        $this->assertSame([], $this->made());
    }

    public function test_a_task_without_progress_is_ended_after_half_an_hour(): void
    {
        $task = $this->start();

        $this->travel(29)->minutes();
        $this->tend();
        $this->assertSame(TaskStatus::Running, $task->fresh()->status);

        $this->travel(2)->minutes();
        $this->tend();

        $task->refresh();
        $this->assertSame([TaskStatus::Failed, 'interrupted'], [$task->status, $task->stop_reason]);
        $this->assertNotNull($task->finished_at);
        $this->advance($task);
        $this->assertSame([], $this->model->requests);
    }

    public function test_an_approved_call_whose_process_died_does_not_hold_the_task(): void
    {
        $task = $this->waiting();
        BrainToolCall::query()->update(['outcome' => CallOutcome::Approved, 'decided_at' => now()]);

        $this->travel(5)->minutes();
        $this->tend();
        $this->assertSame(TaskStatus::Waiting, $task->fresh()->status);

        $this->travel(26)->minutes();
        $this->model->then($this->says('It is not known.'));
        $this->tend();

        $this->assertSame([['interrupted, outcome unknown', true]], $this->results());
        $this->assertSame(TaskStatus::Completed, $task->fresh()->status);
        $this->assertSame([], $this->made());
    }

    public function test_a_decided_task_that_was_not_woken_goes_on(): void
    {
        $task = $this->waiting();
        BrainToolCall::sole()->update(['outcome' => CallOutcome::Approved, 'executed_at' => now(), 'result' => 'Sent']);
        $this->model->then($this->says('Sent.'));

        $this->tend();

        $this->assertSame(TaskStatus::Completed, $task->fresh()->status);
    }

    public function test_a_waiting_task_is_not_interrupted(): void
    {
        Queue::fake();
        $task = $this->waiting();

        $this->travel(2)->hours();
        $this->tend();

        $this->assertSame(TaskStatus::Waiting, $task->fresh()->status);
        Queue::assertNothingPushed();
    }
}

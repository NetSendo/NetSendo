<?php

namespace Tests\Feature\Brain\Operator;

use App\Models\BrainOperatorTask;
use App\Models\BrainToolCall;
use App\Models\Subscriber;
use App\Models\User;
use App\Services\Brain\Operator\Enums\CallOutcome;
use App\Services\Brain\Operator\Enums\TaskStatus;
use App\Services\Brain\Operator\PersonHashes;
use App\Services\ErasureRequestService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Brain\Operator\Concerns\MakesOperatorRecords;
use Tests\TestCase;

class OperatorPruneTest extends TestCase
{
    use MakesOperatorRecords, RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create();
    }

    /** @return array{BrainOperatorTask, BrainToolCall} */
    private function taskWithCall(array $task = [], array $call = [], ?User $owner = null): array
    {
        $task = $this->operatorTask($owner ?? $this->owner, $task);

        return [$task, $this->toolCall($task, $call + ['created_at' => $task->created_at])];
    }

    private function assertContentGone(BrainOperatorTask $task, BrainToolCall $call): void
    {
        $task->refresh();
        $call->refresh();

        foreach (['system_prompt', 'instruction', 'transcript', 'summary', 'person_hashes'] as $column) {
            $this->assertNull($task->$column, "task {$column}");
        }
        foreach (['arguments', 'result', 'note', 'person_hashes'] as $column) {
            $this->assertNull($call->$column, "call {$column}");
        }

        $this->assertNotNull($task->content_pruned_at);
        $this->assertNotNull($call->content_pruned_at);
        // The trail stays
        $this->assertSame('Mail · list', $call->tool_name);
    }

    private function assertContentKept(BrainOperatorTask $task, BrainToolCall $call): void
    {
        $this->assertNotNull($task->refresh()->transcript);
        $this->assertNotNull($task->instruction);
        $this->assertNull($task->content_pruned_at);
        $this->assertNotNull($call->refresh()->arguments);
        $this->assertNotNull($call->result);
        $this->assertNull($call->content_pruned_at);
    }

    public function test_content_goes_after_thirty_days(): void
    {
        $old = $this->taskWithCall(['created_at' => now()->subDays(31)], ['note' => 'Not now']);
        $recent = $this->taskWithCall(['created_at' => now()->subDays(29)]);

        $this->artisan('brain:operator-prune')->assertSuccessful();

        $this->assertContentGone(...$old);
        $this->assertContentKept(...$recent);
    }

    public function test_content_written_after_an_emptying_goes_too(): void
    {
        [$task, $call] = $this->taskWithCall();
        $task->update(BrainOperatorTask::withoutContent());
        $call->update(BrainToolCall::withoutContent());
        $this->assertContentGone($task, $call);

        // A loop that was working meanwhile saves what it holds
        $task->update(['instruction' => 'Check again', 'transcript' => [['role' => 'user', 'content' => 'Check again']]]);
        $call->update(['arguments' => ['folder' => 'inbox'], 'result' => 'One message']);
        $this->assertContentKept($task, $call);

        $this->travel(31)->days();
        $this->artisan('brain:operator-prune')->assertSuccessful();

        $this->assertContentGone($task, $call);
    }

    /** Saves new content on models that were loaded before their rows were emptied, as a working loop does. */
    private function saveLate(BrainOperatorTask $task, BrainToolCall $call): void
    {
        $this->assertNotNull($task->fresh()->content_pruned_at);
        $this->assertNotNull($call->fresh()->content_pruned_at);

        $task->update(['transcript' => [['role' => 'tool', 'content' => 'From: anna@example.com, again']]]);
        $call->update(['result' => 'From: anna@example.com, again']);

        foreach ([$task->fresh(), $call->fresh()] as $stored) {
            $this->assertNull($stored->content_pruned_at);
            $this->assertSame([PersonHashes::of('anna@example.com')], $stored->person_hashes);
        }
    }

    /** @return array{BrainOperatorTask, BrainToolCall} */
    private function aboutAnna(): array
    {
        return $this->taskWithCall(
            ['transcript' => [['role' => 'tool', 'content' => 'From: anna@example.com']]],
            ['result' => 'From: anna@example.com'],
        );
    }

    public function test_content_saved_late_after_the_prune_goes_too(): void
    {
        [$task, $call] = $this->aboutAnna();
        $this->travel(31)->days();
        $this->artisan('brain:operator-prune')->assertSuccessful();

        $this->saveLate($task, $call);
        $this->artisan('brain:operator-prune')->assertSuccessful();

        $this->assertContentGone($task, $call);
    }

    public function test_content_saved_late_after_an_erasure_goes_after_thirty_days(): void
    {
        [$task, $call] = $this->aboutAnna();
        $this->erase('anna@example.com');

        $this->saveLate($task, $call);
        $this->travel(31)->days();
        $this->artisan('brain:operator-prune')->assertSuccessful();

        $this->assertContentGone($task, $call);
    }

    public function test_content_saved_late_is_found_by_the_next_erasure(): void
    {
        [$task, $call] = $this->aboutAnna();
        $this->erase('anna@example.com');

        $this->saveLate($task, $call);
        $this->erase('anna@example.com');

        $this->assertContentGone($task, $call);
    }

    public function test_rows_go_after_twelve_months(): void
    {
        [$old, $oldCall] = $this->taskWithCall(['created_at' => now()->subMonths(13)]);
        [$recent, $recentCall] = $this->taskWithCall(['created_at' => now()->subMonths(11)]);

        $this->artisan('brain:operator-prune')->assertSuccessful();

        $this->assertModelMissing($old);
        $this->assertModelMissing($oldCall);
        $this->assertModelExists($recent);
        $this->assertModelExists($recentCall);
    }

    public function test_it_runs_every_day(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($event) => str_contains((string) $event->command, 'brain:operator-prune'));

        $this->assertNotNull($event);
        $this->assertMatchesRegularExpression('/^\d+ \d+ \* \* \*$/', $event->expression);
    }

    private function erase(string $email, ?User $owner = null): void
    {
        $owner ??= $this->owner;
        $person = Subscriber::factory()->create(['user_id' => $owner->id, 'email' => $email]);

        app(ErasureRequestService::class)->completeFromPanel($person, $owner);
    }

    public function test_content_with_too_many_addresses_goes_with_anybody_of_the_account(): void
    {
        $crowd = implode(' ', array_map(fn (int $i) => "user{$i}@example.com", range(0, PersonHashes::LIMIT)));
        [$task, $call] = $this->taskWithCall(
            ['status' => TaskStatus::Waiting, 'instruction' => $crowd],
            ['outcome' => CallOutcome::Pending, 'result' => $crowd],
        );
        $this->assertSame(['*'], $task->fresh()->person_hashes);
        $this->assertSame(['*'], $call->fresh()->person_hashes);

        $this->erase('anna@example.com', User::factory()->create());
        $this->assertContentKept($task, $call);
        $this->assertSame(TaskStatus::Waiting, $task->status);
        $this->assertSame(CallOutcome::Pending, $call->outcome);

        $this->erase('anna@example.com');
        $this->assertContentGone($task, $call);
        $this->assertSame(TaskStatus::Stopped, $task->status);
        $this->assertSame(CallOutcome::Expired, $call->outcome);
    }

    public function test_erasing_a_person_clears_what_names_them_and_nothing_else(): void
    {
        $about = fn (string $email) => [
            ['transcript' => [['role' => 'tool', 'content' => "From: {$email}"]]],
            ['arguments' => ['to' => [$email]], 'note' => "Ask {$email}"],
        ];
        $theirs = $this->taskWithCall(...$about('Anna@example.com'));
        $neighbours = $this->taskWithCall(...$about('joanna@example.com'));
        $nobodys = $this->taskWithCall();
        $others = $this->taskWithCall(...[...$about('anna@example.com'), User::factory()->create()]);

        $this->erase('anna@example.com');

        $this->assertContentGone(...$theirs);
        $this->assertContentKept(...$neighbours);
        $this->assertContentKept(...$nobodys);
        $this->assertContentKept(...$others);
        $this->assertSame(TaskStatus::Completed, $theirs[0]->status);
        $this->assertSame(CallOutcome::Auto, $theirs[1]->outcome);
    }

    public function test_a_waiting_task_about_an_erased_person_cannot_go_on(): void
    {
        $waiting = ['status' => TaskStatus::Waiting];
        $pending = ['outcome' => CallOutcome::Pending, 'result' => null];
        [$task, $call] = $this->taskWithCall(
            $waiting + ['instruction' => 'Write to anna@example.com'],
            $pending + ['arguments' => ['to' => 'anna@example.com']],
        );
        // Another call of the same task, which does not name the person itself
        $second = $this->toolCall($task, $pending);
        [$unrelated, $unrelatedCall] = $this->taskWithCall($waiting, $pending);

        $this->erase('anna@example.com');

        $this->assertSame(TaskStatus::Stopped, $task->refresh()->status);
        $this->assertSame('person_erased', $task->stop_reason);
        $this->assertNotNull($task->finished_at);
        $this->assertSame(CallOutcome::Expired, $call->refresh()->outcome);
        $this->assertSame(CallOutcome::Expired, $second->refresh()->outcome);
        $this->assertSame(TaskStatus::Waiting, $unrelated->refresh()->status);
        $this->assertSame(CallOutcome::Pending, $unrelatedCall->refresh()->outcome);
    }

    public function test_a_task_is_emptied_with_a_call_that_names_the_person(): void
    {
        [$task, $call] = $this->taskWithCall([], ['result' => 'From: anna@example.com']);
        $this->assertNull($task->fresh()->person_hashes);
        [$other, $otherCall] = $this->taskWithCall();

        $this->erase('anna@example.com');

        $this->assertContentGone($task, $call);
        $this->assertSame([TaskStatus::Completed, null], [$task->status, $task->stop_reason]);
        $this->assertContentKept($other, $otherCall);
    }

    /** The operator locks the task and then its calls; the other way round the two can deadlock. */
    public function test_an_erasure_takes_every_task_before_it_touches_a_call(): void
    {
        $this->taskWithCall([], ['result' => 'From: anna@example.com']);
        $this->taskWithCall(['status' => TaskStatus::Waiting], ['result' => 'From: anna@example.com']);
        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            // Without the quotes, which differ from database to database
            $queries[] = str_replace(['"', '`'], '', $query->sql);
        });

        $this->erase('anna@example.com');

        $first = fn (string $pattern) => array_key_first(preg_grep($pattern, $queries));
        // SQLite leaves out "for update"
        $lock = $first('/^select id, status from brain_operator_tasks where brain_operator_tasks\.id in \(\d+, \d+\) order by id asc/');
        $this->assertNotNull($lock);
        $this->assertLessThan($first('/^update brain_tool_calls (?!.* where 0 = 1)/'), $lock);
        // The calls are locked by their task: by their outcome it would be those of other tasks as well
        $this->assertLessThan($first('/^select id, outcome from brain_tool_calls where brain_operator_task_id in \(\?, \?\) order by id asc/'), $lock);
        $this->assertSame([], preg_grep('/^select .* from brain_tool_calls .*outcome = /', $queries));
    }
}

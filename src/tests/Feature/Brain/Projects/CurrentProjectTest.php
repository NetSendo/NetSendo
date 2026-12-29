<?php

namespace Tests\Feature\Brain\Projects;

use App\Models\AiConversation;
use App\Models\AiGoal;
use App\Models\RevenueEvent;
use App\Models\User;
use App\Services\Brain\Projects\CurrentProject;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\Feature\Brain\Projects\Concerns\WorksWithProjects;
use Tests\TestCase;

/**
 * The project the running Brain task works for, and the rows it creates.
 */
class CurrentProjectTest extends TestCase
{
    use RefreshDatabase;
    use WorksWithProjects;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = $this->brainUser();
    }

    public function test_an_inner_task_has_its_own_project_and_the_outer_one_comes_back(): void
    {
        [$a, $b] = [$this->project('A'), $this->project('B')];
        CurrentProject::run($a, function () use ($a, $b) {
            CurrentProject::run($b, fn () => $this->assertSame($b->id, CurrentProject::id()));
            $this->assertSame($a->id, CurrentProject::id());
            CurrentProject::run(null, fn () => $this->assertNull(CurrentProject::id()));
            $this->assertSame($a->id, CurrentProject::id());
        });
        $this->assertNull(CurrentProject::id());
    }

    public function test_a_failed_task_leaves_no_project_behind(): void
    {
        try {
            CurrentProject::run($this->project('A'), fn () => throw new RuntimeException('x'), background: true);
        } catch (RuntimeException) {
        }

        $this->assertNull(CurrentProject::id());
        $this->assertFalse(CurrentProject::inBackground());
    }

    public function test_a_task_returns_what_its_work_returns(): void
    {
        $a = $this->project('A');

        $this->assertSame($a->name, CurrentProject::run($a, fn () => CurrentProject::get()->name));
        $this->assertSame('done', CurrentProject::runId($a->id, fn () => 'done'));
    }

    public function test_an_inner_task_stays_in_the_background_unless_it_says_otherwise(): void
    {
        CurrentProject::run(null, function () {
            CurrentProject::run(null, fn () => $this->assertTrue(CurrentProject::inBackground()));
            CurrentProject::run(null, fn () => $this->assertFalse(CurrentProject::inBackground()), background: false);
            $this->assertTrue(CurrentProject::inBackground());
        }, background: true);

        $this->assertFalse(CurrentProject::inBackground());
    }

    public function test_a_deleted_project_runs_as_no_project(): void
    {
        CurrentProject::run($this->project('A'), function () {
            CurrentProject::runId(999999, fn () => $this->assertNull(CurrentProject::get()));
            CurrentProject::runId(null, fn () => $this->assertNull(CurrentProject::get()));
        });
    }

    public function test_an_archived_project_still_runs_as_itself(): void
    {
        $a = $this->project('A', ['archived_at' => now()]);

        CurrentProject::runId($a->id, fn () => $this->assertSame($a->id, CurrentProject::id()));
    }

    public function test_a_swapped_project_lasts_until_the_task_ends(): void
    {
        [$a, $b] = [$this->project('A'), $this->project('B')];

        CurrentProject::run($a, function () use ($a, $b) {
            $this->assertSame($a->id, CurrentProject::swap($b)->id);
            $this->assertSame($b->id, CurrentProject::id());
        });

        $this->assertNull(CurrentProject::id());
    }

    public function test_new_brain_rows_take_the_project_of_the_task(): void
    {
        [$a, $b] = [$this->project('A'), $this->project('B')];
        CurrentProject::run($a, function () use ($a, $b) {
            $this->assertSame($a->id, AiGoal::create([...$this->goalFields()])->fresh()->brain_project_id);
            $this->assertSame($b->id, AiGoal::create([...$this->goalFields(), 'brain_project_id' => $b->id])->fresh()->brain_project_id);
            $this->assertNull(AiGoal::create([...$this->goalFields(), 'brain_project_id' => null])->fresh()->brain_project_id);
        });
        $this->assertNull(AiGoal::create([...$this->goalFields()])->fresh()->brain_project_id);
    }

    public function test_conversations_and_sales_do_not_take_the_project_of_the_task(): void
    {
        CurrentProject::run($this->project('A'), function () {
            $conversation = AiConversation::create(['user_id' => $this->user->id, 'channel' => 'web', 'status' => 'active']);
            $sale = RevenueEvent::create([
                'user_id' => $this->user->id, 'source' => RevenueEvent::SOURCE_STRIPE, 'source_id' => '1',
                'amount' => 1000, 'currency' => 'PLN', 'occurred_at' => now(),
            ]);

            $this->assertNull($conversation->fresh()->brain_project_id);
            $this->assertNull($sale->fresh()->brain_project_id);
        });
    }
}

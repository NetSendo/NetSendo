<?php

namespace Tests\Feature\Brain\Projects;

use App\Models\AiActionPlan;
use App\Models\AiBrainSettings;
use App\Models\AiConversation;
use App\Models\AiGoal;
use App\Models\BrainProject;
use App\Models\KnowledgeEntry;
use App\Models\RevenueEvent;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Brain\Projects\Concerns\WorksWithProjects;
use Tests\TestCase;

/**
 * The tables and models of projects in Brain.
 */
class ProjectDataTest extends TestCase
{
    use RefreshDatabase;
    use WorksWithProjects;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = $this->brainUser();
    }

    public function test_a_project_keeps_its_profile(): void
    {
        $project = $this->project('GAPLI', ['aliases' => ['gapli.com'], 'description' => 'Dropshipping', 'rules' => 'Formal tone']);

        $this->assertSame(['gapli.com'], $project->fresh()->aliases);
        $this->assertFalse($project->fresh()->autonomous);
        $this->assertSame([$project->id], BrainProject::forUser($this->user->id)->active()->pluck('id')->all());
    }

    public function test_a_name_is_unique_within_one_account_only(): void
    {
        $this->project('GAPLI');

        $this->expectException(UniqueConstraintViolationException::class);
        $this->project('GAPLI');
    }

    public function test_two_accounts_may_each_have_a_project_of_the_same_name(): void
    {
        $this->project('GAPLI');
        $other = BrainProject::create(['user_id' => User::factory()->create()->id, 'name' => 'GAPLI']);

        $this->assertSame(2, BrainProject::where('name', 'GAPLI')->count());
        $this->assertSame([$other->id], BrainProject::forUser($other->user_id)->pluck('id')->all());
    }

    public function test_rows_of_a_deleted_project_stay_without_a_project(): void
    {
        $project = $this->project('GAPLI');
        $entry = KnowledgeEntry::create([
            'user_id' => $this->user->id, 'category' => 'company', 'title' => 'T', 'content' => 'C',
            'brain_project_id' => $project->id,
        ]);
        $this->assertSame($project->id, $entry->fresh()->brain_project_id);

        $project->delete();

        $this->assertNull($entry->fresh()->brain_project_id);
    }

    public function test_old_rows_and_new_conversations_have_no_project(): void
    {
        $conversation = AiConversation::create(['user_id' => $this->user->id, 'channel' => 'web', 'status' => 'active']);

        $this->assertSame('auto', $conversation->project_choice);
        $this->assertTrue(AiBrainSettings::getForUser(User::factory()->create()->id)->general_work_enabled);
        $this->assertNull($conversation->fresh()->brain_project_id);
        $this->assertSame('auto', $conversation->fresh()->project_choice);
        $this->assertTrue(AiBrainSettings::getForUser($this->user->id)->fresh()->general_work_enabled);
    }

    public function test_the_new_columns_stay_out_of_serialised_rows(): void
    {
        $project = $this->project('GAPLI');
        $conversation = $this->conversation(['brain_project_id' => $project->id, 'project_choice' => 'manual']);
        $plan = AiActionPlan::create([
            'user_id' => $this->user->id, 'agent_type' => 'campaign', 'intent' => 'send', 'title' => 'P', 'plan_data' => [], 'work_mode' => 'semi_auto',
            'brain_project_id' => $project->id,
        ]);
        $goal = AiGoal::create([...$this->goalFields(), 'brain_project_id' => $project->id]);
        $settings = AiBrainSettings::getForUser($this->user->id);
        $sale = RevenueEvent::create([
            'user_id' => $this->user->id, 'source' => RevenueEvent::SOURCE_STRIPE, 'source_id' => '1',
            'amount' => 1000, 'currency' => 'PLN', 'occurred_at' => now(), 'brain_project_id' => $project->id,
        ]);

        foreach ([$conversation, $plan, $goal, $settings, $sale] as $row) {
            foreach ([$row, $row->fresh()] as $model) {
                $keys = array_keys($model->toArray());

                $this->assertSame(
                    [],
                    array_values(array_intersect($keys, ['brain_project_id', 'project_choice', 'general_work_enabled'])),
                    $model::class
                );
            }
        }

        foreach ([$conversation, $plan, $goal, $sale] as $row) {
            $this->assertSame($project->id, $row->fresh()->brain_project_id, $row::class);
        }
        $this->assertSame('manual', $conversation->fresh()->project_choice);
        $this->assertTrue($settings->fresh()->general_work_enabled);
    }
}

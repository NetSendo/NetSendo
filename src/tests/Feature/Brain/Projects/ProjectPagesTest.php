<?php

namespace Tests\Feature\Brain\Projects;

use App\Models\BrainProject;
use App\Models\KnowledgeEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Brain\Projects\Concerns\WorksWithProjects;
use Tests\TestCase;

/** The Projects page and the page of one project. */
class ProjectPagesTest extends TestCase
{
    use RefreshDatabase;
    use WorksWithProjects;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->user = User::factory()->create();
    }

    public function test_the_projects_page_lists_the_users_projects(): void
    {
        $this->project('GAPLI');
        $this->actingAs($this->user)->get(route('brain.projects.index'))->assertOk()
            ->assertInertia(fn ($page) => $page->component('Brain/Projects/Index')->has('projects', 1)->where('projects.0.name', 'GAPLI'));
    }

    public function test_a_project_page_opens_on_the_tab_from_the_address(): void
    {
        $project = $this->project('GAPLI');
        $this->actingAs($this->user)->get(route('brain.projects.show', ['id' => $project->id, 'tab' => 'offer']))->assertOk()
            ->assertInertia(fn ($page) => $page->component('Brain/Projects/Show')->where('project.name', 'GAPLI')->where('tab', 'offer'));
    }

    public function test_a_project_page_of_another_user_is_not_found(): void
    {
        $foreign = BrainProject::create(['user_id' => User::factory()->create()->id, 'name' => 'X']);
        $this->actingAs($this->user)->get(route('brain.projects.show', $foreign->id))->assertNotFound();
    }

    public function test_the_settings_page_gets_the_projects_for_the_knowledge_base(): void
    {
        $this->project('GAPLI');
        $this->actingAs($this->user)->get(route('brain.settings'))->assertInertia(fn ($page) => $page->has('projects', 1)->where('projects.0.name', 'GAPLI'));
    }

    public function test_the_settings_page_offers_only_the_users_active_projects(): void
    {
        $second = $this->project('B', ['sort_order' => 2]);
        $first = $this->project('A', ['sort_order' => 1]);
        $this->project('Archived', ['archived_at' => now()]);
        $this->foreignProject();

        $this->actingAs($this->user)->get(route('brain.settings'))->assertInertia(fn ($page) => $page
            ->where('projects', [['id' => $first->id, 'name' => 'A'], ['id' => $second->id, 'name' => 'B']]));
    }

    public function test_the_entries_of_the_settings_page_name_their_project(): void
    {
        $archived = $this->project('Archived', ['archived_at' => now()]);
        $shared = $this->entry('Shared', null);
        $own = $this->entry('Own', $archived);

        $this->actingAs($this->user)->get(route('brain.settings'))->assertInertia(function ($page) use ($archived, $shared, $own) {
            $entries = collect($page->toArray()['props']['knowledgeEntries'])->keyBy('id');

            $this->assertSame([$archived->id, 'Archived'], [$entries[$own->id]['project_id'], $entries[$own->id]['project_name']]);
            $this->assertArrayHasKey('project_id', $entries[$shared->id]);
            $this->assertNull($entries[$shared->id]['project_id']);
            $this->assertNull($entries[$shared->id]['project_name']);
            $this->assertArrayNotHasKey('brain_project_id', $entries[$own->id]);
        });
    }

    public function test_the_panel_lists_the_entries_of_one_project(): void
    {
        $gapli = $this->project('GAPLI');
        $this->entry('Shared', null);
        $this->entry('Other', $this->project('NetSendo'));
        $own = $this->entry('Own', $gapli);

        $this->actingAs($this->user)->getJson(route('brain.api.knowledge.index', ['project' => $gapli->id]))->assertOk()
            ->assertJsonCount(1, 'entries')
            ->assertJsonCount(1, 'entries.company')
            ->assertJsonPath('entries.company.0.id', $own->id)
            ->assertJsonPath('entries.company.0.project_id', $gapli->id)
            ->assertJsonPath('entries.company.0.project_name', 'GAPLI')
            ->assertJsonPath('categories', KnowledgeEntry::CATEGORIES);
    }

    public function test_the_panel_lists_switched_off_entries_when_asked_to(): void
    {
        $gapli = $this->project('GAPLI');
        $on = $this->entry('On', $gapli);
        $off = $this->entry('Off', $gapli);
        $off->update(['is_active' => false]);
        $this->entry('Off elsewhere', $this->project('NetSendo'))->update(['is_active' => false]);

        $ids = fn (array $query) => $this->actingAs($this->user)
            ->getJson(route('brain.api.knowledge.index', ['project' => $gapli->id, ...$query]))->assertOk()
            ->collect('entries')->flatten(1)->pluck('id')->sort()->values()->all();

        $this->assertSame([$on->id, $off->id], $ids(['include_inactive' => 1]));
        $this->assertSame([$on->id], $ids([]));
        $this->assertSame([$on->id], $ids(['include_inactive' => 0]));
    }

    public function test_the_panel_refuses_the_entries_of_a_foreign_project(): void
    {
        $this->actingAs($this->user)
            ->getJson(route('brain.api.knowledge.index', ['project' => $this->foreignProject()->id]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('project');
    }

    public function test_the_list_does_not_take_the_address_of_the_semantic_search(): void
    {
        $this->actingAs($this->user)->getJson(route('brain.api.knowledge.semantic'))->assertOk()
            ->assertJsonMissingPath('entries')
            ->assertJsonStructure(['licensed']);
    }
}

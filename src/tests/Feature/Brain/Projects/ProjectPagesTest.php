<?php

namespace Tests\Feature\Brain\Projects;

use App\Models\BrainProject;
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
}

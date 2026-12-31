<?php

namespace Tests\Feature\Brain\Knowledge;

use App\Models\KnowledgeEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\Feature\Brain\Projects\Concerns\WorksWithProjects;
use Tests\TestCase;

/** Brain → Knowledge base: the contents of every project and the entries of the chosen one. */
class KnowledgePageTest extends TestCase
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

    public function test_a_guest_is_sent_to_the_login_page(): void
    {
        $this->get(route('brain.knowledge'))->assertRedirect(route('login'));
    }

    public function test_the_page_offers_only_the_users_active_projects(): void
    {
        $second = $this->project('B', ['sort_order' => 2]);
        $first = $this->project('A', ['sort_order' => 1]);
        $this->project('Archived', ['archived_at' => now()]);
        $this->foreignProject();

        $this->page()->assertInertia(fn ($page) => $page
            ->component('Brain/Knowledge')
            ->where('categories', KnowledgeEntry::CATEGORIES)
            ->where('projects', [['id' => $first->id, 'name' => 'A'], ['id' => $second->id, 'name' => 'B']]));
    }

    public function test_the_entries_name_their_project(): void
    {
        $archived = $this->project('Archived', ['archived_at' => now()]);
        $shared = $this->entry('Shared', null);
        $own = $this->entry('Own', $archived);
        KnowledgeEntry::create([
            'user_id' => User::factory()->create()->id, 'category' => 'company', 'title' => 'Foreign', 'content' => 'Foreign',
        ]);

        $this->page()->assertInertia(function ($page) use ($archived, $shared, $own) {
            $entries = collect($page->toArray()['props']['entries'])->keyBy('id');

            $this->assertEqualsCanonicalizing([$own->id, $shared->id], $entries->keys()->all());
            $this->assertSame([$archived->id, 'Archived'], [$entries[$own->id]['project_id'], $entries[$own->id]['project_name']]);
            $this->assertArrayHasKey('project_id', $entries[$shared->id]);
            $this->assertNull($entries[$shared->id]['project_id']);
            $this->assertNull($entries[$shared->id]['project_name']);
            $this->assertArrayNotHasKey('brain_project_id', $entries[$own->id]);
        });
    }

    public function test_the_contents_list_every_project_with_what_it_knows(): void
    {
        $gapli = $this->project('GAPLI', ['sort_order' => 1]);
        $empty = $this->project('Telofia', ['sort_order' => 2]);
        $old = $this->project('Old shop', ['archived_at' => now()]);
        $this->project('Old and empty', ['archived_at' => now()]);

        $this->travelTo('2026-12-01 10:00');
        $this->entry('Price list', $gapli, 'products');
        $this->travelTo('2026-12-02 10:00');
        $this->entry('Who we sell to', $gapli, 'audience');
        $this->travelTo('2026-12-03 10:00');
        $this->entry('Delivery terms', $gapli, 'products')->update(['is_active' => false]);
        $this->entry('Left behind', $old);
        $this->entry('Tone of voice', null, 'brand_voice');
        $this->entry("Of\nanother  account", $this->foreignProject());

        $this->page()->assertInertia(fn ($page) => $page->where('contents', [
            'projects' => [
                [
                    'id' => $gapli->id, 'name' => 'GAPLI', 'archived' => false, 'entries' => 3,
                    'categories' => ['products' => 2, 'audience' => 1],
                    'titles' => ['Delivery terms', 'Who we sell to', 'Price list'],
                ],
                ['id' => $empty->id, 'name' => 'Telofia', 'archived' => false, 'entries' => 0, 'categories' => [], 'titles' => []],
                [
                    'id' => $old->id, 'name' => 'Old shop', 'archived' => true, 'entries' => 1,
                    'categories' => ['company' => 1], 'titles' => ['Left behind'],
                ],
            ],
            'shared' => ['entries' => 1, 'categories' => ['brand_voice' => 1], 'titles' => ['Tone of voice']],
        ]));
    }

    public function test_the_contents_show_the_newest_titles_only(): void
    {
        $gapli = $this->project('GAPLI');

        foreach (range(1, 6) as $day) {
            $this->travelTo("2026-12-0{$day} 10:00");
            $this->entry("Entry {$day}", $gapli);
        }

        $this->page()->assertInertia(fn ($page) => $page
            ->where('contents.projects.0.entries', 6)
            ->where('contents.projects.0.titles', ['Entry 6', 'Entry 5', 'Entry 4', 'Entry 3']));
    }

    public function test_the_page_opens_on_the_place_named_in_the_address(): void
    {
        $gapli = $this->project('GAPLI');
        $archived = $this->project('Archived', ['archived_at' => now()]);

        $this->page()->assertInertia(fn ($page) => $page->where('chosen', null));
        $this->page(['project' => $gapli->id])->assertInertia(fn ($page) => $page
            ->where('chosen', ['id' => $gapli->id, 'name' => 'GAPLI', 'archived' => false]));
        $this->page(['project' => $archived->id])->assertInertia(fn ($page) => $page
            ->where('chosen', ['id' => $archived->id, 'name' => 'Archived', 'archived' => true]));
        $this->page(['project' => 'shared'])->assertInertia(fn ($page) => $page->where('chosen', 'shared'));
    }

    public function test_a_place_that_is_not_the_users_opens_the_contents(): void
    {
        $this->project('GAPLI');

        foreach ([$this->foreignProject()->id, 999999, 'nothing', ''] as $place) {
            $this->page(['project' => $place])->assertOk()->assertInertia(fn ($page) => $page->where('chosen', null));
        }
    }

    public function test_the_page_can_open_one_entry(): void
    {
        $entry = $this->entry('Price list', $this->project('GAPLI'));

        $this->page(['entry' => $entry->id])->assertInertia(fn ($page) => $page->where('entry', $entry->id));
        $this->page(['entry' => 'x'])->assertInertia(fn ($page) => $page->where('entry', null));
        $this->page()->assertInertia(fn ($page) => $page->where('entry', null));
    }

    public function test_the_settings_of_brain_leave_the_knowledge_to_its_own_page(): void
    {
        $this->entry('Shared', null);

        $this->actingAs($this->user)->get(route('brain.settings'))->assertOk()->assertInertia(fn ($page) => $page
            ->component('Brain/Settings')
            ->missing('knowledgeEntries')
            ->missing('knowledgeCategories'));
    }

    public function test_the_menu_of_brain_lists_the_knowledge_base_after_the_projects(): void
    {
        $menu = File::get(resource_path('js/Components/Sidebar/navigation.js'));

        $this->assertMatchesRegularExpression(
            '/route\("brain\.projects\.index"\)[^\n]*\n\s*\{ label: t\("brain\.knowledge\.nav"\), href: route\("brain\.knowledge"\), match: \["brain\.knowledge"\] \},/',
            $menu,
        );
    }

    private function page(array $query = [])
    {
        return $this->actingAs($this->user)->get(route('brain.knowledge', $query));
    }
}

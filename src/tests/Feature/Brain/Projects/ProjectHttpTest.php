<?php

namespace Tests\Feature\Brain\Projects;

use App\Licensing\Feature;
use App\Models\ApiKey;
use App\Models\BrainProject;
use App\Models\Brand;
use App\Models\Mailbox;
use App\Models\User;
use App\Services\Brain\Projects\ProjectDirectory;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\Feature\Brain\Projects\Concerns\WorksWithProjects;
use Tests\Feature\Concerns\ActivatesGold;
use Tests\TestCase;

/** Projects over the panel routes, the two pages and the public API. */
class ProjectHttpTest extends TestCase
{
    use ActivatesGold;
    use RefreshDatabase;
    use WorksWithProjects;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
    }

    public function test_a_project_is_created_changed_archived_and_deleted(): void
    {
        $id = $this->actingAs($this->user)->postJson(route('brain.api.projects.store'), [
            'name' => 'GAPLI', 'aliases' => ['gapli.com'], 'description' => 'Dropshipping', 'rules' => 'Formal tone',
        ])->assertCreated()->assertJsonPath('project.name', 'GAPLI')->assertJsonPath('project.autonomous', false)->json('project.id');

        $this->putJson(route('brain.api.projects.update', $id), ['name' => 'GAPLI', 'rules' => 'Short sentences'])->assertOk()->assertJsonPath('project.rules', 'Short sentences');
        $this->postJson(route('brain.api.projects.archive', $id), ['archived' => true])->assertOk()->assertJsonPath('project.archived', true);
        $this->getJson(route('brain.api.projects.index', ['active' => 1]))->assertOk()->assertJsonCount(0, 'projects');
        $this->deleteJson(route('brain.api.projects.destroy', $id))->assertOk()->assertExactJson(['success' => true]);
        $this->assertSame(0, BrainProject::count());
    }

    public function test_limits_and_ownership_are_checked(): void
    {
        $this->actingAs($this->user);
        $this->postJson(route('brain.api.projects.store'), ['name' => str_repeat('a', 81)])->assertJsonValidationErrors('name');
        $this->postJson(route('brain.api.projects.store'), ['name' => 'A', 'description' => str_repeat('a', 2001)])->assertJsonValidationErrors('description');
        $this->postJson(route('brain.api.projects.store'), ['name' => 'A', 'rules' => str_repeat('a', 3001)])->assertJsonValidationErrors('rules');
        $this->project('GAPLI');
        $this->postJson(route('brain.api.projects.store'), ['name' => 'GAPLI'])->assertJsonValidationErrors('name');
        $foreign = BrainProject::create(['user_id' => User::factory()->create()->id, 'name' => 'X']);
        $this->putJson(route('brain.api.projects.update', $foreign->id), ['name' => 'Y'])->assertNotFound();
        $this->postJson(route('brain.api.projects.store'), ['name' => 'B', 'default_mailbox_id' => $this->foreignMailbox()->id])->assertJsonValidationErrors('default_mailbox_id');
    }

    public function test_deleting_keeps_the_knowledge_as_shared_unless_told_to_delete_it(): void
    {
        [$a, $b] = [$this->project('A'), $this->project('B')];
        $kept = $this->entry('Kept', $a);
        $gone = $this->entry('Gone', $b);
        $this->actingAs($this->user)->deleteJson(route('brain.api.projects.destroy', $a->id))->assertOk();
        $this->deleteJson(route('brain.api.projects.destroy', $b->id), ['knowledge' => 'delete'])->assertOk();
        $this->assertNull($kept->fresh()->brain_project_id);
        $this->assertNull($gone->fresh());
    }

    public function test_an_unknown_choice_for_the_knowledge_deletes_nothing(): void
    {
        $project = $this->project('A');
        $entry = $this->entry('Kept', $project);
        $this->actingAs($this->user);

        foreach (['remove', '', null] as $choice) {
            $this->deleteJson(route('brain.api.projects.destroy', $project->id), ['knowledge' => $choice])
                ->assertJsonValidationErrors('knowledge');
        }

        $this->assertSame($project->id, $entry->fresh()->brain_project_id);
        $this->assertNotNull($project->fresh());
    }

    public function test_working_by_itself_needs_gold_and_everything_else_does_not(): void
    {
        $id = $this->project('A')->id;
        $this->actingAs($this->user);

        // The panel opens its upgrade dialog on 402 with this code and reads the feature
        $refused = fn ($response) => $response->assertStatus(402)
            ->assertJsonPath('code', 'gold_required')
            ->assertJsonPath('feature', 'brain_autonomy')
            ->assertJsonPath('message', __('license.gating.requires_gold', ['feature' => Feature::BrainAutonomy->label()]));

        $refused($this->putJson(route('brain.api.projects.update', $id), ['name' => 'A', 'autonomous' => true]));
        $refused($this->postJson(route('brain.api.projects.store'), ['name' => 'B', 'autonomous' => true]));

        $key = $this->key(['brain:write']);
        $refused($this->withToken($key)->putJson("/api/v1/brain/projects/{$id}", ['autonomous' => true]));
        $refused($this->withToken($key)->postJson('/api/v1/brain/projects', ['name' => 'B', 'autonomous' => true]));

        $this->assertSame(1, BrainProject::count());
        $this->assertFalse(BrainProject::find($id)->autonomous);

        $this->putJson(route('brain.api.projects.update', $id), ['autonomous' => false])->assertOk();

        $this->activateGold();
        $this->putJson(route('brain.api.projects.update', $id), ['name' => 'A', 'autonomous' => true])->assertOk()->assertJsonPath('project.autonomous', true);
    }

    public function test_the_public_api_needs_the_brain_scopes(): void
    {
        $single = '/api/v1/brain/projects/'.$this->project('Read me')->id;
        $this->getJson($single)->assertUnauthorized();
        $this->withToken($this->key(['subscribers:read']))->getJson($single)->assertForbidden();
        $this->withToken($this->key(['brain:read']))->getJson($single)->assertOk();
        $this->withToken($this->key(['brain:write']))->getJson($single)->assertOk();

        $this->withToken($this->key(['brain:read']))->getJson('/api/v1/brain/projects')->assertOk();
        $this->withToken($this->key(['brain:read']))->postJson('/api/v1/brain/projects', ['name' => 'A'])->assertForbidden();
        $this->assertSame(1, BrainProject::count());
        $id = $this->withToken($this->key(['brain:write']))->postJson('/api/v1/brain/projects', ['name' => 'A'])->assertCreated()->json('project.id');

        $write = $this->key(['brain:write']);
        $this->withToken($write)->putJson("/api/v1/brain/projects/{$id}", ['rules' => 'Short'])->assertOk()->assertJsonPath('project.rules', 'Short');
        $this->withToken($write)->postJson("/api/v1/brain/projects/{$id}/archive", ['archived' => true])->assertOk()->assertJsonPath('project.archived', true);
        $this->withToken($write)->deleteJson("/api/v1/brain/projects/{$id}")->assertOk();
        $this->assertSame(1, BrainProject::count());
    }

    public function test_one_project_is_read_over_the_public_api(): void
    {
        $project = $this->project('A', ['aliases' => ['alias'], 'description' => 'About', 'rules' => 'Rules', 'archived_at' => now()]);
        $this->entry('One', $project);

        $this->withToken($this->key(['brain:read']))->getJson("/api/v1/brain/projects/{$project->id}")->assertOk()->assertExactJson(['project' => [
            'id' => $project->id, 'name' => 'A', 'aliases' => ['alias'], 'description' => 'About', 'rules' => 'Rules',
            'default_mailbox_id' => null, 'brand_id' => null, 'autonomous' => false, 'archived' => true,
            'counts' => ['knowledge' => 1, 'lists' => 0, 'mailboxes' => 0, 'offers' => 0, 'tools' => 0],
        ]]);
    }

    public function test_a_name_is_taken_whatever_its_case_and_also_by_an_archived_project(): void
    {
        $this->project('GAPLI');
        $this->project('Łódź', ['archived_at' => now()]);
        $other = $this->project('Other');
        $this->actingAs($this->user);

        foreach (['gapli', '  Gapli ', 'ŁÓDŹ', 'lodz'] as $name) {
            $this->postJson(route('brain.api.projects.store'), ['name' => $name])->assertJsonValidationErrors('name');
        }
        $this->putJson(route('brain.api.projects.update', $other->id), ['name' => 'gapli'])->assertJsonValidationErrors('name');
        $this->assertSame('Other', $other->fresh()->name);

        // Its own name is not taken
        $this->putJson(route('brain.api.projects.update', $other->id), ['name' => ' OTHER '])->assertOk()->assertJsonPath('project.name', 'OTHER');

        // Another account may use the name
        $this->foreignProject()->update(['name' => 'Shared']);
        $this->postJson(route('brain.api.projects.store'), ['name' => 'Shared'])->assertCreated();

        // Signs of other alphabets are not reduced to the same Latin letters
        $this->postJson(route('brain.api.projects.store'), ['name' => '他'])->assertCreated();
        $this->postJson(route('brain.api.projects.store'), ['name' => '她'])->assertCreated();
    }

    public function test_the_name_cannot_be_cleared(): void
    {
        $project = $this->project('A');
        $this->actingAs($this->user);

        foreach ([null, '', '   '] as $name) {
            $this->putJson(route('brain.api.projects.update', $project->id), ['name' => $name])->assertJsonValidationErrors('name');
        }
        $this->postJson(route('brain.api.projects.store'), [])->assertJsonValidationErrors('name');
        $this->assertSame('A', $project->fresh()->name);
    }

    public function test_aliases_are_cleaned_and_limited(): void
    {
        $this->actingAs($this->user);

        $id = $this->postJson(route('brain.api.projects.store'), [
            'name' => 'A', 'aliases' => ['first' => ' gapli.com ', 'x' => '', 'y' => null, 'z' => 'GAPLI.com', 'w' => 'shop'],
        ])->assertCreated()->assertJsonPath('project.aliases', ['gapli.com', 'shop'])->json('project.id');
        // Decoded to an object if it were stored as one; MySQL adds spaces of its own to the text
        $this->assertSame(['gapli.com', 'shop'], json_decode(BrainProject::find($id)->getRawOriginal('aliases')));

        $update = fn (mixed $aliases) => $this->putJson(route('brain.api.projects.update', $id), ['aliases' => $aliases]);

        $update('gapli')->assertJsonValidationErrors('aliases');
        $update(array_map(fn ($i) => "alias {$i}", range(1, 11)))->assertJsonValidationErrors('aliases');
        $update(['a'])->assertJsonValidationErrors('aliases.0');
        $update([str_repeat('a', 81)])->assertJsonValidationErrors('aliases.0');
        $update([['nested']])->assertJsonValidationErrors('aliases.0');
        $this->assertSame(['gapli.com', 'shop'], BrainProject::find($id)->aliases);

        $update(array_map(fn ($i) => "alias {$i}", range(1, 10)))->assertOk()->assertJsonCount(10, 'project.aliases');
        $update(null)->assertOk()->assertJsonPath('project.aliases', []);
        $this->assertSame('[]', BrainProject::find($id)->getRawOriginal('aliases'));

        $without = $this->postJson(route('brain.api.projects.store'), ['name' => 'B'])->assertCreated()->json('project.id');
        $this->assertSame('[]', BrainProject::find($without)->getRawOriginal('aliases'));
    }

    public function test_an_update_changes_only_what_was_sent(): void
    {
        $mailbox = $this->mailbox('office@example.com');
        $brand = Brand::create(['user_id' => $this->user->id, 'name' => 'Mark']);
        $project = $this->project('A', [
            'aliases' => ['alias'], 'description' => 'About', 'rules' => 'Rules',
            'default_mailbox_id' => $mailbox->id, 'brand_id' => $brand->id, 'sort_order' => 4,
        ]);
        $this->actingAs($this->user);

        $this->putJson(route('brain.api.projects.update', $project->id), ['description' => 'New'])->assertOk()->assertJsonPath('project', [
            'id' => $project->id, 'name' => 'A', 'aliases' => ['alias'], 'description' => 'New', 'rules' => 'Rules',
            'default_mailbox_id' => $mailbox->id, 'brand_id' => $brand->id, 'autonomous' => false, 'archived' => false,
            'counts' => ['knowledge' => 0, 'lists' => 0, 'mailboxes' => 0, 'offers' => 0, 'tools' => 0],
            'stats' => ['revenue_30d' => [], 'sales_30d' => 0, 'sends_this_week' => 0, 'sends_limit' => 5],
        ]);

        $this->putJson(route('brain.api.projects.update', $project->id), [
            'description' => '', 'rules' => null, 'default_mailbox_id' => null, 'brand_id' => '', 'autonomous' => null,
        ])->assertOk();

        $project->refresh();
        $this->assertNull($project->description);
        $this->assertNull($project->rules);
        $this->assertNull($project->default_mailbox_id);
        $this->assertNull($project->brand_id);
        $this->assertFalse($project->autonomous);
        $this->assertSame(['alias'], $project->aliases);
        $this->assertSame(4, $project->sort_order);
    }

    public function test_a_deleted_default_mailbox_is_none_so_that_a_project_can_be_sent_back_as_it_was_read(): void
    {
        $gone = $this->mailbox('gone@example.com');
        $kept = $this->mailbox('kept@example.com');
        $project = $this->project('A', ['default_mailbox_id' => $gone->id]);
        $this->project('B', ['default_mailbox_id' => $kept->id]);
        $gone->delete();
        $url = "/api/v1/brain/projects/{$project->id}";
        $key = $this->key(['brain:write']);

        $read = $this->withToken($key)->getJson($url)->assertOk()->assertJsonPath('project.default_mailbox_id', null)->json('project');
        $this->withToken($key)->getJson('/api/v1/brain/projects')->assertOk()
            ->assertJsonPath('projects.0.default_mailbox_id', null)->assertJsonPath('projects.1.default_mailbox_id', $kept->id);

        $this->withToken($key)->putJson($url, $read)->assertOk()->assertExactJson(['project' => $read]);
    }

    public function test_the_mailboxes_of_a_list_of_projects_are_read_in_one_query(): void
    {
        $this->actingAs($this->user);
        $queries = 0;
        DB::listen(function (QueryExecuted $query) use (&$queries) {
            $queries += preg_match('/from [`"]mailboxes[`"] where [`"]mailboxes[`"]\.[`"]id[`"] in/', $query->sql);
        });
        foreach (['A', 'B', 'C'] as $name) {
            $this->project($name, ['default_mailbox_id' => $this->mailbox("{$name}@example.com")->id]);
        }

        $this->getJson(route('brain.api.projects.index'))->assertOk()->assertJsonCount(3, 'projects');

        $this->assertSame(1, $queries);
    }

    public function test_another_name_and_the_name_of_another_project_exclude_each_other(): void
    {
        $shop = $this->project('Sklep Żółty', ['aliases' => ['zolty.pl', 'Łódka']]);
        $other = $this->project('Other', ['aliases' => ['shared']]);
        $this->project('Old', ['aliases' => ['former'], 'archived_at' => now()]);
        $this->foreignProject()->update(['aliases' => ['theirs']]);
        $this->actingAs($this->user);
        $store = fn (array $data) => $this->postJson(route('brain.api.projects.store'), $data);
        $update = fn (BrainProject $project, array $data) => $this->putJson(route('brain.api.projects.update', $project->id), $data);

        // An alias that is the name of another project
        $store(['name' => 'New', 'aliases' => ['fine', ' SKLEP zolty ']])
            ->assertStatus(422)->assertJsonValidationErrors(['aliases.1' => 'The other name has already been taken.']);
        $update($other, ['aliases' => ['Sklep Żółty']])->assertStatus(422)->assertJsonValidationErrors('aliases.0');

        // A name that is an alias of another project
        $store(['name' => 'Zolty.PL'])->assertStatus(422)->assertJsonValidationErrors(['name' => 'The name has already been taken.']);
        $update($other, ['name' => 'lodka'])->assertStatus(422)->assertJsonValidationErrors('name');
        $this->assertSame(['Other', ['shared']], [$other->fresh()->name, $other->fresh()->aliases]);

        // Its own name may stand among its other names, and two projects may share one
        $update($shop, ['name' => 'zolty.pl', 'aliases' => ['zolty.pl', 'Sklep Żółty', 'shared']])->assertOk();

        // Nobody is recognised by an archived project or by one of another account
        $store(['name' => 'Former', 'aliases' => ['Old', 'Foreign']])->assertCreated();
        $store(['name' => 'Theirs'])->assertCreated();
    }

    public function test_the_mailbox_and_the_brand_must_be_the_users_own(): void
    {
        $deleted = $this->mailbox('old@example.com');
        $deleted->delete();
        $foreignBrand = Brand::create(['user_id' => User::factory()->create()->id, 'name' => 'Theirs']);
        $this->actingAs($this->user);

        $this->postJson(route('brain.api.projects.store'), ['name' => 'A', 'brand_id' => $foreignBrand->id])->assertJsonValidationErrors('brand_id');
        $this->postJson(route('brain.api.projects.store'), ['name' => 'A', 'default_mailbox_id' => $deleted->id])->assertJsonValidationErrors('default_mailbox_id');
        $this->assertSame(0, BrainProject::count());
    }

    public function test_the_list_is_ordered_counts_knowledge_and_new_projects_go_last(): void
    {
        $this->actingAs($this->user);
        $this->project('Zulu', ['sort_order' => 2]);
        $alpha = $this->project('Alpha', ['sort_order' => 2, 'archived_at' => now()]);
        $this->project('Middle', ['sort_order' => 1]);
        $this->foreignProject()->update(['sort_order' => 50]);
        $this->entry('One', $alpha);
        $this->entry('Two', $alpha);
        $this->entry('Shared', null);

        $id = $this->postJson(route('brain.api.projects.store'), ['name' => 'New'])->assertCreated()->json('project.id');
        $this->assertSame(3, BrainProject::find($id)->sort_order);

        $projects = $this->getJson(route('brain.api.projects.index'))->assertOk()->json('projects');
        $this->assertSame(['Middle', 'Alpha', 'Zulu', 'New'], array_column($projects, 'name'));
        $this->assertSame([0, 2, 0, 0], array_column(array_column($projects, 'counts'), 'knowledge'));
    }

    public function test_the_directory_sees_a_change_made_over_http_at_once(): void
    {
        $this->actingAs($this->user);
        $directory = fn () => app(ProjectDirectory::class)->active($this->user->id)->pluck('name')->all();
        $this->assertSame([], $directory());

        $id = $this->postJson(route('brain.api.projects.store'), ['name' => 'A'])->assertCreated()->json('project.id');
        $this->assertSame(['A'], $directory());

        $this->postJson(route('brain.api.projects.archive', $id), ['archived' => true])->assertOk();
        $this->assertSame([], $directory());

        $this->postJson(route('brain.api.projects.archive', $id), ['archived' => false])->assertOk()->assertJsonPath('project.archived', false);
        $this->assertSame(['A'], $directory());

        $this->deleteJson(route('brain.api.projects.destroy', $id))->assertOk();
        $this->assertSame([], $directory());
    }

    public function test_the_pages_get_the_projects_mailboxes_and_brands(): void
    {
        $this->withoutVite();
        $mailbox = $this->mailbox('office@example.com', ['name' => 'Office']);
        $this->foreignMailbox();
        $brand = Brand::create(['user_id' => $this->user->id, 'name' => 'Mark']);
        Brand::create(['user_id' => User::factory()->create()->id, 'name' => 'Theirs']);
        $project = $this->project('A', ['archived_at' => now()]);
        $this->foreignProject();
        $this->actingAs($this->user);

        $mailboxes = [['id' => $mailbox->id, 'name' => 'Office', 'from_email' => 'office@example.com']];
        $brands = [['id' => $brand->id, 'name' => 'Mark', 'logo_url' => null]];

        $this->get(route('brain.projects.index'))->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Brain/Projects/Index', false)
            ->has('projects', 1)
            ->where('projects.0.id', $project->id)
            ->where('projects.0.archived', true)
            ->where('mailboxes', $mailboxes)
            ->where('brands', $brands));

        $this->get(route('brain.projects.show', $project->id))->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Brain/Projects/Show', false)
            ->where('project.id', $project->id)
            ->where('project.name', 'A')
            ->where('tab', 'profile')
            ->where('mailboxes', $mailboxes)
            ->where('brands', $brands));

        foreach (['profile', 'knowledge', 'resources', 'offer', 'tools', 'results'] as $tab) {
            $this->get(route('brain.projects.show', ['id' => $project->id, 'tab' => $tab]))
                ->assertInertia(fn (AssertableInertia $page) => $page->component('Brain/Projects/Show', false)->where('tab', $tab));
        }

        foreach (['?tab=nothing', '?tab[]=knowledge'] as $query) {
            $this->get(route('brain.projects.show', $project->id).$query)->assertOk()
                ->assertInertia(fn (AssertableInertia $page) => $page->component('Brain/Projects/Show', false)->where('tab', 'profile'));
        }
    }

    public function test_a_project_of_another_user_is_not_found_on_any_route(): void
    {
        $this->withoutVite();
        $foreign = $this->foreignProject();
        $this->actingAs($this->user);

        $this->get(route('brain.projects.show', $foreign->id))->assertNotFound();
        $this->putJson(route('brain.api.projects.update', $foreign->id), ['name' => 'Y'])->assertNotFound();
        $this->postJson(route('brain.api.projects.archive', $foreign->id), ['archived' => true])->assertNotFound();
        $this->deleteJson(route('brain.api.projects.destroy', $foreign->id), ['knowledge' => 'delete'])->assertNotFound();
        $this->getJson(route('brain.api.projects.index'))->assertOk()->assertJsonCount(0, 'projects');

        $token = $this->key(['brain:write']);
        $this->withToken($token)->getJson("/api/v1/brain/projects/{$foreign->id}")->assertNotFound();
        $this->withToken($token)->putJson("/api/v1/brain/projects/{$foreign->id}", ['name' => 'Y'])->assertNotFound();
        $this->withToken($token)->postJson("/api/v1/brain/projects/{$foreign->id}/archive", ['archived' => true])->assertNotFound();
        $this->withToken($token)->deleteJson("/api/v1/brain/projects/{$foreign->id}")->assertNotFound();

        $this->assertSame('Foreign', $foreign->fresh()->name);
        $this->assertNull($foreign->fresh()->archived_at);
    }

    public function test_a_name_the_index_refuses_after_the_check_is_a_validation_error_on_store(): void
    {
        $this->actingAs($this->user);
        $this->insertOnceBefore('creating', fn () => DB::table('brain_projects')->insert([
            'user_id' => $this->user->id, 'name' => 'Twice',
        ]));

        $this->postJson(route('brain.api.projects.store'), ['name' => 'Twice'])
            ->assertStatus(422)
            ->assertJsonPath('errors.name', [$this->takenMessage()]);

        $this->assertSame(1, BrainProject::where('name', 'Twice')->count());
    }

    public function test_a_name_the_index_refuses_after_the_check_is_a_validation_error_on_update(): void
    {
        [$project, $other] = [$this->project('A'), $this->project('B')];
        $this->actingAs($this->user);
        $this->insertOnceBefore('updating', fn () => DB::table('brain_projects')->where('id', $other->id)->update(['name' => 'Twice']));

        $this->putJson(route('brain.api.projects.update', $project->id), ['name' => 'Twice'])
            ->assertStatus(422)
            ->assertJsonPath('errors.name', [$this->takenMessage()]);

        $this->assertSame(1, BrainProject::where('name', 'Twice')->count());
        $this->assertSame('A', $project->fresh()->name);
    }

    public function test_two_names_the_database_may_take_for_one_never_end_in_a_server_error(): void
    {
        $this->actingAs($this->user);
        $this->postJson(route('brain.api.projects.store'), ['name' => 'A 🚀'])->assertCreated();

        // MySQL gives all emoji one weight and refuses the second name; SQLite stores it
        $response = $this->postJson(route('brain.api.projects.store'), ['name' => 'A 🔥']);

        $this->assertContains($response->status(), [201, 422]);
        $response->status() === 201
            ? $response->assertJsonPath('project.name', 'A 🔥')
            : $response->assertJsonValidationErrors('name');
    }

    private function foreignMailbox(): Mailbox
    {
        return Mailbox::factory()->create(['user_id' => User::factory()->create()->id]);
    }

    /** Stands for a second request that writes between the name check and this write. */
    private function insertOnceBefore(string $event, Closure $write): void
    {
        $done = false;

        BrainProject::$event(function () use (&$done, $write) {
            if (! $done) {
                $done = true;
                $write();
            }
        });
    }

    /** The message of the ordinary check, so both refusals read the same. */
    private function takenMessage(): string
    {
        $this->project('Seen');
        $message = $this->postJson(route('brain.api.projects.store'), ['name' => 'Seen'])->json('errors.name.0');
        $this->assertNotEmpty($message);

        return $message;
    }

    private function key(array $permissions): string
    {
        return ApiKey::generate($this->user->id, 'Integration', $permissions)['key'];
    }
}

<?php

namespace Tests\Feature\Brain\Projects;

use App\Models\ApiKey;
use App\Models\BrainConnection;
use App\Models\BrainProject;
use App\Models\BrainProjectResource;
use App\Models\ContactList;
use App\Models\Mailbox;
use App\Models\PolarProduct;
use App\Models\StripeProduct;
use App\Models\Subscriber;
use App\Models\TpayProduct;
use App\Models\User;
use App\Services\Brain\Projects\ProjectResources;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Brain\Projects\Concerns\WorksWithProjects;
use Tests\TestCase;

/** Which lists, mailboxes, products and tool connections belong to a project. */
class ProjectResourcesTest extends TestCase
{
    use RefreshDatabase;
    use WorksWithProjects;

    private User $user;

    private ProjectResources $resources;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create(['locale' => 'en']);
        $this->resources = app(ProjectResources::class);
    }

    // --- Assigning ------------------------------------------------------------------------

    public function test_a_list_belongs_to_one_project_and_a_tool_connection_to_many(): void
    {
        [$a, $b] = [$this->project('A'), $this->project('B')];
        $list = $this->listIn(null, 'Newsletter');
        $connection = $this->connection();

        $this->resources->sync($a, 'list', [$list->id]);
        $this->resources->sync($b, 'list', [$list->id]);
        $this->assertSame([[], [$list->id]], [$this->resources->ids($a->fresh(), 'list'), $this->resources->ids($b, 'list')]);

        $this->resources->sync($a, 'connection', [$connection->id]);
        $this->resources->sync($b, 'connection', [$connection->id]);
        $this->assertSame([$connection->id], $this->resources->ids($a, 'connection'));
        $this->assertSame([$connection->id], $this->resources->ids($b, 'connection'));
    }

    public function test_every_type_but_the_connection_belongs_to_one_project(): void
    {
        [$a, $b] = [$this->project('A'), $this->project('B')];

        foreach ($this->oneOfEach() as $type => $id) {
            $this->resources->sync($a, $type, [$id]);
            $this->resources->sync($b, $type, [$id]);
            $this->assertSame($type === 'connection' ? [$id] : [], $this->resources->ids($a, $type), $type);
            $this->assertSame([$id], $this->resources->ids($b, $type), $type);
        }
    }

    public function test_an_archived_project_gives_its_list_away_too(): void
    {
        $archived = $this->project('Old', ['archived_at' => now()]);
        $list = $this->listIn($archived, 'Newsletter');
        $new = $this->project('New');

        $this->resources->sync($new, 'list', [$list->id]);

        $this->assertSame([], $this->resources->ids($archived, 'list'));
        $this->assertSame([$list->id], $this->resources->ids($new, 'list'));
    }

    public function test_foreign_resources_are_dropped(): void
    {
        $a = $this->project('A');
        $theirs = ContactList::create(['user_id' => User::factory()->create()->id, 'name' => 'Theirs', 'type' => 'email']);
        $this->resources->sync($a, 'list', [$theirs->id]);
        $this->assertSame([], $this->resources->ids($a, 'list'));
    }

    public function test_foreign_resources_of_every_type_are_dropped(): void
    {
        $a = $this->project('A');
        $own = $this->user;
        $this->user = User::factory()->create();
        $theirs = $this->oneOfEach();
        $this->user = $own;

        foreach ($theirs as $type => $id) {
            $this->resources->sync($a, $type, [$id]);
        }

        $this->assertSame(0, BrainProjectResource::count());
    }

    public function test_saving_replaces_one_type_and_leaves_the_others(): void
    {
        $a = $this->project('A');
        [$first, $second, $third] = [$this->listIn($a, 'One'), $this->listIn($a, 'Two'), $this->listIn(null, 'Three')];
        $box = $this->mailbox('a@example.com');
        $this->resources->sync($a, 'mailbox', [$box->id]);
        $kept = BrainProjectResource::where('resource_type', 'list')->where('resource_id', $second->id)->value('id');

        // The same id twice is one assignment
        $this->resources->sync($a, 'list', [$third->id, $second->id, $third->id]);

        $this->assertSame([$second->id, $third->id], $this->resources->ids($a, 'list'));
        $this->assertSame([$box->id], $this->resources->ids($a, 'mailbox'));
        $this->assertSame($kept, BrainProjectResource::where('resource_type', 'list')->where('resource_id', $second->id)->value('id'));

        $this->resources->sync($a, 'list', []);
        $this->assertSame([], $this->resources->ids($a, 'list'));
        $this->assertNotNull($first->fresh());
    }

    /** A read that answered "nothing" would hide a misspelled type. */
    #[DataProvider('methodsWithAType')]
    public function test_an_unknown_type_is_a_mistake_of_the_caller(Closure $call): void
    {
        $project = $this->project('A');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('stripe');
        $call($this->resources, $project, 'stripe');
    }

    /** @return array<string, array{Closure}> every public method that takes a type */
    public static function methodsWithAType(): array
    {
        return [
            'ids' => [fn (ProjectResources $resources, BrainProject $project, string $type) => $resources->ids($project, $type)],
            'sync' => [fn (ProjectResources $resources, BrainProject $project, string $type) => $resources->sync($project, $type, [1])],
            'claim' => [fn (ProjectResources $resources, BrainProject $project, string $type) => $resources->claim($project, $type, 1)],
            'projectOf' => [fn (ProjectResources $resources, BrainProject $project, string $type) => $resources->projectOf($project->user_id, $type, 1)],
            'projectsOf' => [fn (ProjectResources $resources, BrainProject $project, string $type) => $resources->projectsOf($project->user_id, $type, [1])],
            'projectsOf without ids' => [fn (ProjectResources $resources, BrainProject $project, string $type) => $resources->projectsOf($project->user_id, $type, [])],
        ];
    }

    public function test_deleting_a_project_frees_its_resources(): void
    {
        $gone = $this->project('Gone');
        $list = $this->listIn($gone, 'Newsletter');
        $this->assertSame($gone->id, $this->resources->projectOf($this->user->id, 'list', $list->id)?->id);

        $gone->delete();

        $this->assertSame(0, BrainProjectResource::count());
        $this->assertNull($this->resources->projectOf($this->user->id, 'list', $list->id));
        $this->assertSame([$list->id], $this->resources->suggest($this->user, 'Newsletter', [])['list']);
    }

    // --- The project of a resource --------------------------------------------------------

    public function test_the_project_of_a_resource_is_an_active_one(): void
    {
        [$a, $b] = [$this->project('A'), $this->project('B', ['archived_at' => now()])];
        [$inA, $inB, $free] = [$this->listIn($a, 'One'), $this->listIn($b, 'Two'), $this->listIn(null, 'Three')];
        $connection = $this->connection();
        $this->resources->sync($a, 'connection', [$connection->id]);
        $userId = $this->user->id;

        $this->assertSame($a->id, $this->resources->projectOf($userId, 'list', $inA->id)->id);
        $this->assertNull($this->resources->projectOf($userId, 'list', $inB->id));
        $this->assertNull($this->resources->projectOf($userId, 'list', $free->id));
        $this->assertNull($this->resources->projectOf($userId, 'mailbox', $inA->id));
        $this->assertNull($this->resources->projectOf(User::factory()->create()->id, 'list', $inA->id));

        $found = $this->resources->projectsOf($userId, 'list', [$inA->id, $inB->id, $free->id]);
        $this->assertSame([$inA->id => $a->id], array_map(fn (BrainProject $project) => $project->id, $found));

        // A connection serves many projects, so it has no single one
        $this->assertNull($this->resources->projectOf($userId, 'connection', $connection->id));
        $this->assertSame([], $this->resources->projectsOf($userId, 'connection', [$connection->id]));
    }

    public function test_the_project_of_a_resource_is_read_once_and_never_out_of_date(): void
    {
        [$a, $b] = [$this->project('A'), $this->project('B')];
        $list = $this->listIn($a, 'Newsletter');
        $holder = fn () => $this->resources->projectOf($this->user->id, 'list', $list->id)?->name;

        $this->assertSame('A', $holder());
        $this->assertSame(0, $this->queriesOf($holder));

        $this->resources->sync($b, 'list', [$list->id]);
        $this->assertSame('B', $holder());

        $b->update(['name' => 'Renamed']);
        $this->assertSame('Renamed', $holder());

        $b->update(['archived_at' => now()]);
        $this->assertNull($holder());
        $b->update(['archived_at' => null]);
        $this->assertSame('Renamed', $holder());

        BrainProjectResource::where('resource_id', $list->id)->first()->delete();
        $this->assertNull($holder());

        BrainProjectResource::create([
            'brain_project_id' => $a->id, 'user_id' => $this->user->id, 'resource_type' => 'list', 'resource_id' => $list->id,
        ]);
        $this->assertSame('A', $holder());
    }

    public function test_the_cache_does_not_outlive_the_request(): void
    {
        $this->assertSame($this->resources, app(ProjectResources::class));
        app()->forgetScopedInstances();
        $this->assertNotSame($this->resources, app(ProjectResources::class));
    }

    // --- Suggestions ----------------------------------------------------------------------

    public function test_resources_are_suggested_by_name(): void
    {
        $gapliList = $this->listIn(null, 'GAPLI — Newsletter', 0, ['default_mailbox_id' => ($box = $this->mailbox('contact@other.example'))->id]);
        $this->listIn(null, 'Stara Licencja NetSendo');
        $named = $this->mailbox('hello@gapli.com');
        $suggested = $this->resources->suggest($this->user, 'GAPLI', ['gapli.com']);
        $this->assertSame([$gapliList->id], $suggested['list']);
        $this->assertEqualsCanonicalizing([$box->id, $named->id], $suggested['mailbox']);
        $this->assertSame(['list', 'mailbox', 'stripe_product', 'polar_product', 'tpay_product'], array_keys($suggested));
    }

    public function test_mailboxes_and_products_are_suggested_by_what_names_them(): void
    {
        $byAddress = $this->mailbox('hello@gapli.com', ['from_name' => 'Shop']);
        $bySender = $this->mailbox('office@example.com', ['from_name' => 'Team Gapli']);
        // The mailbox's own name is not what the reader of a mail sees
        $this->mailbox('other@example.com', ['name' => 'GAPLI box', 'from_name' => 'Other']);
        $broadcast = $this->mailbox('news@example.com', ['from_name' => 'News']);
        $this->listIn(null, 'Klienci Gapli', 0, ['broadcast_mailbox_id' => $broadcast->id]);
        [$stripe, $polar, $tpay] = [$this->product(StripeProduct::class, 'GAPLI Start'), $this->product(PolarProduct::class, 'Kurs gapli'), $this->product(TpayProduct::class, 'Gapli Pro')];
        $this->product(StripeProduct::class, 'NetSendo GOLD');

        $suggested = $this->resources->suggest($this->user, 'Something', ['gapli']);

        $this->assertSame([$byAddress->id, $bySender->id, $broadcast->id], $suggested['mailbox']);
        $this->assertSame([[$stripe->id], [$polar->id], [$tpay->id]], [$suggested['stripe_product'], $suggested['polar_product'], $suggested['tpay_product']]);
    }

    public function test_suggestions_ignore_case_and_diacritics_and_short_names(): void
    {
        $lodz = $this->listIn(null, 'ŁÓDŹ — klienci');
        $plain = $this->listIn(null, 'Sklep lodz');
        $go = $this->listIn(null, 'Gogo');

        $lists = fn (string $name, array $aliases = []) => $this->resources->suggest($this->user, $name, $aliases)['list'];

        $this->assertSame([$lodz->id, $plain->id], $lists('lodz'));
        $this->assertSame([$lodz->id, $plain->id], $lists('Nowy', ['Łódź']));
        $this->assertSame([], $lists('Go', ['go', ' G ', '']));
        $this->assertSame([$go->id], $lists('Gog'));
        // Nothing is left of these after folding, and an empty text is in every name
        $this->assertSame([], $lists('🚀🚀🚀', ['   ']));
    }

    public function test_what_is_deleted_foreign_or_held_is_not_suggested(): void
    {
        $holder = $this->project('Holder', ['archived_at' => now()]);
        $this->listIn($holder, 'Gapli held');
        $this->listIn(null, 'Gapli deleted')->delete();
        $deletedBox = $this->mailbox('old@example.com');
        $heldBox = $this->mailbox('held@example.com');
        $this->resources->sync($holder, 'mailbox', [$heldBox->id]);
        $foreignBox = Mailbox::factory()->create(['user_id' => User::factory()->create()->id]);
        $free = $this->listIn(null, 'Gapli free', 0, ['default_mailbox_id' => $deletedBox->id, 'broadcast_mailbox_id' => $heldBox->id]);
        $second = $this->listIn(null, 'Gapli second', 0, ['default_mailbox_id' => $foreignBox->id]);
        $deletedBox->delete();
        ContactList::create(['user_id' => User::factory()->create()->id, 'name' => 'Gapli theirs', 'type' => 'email']);

        $suggested = $this->resources->suggest($this->user, 'Gapli', []);

        $this->assertSame([$free->id, $second->id], $suggested['list']);
        $this->assertSame([], $suggested['mailbox']);
    }

    public function test_suggestions_are_asked_for_over_http(): void
    {
        $list = $this->listIn(null, 'GAPLI — Newsletter');
        $project = $this->project('GAPLI');
        $this->actingAs($this->user);
        $ask = fn (array $data) => $this->postJson(route('brain.api.projects.suggest'), $data);

        // A project that does not exist yet
        $ask(['name' => ' GAPLI ', 'aliases' => ['', 'gapli.com']])->assertOk()->assertExactJson(['suggested' => [
            'list' => [$list->id], 'mailbox' => [], 'stripe_product' => [], 'polar_product' => [], 'tpay_product' => [],
        ]]);

        $ask(['name' => 'GAPLI', 'project_id' => $project->id])->assertOk()->assertJsonPath('suggested.list', [$list->id]);
        $this->resources->sync($project, 'list', [$list->id]);
        $ask(['name' => 'GAPLI', 'project_id' => $project->id])->assertOk()->assertJsonPath('suggested.list', []);

        $ask([])->assertJsonValidationErrors('name');
        $ask(['name' => 'GAPLI', 'aliases' => 'x'])->assertJsonValidationErrors('aliases');
        $ask(['name' => 'GAPLI', 'project_id' => $this->foreignProject()->id])->assertJsonValidationErrors('project_id');
        $this->assertSame(1, BrainProjectResource::count());
    }

    // --- The panel's routes ---------------------------------------------------------------

    public function test_the_resources_are_saved_over_http(): void
    {
        $a = $this->project('A');
        $list = $this->listIn(null, 'L');
        $this->actingAs($this->user)->putJson(route('brain.api.projects.resources.update', $a->id), ['list' => [$list->id]])->assertOk()->assertJsonPath('project.counts.lists', 1)->assertJsonPath('assigned.list', [$list->id]);
        $this->getJson(route('brain.api.projects.resources', $a->id))->assertJsonPath('assigned.list', [$list->id]);
    }

    public function test_a_save_changes_only_the_types_that_were_sent(): void
    {
        $a = $this->project('A');
        $all = $this->oneOfEach();
        $this->actingAs($this->user);
        $put = fn (array $data) => $this->putJson(route('brain.api.projects.resources.update', $a->id), $data);

        $put(array_map(fn (int $id) => [$id], $all))->assertOk()
            ->assertJsonPath('assigned', array_map(fn (int $id) => [$id], $all))
            ->assertJsonPath('project.counts', ['knowledge' => 0, 'lists' => 1, 'mailboxes' => 1, 'offers' => 3, 'tools' => 1]);

        $put([])->assertOk()->assertJsonPath('project.counts.lists', 1);
        $put(['list' => []])->assertOk()->assertJsonPath('assigned.list', [])->assertJsonPath('assigned.mailbox', [$all['mailbox']]);
    }

    public function test_unknown_foreign_and_deleted_ids_are_dropped_without_an_error(): void
    {
        $a = $this->project('A');
        $list = $this->listIn(null, 'Mine');
        ($deleted = $this->listIn(null, 'Deleted'))->delete();
        $theirs = ContactList::create(['user_id' => User::factory()->create()->id, 'name' => 'Theirs', 'type' => 'email']);

        $this->actingAs($this->user)
            ->putJson(route('brain.api.projects.resources.update', $a->id), ['list' => [$theirs->id, 999999, $deleted->id, $list->id, -1]])
            ->assertOk()->assertJsonPath('assigned.list', [$list->id]);
    }

    public function test_a_wrong_key_or_value_is_refused_and_nothing_is_saved(): void
    {
        $a = $this->project('A');
        $list = $this->listIn($a, 'L');
        $this->actingAs($this->user);
        $put = fn (array $data) => $this->putJson(route('brain.api.projects.resources.update', $a->id), $data);

        $put(['list' => [], 'segment' => [1]])->assertUnprocessable()->assertJsonPath('errors.segment', ['The segment field is prohibited.']);
        $put(['list' => [], 'a.b' => [1]])->assertUnprocessable();
        $put([1, 2])->assertUnprocessable();

        foreach ([null, 5, 'x', ['a' => $list->id], ['x'], [true], [1.5], [null], [[1]]] as $value) {
            $put(['mailbox' => [], 'list' => $value])->assertUnprocessable()->assertJsonPath('errors.list', ['The lists field must be a list of ids.']);
        }

        $this->assertSame([$list->id], $this->resources->ids($a, 'list'));
    }

    public function test_the_options_say_what_each_resource_is_and_who_holds_it(): void
    {
        $other = $this->project('Other');
        $old = $this->project('Old', ['archived_at' => now()]);
        $box = $this->mailbox('office@example.com', ['name' => 'Office']);
        $a = $this->project('A', ['default_mailbox_id' => $box->id]);
        $mine = $this->listIn($a, 'B mine', 2);
        $left = Subscriber::factory()->create(['user_id' => $this->user->id]);
        $mine->subscribers()->attach($left->id, ['status' => 'unsubscribed']);
        $held = $this->listIn($other, 'C held');
        $archived = $this->listIn($old, 'D archived', 0, ['type' => 'sms']);
        $free = $this->listIn(null, 'A free');
        $this->listIn(null, 'Deleted')->delete();
        $connection = $this->connection();
        $this->resources->sync($other, 'connection', [$connection->id]);
        $this->resources->sync($old, 'connection', [$connection->id]);
        $product = $this->product(StripeProduct::class, 'Course', 4900);

        $options = $this->actingAs($this->user)->getJson(route('brain.api.projects.resources', $a->id))->assertOk()->json('options');

        $this->assertSame(ProjectResources::TYPES, array_keys($options));
        $this->assertSame([
            ['id' => $free->id, 'name' => 'A free', 'detail' => 'People: 0', 'project' => null],
            ['id' => $mine->id, 'name' => 'B mine', 'detail' => 'People: 2', 'project' => null],
            ['id' => $held->id, 'name' => 'C held', 'detail' => 'People: 0', 'project' => 'Other'],
            ['id' => $archived->id, 'name' => 'D archived', 'detail' => 'SMS · People: 0', 'project' => 'Old'],
        ], $options['list']);
        $this->assertSame([['id' => $box->id, 'name' => 'Office', 'detail' => 'office@example.com', 'project' => null, 'default' => true]], $options['mailbox']);
        $this->assertSame([['id' => $product->id, 'name' => 'Course', 'detail' => '49,00 PLN', 'project' => null]], $options['stripe_product']);
        // The rest of the address may hold a key
        $this->assertSame([['id' => $connection->id, 'name' => 'Aderlo', 'detail' => 'mcp.example.com', 'project' => 'Old, Other']], $options['connection']);
        $this->assertSame([], $options['polar_product']);
    }

    public function test_a_resource_that_is_gone_is_not_counted_and_not_offered(): void
    {
        $a = $this->project('A');
        $all = $this->oneOfEach();
        foreach ($all as $type => $id) {
            $this->resources->sync($a, $type, [$id]);
        }

        foreach ([ContactList::class, Mailbox::class, StripeProduct::class, PolarProduct::class, TpayProduct::class, BrainConnection::class] as $model) {
            $model::query()->first()->delete();
        }

        $this->actingAs($this->user)->getJson(route('brain.api.projects.index'))->assertOk()
            ->assertJsonPath('projects.0.counts', ['knowledge' => 0, 'lists' => 0, 'mailboxes' => 0, 'offers' => 0, 'tools' => 0]);
        $this->getJson(route('brain.api.projects.resources', $a->id))->assertOk()
            ->assertJsonPath('options', array_fill_keys(ProjectResources::TYPES, []));
        $this->assertSame([$all['list']], $this->resources->ids($a, 'list'));
    }

    public function test_the_counts_of_all_projects_take_a_fixed_number_of_queries(): void
    {
        $this->actingAs($this->user);
        $index = fn () => $this->getJson(route('brain.api.projects.index'))->assertOk();

        $this->listIn($this->project('P0'), 'L0');
        $index();
        $one = $this->queriesOf($index);

        foreach (range(1, 5) as $i) {
            $project = $this->project("P{$i}");
            $this->entry("E{$i}", $project);
            foreach (range(1, $i) as $n) {
                $this->listIn($project, "L{$i}.{$n}");
            }
        }

        // The counts stay fixed; the weekly sends are counted for one project at a time, in two queries
        $this->assertSame($one + 5 * 2, $this->queriesOf($index));
        $counts = collect($index()->json('projects'))->pluck('counts', 'name');
        $this->assertSame([1, 0], [$counts['P0']['lists'], $counts['P0']['knowledge']]);
        $this->assertSame([5, 1], [$counts['P5']['lists'], $counts['P5']['knowledge']]);
    }

    public function test_the_project_page_is_told_to_ask_for_suggestions(): void
    {
        $this->withoutVite();
        $a = $this->project('A');
        $this->actingAs($this->user);

        $this->get(route('brain.projects.show', ['id' => $a->id, 'tab' => 'resources', 'suggest' => 1]))
            ->assertInertia(fn ($page) => $page->where('tab', 'resources')->where('suggest', true));
        $this->get(route('brain.projects.show', $a->id))->assertInertia(fn ($page) => $page->where('suggest', false));
    }

    // --- Another account, the public API --------------------------------------------------

    public function test_a_project_of_another_account_is_not_found(): void
    {
        $foreign = $this->foreignProject();
        $list = $this->listIn(null, 'Mine');
        $this->actingAs($this->user);

        $this->getJson(route('brain.api.projects.resources', $foreign->id))->assertNotFound();
        $this->putJson(route('brain.api.projects.resources.update', $foreign->id), ['list' => [$list->id]])->assertNotFound();

        $key = $this->key(['brain:write']);
        $this->withToken($key)->getJson("/api/v1/brain/projects/{$foreign->id}/resources")->assertNotFound();
        $this->withToken($key)->putJson("/api/v1/brain/projects/{$foreign->id}/resources", ['list' => [$list->id]])->assertNotFound();
        $this->assertSame(0, BrainProjectResource::count());
    }

    public function test_the_public_api_reads_and_saves_the_same(): void
    {
        $a = $this->project('A');
        $list = $this->listIn(null, 'L');
        $theirs = ContactList::create(['user_id' => User::factory()->create()->id, 'name' => 'Theirs', 'type' => 'email']);
        $url = "/api/v1/brain/projects/{$a->id}/resources";

        $this->getJson($url)->assertUnauthorized();
        $this->withToken($this->key(['subscribers:read']))->getJson($url)->assertForbidden();
        $this->withToken($this->key(['brain:read']))->putJson($url, ['list' => [$list->id]])->assertForbidden();
        $this->assertSame(0, BrainProjectResource::count());

        $this->withToken($this->key(['brain:write']))->putJson($url, ['list' => [$list->id, $theirs->id]])->assertOk()
            ->assertJsonPath('project.counts.lists', 1)->assertJsonPath('assigned.list', [$list->id]);
        $this->withToken($this->key(['brain:write']))->getJson($url)->assertOk()
            ->assertJsonPath('assigned.list', [$list->id])->assertJsonPath('options.list.0.name', 'L');
        $this->withToken($this->key(['brain:write']))->putJson($url, ['nothing' => []])->assertUnprocessable();
    }

    /** The options name every list, mailbox, product and tool server of the account, not only the project's. */
    public function test_a_key_that_only_reads_does_not_see_what_could_be_assigned(): void
    {
        $a = $this->project('A');
        $list = $this->listIn($a, 'L');
        $this->listIn(null, 'Elsewhere');
        $url = "/api/v1/brain/projects/{$a->id}/resources";

        // Nor does it by saying that it is another key
        foreach ([$url, "{$url}?api_key=x"] as $address) {
            $body = $this->withToken($this->key(['brain:read', 'lists:write']))->getJson($address)->assertOk()->json();
            $this->assertSame(['assigned'], array_keys($body));
            $this->assertSame([$list->id], $body['assigned']['list']);
        }

        $body = $this->withToken($this->key(['brain:write']))->getJson($url)->assertOk()->json();
        $this->assertSame(['assigned', 'options'], array_keys($body));
        $this->assertSame(['Elsewhere', 'L'], array_column($body['options']['list'], 'name'));

        // The panel needs them for its picker
        $this->app['auth']->forgetGuards();
        $panel = $this->withoutToken()->actingAs($this->user)->getJson(route('brain.api.projects.resources', $a->id))->assertOk()->json();
        $this->assertSame($body, $panel);
    }

    public function test_a_public_save_of_one_type_leaves_the_others_and_an_empty_list_empties_it(): void
    {
        $a = $this->project('A');
        $list = $this->listIn(null, 'L');
        $box = $this->mailbox('office@example.com');
        $url = "/api/v1/brain/projects/{$a->id}/resources";
        $key = $this->key(['brain:write']);

        $this->withToken($key)->getJson($url)->assertOk()
            ->assertJsonPath('options.list.0.id', $list->id)->assertJsonPath('assigned.list', []);
        $this->withToken($key)->putJson($url, ['list' => [$list->id]])->assertOk()->assertJsonPath('assigned.list', [$list->id]);
        $this->withToken($key)->putJson($url, ['mailbox' => [$box->id]])->assertOk()
            ->assertJsonPath('assigned.list', [$list->id])->assertJsonPath('assigned.mailbox', [$box->id]);
        $this->withToken($key)->putJson($url, ['list' => []])->assertOk()
            ->assertJsonPath('assigned.list', [])->assertJsonPath('assigned.mailbox', [$box->id]);
        $this->assertSame([[], [$box->id]], [$this->resources->ids($a, 'list'), $this->resources->ids($a, 'mailbox')]);
    }

    public function test_a_save_to_a_project_deleted_meanwhile_is_not_found(): void
    {
        [$other, $gone] = [$this->project('Other'), $this->project('Gone')];
        $list = $this->listIn($other, 'L');
        $this->deleteOnceFound($gone);

        $this->actingAs($this->user)
            ->putJson(route('brain.api.projects.resources.update', $gone->id), ['list' => [$list->id]])->assertNotFound();

        // The list was not taken from the project that has it
        $this->assertSame([$list->id], $this->resources->ids($other, 'list'));
    }

    public function test_the_public_api_does_not_find_a_project_deleted_meanwhile_either(): void
    {
        [$other, $gone] = [$this->project('Other'), $this->project('Gone')];
        $list = $this->listIn($other, 'L');
        $this->deleteOnceFound($gone);

        $this->withToken($this->key(['brain:write']))
            ->putJson("/api/v1/brain/projects/{$gone->id}/resources", ['list' => [$list->id]])->assertNotFound();

        $this->assertSame([$list->id], $this->resources->ids($other, 'list'));
    }

    // --- The default mailbox --------------------------------------------------------------

    public function test_a_free_default_mailbox_is_assigned_to_the_project(): void
    {
        [$first, $second] = [$this->mailbox('a@example.com'), $this->mailbox('b@example.com')];
        $this->actingAs($this->user);

        $id = $this->postJson(route('brain.api.projects.store'), ['name' => 'A', 'default_mailbox_id' => $first->id])
            ->assertCreated()->assertJsonPath('project.counts.mailboxes', 1)->json('project.id');
        $this->putJson(route('brain.api.projects.update', $id), ['default_mailbox_id' => $second->id])
            ->assertOk()->assertJsonPath('project.counts.mailboxes', 2);

        $this->assertSame([$first->id, $second->id], $this->resources->ids(BrainProject::find($id), 'mailbox'));
    }

    public function test_a_default_mailbox_of_another_project_stays_there(): void
    {
        $box = $this->mailbox('a@example.com');
        $holder = $this->project('Holder', ['archived_at' => now()]);
        $this->resources->sync($holder, 'mailbox', [$box->id]);

        $id = $this->actingAs($this->user)->postJson(route('brain.api.projects.store'), ['name' => 'A', 'default_mailbox_id' => $box->id])
            ->assertCreated()->assertJsonPath('project.default_mailbox_id', $box->id)->assertJsonPath('project.counts.mailboxes', 0)->json('project.id');

        $this->assertSame([$box->id], $this->resources->ids($holder, 'mailbox'));
        $this->getJson(route('brain.api.projects.resources', $id))->assertJsonPath('options.mailbox.0.project', 'Holder')->assertJsonPath('options.mailbox.0.default', true);
    }

    public function test_the_default_mailbox_outlives_its_assignment(): void
    {
        $box = $this->mailbox('a@example.com');
        $this->actingAs($this->user);
        $id = $this->postJson(route('brain.api.projects.store'), ['name' => 'A', 'default_mailbox_id' => $box->id])->json('project.id');

        $this->putJson(route('brain.api.projects.resources.update', $id), ['mailbox' => []])->assertOk()
            ->assertJsonPath('project.default_mailbox_id', $box->id)->assertJsonPath('assigned.mailbox', []);

        // The form sends all its fields; the mailbox was unticked on purpose and has not changed
        $this->putJson(route('brain.api.projects.update', $id), ['description' => 'New', 'default_mailbox_id' => $box->id])->assertOk()
            ->assertJsonPath('project.counts.mailboxes', 0);

        $this->resources->sync($this->project('B'), 'mailbox', [$box->id]);
        $this->assertSame($box->id, (int) BrainProject::find($id)->default_mailbox_id);
    }

    // --- The words of a refusal -----------------------------------------------------------

    public function test_a_refusal_names_the_field_in_words(): void
    {
        $this->actingAs($this->user);
        $refusal = fn (string $field, array $data) => $this->postJson(route('brain.api.projects.store'), ['name' => 'A', ...$data])
            ->assertUnprocessable()->json('errors')[$field][0];

        $this->assertSame('The other name field must be at least 2 characters.', $refusal('aliases.0', ['aliases' => ['a']]));
        $this->assertSame('The selected default mailbox is invalid.', $refusal('default_mailbox_id', ['default_mailbox_id' => 999]));
        $this->assertSame('The selected project is invalid.', $this->postJson(route('brain.api.projects.suggest'), ['name' => 'A', 'project_id' => 999])->json('errors.project_id.0'));
    }

    public function test_the_words_of_the_fields_exist_in_every_language(): void
    {
        $english = trans('brain.projects.fields', [], 'en');
        $this->assertSame([], array_diff(ProjectResources::TYPES, array_keys($english)));

        foreach (['pl', 'de', 'es'] as $locale) {
            $this->assertSame(array_keys($english), array_keys(trans('brain.projects.fields', [], $locale)), $locale);
            $this->assertSame(['ids', 'people'], array_keys(trans('brain.projects.resources', [], $locale)), $locale);
        }

        App::setLocale('pl');
        $this->assertStringContainsString('domyślna skrzynka', validator(
            ['default_mailbox_id' => 'x'], ['default_mailbox_id' => 'integer'], [], trans('brain.projects.fields'),
        )->errors()->first());
    }

    // --- Helpers --------------------------------------------------------------------------

    /** Another request deletes the project after this one has found it and before it saves. */
    private function deleteOnceFound(BrainProject $project): void
    {
        BrainProject::retrieved(function (BrainProject $found) use ($project) {
            if ($found->is($project)) {
                DB::table('brain_projects')->where('id', $project->id)->delete();
            }
        });
    }

    /** @return array<string, int> type => the id of one resource of the user, in the order of TYPES */
    private function oneOfEach(): array
    {
        return [
            'list' => $this->listIn(null, 'List')->id,
            'mailbox' => $this->mailbox('box'.$this->user->id.'@example.com')->id,
            'stripe_product' => $this->product(StripeProduct::class, 'Stripe')->id,
            'polar_product' => $this->product(PolarProduct::class, 'Polar')->id,
            'tpay_product' => $this->product(TpayProduct::class, 'Tpay')->id,
            'connection' => $this->connection()->id,
        ];
    }

    /** @param  class-string<StripeProduct|PolarProduct|TpayProduct>  $model */
    private function product(string $model, string $name, int $price = 1000): StripeProduct|PolarProduct|TpayProduct
    {
        $gateway = ['stripe_product_id' => uniqid('prod_'), 'polar_product_id' => uniqid('polar_'), 'tpay_product_id' => uniqid('tpay_')];
        $fillable = array_flip((new $model)->getFillable());

        return $model::create(['user_id' => $this->user->id, 'name' => $name, 'price' => $price, 'currency' => 'pln', ...array_intersect_key($gateway, $fillable)]);
    }

    private function queriesOf(callable $run): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $run();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    }

    private function key(array $permissions): string
    {
        return ApiKey::generate($this->user->id, 'Integration', $permissions)['key'];
    }
}

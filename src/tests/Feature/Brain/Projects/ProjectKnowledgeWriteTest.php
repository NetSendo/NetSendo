<?php

namespace Tests\Feature\Brain\Projects;

use App\Models\AiActionPlan;
use App\Models\AiActionPlanStep;
use App\Models\AiBrainSettings;
use App\Models\AiIntegration;
use App\Models\AiPerformanceSnapshot;
use App\Models\ApiKey;
use App\Models\BrainProject;
use App\Models\KnowledgeEntry;
use App\Models\User;
use App\Services\Brain\AgentOrchestrator;
use App\Services\Brain\KnowledgeBaseService;
use App\Services\Brain\Projects\CurrentProject;
use App\Services\Brain\Telegram\TelegramBotService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Brain\Projects\Concerns\WorksWithProjects;
use Tests\Feature\Concerns\ActivatesGold;
use Tests\TestCase;

/** The write side of the knowledge base: the project of an entry is chosen, moved and filtered. */
class ProjectKnowledgeWriteTest extends TestCase
{
    use ActivatesGold;
    use RefreshDatabase;
    use WorksWithProjects;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = $this->brainUser();
    }

    public function test_an_entry_goes_to_the_chosen_project_and_can_be_moved(): void
    {
        [$a, $b] = [$this->project('A'), $this->project('B')];

        $id = $this->actingAs($this->user)
            ->postJson(route('brain.api.knowledge.store'), $this->body(['project_id' => $a->id]))
            ->assertCreated()
            ->assertJsonPath('project_id', $a->id)
            ->assertJsonPath('project_name', 'A')
            ->assertJsonMissingPath('brain_project_id')
            ->json('id');
        $this->assertSame($a->id, KnowledgeEntry::find($id)->brain_project_id);

        $this->postJson(route('brain.api.knowledge.bulk-move'), ['ids' => [$id], 'project_id' => $b->id])
            ->assertOk()
            ->assertExactJson(['moved' => 1]);
        $this->assertSame($b->id, KnowledgeEntry::find($id)->brain_project_id);

        $this->postJson(route('brain.api.knowledge.bulk-move'), ['ids' => [$id], 'project_id' => null])
            ->assertOk()
            ->assertExactJson(['moved' => 1]);
        $this->assertNull(KnowledgeEntry::find($id)->brain_project_id);
    }

    public function test_an_entry_added_by_hand_without_a_project_is_shared(): void
    {
        $this->project('A');
        $this->actingAs($this->user);

        foreach ([[], ['project_id' => null]] as $extra) {
            $id = $this->postJson(route('brain.api.knowledge.store'), $this->body($extra))
                ->assertCreated()
                ->assertJsonPath('project_id', null)
                ->assertJsonPath('project_name', null)
                ->json('id');
            $this->assertNull(KnowledgeEntry::find($id)->brain_project_id);
        }
    }

    public function test_an_update_keeps_moves_or_shares_the_entry(): void
    {
        [$a, $b] = [$this->project('A'), $this->project('B')];
        $entry = $this->entry('Note', $a);
        $url = route('brain.api.knowledge.update', $entry->id);
        $this->actingAs($this->user);

        $this->putJson($url, ['title' => 'Renamed'])->assertOk()
            ->assertJsonPath('title', 'Renamed')->assertJsonPath('project_id', $a->id)->assertJsonPath('project_name', 'A');
        $this->assertSame($a->id, $entry->fresh()->brain_project_id);

        $this->putJson($url, ['project_id' => $b->id])->assertOk()->assertJsonPath('project_name', 'B');
        $this->assertSame($b->id, $entry->fresh()->brain_project_id);

        $this->putJson($url, ['project_id' => null])->assertOk()->assertJsonPath('project_id', null);
        $this->assertNull($entry->fresh()->brain_project_id);
    }

    public function test_an_entry_of_an_archived_project_can_be_edited_but_nothing_is_moved_into_one(): void
    {
        $archived = $this->project('Old', ['archived_at' => now()]);
        $this->project('A');
        $entry = $this->entry('Note', $archived);
        $other = $this->entry('Other', null);
        $url = route('brain.api.knowledge.update', $entry->id);
        $this->actingAs($this->user);

        $this->putJson($url, ['title' => 'Edited'])->assertOk()->assertJsonPath('project_name', 'Old');
        // A form that sends every field names the project the entry already has
        $this->putJson($url, ['title' => 'Again', 'project_id' => $archived->id])->assertOk();
        $this->assertSame($archived->id, $entry->fresh()->brain_project_id);

        $this->putJson(route('brain.api.knowledge.update', $other->id), ['project_id' => $archived->id])
            ->assertStatus(422)->assertJsonValidationErrors('project_id');
        $this->postJson(route('brain.api.knowledge.store'), $this->body(['project_id' => $archived->id]))
            ->assertStatus(422)->assertJsonValidationErrors('project_id');
        $this->postJson(route('brain.api.knowledge.bulk-move'), ['ids' => [$other->id], 'project_id' => $archived->id])
            ->assertStatus(422)->assertJsonValidationErrors('project_id');
        $this->assertNull($other->fresh()->brain_project_id);
    }

    public function test_a_foreign_or_unknown_project_is_refused_and_nothing_changes(): void
    {
        $foreign = $this->foreignProject();
        $a = $this->project('A');
        $entry = $this->entry('Note', $a);
        $this->actingAs($this->user);

        foreach ([$foreign->id, 999999, 'abc', ['x']] as $wrong) {
            $this->postJson(route('brain.api.knowledge.store'), $this->body(['title' => 'Refused', 'project_id' => $wrong]))
                ->assertStatus(422)->assertJsonValidationErrors('project_id');
            $this->putJson(route('brain.api.knowledge.update', $entry->id), ['title' => 'Changed', 'project_id' => $wrong])
                ->assertStatus(422)->assertJsonValidationErrors('project_id');
            $this->postJson(route('brain.api.knowledge.bulk-move'), ['ids' => [$entry->id], 'project_id' => $wrong])
                ->assertStatus(422)->assertJsonValidationErrors('project_id');
        }

        $this->assertSame(0, KnowledgeEntry::where('title', 'Refused')->count());
        $this->assertSame(['Note', $a->id], [$entry->fresh()->title, $entry->fresh()->brain_project_id]);
    }

    public function test_only_the_users_own_entries_are_moved(): void
    {
        $a = $this->project('A');
        $foreign = $this->foreignProject();
        $theirs = KnowledgeEntry::create([
            'user_id' => $foreign->user_id, 'category' => 'company', 'title' => 'T', 'content' => 'C',
            'brain_project_id' => $foreign->id,
        ]);
        $mine = $this->entry('Mine', null);
        $this->actingAs($this->user);

        $this->postJson(route('brain.api.knowledge.bulk-move'), ['ids' => [$theirs->id], 'project_id' => $a->id])
            ->assertOk()->assertExactJson(['moved' => 0]);
        $this->postJson(route('brain.api.knowledge.bulk-move'), ['ids' => [$theirs->id, $mine->id], 'project_id' => $a->id])
            ->assertOk()->assertExactJson(['moved' => 1]);

        $this->assertSame($foreign->id, $theirs->fresh()->brain_project_id);
        $this->assertSame($a->id, $mine->fresh()->brain_project_id);
        $this->putJson(route('brain.api.knowledge.update', $theirs->id), ['project_id' => $a->id])->assertNotFound();
    }

    public function test_a_bulk_move_needs_the_ids_and_the_target(): void
    {
        $entry = $this->entry('Note', $this->project('A'));
        $this->actingAs($this->user);

        $this->postJson(route('brain.api.knowledge.bulk-move'), ['ids' => [$entry->id]])
            ->assertStatus(422)->assertJsonValidationErrors('project_id');
        $this->postJson(route('brain.api.knowledge.bulk-move'), ['ids' => [], 'project_id' => null])
            ->assertStatus(422)->assertJsonValidationErrors('ids');
        $this->assertNotNull($entry->fresh()->brain_project_id);
    }

    /** MySQL takes about 65,000 values in one query, and a bulk move is one query. */
    public function test_a_bulk_move_takes_at_most_a_thousand_entries(): void
    {
        $entry = $this->entry('Note', $this->project('A'));
        $this->actingAs($this->user);
        $move = fn (int $number) => $this->postJson(route('brain.api.knowledge.bulk-move'), [
            'ids' => range($entry->id, $entry->id + $number - 1), 'project_id' => null,
        ]);

        $move(1001)->assertStatus(422)->assertJsonValidationErrors('ids');
        $this->assertNotNull($entry->fresh()->brain_project_id);

        $move(1000)->assertOk()->assertExactJson(['moved' => 1]);
        $this->assertNull($entry->fresh()->brain_project_id);
    }

    public function test_the_list_the_summary_and_the_search_are_filtered_by_project(): void
    {
        [$a, $b] = [$this->project('A'), $this->project('B')];
        $this->entry('Apple in A', $a);
        $this->entry('Apple in B', $b, 'products');
        $this->entry('Apple shared', null);
        $this->actingAs($this->user);

        $this->assertListed([], ['Apple in A', 'Apple in B', 'Apple shared']);
        $this->assertListed(['project' => $a->id], ['Apple in A']);
        $this->assertListed(['project' => 'none'], ['Apple shared']);

        $names = collect($this->getJson($this->listUrl([]))->json('entries'))->flatten(1)->pluck('project_name', 'title')->all();
        $this->assertEquals(['Apple in A' => 'A', 'Apple in B' => 'B', 'Apple shared' => null], $names);

        $this->getJson($this->listUrl(['search' => 'Apple', 'project' => $a->id]))
            ->assertOk()->assertJsonCount(1)->assertJsonPath('0.title', 'Apple in A')
            ->assertJsonPath('0.project_id', $a->id)->assertJsonPath('0.project_name', 'A');
        $this->getJson($this->listUrl(['search' => 'Apple', 'project' => 'none']))
            ->assertOk()->assertJsonCount(1)->assertJsonPath('0.title', 'Apple shared')->assertJsonPath('0.project_id', null);
        $this->getJson($this->listUrl(['search' => 'Apple']))->assertOk()->assertJsonCount(3);
    }

    public function test_an_archived_project_can_be_filtered_by_and_a_foreign_one_cannot(): void
    {
        $archived = $this->project('Old', ['archived_at' => now()]);
        $this->entry('Kept', $archived);
        $foreign = $this->foreignProject();
        $this->actingAs($this->user);

        $this->assertListed(['project' => $archived->id], ['Kept']);

        foreach ([$foreign->id, 999999, 'abc'] as $wrong) {
            foreach ([['project' => $wrong], ['project' => $wrong, 'search' => 'Kept']] as $query) {
                $this->getJson($this->listUrl($query))->assertStatus(422)->assertJsonValidationErrors('project');
            }
        }
    }

    public function test_the_project_names_take_no_query_per_entry(): void
    {
        $projects = [$this->project('A'), $this->project('B'), $this->project('C')];
        foreach ([...$projects, ...$projects] as $i => $project) {
            $this->entry("Entry {$i}", $project);
        }
        $this->actingAs($this->user);

        $queries = 0;
        DB::listen(function ($query) use (&$queries) {
            $queries += str_contains($query->sql, 'brain_projects') ? 1 : 0;
        });
        $this->getJson($this->listUrl([]))->assertOk();

        // One for "has this account projects", one for the names
        $this->assertSame(2, $queries);
    }

    public function test_the_public_api_takes_and_shows_the_project(): void
    {
        [$a, $b] = [$this->project('A'), $this->project('B')];
        $this->withApiKey(['brain:write']);

        $id = $this->postJson('/api/v1/brain/knowledge', $this->body(['project_id' => $a->id]))
            ->assertCreated()->assertJsonPath('project_name', 'A')->json('id');
        $this->entry('Shared', null);

        $this->getJson('/api/v1/brain/knowledge?project=' . $a->id)
            ->assertOk()->assertJsonCount(1, 'entries.company')->assertJsonPath('entries.company.0.project_name', 'A')
            ->assertJsonPath('summary.total_entries', 1);
        $this->getJson('/api/v1/brain/knowledge?project=none')
            ->assertOk()->assertJsonCount(1, 'entries.company')->assertJsonPath('entries.company.0.title', 'Shared');

        $this->putJson("/api/v1/brain/knowledge/{$id}", ['project_id' => $b->id])->assertOk()->assertJsonPath('project_id', $b->id);
        $this->assertSame($b->id, KnowledgeEntry::find($id)->brain_project_id);
        $this->putJson("/api/v1/brain/knowledge/{$id}", ['project_id' => $this->foreignProject()->id])
            ->assertStatus(422)->assertJsonValidationErrors('project_id');
    }

    public function test_the_public_api_never_lists_switched_off_entries(): void
    {
        $this->withApiKey(['brain:write']);
        $on = $this->entry('On', null);
        $this->entry('Off', null)->update(['is_active' => false]);

        $plain = $this->getJson('/api/v1/brain/knowledge')->assertOk()
            ->assertJsonCount(1, 'entries.company')->assertJsonPath('entries.company.0.id', $on->id);
        $asked = $this->getJson('/api/v1/brain/knowledge?include_inactive=1')->assertOk();

        $this->assertSame($plain->json(), $asked->json());
    }

    public function test_the_public_api_of_an_account_without_projects_gets_no_project_keys(): void
    {
        $this->withApiKey(['brain:write']);

        $id = $this->postJson('/api/v1/brain/knowledge', $this->body(['title' => 'Apple']))
            ->assertCreated()->assertJsonMissingPath('project_id')->assertJsonMissingPath('project_name')->json('id');
        $this->putJson("/api/v1/brain/knowledge/{$id}", ['title' => 'Apple pie'])->assertOk()->assertJsonMissingPath('project_id');
        $this->getJson('/api/v1/brain/knowledge')->assertOk()->assertJsonMissingPath('entries.company.0.project_id');
        $this->getJson('/api/v1/brain/knowledge?search=Apple')->assertOk()->assertJsonCount(1)->assertJsonMissingPath('0.project_name');
    }

    public function test_an_entry_brain_adds_goes_to_the_project_of_the_task(): void
    {
        $a = $this->project('A');

        CurrentProject::run($a, fn () => $this->knowledge()->addEntry($this->user, 'insights', 'Found', 'Text', 'web_research'));
        $this->knowledge()->addEntry($this->user, 'insights', 'Outside', 'Text', 'web_research');

        $this->assertSame($a->id, KnowledgeEntry::where('title', 'Found')->value('brain_project_id'));
        $this->assertNull(KnowledgeEntry::where('title', 'Outside')->value('brain_project_id'));
    }

    public function test_a_project_given_to_add_entry_wins_over_the_one_of_the_task(): void
    {
        [$a, $b] = [$this->project('A'), $this->project('B')];

        $entry = CurrentProject::run($a, fn () => $this->knowledge()->addEntry($this->user, 'insights', 'T', 'C', projectId: $b->id));

        $this->assertSame($b->id, $entry->brain_project_id);
    }

    public function test_the_research_agent_saves_into_the_project_of_its_plan(): void
    {
        $this->activateGold();
        AiBrainSettings::getForUser($this->user->id)->update(['perplexity_api_key' => 'pplx-test']);
        Http::preventStrayRequests();
        Http::fake([
            'api.perplexity.ai/*' => Http::response(['choices' => [['message' => ['content' => 'Competitors send weekly.']]]]),
            'api.anthropic.com/*' => Http::response([
                'content' => [['type' => 'text', 'text' => 'Weekly newsletters are the norm.']],
                'usage' => ['input_tokens' => 10, 'output_tokens' => 5],
            ]),
        ]);
        $a = $this->project('A');
        $plan = AiActionPlan::create([
            'user_id' => $this->user->id, 'agent_type' => 'research', 'title' => 'Research', 'intent' => 'research',
            'status' => 'approved', 'work_mode' => 'autonomous', 'plan_data' => [], 'brain_project_id' => $a->id,
        ]);
        AiActionPlanStep::create([
            'ai_action_plan_id' => $plan->id, 'step_order' => 1, 'action_type' => 'deep_research',
            'title' => 'Look', 'config' => ['query' => 'newsletters'], 'status' => 'pending',
        ]);
        AiActionPlanStep::create([
            'ai_action_plan_id' => $plan->id, 'step_order' => 2, 'action_type' => 'save_to_knowledge',
            'title' => 'Save', 'config' => ['title' => 'Market note'], 'status' => 'pending',
        ]);

        app(AgentOrchestrator::class)->executePlan($plan, $this->user);

        $this->assertSame($a->id, KnowledgeEntry::where('title', 'Market note')->value('brain_project_id'));
    }

    public function test_telegram_and_conversation_writers_follow_the_running_task(): void
    {
        $this->activateGold();
        AiBrainSettings::getForUser($this->user->id)->update(['telegram_chat_id' => '555', 'telegram_bot_token' => '1:token']);
        Http::preventStrayRequests();
        Http::fake([
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]]),
            'api.anthropic.com/*' => Http::response([
                'content' => [['type' => 'text', 'text' => '[{"category":"products","title":"Learned","content":"The course costs 297 EUR."}]']],
                'usage' => ['input_tokens' => 10, 'output_tokens' => 5],
            ]),
        ]);
        $a = $this->project('A');
        // A Telegram command takes its project from the chat's conversation
        $this->conversation([
            'channel' => 'telegram', 'brain_project_id' => $a->id, 'project_choice' => 'manual', 'last_activity_at' => now(),
        ]);

        app(TelegramBotService::class)->processUpdate([
            'message' => ['chat' => ['id' => 555], 'from' => ['username' => 'owner'], 'text' => '/knowledge Books ship by courier'],
        ]);
        CurrentProject::run($a, fn () => $this->knowledge()->autoEnrich($this->user, 'user: the course costs 297 EUR'));

        $this->assertSame($a->id, KnowledgeEntry::where('source', 'telegram')->value('brain_project_id'));
        $this->assertSame($a->id, KnowledgeEntry::where('title', 'Learned')->value('brain_project_id'));
    }

    public function test_a_performance_pattern_is_a_duplicate_only_in_the_scope_it_would_go_to(): void
    {
        [$a, $b] = [$this->project('A'), $this->project('B')];
        $snapshot = AiPerformanceSnapshot::create([
            'user_id' => $this->user->id, 'campaign_title' => 'Spring', 'sent_count' => 100,
            'benchmark_comparison' => ['open_rate' => 'above'],
        ]);
        $extract = fn () => $this->knowledge()->extractPerformancePatterns($this->user, $snapshot);

        CurrentProject::run($a, $extract);
        CurrentProject::run($a, $extract);
        CurrentProject::run($b, $extract);
        $extract();
        $extract();

        $this->assertEquals(
            [$a->id, $b->id, null],
            KnowledgeEntry::where('source_reference', 'snapshot:' . $snapshot->id)->orderBy('id')->pluck('brain_project_id')->all(),
        );
    }

    public function test_a_moved_entry_is_found_by_meaning_in_its_new_project_without_a_new_index(): void
    {
        $this->activateGold();
        AiIntegration::create(['provider' => 'openai', 'name' => 'OpenAI', 'api_key' => 'sk-test', 'is_active' => true]);
        Http::preventStrayRequests();
        Http::fake(['api.openai.com/v1/embeddings' => fn (Request $request) => Http::response([
            'data' => collect($request['input'])
                ->map(fn (string $text, int $index) => ['index' => $index, 'embedding' => str_contains(mb_strtolower($text), 'price') || str_contains($text, 'cost') ? [1.0, 0.0] : [0.0, 1.0]])
                ->all(),
        ])]);
        [$a, $b] = [$this->project('A'), $this->project('B')];
        $entry = $this->knowledge()->addEntry($this->user, 'products', 'Offer', 'The course costs 297 EUR.', projectId: $a->id);
        $chunkIds = $entry->chunks()->pluck('id')->all();
        $this->assertNotEmpty($chunkIds);

        // No word of the question stands in the entry, so only the meaning can find it
        $found = fn (BrainProject $project) => CurrentProject::run(
            $project,
            fn () => $this->knowledge()->search($this->user, 'price')->pluck('title')->all(),
        );
        $this->assertSame(['Offer'], $found($a));
        $this->assertSame([], $found($b));

        $this->actingAs($this->user)
            ->postJson(route('brain.api.knowledge.bulk-move'), ['ids' => [$entry->id], 'project_id' => $b->id])
            ->assertOk();

        $this->assertSame([], $found($a));
        $this->assertSame(['Offer'], $found($b));
        $this->assertSame($chunkIds, $entry->chunks()->pluck('id')->all());

        $this->getJson($this->listUrl(['search' => 'price', 'project' => $b->id]))->assertOk()->assertJsonCount(1);
        $this->getJson($this->listUrl(['search' => 'price', 'project' => $a->id]))->assertOk()->assertJsonCount(0);
        $this->getJson($this->listUrl(['search' => 'price', 'project' => 'none']))->assertOk()->assertJsonCount(0);
    }

    private function knowledge(): KnowledgeBaseService
    {
        return app(KnowledgeBaseService::class);
    }

    private function body(array $extra = []): array
    {
        return ['category' => 'company', 'title' => 'T', 'content' => 'C', ...$extra];
    }

    /** The panel has no list route of its own: the controller is the one of the public API. */
    private function listUrl(array $query): string
    {
        if (! $this->defaultHeaders) {
            $this->withApiKey(['brain:read']);
        }

        return route('api.v1.brain.knowledge.index', $query);
    }

    private function withApiKey(array $permissions): void
    {
        $key = ApiKey::generate($this->user->id, 'Integration', $permissions)['key'];

        $this->withHeaders(['Authorization' => 'Bearer ' . $key]);
    }

    /** The grouped list and its summary hold exactly these titles. */
    private function assertListed(array $query, array $titles): void
    {
        $response = $this->getJson($this->listUrl($query))->assertOk()->assertJsonPath('summary.total_entries', count($titles));

        $this->assertEqualsCanonicalizing($titles, collect($response->json('entries'))->flatten(1)->pluck('title')->all());
        $this->assertEqualsCanonicalizing($titles, array_column($response->json('summary.recent'), 'title'));
    }
}

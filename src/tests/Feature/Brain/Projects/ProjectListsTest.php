<?php

namespace Tests\Feature\Brain\Projects;

use App\Models\BrainProject;
use App\Models\BrainProjectResource;
use App\Models\ContactList;
use App\Models\Subscriber;
use App\Models\User;
use App\Services\Brain\AgentOrchestrator;
use App\Services\Brain\Agents\CampaignAgent;
use App\Services\Brain\Agents\FunnelAgent;
use App\Services\Brain\Agents\ListAgent;
use App\Services\Brain\Projects\CurrentProject;
use App\Services\Brain\Projects\ProjectLists;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Brain\Projects\Concerns\WorksWithProjects;
use Tests\Feature\Concerns\ActivatesGold;
use Tests\TestCase;

/**
 * Every prompt that lists the account's lists shows the current project's first, with their
 * notes. An account without projects gets the text it always got.
 */
class ProjectListsTest extends TestCase
{
    use ActivatesGold;
    use RefreshDatabase;
    use WorksWithProjects;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        $this->activateGold();
        $this->user = $this->brainUser();
    }

    private function lists(): ProjectLists
    {
        return app(ProjectLists::class);
    }

    /** The lists as most sites read them today. */
    private function today(int $limit): Collection
    {
        return ContactList::where('user_id', $this->user->id)->withCount('subscribers')
            ->orderByDesc('subscribers_count')->limit($limit)->get();
    }

    /** @return list<string> */
    private function linesOf(Collection $arranged): array
    {
        return $arranged->map(fn (ContactList $list) => $list->name.$this->lists()->suffix($list))->values()->all();
    }

    /** @return array{0: BrainProject, 1: BrainProject} */
    private function threeLists(): array
    {
        [$gapli, $netsendo] = [$this->project('GAPLI'), $this->project('NetSendo')];
        $this->listIn($gapli, 'GAPLI VIP', 3, ['description' => 'Do not mix with NetSendo lists']);
        $this->listIn($netsendo, 'Old licence', 50);
        $this->listIn(null, 'Loose', 20);

        return [$gapli, $netsendo];
    }

    // ------------------------------------------------------------------
    // ProjectLists
    // ------------------------------------------------------------------

    public function test_the_projects_lists_come_first_with_their_notes_and_the_rest_is_labelled(): void
    {
        [$gapli] = $this->threeLists();

        $lines = CurrentProject::run($gapli, fn () => $this->linesOf($this->lists()->arrange($this->today(limit: 2), $this->user)));

        $this->assertSame([
            'GAPLI VIP [project: GAPLI] — note: Do not mix with NetSendo lists',
            'Old licence [project: NetSendo]',
            'Loose',
        ], $lines);
    }

    /** @return array{0: BrainProject} two of the three largest lists are GAPLI's */
    private function sixLists(): array
    {
        [$gapli, $netsendo] = [$this->project('GAPLI'), $this->project('NetSendo')];
        $this->listIn($gapli, 'Own large', 9);
        $this->listIn(null, 'Second', 8);
        $this->listIn($gapli, 'Own third', 7);
        $this->listIn($netsendo, 'Fourth', 6);
        $this->listIn(null, 'Deleted', 5)->delete();
        $this->listIn(null, 'Fifth', 4);
        $this->listIn($gapli, 'Own small', 1);
        $this->listIn(null, 'Sixth', 2);
        ContactList::create(['user_id' => User::factory()->create()->id, 'name' => 'Theirs', 'type' => 'email'])
            ->subscribers()->attach(Subscriber::factory()->count(6)->create()->pluck('id'), ['status' => 'active']);

        return [$gapli];
    }

    public function test_the_rest_of_the_account_keeps_the_sites_number(): void
    {
        [$gapli] = $this->sixLists();

        $arranged = CurrentProject::run($gapli, fn () => $this->lists()->arrange($this->today(limit: 3), $this->user));

        // The site read Own large, Second and Own third
        $this->assertSame(['Own large', 'Own third', 'Own small', 'Second', 'Fourth', 'Fifth'], $arranged->pluck('name')->all());
        $this->assertSame([9, 7, 1, 8, 6, 4], $arranged->pluck('subscribers_count')->map(fn ($count) => (int) $count)->all());
        $this->assertSame(' [project: NetSendo]', $this->lists()->suffix($arranged[4]));
        $this->assertSame('', $this->lists()->suffix($arranged[5]));
    }

    public function test_without_a_current_project_the_sites_number_is_not_made_up(): void
    {
        $this->sixLists();

        $lines = $this->linesOf($this->lists()->arrange($this->today(limit: 3), $this->user));

        $this->assertSame(['Own large [project: GAPLI]', 'Second', 'Own third [project: GAPLI]'], $lines);
    }

    public function test_a_site_that_read_every_list_gets_none_twice(): void
    {
        [$gapli] = $this->sixLists();

        $arranged = CurrentProject::run($gapli, fn () => $this->lists()->arrange($this->today(limit: 100), $this->user));

        $this->assertSame(
            ['Own large', 'Own third', 'Own small', 'Second', 'Fourth', 'Fifth', 'Sixth'],
            $arranged->pluck('name')->all(),
        );
    }

    public function test_without_a_current_project_the_order_stays_and_only_labels_are_added(): void
    {
        $this->threeLists();

        $lines = $this->linesOf($this->lists()->arrange($this->today(limit: 2), $this->user));

        $this->assertSame(['Old licence [project: NetSendo]', 'Loose'], $lines);
    }

    public function test_an_account_without_projects_gets_its_collection_back_untouched(): void
    {
        $this->threeLists();
        BrainProject::query()->delete();
        $lists = $this->today(limit: 2);

        DB::enableQueryLog();
        $arranged = $this->lists()->arrange($lists, $this->user);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertSame($lists, $arranged);
        $this->assertCount(1, $queries);
        $this->assertStringContainsString('brain_projects', $queries[0]['query']);
        $this->assertSame('', $this->lists()->suffix($lists->first()));
        $this->assertSame('', $this->lists()->moreLine());
    }

    public function test_a_project_with_more_than_sixty_lists_shows_sixty_and_says_how_many_are_left(): void
    {
        $big = $this->project('Big');
        foreach (range(1, 65) as $i) {
            $this->listIn($big, "L{$i}", $i);
        }

        $arranged = CurrentProject::run($big, fn () => $this->lists()->arrange(collect(), $this->user));

        $this->assertCount(60, $arranged);
        $this->assertSame(['L65', 'L64'], $arranged->take(2)->pluck('name')->all());
        $this->assertSame('L6', $arranged->last()->name);
        $this->assertSame(5, $this->lists()->leftOut());
        $this->assertSame('(+ 5 more lists of this project not shown)', $this->lists()->moreLine());

        // A site that reads every list shows the rest too, so nothing is left out
        $all = CurrentProject::run($big, fn () => $this->lists()->arrange($this->today(limit: 100), $this->user));

        $this->assertCount(65, $all);
        $this->assertCount(65, $all->pluck('id')->unique());
        $this->assertSame('', $this->lists()->moreLine());
    }

    public function test_the_note_is_one_line_without_brackets_and_at_most_200_characters(): void
    {
        $gapli = $this->project("GA [PLI]\nshop");
        $this->listIn($gapli, 'Lines', 3, ['description' => "Consent [2024]:\r\n\r\n  no   offers\tof NetSendo "]);
        $this->listIn($gapli, 'Long', 2, ['description' => str_repeat('ż', 250)]);
        $this->listIn($gapli, 'Blank', 1, ['description' => " \n "]);
        $this->listIn($gapli, 'None');

        $lines = CurrentProject::run($gapli, fn () => $this->linesOf($this->lists()->arrange($this->today(limit: 10), $this->user)));

        $this->assertSame([
            'Lines [project: GA (PLI) shop] — note: Consent (2024): no offers of NetSendo',
            'Long [project: GA (PLI) shop] — note: '.str_repeat('ż', 200),
            'Blank [project: GA (PLI) shop]',
            'None [project: GA (PLI) shop]',
        ], $lines);
    }

    public function test_a_list_of_an_archived_project_has_no_label(): void
    {
        [$gapli, $netsendo] = $this->threeLists();
        $netsendo->update(['archived_at' => now()]);

        $this->assertSame(
            ['Old licence', 'Loose', 'GAPLI VIP [project: GAPLI]'],
            $this->linesOf($this->lists()->arrange($this->today(limit: 10), $this->user)),
        );
    }

    public function test_work_of_an_archived_project_still_gets_its_lists_first(): void
    {
        [$gapli] = $this->threeLists();
        $gapli->update(['archived_at' => now()]);

        $lines = CurrentProject::run($gapli, fn () => $this->linesOf($this->lists()->arrange($this->today(limit: 2), $this->user)));

        $this->assertSame('GAPLI VIP [project: GAPLI] — note: Do not mix with NetSendo lists', $lines[0]);
        $this->assertCount(3, $lines);
    }

    public function test_neither_another_accounts_list_nor_a_deleted_one_appears(): void
    {
        $gapli = $this->project('GAPLI');
        $this->listIn($gapli, 'Kept', 1);
        $this->listIn($gapli, 'Deleted', 2)->delete();
        $foreign = ContactList::create(['user_id' => User::factory()->create()->id, 'name' => 'Theirs', 'type' => 'email']);
        BrainProjectResource::create([
            'brain_project_id' => $gapli->id, 'user_id' => $this->user->id,
            'resource_type' => 'list', 'resource_id' => $foreign->id,
        ]);

        $arranged = CurrentProject::run($gapli, fn () => $this->lists()->arrange($this->today(limit: 10), $this->user));

        $this->assertSame(['Kept'], $arranged->pluck('name')->all());
        $this->assertSame(0, $this->lists()->leftOut());
    }

    public function test_the_current_project_of_another_account_is_ignored(): void
    {
        $this->threeLists();
        $foreign = $this->foreignProject();

        $lines = CurrentProject::run($foreign, fn () => $this->linesOf($this->lists()->arrange($this->today(limit: 2), $this->user)));

        $this->assertSame(['Old licence [project: NetSendo]', 'Loose'], $lines);
    }

    public function test_a_second_call_starts_the_count_again_and_keeps_the_earlier_labels(): void
    {
        $big = $this->project('Big');
        foreach (range(1, 61) as $i) {
            $this->listIn($big, "L{$i}", $i, ['description' => 'Promise']);
        }
        $loose = $this->listIn(null, 'Loose');

        $first = CurrentProject::run($big, fn () => $this->lists()->arrange(collect(), $this->user));
        $this->assertSame(1, $this->lists()->leftOut());

        $this->lists()->arrange(collect([$loose]), $this->user);
        $this->assertSame(0, $this->lists()->leftOut());
        $this->assertSame(' [project: Big] — note: Promise', $this->lists()->suffix($first->first()));

        // Arranged again outside the project, a list loses its note
        $this->lists()->arrange($first, $this->user);
        $this->assertSame(' [project: Big]', $this->lists()->suffix($first->first()));
    }

    public function test_arranging_changes_no_attribute_of_a_model(): void
    {
        [$gapli] = $this->threeLists();

        $arranged = CurrentProject::run($gapli, fn () => $this->lists()->arrange($this->today(limit: 10), $this->user));

        foreach ($arranged as $list) {
            $this->assertFalse($list->isDirty());
        }
    }

    // ------------------------------------------------------------------
    // Accounts without projects: written against the code before this change
    // ------------------------------------------------------------------

    /** @return array<string, array{bool}> */
    public static function accountsWithoutActiveProjects(): array
    {
        return ['no projects' => [false], 'archived projects only' => [true]];
    }

    /** @return array{0: int, 1: int} the ids of the larger and the smaller list */
    private function plainLists(bool $archived): array
    {
        $project = $archived ? $this->project('Old', ['archived_at' => now()]) : null;
        $small = $this->listIn($project, 'Small', 1, ['description' => 'Never shown']);
        $big = $this->listIn($project, 'Big', 3, ['description' => 'Never shown']);
        $this->fakeModel([]);

        return [$big->id, $small->id];
    }

    #[DataProvider('accountsWithoutActiveProjects')]
    public function test_the_auto_context_is_unchanged_without_projects(bool $archived): void
    {
        [$big, $small] = $this->plainLists($archived);

        $context = app(AgentOrchestrator::class)->gatherAutoContext($this->user, 'list');

        $this->assertSame([
            ['id' => $big, 'name' => 'Big', 'subscribers_count' => 3],
            ['id' => $small, 'name' => 'Small', 'subscribers_count' => 1],
        ], $context['lists']);
        $this->assertSame(4, $context['total_subscribers']);
    }

    #[DataProvider('accountsWithoutActiveProjects')]
    public function test_the_cron_task_lines_are_unchanged_without_projects(bool $archived): void
    {
        [$big, $small] = $this->plainLists($archived);

        app(AgentOrchestrator::class)->executeCronTask(['agent' => 'funnel', 'title' => 'Welcome', 'action' => 'Welcome'], $this->user);

        $this->assertStringContainsString(
            "Available lists:\n  - Big (ID: {$big}, 3 subscribers)\n  - Small (ID: {$small}, 1 subscribers)\n---\n",
            $this->promptWith('Available lists:'),
        );
    }

    #[DataProvider('accountsWithoutActiveProjects')]
    public function test_the_campaign_question_is_unchanged_without_projects(bool $archived): void
    {
        $this->plainLists($archived);

        $question = app(CampaignAgent::class)->getInfoQuestions(['intent' => 'campaign'], $this->user);

        $this->assertStringContainsString("📋 **Your lists:**\n• Big (3)\n• Small (1)\n\n5. **When to send?**", $question);
    }

    #[DataProvider('accountsWithoutActiveProjects')]
    public function test_the_campaign_plan_prompt_is_unchanged_without_projects(bool $archived): void
    {
        [$big, $small] = $this->plainLists($archived);

        app(CampaignAgent::class)->plan(['intent' => 'Send a newsletter'], $this->user);

        $this->assertStringContainsString(
            "AVAILABLE MAILING LISTS:\n  - ID: {$big} | \"Big\" | 3 subscribers\n  - ID: {$small} | \"Small\" | 1 subscribers\n\n\nCRM CONTACTS: none",
            $this->prompts[0],
        );
    }

    #[DataProvider('accountsWithoutActiveProjects')]
    public function test_the_list_agent_prompts_are_unchanged_without_projects(bool $archived): void
    {
        [$big, $small] = $this->plainLists($archived);
        $lines = "- [{$big}] Big: 3 subscribers\n- [{$small}] Small: 1 subscribers\n\n";

        app(ListAgent::class)->plan(['intent' => 'Tidy the lists'], $this->user);
        app(ListAgent::class)->advise(['intent' => 'Tidy the lists'], $this->user);

        $this->assertStringContainsString("Current user lists:\n{$lines}", $this->prompts[0]);
        $this->assertStringContainsString("Current lists:\n{$lines}", $this->prompts[1]);
    }

    #[DataProvider('accountsWithoutActiveProjects')]
    public function test_the_funnel_prompt_is_unchanged_without_projects(bool $archived): void
    {
        [$big, $small] = $this->plainLists($archived);

        app(FunnelAgent::class)->plan(['intent' => 'Welcome funnel'], $this->user);

        $this->assertStringContainsString(
            "AVAILABLE MAILING LISTS:\n  - ID: {$big} | \"Big\" | 3 subscribers\n  - ID: {$small} | \"Small\" | 1 subscribers\n\n\n",
            $this->prompts[0],
        );
    }

    // ------------------------------------------------------------------
    // The same places in a project
    // ------------------------------------------------------------------

    /** @return array{0: BrainProject, 1: int, 2: int, 3: int} GAPLI and the ids of VIP, Old licence and Loose */
    private function promptLists(): array
    {
        [$gapli, $netsendo] = [$this->project('GAPLI'), $this->project('NetSendo')];
        $vip = $this->listIn($gapli, 'GAPLI VIP', 1, ['description' => 'Do not mix with NetSendo lists']);
        $old = $this->listIn($netsendo, 'Old licence', 3, ['description' => 'Never shown']);
        $loose = $this->listIn(null, 'Loose', 2);

        return [$gapli, $vip->id, $old->id, $loose->id];
    }

    public function test_the_cron_task_shows_the_projects_lists_first(): void
    {
        [$gapli, $vip, $old, $loose] = $this->promptLists();
        $this->fakeModel([]);

        CurrentProject::run($gapli, fn () => app(AgentOrchestrator::class)
            ->executeCronTask(['agent' => 'funnel', 'title' => 'Welcome', 'action' => 'Welcome'], $this->user));

        $this->assertStringContainsString(
            "Available lists:\n"
            ."  - GAPLI VIP (ID: {$vip}, 1 subscribers) [project: GAPLI] — note: Do not mix with NetSendo lists\n"
            ."  - Old licence (ID: {$old}, 3 subscribers) [project: NetSendo]\n"
            ."  - Loose (ID: {$loose}, 2 subscribers)\n",
            $this->promptWith('Available lists:'),
        );
    }

    public function test_the_campaign_question_shows_the_projects_lists_first_and_says_what_is_left_out(): void
    {
        $big = $this->project('Big');
        foreach (range(1, 62) as $i) {
            $this->listIn($big, "L{$i}", $i);
        }

        $question = CurrentProject::run($big, fn () => app(CampaignAgent::class)->getInfoQuestions(['intent' => 'campaign'], $this->user));

        $this->assertStringContainsString("📋 **Your lists:**\n• L62 (62) (project: Big)\n• L61 (61) (project: Big)\n", $question);
        $this->assertStringContainsString("• L3 (3) (project: Big)\n(+ 2 more lists of this project not shown)\n\n5.", $question);
    }

    public function test_the_campaign_question_speaks_the_owners_language_and_shows_no_note(): void
    {
        [$gapli] = $this->promptLists();
        app()->setLocale('pl');

        $question = CurrentProject::run($gapli, fn () => app(CampaignAgent::class)->getInfoQuestions(['intent' => 'campaign'], $this->user));

        $this->assertStringContainsString("• GAPLI VIP (1) (projekt: GAPLI)\n• Old licence (3) (projekt: NetSendo)\n• Loose (2)\n", $question);
        $this->assertStringNotContainsString('note:', $question);
        $this->assertStringNotContainsString('Do not mix', $question);
    }

    /** @return array<string, array{string, int, string}> */
    public static function moreLinesForTheOwner(): array
    {
        return [
            'en one' => ['en', 1, '(+ 1 more list of this project not shown)'],
            'en several' => ['en', 5, '(+ 5 more lists of this project not shown)'],
            'pl one' => ['pl', 1, '(+ 1 listy tego projektu nie pokazano)'],
            'pl few' => ['pl', 2, '(+ 2 list tego projektu nie pokazano)'],
            'pl many' => ['pl', 5, '(+ 5 list tego projektu nie pokazano)'],
            'de one' => ['de', 1, '(+ 1 weitere Liste dieses Projekts nicht angezeigt)'],
            'de several' => ['de', 2, '(+ 2 weitere Listen dieses Projekts nicht angezeigt)'],
            'es one' => ['es', 1, '(+ 1 lista más de este proyecto sin mostrar)'],
            'es several' => ['es', 2, '(+ 2 listas más de este proyecto sin mostrar)'],
        ];
    }

    #[DataProvider('moreLinesForTheOwner')]
    public function test_the_owner_is_told_what_is_left_out_in_their_language(string $locale, int $leftOut, string $line): void
    {
        $big = $this->project('Big');
        foreach (range(1, 60 + $leftOut) as $i) {
            $this->listIn($big, "L{$i}");
        }
        app()->setLocale($locale);

        CurrentProject::run($big, fn () => $this->lists()->arrange(collect(), $this->user));

        $this->assertSame($line, $this->lists()->ownerMoreLine());
        // The model's line stays as it is in every language
        $this->assertSame("(+ {$leftOut} more lists of this project not shown)", $this->lists()->moreLine());
    }

    public function test_every_agent_prompt_says_how_many_lists_are_left_out(): void
    {
        $big = $this->project('Big');
        foreach (range(1, 61) as $i) {
            $this->listIn($big, "L{$i}", $i);
        }
        $this->fakeModel([]);

        CurrentProject::run($big, function () {
            app(CampaignAgent::class)->plan(['intent' => 'Send a newsletter'], $this->user);
            app(ListAgent::class)->plan(['intent' => 'Tidy the lists'], $this->user);
            app(FunnelAgent::class)->plan(['intent' => 'Welcome funnel'], $this->user);
        });

        $this->assertCount(3, $this->prompts);
        foreach ($this->prompts as $prompt) {
            $this->assertMatchesRegularExpression('/L2\b[^\n]*\[project: Big\]\n\(\+ 1 more lists of this project not shown\)\n/', $prompt);
        }
    }

    /** @return array<string, array{string, string}> the agent and the line that precedes its lists */
    public static function agents(): array
    {
        return [
            'campaign' => ['campaign', 'AVAILABLE MAILING LISTS:'],
            'list' => ['list', 'Current user lists:'],
            'funnel' => ['funnel', 'AVAILABLE MAILING LISTS:'],
        ];
    }

    #[DataProvider('agents')]
    public function test_a_message_in_a_project_reaches_the_agent_with_the_projects_lists_first(string $agent, string $heading): void
    {
        [$gapli] = $this->promptLists();
        $this->fakeModel(['Classify the user\'s intent' => json_encode([
            'requires_agent' => true, 'agent' => $agent, 'task_type' => $agent, 'confidence' => 0.9,
            'intent' => 'Prepare it for the readers', 'parameters' => ['topic' => 'news'],
        ])]);
        $conversation = $this->conversation(['brain_project_id' => $gapli->id]);

        app(AgentOrchestrator::class)->processMessage('Prepare it for the readers', $this->user, 'web', $conversation->id);

        $prompt = $this->promptWith($heading);
        $this->assertNotNull($prompt);
        $lists = substr($prompt, strpos($prompt, $heading));
        $this->assertStringContainsString('[project: GAPLI] — note: Do not mix with NetSendo lists', $lists);
        $this->assertStringContainsString('[project: NetSendo]', $lists);
        $this->assertLessThan(strpos($lists, 'Old licence'), strpos($lists, 'GAPLI VIP'));
    }
}

<?php

namespace Tests\Feature\Brain\Projects;

use App\Models\AiActionPlan;
use App\Models\AiBrainActivityLog;
use App\Models\AiBrainSettings;
use App\Models\AiCampaignCalendar;
use App\Models\AiExecutionLog;
use App\Models\AiGoal;
use App\Models\AiIntegration;
use App\Models\AiPendingApproval;
use App\Models\AiPerformanceSnapshot;
use App\Models\ApiKey;
use App\Models\BrainProject;
use App\Models\ContactList;
use App\Models\CrmContact;
use App\Models\CrmDeal;
use App\Models\CrmPipeline;
use App\Models\CrmStage;
use App\Models\Message;
use App\Models\Subscriber;
use App\Models\User;
use App\Services\Brain\AgentOrchestrator;
use App\Services\Brain\GoalOutcomeService;
use App\Services\Brain\ModeController;
use App\Services\Brain\PerformanceTracker;
use App\Services\Brain\Projects\CurrentProject;
use App\Services\Brain\Projects\ProjectLists;
use App\Services\Brain\Projects\ProjectResources;
use App\Services\Brain\Projects\ProjectRuns;
use App\Services\Brain\SituationAnalyzer;
use App\Services\Brain\Skills\MarketingSalesSkill;
use App\Services\Brain\TaskScorer;
use App\Services\Brain\WeeklyDigestService;
use Closure;
use Error;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Feature\Brain\Projects\Concerns\WorksWithProjects;
use Tests\Feature\Concerns\ActivatesGold;
use Tests\TestCase;
use Throwable;

/** One cycle of Brain's background work: a general run and one for each project that works by itself. */
class BackgroundRunsTest extends TestCase
{
    use ActivatesGold;
    use RefreshDatabase;
    use WorksWithProjects;

    /** Phrases by which the fake model knows what it is asked. */
    private const ANALYSIS = 'You are an expert marketing strategist and CRM advisor';

    private const PLAN = 'You are an email marketing expert';

    private const CALENDAR = "planning the upcoming week's email campaigns";

    private const DECOMPOSITION = 'Decompose this goal into sequential plans';

    private const DIGEST = 'preparing a weekly performance digest';

    private User $user;

    /** @var list<array> what was sent to the fake Telegram, in order */
    private array $telegram = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->activateGold();
        // A Monday, so an entry planned today and one of this week are never in two weeks
        $this->travelTo('2026-12-28 10:00:00');

        $this->user = $this->brainUser();
        $this->user->update(['name' => 'Owner', 'timezone' => 'Europe/Warsaw']);
        $settings = AiBrainSettings::getForUser($this->user->id);
        $settings->update([
            'cron_enabled' => true, 'cron_interval_minutes' => 60, 'telegram_chat_id' => '1001',
            'telegram_linked_at' => now(), 'telegram_bot_token' => '123456:TEST-TOKEN',
        ]);
        $settings->setWorkMode('semi_auto');

        Http::fake(['api.telegram.org/*' => function (Request $request) {
            $this->telegram[] = $request->data();

            return Http::response(['ok' => true, 'result' => ['message_id' => count($this->telegram)]]);
        }]);
        $this->fakeModel([]);
    }

    private function runCron(): void
    {
        $this->artisan('brain:run-cron')->assertSuccessful();
    }

    /** @param  array<string, mixed>  $task  what differs from an ordinary task of the campaign agent */
    private function analysisWithOneTask(array $task = []): string
    {
        return json_encode(['summary' => 'All quiet.', 'priorities' => [[
            'title' => 'Write to the readers', 'agent' => 'campaign', 'action' => 'Send the news to all readers',
            'priority' => 'medium', 'reasoning' => 'Nobody wrote for a week', ...$task,
        ]]]);
    }

    /** A plan that only picks an audience: it runs to its end and sends nothing. */
    private function campaignPlan(array $audience = []): string
    {
        return json_encode(['title' => 'News of the week', 'description' => 'A short newsletter', 'steps' => [
            ['action_type' => 'select_audience', 'title' => 'Pick the readers', 'config' => (object) $audience],
        ]]);
    }

    private function decomposition(): string
    {
        return json_encode(['plans' => [
            ['order' => 1, 'agent' => 'campaign', 'intent' => 'Invite readers', 'title' => 'Invite', 'depends_on' => null, 'description' => 'Invite them'],
            ['order' => 2, 'agent' => 'campaign', 'intent' => 'Thank readers', 'title' => 'Thank', 'depends_on' => 1, 'description' => 'Thank them'],
        ]]);
    }

    /** @param  array<string, string|Closure>  $replies  instead of the usual ones */
    private function fakeBackgroundModel(array $replies = []): void
    {
        $this->fakeModel([...[
            self::ANALYSIS => $this->analysisWithOneTask(),
            self::PLAN => $this->campaignPlan(),
            self::DECOMPOSITION => $this->decomposition(),
            self::DIGEST => 'A calm week.',
            self::CALENDAR => 'nothing to plan',
        ], ...$replies]);
    }

    private function dueEntry(?BrainProject $project, string $topic = 'Planned', array $attributes = []): AiCampaignCalendar
    {
        return AiCampaignCalendar::create([
            'user_id' => $this->user->id, 'week_start' => now()->startOfWeek(), 'planned_date' => now(),
            'campaign_type' => 'newsletter', 'topic' => $topic, 'target_audience' => 'Readers', 'description' => 'News',
            'status' => 'draft', 'brain_project_id' => $project?->id, ...$attributes,
        ]);
    }

    /** All that a cycle asked, sent and stored, with the ids of the rows taken out. */
    private function whatTheCycleDid(): string
    {
        $rows = fn (string $model, array $columns) => $model::where('user_id', $this->user->id)->orderBy('id')->get()
            // MySQL gives the keys of a JSON column back in its own order
            ->map(fn ($row) => json_encode(Arr::sortRecursive($row->only([...$columns, 'brain_project_id'])), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES))
            ->implode("\n");

        $text = collect([
            'MODEL CALLS' => collect($this->prompts)->map(fn (string $prompt) => match (true) {
                str_contains($prompt, self::ANALYSIS), str_contains($prompt, self::DIGEST) => $prompt,
                // The text of the other prompts is tested with their agents
                default => str($prompt)->after("\n\n")->before("\n")->toString(),
            })->implode("\n=====\n"),
            'TELEGRAM' => collect($this->telegram)->map(fn (array $sent) => $sent['text']."\n".($sent['reply_markup'] ?? ''))->implode("\n=====\n"),
            'ACTIVITY' => $rows(AiBrainActivityLog::class, ['event_type', 'agent_name', 'status', 'metadata']),
            'PLANS' => $rows(AiActionPlan::class, ['agent_type', 'title', 'intent', 'status', 'work_mode']),
            'APPROVALS' => $rows(AiPendingApproval::class, ['channel', 'status', 'summary']),
            'GOALS' => $rows(AiGoal::class, ['title', 'status', 'priority', 'progress_percent', 'context']),
            'CALENDAR' => $rows(AiCampaignCalendar::class, ['topic', 'status']),
            'SETTINGS' => $rows(AiBrainSettings::class, ['last_cron_run_at', 'last_activity_at']),
        ])->map(fn (string $part, string $title) => "##### {$title}\n{$part}")->implode("\n\n")."\n";

        return preg_replace(
            ['/((?:approve|reject)(?:_goal)?:)\d+/', '/("[a-z_]*ids?"\s*:\s*\[?\s*)\d+/', '/("duration_ms"\s*:\s*)\d+/', '/pending_\d+/'],
            ['$1#', '$1#', '$1#', 'pending_#'],
            $text,
        );
    }

    public static function cyclesWithoutProjects(): array
    {
        return ['approval' => ['approval'], 'automatic' => ['automatic'], 'goal' => ['goal'], 'quiet' => ['quiet']];
    }

    #[DataProvider('cyclesWithoutProjects')]
    public function test_a_cycle_of_an_account_without_projects_is_as_it_was(string $cycle): void
    {
        // The files were written by the code from before the runs
        if ($cycle !== 'quiet') {
            $list = $this->listIn(null, 'Newsletter', 20);
            $this->fakeBackgroundModel([
                self::ANALYSIS => $this->analysisWithOneTask(['priority' => 'high', 'target_list_ids' => [$list->id, 999999]]),
                self::CALENDAR => json_encode([['planned_day' => 2, 'campaign_type' => 'newsletter', 'topic' => 'Next week', 'description' => 'More', 'target_audience' => 'All']]),
            ]);
            foreach (range(1, 4) as $i) {
                $this->dueEntry(null, "Planned {$i}");
            }
        } else {
            AiBrainSettings::getForUser($this->user->id)->update(['preferred_integration_id' => null]);
            AiIntegration::query()->delete();
        }
        if ($cycle !== 'approval') {
            AiBrainSettings::getForUser($this->user->id)->setWorkMode('autonomous');
        }
        if ($cycle === 'goal') {
            AiBrainSettings::getForUser($this->user->id)->setWorkMode('semi_auto');
            AiGoal::create([...$this->goalFields(), 'status' => 'active']);
        }

        $this->runCron();

        $this->assertStringEqualsFile(base_path("tests/Fixtures/brain-cycles/{$cycle}.txt"), $this->whatTheCycleDid());
        $this->assertStringEqualsFile(base_path("tests/Fixtures/brain-cycles/prompts/{$cycle}.txt"), $this->everyPrompt());
    }

    /** The whole text of every model call, without the ids of the rows and the types drawn at random. */
    private function everyPrompt(): string
    {
        return preg_replace(
            ['/((?:\bID|ids?")\W{1,4})\d+/', '/(?:^- \w+: \d+ send\(s\) \(untested — exploration slot\)\n)+/m'],
            ['$1#', "- (types drawn at random)\n"],
            implode("\n=====\n", $this->prompts),
        );
    }

    /** The analysis prompt of a run: of the project, or of general work. */
    private function promptOfRun(?BrainProject $project): ?string
    {
        return collect($this->prompts)
            ->filter(fn (string $prompt) => str_contains($prompt, self::ANALYSIS))
            ->first(fn (string $prompt) => $project
                ? str_contains($prompt, "--- PROJECT: {$project->name} ---")
                : ! str_contains($prompt, '--- PROJECT: '));
    }

    /** @return list<string> the texts sent to Telegram that contain the phrase */
    private function sentWith(string $phrase): array
    {
        return array_values(array_filter(array_column($this->telegram, 'text'), fn (string $text) => str_contains($text, $phrase)));
    }

    private function settings(): AiBrainSettings
    {
        return AiBrainSettings::getForUser($this->user->id)->fresh();
    }

    private function goal(?BrainProject $project, string $title = 'Grow the newsletter', array $attributes = []): AiGoal
    {
        return AiGoal::create([...$this->goalFields(), 'title' => $title, 'brain_project_id' => $project?->id, 'status' => 'active', ...$attributes]);
    }

    /** A campaign of Brain old enough to be reviewed. */
    private function completedCampaign(?BrainProject $project): void
    {
        $name = $project?->name ?? 'none';
        $message = Message::factory()->create(['user_id' => $this->user->id, 'subject' => $name, 'status' => 'sent', 'sent_count' => 10]);
        $this->planIn($project, 'campaign', [['create_message', ['message_id' => $message->id]]])
            ->update(['status' => 'completed', 'completed_at' => now()->subHours(30), 'title' => "Campaign of {$name}"]);
    }

    /** @return list<?int> the projects of the user's rows, in the order they were written */
    private function projectsOf(string $model): array
    {
        return $model::where('user_id', $this->user->id)->orderBy('id')->pluck('brain_project_id')->all();
    }

    // --- Which runs a cycle has ---

    public function test_an_account_without_projects_makes_one_run_as_before(): void
    {
        BrainProject::query()->delete();
        $this->assertSame([['project' => null, 'initiative' => true]], app(ProjectRuns::class)->for($this->user, AiBrainSettings::getForUser($this->user->id)));
    }

    public static function switches(): array
    {
        return [
            'general on, one project on' => [true, true, false],
            'general on, both on' => [true, true, true],
            'general on, none on' => [true, false, false],
            'general off, one project on' => [false, true, false],
            'general off, both on' => [false, true, true],
            'general off, none on' => [false, false, false],
        ];
    }

    #[DataProvider('switches')]
    public function test_the_switches_decide_who_runs_and_who_looks_after_what(bool $general, bool $first, bool $second): void
    {
        $settings = $this->settings();
        $settings->update(['general_work_enabled' => $general]);
        $a = $this->project('A', ['autonomous' => $first, 'sort_order' => 1]);
        $b = $this->project('B', ['autonomous' => $second, 'sort_order' => 2]);
        $this->project('Old', ['autonomous' => true, 'archived_at' => now()]);
        $this->foreignProject()->update(['autonomous' => true]);

        $runs = app(ProjectRuns::class);
        $own = array_values(array_filter([$first ? $a->id : null, $second ? $b->id : null]));
        $others = array_values(array_diff([$a->id, $b->id], $own));

        $this->assertSame(
            [[null, $general], ...array_map(fn (int $id) => [$id, true], $own)],
            array_map(fn (array $run) => [$run['project']?->id, $run['initiative']], $runs->for($this->user, $settings)),
        );
        $this->assertSame([null, ...$others], $runs->looksAfter($this->user, null));
        $this->assertSame([$a->id], $runs->looksAfter($this->user, $a));
    }

    public function test_only_archived_projects_are_no_projects(): void
    {
        $this->project('Old', ['autonomous' => true, 'archived_at' => now()]);
        $runs = app(ProjectRuns::class);

        $this->assertSame([['project' => null, 'initiative' => true]], $runs->for($this->user, $this->settings()));
        $this->assertSame([null], $runs->looksAfter($this->user, null));
    }

    // --- A project's own run ---

    public function test_a_project_that_works_by_itself_gets_its_own_run_and_its_rows_carry_it(): void
    {
        $gapli = $this->project('GAPLI', ['autonomous' => true]);
        $this->listIn($gapli, 'GAPLI — Newsletter', 5);
        $this->fakeBackgroundModel();

        $this->runCron();

        $this->assertSame([null, $gapli->id], AiBrainActivityLog::where('user_id', $this->user->id)->pluck('brain_project_id')->unique()->sort()->values()->all());
        $this->assertEqualsCanonicalizing([null, $gapli->id], AiActionPlan::where('user_id', $this->user->id)->pluck('brain_project_id')->all());
        $this->assertEqualsCanonicalizing([null, $gapli->id], AiPendingApproval::where('user_id', $this->user->id)->pluck('brain_project_id')->all());
        $this->assertStringContainsString('--- PROJECT: GAPLI ---', $this->promptOfRun($gapli));
        $this->assertStringContainsString('GAPLI — Newsletter', $this->promptOfRun($gapli));
    }

    public function test_the_analysis_of_a_project_asks_for_lists_out_of_its_own(): void
    {
        $gapli = $this->project('GAPLI', ['autonomous' => true, 'rules' => 'Never promise a date']);
        $list = $this->listIn($gapli, 'Buyers', 2, ['description' => 'Agreed to one mail a month']);
        $loose = $this->listIn(null, 'Loose', 3);
        $this->fakeBackgroundModel();

        $this->runCron();

        $prompt = $this->promptOfRun($gapli);
        $this->assertStringContainsString('Never promise a date', $prompt);
        $this->assertStringContainsString("  - Buyers (ID: {$list->id}, 2 subscribers) [project: GAPLI] — note: Agreed to one mail a month\n", $prompt);
        $this->assertStringContainsString("\"target_list_ids\": [{$list->id}]", $prompt);
        $this->assertStringNotContainsString("(ID: {$loose->id},", $prompt);
    }

    public function test_the_analysis_of_a_project_shows_no_more_lists_than_other_prompts(): void
    {
        $gapli = $this->project('GAPLI', ['autonomous' => true]);
        foreach (range(1, 62) as $i) {
            $lists[] = ContactList::create(['user_id' => $this->user->id, 'name' => "List {$i}", 'type' => 'email'])->id;
        }
        app(ProjectResources::class)->sync($gapli, 'list', $lists);
        $this->fakeBackgroundModel();

        $this->runCron();

        $this->assertSame(60, substr_count($this->promptOfRun($gapli), '[project: GAPLI]'));
        $this->assertStringContainsString('(+ 2 more lists of this project not shown)', $this->promptOfRun($gapli));
    }

    public function test_a_project_without_lists_is_asked_for_none(): void
    {
        $gapli = $this->project('GAPLI', ['autonomous' => true]);
        $this->fakeBackgroundModel();

        $this->runCron();

        $this->assertStringContainsString('"target_list_ids": []', $this->promptOfRun($gapli));
    }

    public function test_only_lists_of_the_user_are_kept_from_the_answer(): void
    {
        $gapli = $this->project('GAPLI', ['autonomous' => true]);
        $own = $this->listIn($gapli, 'Buyers', 1);
        $loose = $this->listIn(null, 'Loose', 1);
        $foreign = ContactList::create(['user_id' => User::factory()->create()->id, 'name' => 'Foreign', 'type' => 'email']);
        $this->fakeBackgroundModel([self::ANALYSIS => $this->analysisWithOneTask([
            // The id of a list of no project stays: a project steers and never forbids
            'target_list_ids' => [$own->id, (string) $loose->id, $foreign->id, 999999, 'all', null, [$own->id]],
        ])]);

        $report = CurrentProject::run($gapli, fn () => app(SituationAnalyzer::class)->analyze($this->user), background: true);

        $this->assertSame([$own->id, $loose->id], $report['priorities'][0]['target_list_ids']);
    }

    public function test_an_answer_without_a_list_of_ids_is_no_error(): void
    {
        $gapli = $this->project('GAPLI');
        $this->fakeBackgroundModel([self::ANALYSIS => $this->analysisWithOneTask(['target_list_ids' => 'all'])]);

        $report = CurrentProject::run($gapli, fn () => app(SituationAnalyzer::class)->analyze($this->user));

        $this->assertSame([], $report['priorities'][0]['target_list_ids']);
    }

    public function test_general_work_chooses_from_the_lists_it_may_take(): void
    {
        $gapli = $this->project('GAPLI', ['autonomous' => true]);
        $shop = $this->project('Shop');
        $taken = $this->listIn($gapli, 'GAPLI buyers', 9);
        $loose = $this->listIn(null, 'Loose', 5, ['description' => 'One mail a month']);
        $ofShop = $this->listIn($shop, 'Shop buyers', 3, ['description' => 'Only sales']);
        $this->fakeBackgroundModel([self::ANALYSIS => $this->analysisWithOneTask([
            'target_list_ids' => [$taken->id, $ofShop->id, $loose->id, 999999],
        ])]);

        $report = CurrentProject::run(null, fn () => app(SituationAnalyzer::class)->analyze($this->user), background: true);

        $prompt = $this->promptOfRun(null);
        $this->assertStringContainsString(
            "\n\nCONTACT LISTS THIS WORK MAY USE:\n"
            ."  - Loose (ID: {$loose->id}, 5 subscribers) — note: One mail a month\n"
            ."  - Shop buyers (ID: {$ofShop->id}, 3 subscribers) [project: Shop] — note: Only sales\n\nCURRENT CONTEXT:\n",
            $prompt,
        );
        $this->assertStringContainsString('11. In target_list_ids use only ids from CONTACT LISTS THIS WORK MAY USE;', $prompt);
        $this->assertStringContainsString("\"target_list_ids\": [{$loose->id}, {$ofShop->id}]", $prompt);
        $this->assertStringNotContainsString('GAPLI buyers', $prompt);
        $this->assertSame([$ofShop->id, $loose->id], $report['priorities'][0]['target_list_ids']);
    }

    public function test_general_work_is_shown_no_more_lists_than_a_project(): void
    {
        $this->project('Shop');
        foreach (range(1, 62) as $i) {
            ContactList::create(['user_id' => $this->user->id, 'name' => "List {$i}", 'type' => 'email']);
        }
        $this->fakeBackgroundModel();

        $this->runCron();

        $this->assertSame(60, substr_count($this->promptOfRun(null), '  - List '));
        $this->assertStringContainsString('(+ 2 more lists not shown)', $this->promptOfRun(null));
    }

    public function test_an_analysis_asked_for_in_the_chat_is_not_narrowed(): void
    {
        $gapli = $this->project('GAPLI', ['autonomous' => true]);
        $list = $this->listIn($gapli, 'GAPLI buyers', 9);
        $this->fakeBackgroundModel([self::ANALYSIS => $this->analysisWithOneTask(['target_list_ids' => [$list->id]])]);

        $report = app(SituationAnalyzer::class)->analyze($this->user);

        $this->assertStringNotContainsString('CONTACT LISTS', $this->promptOfRun(null));
        $this->assertSame([$list->id], $report['priorities'][0]['target_list_ids']);
    }

    public function test_a_run_is_told_of_the_last_analysis_of_its_own(): void
    {
        $gapli = $this->project('GAPLI', ['autonomous' => true]);
        $this->fakeBackgroundModel([self::ANALYSIS => fn () => json_encode([
            'summary' => str_contains(end($this->prompts), '--- PROJECT: GAPLI ---') ? 'Gapli is quiet.' : 'The account is quiet.',
            'priorities' => [],
        ])]);

        $this->runCron();
        $this->prompts = [];
        $this->travel(2)->hours();
        $this->runCron();

        $this->assertStringContainsString("changed):\nSummary: Gapli is quiet.", $this->promptOfRun($gapli));
        $this->assertStringContainsString("changed):\nSummary: The account is quiet.", $this->promptOfRun(null));
    }

    public function test_the_plan_for_approval_reads_the_lists_of_the_project_first(): void
    {
        $gapli = $this->project('GAPLI', ['autonomous' => true]);
        $this->listIn(null, 'Loose', 9);
        $list = $this->listIn($gapli, 'Buyers', 2, ['description' => 'One mail a month']);
        $this->fakeBackgroundModel();

        $this->runCron();

        $plans = array_values(array_filter($this->prompts, fn (string $prompt) => str_contains($prompt, self::PLAN)));
        $this->assertCount(2, $plans);
        $this->assertStringNotContainsString('--- PROJECT: ', $plans[0]);
        $this->assertStringContainsString('--- PROJECT: GAPLI ---', $plans[1]);
        $this->assertStringContainsString("AVAILABLE MAILING LISTS:\n  - ID: {$list->id} | \"Buyers\" | 2 subscribers [project: GAPLI] — note: One mail a month\n", $plans[1]);
    }

    public function test_full_automatic_asks_about_nothing_in_a_project(): void
    {
        $gapli = $this->project('GAPLI', ['autonomous' => true]);
        $this->listIn($gapli, 'Buyers', 2);
        $this->settings()->setWorkMode('autonomous');
        $this->fakeBackgroundModel([self::ANALYSIS => $this->analysisWithOneTask(['priority' => 'high'])]);

        $this->runCron();

        $this->assertSame(0, AiPendingApproval::count());
        $this->assertSame([], array_filter($this->telegram, fn (array $sent) => isset($sent['reply_markup'])));
        $this->assertEqualsCanonicalizing([null, $gapli->id], $this->projectsOf(AiGoal::class));
        $this->assertSame(['completed'], AiActionPlan::where('brain_project_id', $gapli->id)->pluck('status')->unique()->all());
    }

    // --- General work ---

    public function test_the_owners_goal_in_a_switched_off_project_is_continued_in_that_project(): void
    {
        $netsendo = $this->project('NetSendo');
        $goal = $this->goal($netsendo);
        $this->fakeBackgroundModel();

        $this->runCron();

        $this->assertSame([$netsendo->id], AiActionPlan::where('ai_goal_id', $goal->id)->pluck('brain_project_id')->unique()->all());
        $this->assertStringContainsString('--- PROJECT: NetSendo ---', $this->promptWith(self::DECOMPOSITION));
        // The project itself is left alone
        $this->assertNull($this->promptOfRun($netsendo));
    }

    public static function accountsWithoutActiveProjects(): array
    {
        return ['no project at all' => [false], 'only an archived one' => [true]];
    }

    /** Without an active project the panel has no switch to bring general work back with. */
    #[DataProvider('accountsWithoutActiveProjects')]
    public function test_the_switch_of_general_work_counts_only_beside_an_active_project(bool $archived): void
    {
        $settings = $this->settings();
        $settings->update(['general_work_enabled' => false]);
        if ($archived) {
            $this->project('Old', ['autonomous' => true, 'archived_at' => now()]);
        }
        $this->fakeBackgroundModel();

        $this->assertSame([['project' => null, 'initiative' => true]], app(ProjectRuns::class)->for($this->user, $settings));
        $this->runCron();

        $this->assertNotNull($this->promptWith(self::ANALYSIS));
        $this->assertNotNull($this->promptWith(self::CALENDAR));
        $this->assertCount(1, $this->sentWith('CRON Report'));
    }

    public function test_with_general_work_off_only_the_owners_goals_move(): void
    {
        $this->settings()->update(['general_work_enabled' => false]);
        $this->project('Shop');
        $this->listIn(null, 'Newsletter', 20);
        $goal = $this->goal(null);
        $entry = $this->dueEntry(null);
        $this->fakeBackgroundModel();

        $this->runCron();

        $this->assertNull($this->promptWith(self::ANALYSIS));
        $this->assertNull($this->promptWith(self::CALENDAR));
        $this->assertSame([$goal->id], AiActionPlan::where('user_id', $this->user->id)->pluck('ai_goal_id')->all());
        $this->assertSame('pending_approval', $entry->fresh()->status);
        $this->assertSame([$goal->id], AiGoal::pluck('id')->all());
        $this->assertNotNull($this->settings()->last_cron_run_at);

        // The report has the goals and the calendar, and says nothing of tasks nobody looked for
        $this->assertSame(
            ["🧠 *Brain CRON Report*\n\n🎯 *1 goals continued*\n  ▶️ Grow the newsletter (0%)\n\n📅 *Campaign calendar*\n  📩 Planned — handed over for approval\n\n⏰ Next run: ~11:00"],
            $this->sentWith('CRON Report'),
        );
    }

    public function test_with_general_work_off_the_books_are_kept(): void
    {
        $this->settings()->update(['general_work_enabled' => false]);
        $shop = $this->project('Shop');
        $this->listIn(null, 'Newsletter', 20);
        $this->listIn($shop, 'Shop readers', 5);
        foreach ([null, $shop] as $project) {
            $name = $project?->name ?? 'none';
            $this->goal($project, "Goal of {$name}", ['target_metric' => 'subscribers', 'target_value' => 100]);
            $this->completedCampaign($project);
        }
        $this->fakeBackgroundModel([self::ANALYSIS => $this->analysisWithOneTask(['priority' => 'high'])]);

        $this->runCron();

        $this->assertSame([null, $shop->id], AiBrainActivityLog::where('event_type', 'goal_metric_evaluated')->orderBy('id')->pluck('brain_project_id')->all());
        $this->assertSame([25.0, 5.0], AiGoal::orderBy('id')->get()->map(fn (AiGoal $goal) => (float) $goal->baseline_value)->all());
        $this->assertSame(
            ['Campaign of none' => null, 'Campaign of Shop' => $shop->id],
            AiPerformanceSnapshot::orderBy('id')->pluck('brain_project_id', 'campaign_title')->all(),
        );
        $this->assertStringContainsString('Campaign of Shop', $this->sentWith('CRON Report')[0]);

        // One question to the model for each campaign, and none that would be initiative
        $this->assertCount(2, array_filter($this->prompts, fn (string $prompt) => str_contains($prompt, 'You are a marketing performance analyst')));
        $this->assertNull($this->promptWith(self::ANALYSIS));
        $this->assertNull($this->promptWith(self::CALENDAR));
        $this->assertSame(0, AiPendingApproval::whereNull('ai_action_plan_id')->count());
        $this->assertSame(2, AiGoal::count());
        $this->assertSame(0, AiActionPlan::where('status', '!=', 'completed')->whereNull('ai_goal_id')->count());
    }

    public function test_goals_and_entries_of_an_archived_project_stand_still(): void
    {
        $old = $this->project('Old', ['archived_at' => now()]);
        $goal = $this->goal($old);
        $entry = $this->dueEntry($old);
        $this->fakeBackgroundModel();

        $this->runCron();

        $this->assertFalse(AiActionPlan::where('ai_goal_id', $goal->id)->exists());
        $this->assertSame('draft', $entry->fresh()->status);
    }

    public function test_general_work_leaves_the_lists_of_self_working_projects_alone(): void
    {
        $gapli = $this->project('GAPLI', ['autonomous' => true]);
        $big = $this->listIn($gapli, 'GAPLI big', 90);
        $loose = $this->listIn(null, 'Loose', 10);

        $picked = CurrentProject::run(null, fn () => app(ProjectLists::class)->defaults($this->user, 3), background: true);
        $this->assertSame([$loose->id], $picked->pluck('id')->all());

        // Also when the command picks
        $this->settings()->setWorkMode('autonomous');
        $this->fakeBackgroundModel();
        $this->runCron();

        $audience = fn (?BrainProject $project) => AiActionPlan::where('user_id', $this->user->id)->inProject($project?->id)->with('steps')->get()
            ->map(fn (AiActionPlan $plan) => $plan->steps->first()->result['selected_lists'] ?? null)->unique()->values()->all();
        $this->assertSame([[$loose->id]], $audience(null));
        $this->assertSame([[$big->id]], $audience($gapli));
    }

    /** The approval mode: the plan is made in the background and runs hours later, from a job. */
    public function test_an_approved_plan_of_general_work_still_leaves_those_lists_alone(): void
    {
        $gapli = $this->project('GAPLI', ['autonomous' => true]);
        $this->listIn($gapli, 'GAPLI big', 90);
        $loose = $this->listIn(null, 'Loose', 10);
        $this->fakeBackgroundModel();
        $this->runCron();
        $plan = AiActionPlan::whereNull('brain_project_id')->orderBy('id')->firstOrFail();
        $this->assertSame('pending_approval', $plan->status);

        $this->actingAs($this->user)
            ->postJson(route('brain.api.plans.approve', $plan->id), ['approved' => true])->assertOk();

        $this->assertSame('completed', $plan->fresh()->status);
        $this->assertSame([$loose->id], $plan->steps()->first()->result['selected_lists']);
        $this->assertFalse(CurrentProject::inBackground());
    }

    public function test_a_plan_asked_for_in_the_chat_may_take_any_list(): void
    {
        $gapli = $this->project('GAPLI', ['autonomous' => true]);
        $big = $this->listIn($gapli, 'GAPLI big', 90);
        $plan = $this->planIn(null, 'campaign', [['select_audience', []]]);

        app(AgentOrchestrator::class)->executePlan($plan, $this->user);

        $this->assertContains($big->id, $plan->steps()->first()->result['selected_lists']);
    }

    public function test_that_a_plan_is_background_work_is_kept_only_with_projects_and_never_shown(): void
    {
        $this->listIn(null, 'Loose', 10);
        $this->fakeBackgroundModel();
        $this->runCron();
        $this->assertSame([['steps']], AiActionPlan::all()->map(fn (AiActionPlan $plan) => array_keys($plan->plan_data))->unique()->values()->all());

        $this->project('Shop');
        $this->travel(2)->hours();
        $this->runCron();
        $plan = AiActionPlan::latest('id')->first();
        $this->assertTrue($plan->madeInBackground());

        $key = ApiKey::generate($this->user->id, 'Reader', ['brain:read'])['key'];
        foreach ([
            $this->withToken($key)->getJson("/api/v1/brain/plans/{$plan->id}")->assertOk()->json(),
            $this->withToken($key)->getJson('/api/v1/brain/plans')->assertOk()->json('data.0'),
            $this->actingAs($this->user)->getJson(route('brain.api.plans.index'))->assertOk()->json('data.0'),
        ] as $shown) {
            $this->assertSame($plan->id, $shown['id']);
            $this->assertSame(['steps'], array_keys($shown['plan_data']));
        }
        $this->assertStringNotContainsString('background', json_encode(AgentOrchestrator::planCard($plan)));
        // Showing it does not take it away
        $this->assertTrue($plan->fresh()->madeInBackground());
    }

    // --- Limits of one cycle ---

    public function test_the_limits_of_a_cycle_are_those_of_one_run(): void
    {
        $gapli = $this->project('GAPLI', ['autonomous' => true]);
        $this->settings()->update(['cron_max_tasks' => 1]);
        foreach ([null, $gapli] as $project) {
            $this->listIn($project, 'List of '.($project?->name ?? 'none'), 5);
            foreach (range(1, 3) as $i) {
                $this->goal($project, "Goal {$i}");
            }
        }
        $task = fn (string $title) => ['title' => $title, 'agent' => 'campaign', 'action' => $title, 'priority' => 'urgent'];
        $this->fakeBackgroundModel([self::ANALYSIS => json_encode(['summary' => 'Busy.', 'priorities' => [$task('First'), $task('Second')]])]);

        $this->runCron();

        foreach ([null, $gapli->id] as $id) {
            $this->assertSame(2, AiActionPlan::inProject($id)->whereNotNull('ai_goal_id')->count());
            $this->assertSame(1, AiActionPlan::inProject($id)->whereNull('ai_goal_id')->count());
        }
    }

    public function test_each_run_has_its_own_three_places_in_the_calendar(): void
    {
        $gapli = $this->project('GAPLI', ['autonomous' => true]);
        $shop = $this->project('Shop');
        // The earliest entries are GAPLI's, whose week is full
        foreach (range(1, 5) as $i) {
            $this->dueEntry($gapli, "Sent {$i}", ['status' => 'completed']);
        }
        foreach (range(1, 4) as $i) {
            $held[] = $this->dueEntry($gapli, "Held {$i}", ['planned_date' => now()->subDays(3)]);
        }
        $ofShop = $this->dueEntry($shop, 'Shop', ['planned_date' => now()->subDay()]);
        foreach (range(1, 3) as $i) {
            $loose[] = $this->dueEntry(null, "Loose {$i}");
        }

        $this->runCron();

        $status = fn (array $entries) => array_map(fn (AiCampaignCalendar $entry) => $entry->fresh()->status, $entries);
        $this->assertSame(['draft', 'draft', 'draft', 'draft'], $status($held));
        $this->assertSame(['pending_approval'], $status([$ofShop]));
        $this->assertSame(['pending_approval', 'pending_approval', 'draft'], $status($loose));
    }

    public function test_entries_of_a_full_week_take_no_place_in_the_calendar(): void
    {
        $shop = $this->project('Shop');
        foreach (range(1, 5) as $i) {
            $this->dueEntry($shop, "Sent {$i}", ['status' => 'completed']);
        }
        foreach (range(1, 3) as $i) {
            $held[] = $this->dueEntry($shop, "Held {$i}", ['planned_date' => now()->subDays(3)]);
        }
        $loose = $this->dueEntry(null, 'Loose');

        $this->artisan('brain:run-cron')
            ->expectsOutputToContain('3 calendar entries skipped — weekly limit (5) reached.')
            ->assertSuccessful();

        $this->assertSame(['draft', 'draft', 'draft'], array_map(fn (AiCampaignCalendar $entry) => $entry->fresh()->status, $held));
        $this->assertSame('pending_approval', $loose->fresh()->status);
    }

    public function test_a_due_entry_of_a_switched_off_project_runs_in_that_project(): void
    {
        $shop = $this->project('Shop');
        $entry = $this->dueEntry($shop, 'Sale');
        $this->settings()->setWorkMode('autonomous');
        $this->settings()->update(['general_work_enabled' => false]);
        $this->listIn($shop, 'Shoppers', 3);
        $this->fakeBackgroundModel();

        $this->runCron();

        $this->assertSame('completed', $entry->fresh()->status);
        $this->assertSame([$shop->id], $this->projectsOf(AiActionPlan::class));
        $this->assertSame(
            ["🧠 *Brain CRON Report*\n\n📅 *Campaign calendar*\n  ✅ Sale (project: Shop) — campaign carried out\n\n⏰ Next run: ~11:00"],
            $this->sentWith('CRON Report'),
        );
    }

    public static function whatBecomesOfAnEntry(): array
    {
        $plan = fn (string $action) => json_encode(['title' => 'Sale', 'description' => 'Sale', 'steps' => [
            ['action_type' => $action, 'title' => 'The step', 'config' => (object) []],
        ]]);

        return [
            'carried out' => ['autonomous', $plan('select_audience'), '✅ Summer\\_sale — campaign carried out'],
            'handed over by the mode' => ['semi_auto', $plan('select_audience'), '📩 Summer\\_sale — handed over for approval'],
            'without a plan' => ['autonomous', 'no plan', '❌ Summer\\_sale — failed'],
            'with a plan that failed' => ['autonomous', $plan('schedule_send'), '❌ Summer\\_sale — failed'],
        ];
    }

    #[DataProvider('whatBecomesOfAnEntry')]
    public function test_a_run_whose_only_action_was_a_due_entry_is_reported(string $mode, string $plan, string $line): void
    {
        $gapli = $this->project('GAPLI', ['autonomous' => true]);
        $this->dueEntry($gapli, 'Summer_sale');
        $this->listIn($gapli, 'Newsletter', 3);
        // With a campaign this week no other one is suggested
        $this->planIn($gapli, 'campaign', []);
        $this->settings()->setWorkMode($mode);
        $this->fakeBackgroundModel([self::ANALYSIS => 'no report', self::PLAN => $plan]);

        $this->runCron();

        // Under the project's own part its name would only repeat
        $this->assertSame(
            ["🧠 *Brain CRON Report*\n\n📅 *Campaign calendar*\n  {$line}\n\n✅ Cycle complete — no high-priority tasks.\n⏰ Next run: ~11:00"],
            $this->sentWith('CRON Report'),
        );
    }

    public function test_an_entry_that_throws_is_reported_as_failed(): void
    {
        $this->dueEntry($this->project('Shop'), 'Sale');
        $this->settings()->setWorkMode('autonomous');
        $this->partialMock(AgentOrchestrator::class, fn ($mock) => $mock->shouldReceive('executeCronTask')->andThrow(new RuntimeException('Broken')));
        $this->fakeBackgroundModel([self::ANALYSIS => 'no report']);

        $this->runCron();

        $this->assertStringContainsString('❌ Sale (project: Shop) — failed', $this->sentWith('CRON Report')[0]);
    }

    public function test_the_words_about_the_calendar_are_in_every_language(): void
    {
        $words = array_map(fn (string $locale) => __('brain.projects.report', [], $locale), ['en', 'pl', 'de', 'es']);

        foreach ($words as $texts) {
            $this->assertSame(['calendar', 'calendar_done', 'calendar_for_approval', 'calendar_failed'], array_keys($texts));
        }
        $this->assertCount(16, array_unique(array_merge(...array_map('array_values', $words))));
    }

    public function test_a_goal_of_a_switched_off_project_is_named_with_it(): void
    {
        $shop = $this->project('Shop_1');
        $this->goal($shop, 'Sell more');
        $this->goal(null, 'Write more');
        $this->fakeBackgroundModel([self::ANALYSIS => 'no report']);

        $this->runCron();

        $report = $this->sentWith('CRON Report')[0];
        $this->assertMatchesRegularExpression('/ Sell more \(project: Shop\\\\_1\) \(\d+%\)\n/', $report);
        $this->assertMatchesRegularExpression('/ Write more \(\d+%\)\n/', $report);
    }

    public function test_goals_are_proposed_to_a_project_that_has_none(): void
    {
        $gapli = $this->project('GAPLI', ['autonomous' => true]);
        $this->goal(null);
        $this->fakeBackgroundModel([self::ANALYSIS => $this->analysisWithOneTask(['priority' => 'high'])]);

        $this->runCron();

        $proposal = AiPendingApproval::whereNull('ai_action_plan_id')->sole();
        $this->assertSame($gapli->id, $proposal->brain_project_id);
        $this->assertSame('GAPLI', json_decode($proposal->summary, true)['project']);
        $this->assertSame(
            ["🎯 *Goal Proposal*\n\n*Write to the readers*\nNobody wrote for a week\n\nProject: GAPLI\n\n🟠 Priority: high\n⏰ Plan expires in 24h."],
            $this->sentWith('Goal Proposal'),
        );
    }

    // --- Work on what is there already ---

    public function test_a_measured_goal_is_evaluated_once_and_in_its_project(): void
    {
        $gapli = $this->project('GAPLI', ['autonomous' => true]);
        $shop = $this->project('Shop');
        $old = $this->project('Old', ['archived_at' => now()]);
        $this->listIn(null, 'Newsletter', 2);
        foreach ([null, $gapli, $shop, $old] as $project) {
            $this->goal($project, 'Goal of '.($project?->name ?? 'none'), ['target_metric' => 'subscribers', 'target_value' => 100]);
        }

        $this->runCron();

        $this->assertEqualsCanonicalizing(
            [null, $gapli->id, $shop->id],
            AiBrainActivityLog::where('event_type', 'goal_metric_evaluated')->pluck('brain_project_id')->all(),
        );
    }

    public function test_the_campaigns_of_a_project_are_reviewed_in_its_run(): void
    {
        $gapli = $this->project('GAPLI', ['autonomous' => true]);
        $shop = $this->project('Shop');
        foreach ([null, $gapli, $shop] as $project) {
            $this->completedCampaign($project);
        }

        $this->runCron();

        $this->assertSame(
            ['Campaign of none' => null, 'Campaign of Shop' => $shop->id, 'Campaign of GAPLI' => $gapli->id],
            AiPerformanceSnapshot::orderBy('id')->pluck('brain_project_id', 'campaign_title')->all(),
        );
        [$general, $ofGapli] = explode('📌 GAPLI', $this->sentWith('CRON Report')[0]);
        $this->assertStringContainsString('Campaign of Shop', $general);
        $this->assertStringNotContainsString('Campaign of GAPLI', $general);
        $this->assertStringContainsString('Campaign of GAPLI', $ofGapli);
    }

    // --- The report ---

    public function test_one_report_has_a_part_per_project(): void
    {
        $gapli = $this->project('GAPLI', ['autonomous' => true]);
        $this->project('Quiet', ['autonomous' => true]);
        $this->project('Switched off');
        $this->settings()->setWorkMode('autonomous');
        $this->fakeBackgroundModel([self::ANALYSIS => fn () => str_contains(end($this->prompts), 'PROJECT: Quiet') ? 'no report' : $this->analysisWithOneTask()]);

        $this->runCron();

        $part = fn (int $score) => "📋 All quiet.\n\n📝 Tasks found: 1\n\n✅ [{$score}] Write to the readers\n\n📊 Executed: 1/1";
        $reports = $this->sentWith('CRON Report');
        $this->assertCount(1, $reports);
        $this->assertSame(
            "🧠 *Brain CRON Report*\n\n📌 Whole account\n{$part(83)}\n\n📌 GAPLI\n{$part(83)}\n\n⏰ Next run: ~11:00",
            $reports[0],
        );
    }

    public function test_a_single_part_is_sent_without_a_heading(): void
    {
        $this->project('GAPLI_shop', ['autonomous' => true]);
        $this->fakeBackgroundModel([self::ANALYSIS => fn () => str_contains(end($this->prompts), 'PROJECT: ') ? 'no report' : $this->analysisWithOneTask()]);

        $this->runCron();

        $report = $this->sentWith('CRON Report')[0];
        $this->assertStringStartsWith("🧠 *Brain CRON Report*\n\n📋 All quiet.\n", $report);
        $this->assertStringNotContainsString('Whole account', $report);
        $this->assertStringNotContainsString('GAPLI', $report);
    }

    public function test_a_cycle_with_projects_and_nothing_to_say_sends_no_report(): void
    {
        $this->project('GAPLI', ['autonomous' => true]);
        $this->fakeBackgroundModel([self::ANALYSIS => 'no report']);

        $this->runCron();

        $this->assertSame([], $this->sentWith('CRON Report'));
        $this->assertNotNull($this->settings()->last_cron_run_at);
    }

    /** Telegram reads an escaped sign only outside bold, so the name stands on a plain line. */
    public function test_a_name_with_markdown_in_it_survives_in_the_report(): void
    {
        $this->project('GAPLI_shop', ['autonomous' => true]);
        $this->project('Five*Star', ['autonomous' => true]);
        $this->fakeBackgroundModel();

        $this->runCron();

        $report = $this->sentWith('CRON Report')[0];
        $this->assertStringContainsString("\n📌 GAPLI\\_shop\n", $report);
        $this->assertStringContainsString("\n📌 Five\\*Star\n", $report);
    }

    // --- One cycle ---

    public function test_the_time_of_the_cycle_is_written_once(): void
    {
        $this->project('GAPLI', ['autonomous' => true]);
        $this->fakeBackgroundModel();
        $written = 0;
        AiBrainSettings::updated(function (AiBrainSettings $settings) use (&$written) {
            $written += $settings->wasChanged('last_cron_run_at') ? 1 : 0;
        });

        $this->runCron();

        $this->assertSame(1, $written);
    }

    /** The scorer is outside every catch of a run, so an exception in it ends the run. */
    private function breakRunsOf(Closure $broken, Throwable $with = new RuntimeException('The scorer broke')): void
    {
        $scorer = new TaskScorer;
        $this->mock(TaskScorer::class, fn ($mock) => $mock->shouldReceive('scoreAll')->andReturnUsing(function (...$arguments) use ($scorer, $broken, $with) {
            throw_if($broken(CurrentProject::id()), $with);

            return $scorer->scoreAll(...$arguments);
        }));
    }

    public function test_a_run_that_fails_stops_neither_the_next_one_nor_the_report(): void
    {
        $a = $this->project('Alpha', ['autonomous' => true, 'sort_order' => 1]);
        $b = $this->project('Beta', ['autonomous' => true, 'sort_order' => 2]);
        $this->fakeBackgroundModel();
        $this->breakRunsOf(fn (?int $projectId) => $projectId === $a->id);

        $this->runCron();

        $this->assertSame([null, $b->id], $this->projectsOf(AiActionPlan::class));
        $error = AiBrainActivityLog::where('event_type', 'cron_error')->sole();
        $this->assertSame([$a->id, 'error', ['error' => 'The scorer broke']], [$error->brain_project_id, $error->status, $error->metadata]);

        $report = $this->sentWith('CRON Report')[0];
        $this->assertStringContainsString('📌 Whole account', $report);
        $this->assertStringContainsString('📌 Beta', $report);
        $this->assertStringNotContainsString('Alpha', $report);
        $this->assertNotNull($this->settings()->last_cron_run_at);
        $this->assertCount(1, $this->sentWith('Weekly Digest'));
        $this->assertNull(CurrentProject::get());
        $this->assertFalse(CurrentProject::inBackground());
    }

    public function test_a_cycle_in_which_every_run_fails_stays_due_as_before(): void
    {
        $this->fakeBackgroundModel();
        $this->breakRunsOf(fn () => true);

        $this->artisan('brain:run-cron')
            ->expectsOutput("[Brain CRON] Error for user #{$this->user->id}: The scorer broke")
            ->expectsOutput('[Brain CRON] Cycle complete. Processed: 0, Skipped: 0')
            ->assertSuccessful();

        $this->assertSame(1, AiBrainActivityLog::where('event_type', 'cron_error')->count());
        $this->assertNull($this->settings()->last_cron_run_at);
        $this->assertSame([], $this->telegram);
    }

    public function test_an_error_in_a_run_stops_neither_the_next_run_nor_the_report(): void
    {
        $a = $this->project('Alpha', ['autonomous' => true, 'sort_order' => 1]);
        $b = $this->project('Beta', ['autonomous' => true, 'sort_order' => 2]);
        $this->fakeBackgroundModel();
        $this->breakRunsOf(fn (?int $projectId) => $projectId === $a->id, new Error('Not an exception'));

        $this->runCron();

        $this->assertSame([null, $b->id], $this->projectsOf(AiActionPlan::class));
        $error = AiBrainActivityLog::where('event_type', 'cron_error')->sole();
        $this->assertSame([$a->id, ['error' => 'Not an exception']], [$error->brain_project_id, $error->metadata]);
        $this->assertCount(1, $this->sentWith('CRON Report'));

        // The cycle counts as done, so what the other runs did is not repeated
        $this->assertNotNull($this->settings()->last_cron_run_at);
        $asked = count($this->prompts);
        $this->travel(5)->minutes();
        $this->runCron();
        $this->assertCount($asked, $this->prompts);
    }

    public function test_an_error_around_the_runs_of_one_account_does_not_stop_the_next_account(): void
    {
        $next = $this->brainUser();
        AiBrainSettings::getForUser($next->id)->update(['cron_enabled' => true, 'cron_interval_minutes' => 60]);
        $this->fakeBackgroundModel();
        $runs = app(ProjectRuns::class);
        // Asked for once per account, before any run of it
        $this->app->bind(ProjectRuns::class, function () use ($runs) {
            static $broken = false;
            if (! $broken) {
                $broken = true;
                throw new Error('Not an exception');
            }

            return $runs;
        });

        $this->runCron();

        $error = AiBrainActivityLog::where('event_type', 'cron_error')->sole();
        $this->assertSame([$this->user->id, ['error' => 'Not an exception']], [$error->user_id, $error->metadata]);
        $this->assertNull($this->settings()->last_cron_run_at);
        $this->assertNotNull(AiBrainSettings::getForUser($next->id)->fresh()->last_cron_run_at);
    }

    public function test_the_time_is_written_after_the_first_run_that_finishes(): void
    {
        $gapli = $this->project('GAPLI', ['autonomous' => true]);
        $this->fakeBackgroundModel();
        $before = [];
        $this->breakRunsOf(function (?int $projectId) use (&$before) {
            $before[] = $this->settings()->last_cron_run_at;

            return $projectId === null;
        });

        $this->runCron();

        $this->assertSame([null, null], $before);
        $this->assertSame([$gapli->id], $this->projectsOf(AiActionPlan::class));
        $this->assertNotNull($this->settings()->last_cron_run_at);
    }

    public function test_no_time_is_written_when_the_run_of_every_project_fails(): void
    {
        $this->project('GAPLI', ['autonomous' => true]);
        $this->fakeBackgroundModel();
        $this->breakRunsOf(fn () => true);

        $this->runCron();

        $this->assertSame(2, AiBrainActivityLog::where('event_type', 'cron_error')->count());
        $this->assertNull($this->settings()->last_cron_run_at);
    }

    /** General work also keeps the books of the projects that are switched off, one after the other. */
    public function test_a_project_whose_books_fail_does_not_stop_the_next_one(): void
    {
        $a = $this->project('Alpha', ['sort_order' => 1]);
        $b = $this->project('Beta', ['sort_order' => 2]);
        $this->fakeBackgroundModel([self::ANALYSIS => 'no report']);
        $reviewed = $measured = [];
        $step = function (string $class, string $method, array &$seen, array $result) use ($a): void {
            $answer = function () use (&$seen, $result, $a) {
                $seen[] = CurrentProject::id();
                throw_if(CurrentProject::id() === $a->id, new RuntimeException('Broken books'));

                return $result;
            };
            $this->mock($class, fn ($mock) => $mock->shouldReceive($method)->andReturnUsing($answer));
        };
        $step(PerformanceTracker::class, 'reviewCompletedCampaigns', $reviewed, ['reviewed' => 1, 'lessons' => []]);
        $step(GoalOutcomeService::class, 'evaluateForUser', $measured, ['evaluated' => 0, 'completed' => 0]);

        $this->runCron();

        $this->assertEqualsCanonicalizing([null, $a->id, $b->id], $reviewed);
        $this->assertEqualsCanonicalizing([null, $a->id, $b->id], $measured);
        $this->assertSame($b->id, end($reviewed));
        // What the others gave is still in the report
        $this->assertStringContainsString(__('brain.monitor.performance_reviewed', ['count' => 2]), $this->sentWith('CRON Report')[0]);
    }

    // --- The tasks a run is offered ---

    /** @return list<string> the kinds of the tasks, in the order they are offered */
    private function offered(?BrainProject $project, ?bool $background = true): array
    {
        return CurrentProject::run(
            $project,
            fn () => array_map(fn (array $task) => preg_replace('/^suggest_|_\d+$/', '', $task['id']), MarketingSalesSkill::getSuggestedTasks($this->user)),
            $background,
        );
    }

    /** A CRM with one hot lead and enough open deals to review. */
    private function busyCrm(): void
    {
        $person = Subscriber::create(['user_id' => $this->user->id, 'email' => 'lead@example.com', 'status' => 'active', 'is_active_global' => true]);
        CrmContact::create(['user_id' => $this->user->id, 'subscriber_id' => $person->id, 'status' => 'lead', 'score' => 80]);
        $pipeline = CrmPipeline::create(['user_id' => $this->user->id, 'name' => 'Sales', 'is_default' => true]);
        $stage = CrmStage::create(['crm_pipeline_id' => $pipeline->id, 'name' => 'New', 'order' => 1]);
        foreach (range(1, 4) as $i) {
            CrmDeal::create([
                'user_id' => $this->user->id, 'owner_id' => $this->user->id, 'crm_pipeline_id' => $pipeline->id,
                'crm_stage_id' => $stage->id, 'name' => "Deal {$i}", 'value' => 100, 'currency' => 'PLN', 'status' => 'open',
            ]);
        }
    }

    private function executions(?BrainProject $project, int $count, string $agent = 'campaign'): void
    {
        foreach (range(1, $count) as $i) {
            AiExecutionLog::create(['user_id' => $this->user->id, 'agent_type' => $agent, 'action' => 'step', 'status' => 'success', 'brain_project_id' => $project?->id]);
        }
    }

    public function test_without_projects_the_same_tasks_are_offered_as_before(): void
    {
        $this->listIn(null, 'Newsletter', 101);
        $this->busyCrm();
        $this->executions(null, 11);
        $all = ['campaign', 'drip', 'hot_leads', 'pipeline_review', 'segmentation', 'analytics', 'hygiene'];

        $this->assertSame($all, $this->offered(null));
        $this->assertSame($all, $this->offered(null, background: null));

        $this->planIn(null, 'campaign', [])->update(['intent' => 'A drip for new readers']);
        $this->executions(null, 1, 'analytics');
        $this->assertSame(['hot_leads', 'pipeline_review', 'segmentation', 'hygiene'], $this->offered(null));
    }

    public function test_the_crm_is_offered_to_general_work_only(): void
    {
        $gapli = $this->project('GAPLI', ['autonomous' => true]);
        $this->busyCrm();

        $this->assertSame(['hot_leads', 'pipeline_review'], $this->offered(null));
        $this->assertSame([], $this->offered($gapli));
    }

    public function test_the_hot_leads_are_followed_up_once_in_a_cycle(): void
    {
        $this->project('GAPLI', ['autonomous' => true]);
        $this->project('Telofia', ['autonomous' => true]);
        $this->busyCrm();
        $this->settings()->setWorkMode('autonomous');
        $this->fakeBackgroundModel();

        $this->runCron();

        $started = AiBrainActivityLog::where('event_type', 'cron_task_dispatch')->get()
            ->where('metadata.task_title', __('brain.suggested.hot_leads_title', ['count' => 1]));
        $this->assertSame([null], $started->pluck('brain_project_id')->all());
    }

    public function test_the_history_of_a_project_hides_tasks_in_that_project_only(): void
    {
        $a = $this->project('Alpha', ['autonomous' => true]);
        $b = $this->project('Beta', ['autonomous' => true]);
        foreach ([$a, $b, null] as $project) {
            $this->listIn($project, 'List of '.($project?->name ?? 'none'), 50);
        }

        $this->planIn($a, 'campaign', [])->update(['intent' => 'A drip for new readers', 'created_at' => now()->subDays(6)]);
        $this->assertSame(['segmentation'], $this->offered($a));
        $this->assertSame(['campaign', 'drip', 'segmentation'], $this->offered($b));
        $this->assertSame(['campaign', 'drip', 'segmentation'], $this->offered(null));
        // A chat about no project still sees the whole account
        $this->assertSame(['segmentation', 'hygiene'], $this->offered(null, background: null));

        $this->executions($b, 11);
        $this->assertSame(['segmentation'], $this->offered($a));
        $this->assertSame(['campaign', 'drip', 'segmentation', 'analytics'], $this->offered($b));
        $this->assertSame(['campaign', 'drip', 'segmentation'], $this->offered(null));

        $this->executions($a, 1, 'analytics');
        $this->assertSame(['campaign', 'drip', 'segmentation', 'analytics'], $this->offered($b));
        $this->executions($b, 1, 'analytics');
        $this->assertSame(['campaign', 'drip', 'segmentation'], $this->offered($b));
    }

    public static function projectsThatGo(): array
    {
        return [
            'archived after the analysis' => ['archive', 'situation_analysis'],
            'deleted after the analysis' => ['delete', 'situation_analysis'],
            'archived after the first task' => ['archive', 'cron_task'],
            'deleted after the first task' => ['delete', 'cron_task'],
        ];
    }

    #[DataProvider('projectsThatGo')]
    public function test_a_run_ends_when_its_project_goes(string $how, string $after): void
    {
        $gone = $this->project('Gone', ['autonomous' => true, 'sort_order' => 1]);
        $next = $this->project('Next', ['autonomous' => true, 'sort_order' => 2]);
        foreach ([null, $gone, $next] as $project) {
            $this->listIn($project, 'List of '.($project?->name ?? 'none'), 5);
        }
        $this->settings()->setWorkMode('autonomous');
        // The digest is general work of the cycle itself and would blur the counts
        AiBrainActivityLog::logEvent($this->user->id, 'weekly_digest', 'completed');
        $task = fn (string $title) => ['title' => $title, 'agent' => 'campaign', 'action' => $title, 'priority' => 'urgent'];
        $this->fakeBackgroundModel([self::ANALYSIS => json_encode(['summary' => 'Busy.', 'priorities' => [$task('First'), $task('Second')]])]);

        $generalRows = fn () => array_map(
            fn (string $model) => $model::whereNull('brain_project_id')->count(),
            [AiActionPlan::class, AiBrainActivityLog::class, AiCampaignCalendar::class, AiGoal::class, AiPendingApproval::class, AiExecutionLog::class],
        );
        $asked = $counted = null;
        AiBrainActivityLog::created(function (AiBrainActivityLog $log) use ($gone, $how, $after, $generalRows, &$asked, &$counted) {
            if ($counted === null && $log->event_type === $after && $log->brain_project_id === $gone->id) {
                $how === 'archive' ? $gone->fresh()->update(['archived_at' => now()]) : $gone->fresh()->delete();
                [$asked, $counted] = [count($this->prompts), $generalRows()];
            }
        });

        $this->runCron();

        // What came next was asked for the next project
        $this->assertNotNull($asked);
        $this->assertStringContainsString('--- PROJECT: Next ---', $this->prompts[$asked]);
        $this->assertSame($counted, $generalRows());
        $this->assertSame(2, AiActionPlan::inProject($next->id)->count());
        $this->assertSame(0, AiBrainActivityLog::where('event_type', 'cron_error')->count());

        $report = $this->sentWith('CRON Report')[0];
        $ofGone = str($report)->between("📌 Gone\n", "\n\n📌 Next")->toString();
        $after === 'cron_task'
            ? $this->assertMatchesRegularExpression('/✅ \[\d+\] First\n⏭️ \[\d+\] Second\n\n📊 Executed: 1\/2$/u', $ofGone)
            : $this->assertSame('📋 Busy.', $ofGone);
        // A suggested task that counts the whole account may join them, so the total is open
        $this->assertStringContainsString('📊 Executed: 2/', str($report)->after('📌 Next')->toString());
    }

    public function test_a_project_that_goes_before_its_run_has_none(): void
    {
        $gone = $this->project('Gone', ['autonomous' => true]);
        $this->fakeBackgroundModel();
        AiBrainActivityLog::created(fn () => BrainProject::whereKey($gone->id)->update(['archived_at' => now()]));

        $this->runCron();

        $this->assertNotNull($this->promptOfRun(null));
        $this->assertNull($this->promptOfRun($gone));
    }

    public function test_general_work_leaves_a_goal_whose_project_went_during_the_cycle(): void
    {
        $shop = $this->project('Shop');
        $first = $this->goal(null, 'First', ['priority' => 'urgent']);
        $second = $this->goal($shop, 'Second');
        $this->settings()->setWorkMode('autonomous');
        $this->fakeBackgroundModel();
        AiBrainActivityLog::created(function (AiBrainActivityLog $log) use ($shop) {
            if ($log->event_type === 'goal_sub_plan_executed') {
                BrainProject::whereKey($shop->id)->delete();
            }
        });

        $this->runCron();

        // Both were chosen before it went, and the second is not continued as a goal of no project
        $this->assertSame([$first->id], AiBrainActivityLog::where('event_type', 'goal_sub_plan_executed')->get()->pluck('metadata.goal_id')->all());
        $this->assertNull($second->fresh()->context['decomposition'] ?? null);
    }

    // --- Approvals ---

    public function test_an_approval_names_its_project_its_sender_and_the_lists_beyond_it(): void
    {
        $mailbox = $this->mailbox('news_box@gapli.example');
        $gapli = $this->project('GAPLI', ['autonomous' => true, 'default_mailbox_id' => $mailbox->id]);
        $buyers = $this->listIn($gapli, 'Buyers', 1);
        $loose = $this->listIn(null, 'Loose', 1);
        $steps = fn (array $lists) => json_encode(['title' => 'News of the week', 'description' => 'A short newsletter', 'steps' => [
            ['action_type' => 'select_audience', 'title' => 'Pick', 'config' => ['list_ids' => $lists]],
            ['action_type' => 'create_message', 'title' => 'Write', 'config' => ['subject' => 'News']],
            ['action_type' => 'schedule_send', 'title' => 'Send', 'config' => (object) []],
        ]]);
        $this->goal($gapli);
        $this->fakeBackgroundModel([self::PLAN => fn () => $steps(str_contains(end($this->prompts), 'Invite readers') ? [$loose->id] : [$buyers->id])]);

        $this->runCron();

        $ofGapli = AiPendingApproval::where('brain_project_id', $gapli->id)->orderBy('id')->pluck('summary')->all();
        $this->assertSame([
            "🎯 Goal: Grow the newsletter\n📋 News of the week\nA short newsletter\n\nProject: GAPLI\nOutside the project: Loose (no project)",
            "📋 **News of the week**\nA short newsletter\n\nProject: GAPLI\nSender: news_box@gapli.example\n\n🤖 Agent: campaign\n⏰ Plan expires in 24h.",
        ], $ofGapli);

        $messages = $this->sentWith('Project: GAPLI');
        $this->assertCount(2, $messages);
        $this->assertStringContainsString("A short newsletter\n\nProject: GAPLI\nOutside the project: Loose (no project)\n\n🎯 Agent: campaign\n", $messages[0]);
        $this->assertStringContainsString("A short newsletter\n\nProject: GAPLI\nSender: news\\_box@gapli.example\n\n🎯 Agent: campaign\n", $messages[1]);

        // Of no project: the sender follows the lists, and there is no project to name
        $general = AiPendingApproval::whereNull('brain_project_id')->sole();
        $this->assertStringNotContainsString('Project: ', $general->summary);
        $this->assertStringContainsString("\n\nSender: news_box@gapli.example\n\n", $general->summary);
    }

    public function test_an_approval_of_a_dangerous_step_in_full_automatic_names_the_project(): void
    {
        $gapli = $this->project('GAPLI', ['autonomous' => true]);
        $plan = $this->planIn($gapli, 'list', [['clean_bounced', []]]);
        $before = $this->planIn(null, 'list', [['clean_bounced', []]]);

        $modes = app(ModeController::class);
        $summary = "📋 **Test plan**\n\n%s".__('brain.steps_to_execute')."\n  1. clean_bounced\n\n🕐 Plan expires in 24h.";
        $this->assertSame(sprintf($summary, "Project: GAPLI\n\n"), $modes->requestApproval($plan, $this->user, 'telegram')->summary);
        $this->assertSame(sprintf($summary, ''), $modes->requestApproval($before, $this->user, 'telegram')->summary);
    }

    // --- The weekly digest ---

    public function test_the_digest_is_one_call_with_a_block_per_active_project(): void
    {
        $gapli = $this->project('GAPLI', ['autonomous' => true]);
        $shop = $this->project('Shop');
        $this->project('Old', ['archived_at' => now()]);
        $this->fakeBackgroundModel();
        $askedIn = [];
        DB::listen(function (QueryExecuted $query) use (&$askedIn) {
            if (str_contains($query->sql, 'email_opens')) {
                $askedIn[] = CurrentProject::id();
            }
        });

        $this->runCron();

        $digests = array_values(array_filter($this->prompts, fn (string $prompt) => str_contains($prompt, self::DIGEST)));
        $this->assertCount(1, $digests);
        $this->assertCount(1, $this->sentWith('Weekly Digest'));

        $data = json_decode(str($digests[0])->between("METRICS DATA:\n", "\n\nGenerate a concise")->toString(), true);
        $this->assertSame(['GAPLI', 'Shop'], array_column($data['projects'], 'name'));
        $this->assertSame(['name', 'current', 'trends', 'pnl'], array_keys($data['projects'][0]));
        $this->assertSame(['campaigns', 'subscribers', 'ai_usage'], array_keys($data['projects'][0]['current']));
        $this->assertStringContainsString('`projects`', str($digests[0])->after('RULES:')->toString());

        // This period and the one before it, for the account and then for each project
        $this->assertSame([null, null, $gapli->id, $gapli->id, $shop->id, $shop->id], array_slice($askedIn, -6));
        $this->assertSame([null], AiBrainActivityLog::where('event_type', 'weekly_digest')->pluck('brain_project_id')->all());
    }

    public function test_the_digest_built_without_a_model_has_the_projects_too(): void
    {
        AiIntegration::query()->delete();
        $this->listIn(null, 'Newsletter', 3);
        $this->listIn($this->project('GAPLI'), 'GAPLI readers', 2);

        $report = app(WeeklyDigestService::class)->generateDigest($this->user)['ai_report'];

        $this->assertStringStartsWith("📊 **Performance Digest**\n\n**Campaigns**: 0 sent", $report);
        $this->assertStringEndsWith(
            "\n\n**GAPLI**\nCampaigns: 0 sent | OR: 0% | CTR: 0%\nSubscribers: 2 total | +2 new | -0 unsubs",
            $report,
        );
    }

    // --- The switch of general work ---

    public function test_the_switch_of_general_work_is_saved_and_shown(): void
    {
        $url = route('brain.api.monitor.cron');
        $cron = ['cron_enabled' => true, 'cron_interval_minutes' => 60];
        $this->actingAs($this->user);

        $this->getJson(route('brain.api.monitor'))->assertOk()->assertJsonPath('cron.general_work_enabled', true);

        $this->putJson($url, [...$cron, 'general_work_enabled' => false])->assertOk()->assertJsonPath('general_work_enabled', false);
        $this->assertFalse($this->settings()->general_work_enabled);
        $this->getJson(route('brain.api.monitor'))->assertJsonPath('cron.general_work_enabled', false);

        // Absent leaves it alone
        $this->putJson($url, $cron)->assertOk()->assertJsonPath('general_work_enabled', false);
        $this->assertFalse($this->settings()->general_work_enabled);

        foreach (['sometimes', null] as $wrong) {
            $this->putJson($url, [...$cron, 'general_work_enabled' => $wrong])->assertJsonValidationErrorFor('general_work_enabled');
        }
    }
}

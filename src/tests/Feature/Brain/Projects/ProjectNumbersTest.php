<?php

namespace Tests\Feature\Brain\Projects;

use App\Models\AbTest;
use App\Models\AiActionPlan;
use App\Models\AiBrainActivityLog;
use App\Models\AiBrainSettings;
use App\Models\AiCampaignCalendar;
use App\Models\AiExecutionLog;
use App\Models\AiGoal;
use App\Models\AiIntegration;
use App\Models\AiPerformanceSnapshot;
use App\Models\BrainProject;
use App\Models\ContactList;
use App\Models\CrmCompany;
use App\Models\CrmContact;
use App\Models\CrmDeal;
use App\Models\CrmPipeline;
use App\Models\CrmStage;
use App\Models\EmailClick;
use App\Models\EmailOpen;
use App\Models\Message;
use App\Models\MessageQueueEntry;
use App\Models\RevenueEvent;
use App\Models\Subscriber;
use App\Models\Tag;
use App\Models\User;
use App\Services\Brain\AgentOrchestrator;
use App\Services\Brain\Agents\AnalyticsAgent;
use App\Services\Brain\Agents\CampaignAgent;
use App\Services\Brain\Agents\CrmAgent;
use App\Services\Brain\Agents\ListAgent;
use App\Services\Brain\Agents\RevenueAgent;
use App\Services\Brain\Agents\SegmentationAgent;
use App\Services\Brain\AllocationService;
use App\Services\Brain\CampaignCalendarService;
use App\Services\Brain\GoalOutcomeService;
use App\Services\Brain\GoalPlanner;
use App\Services\Brain\PerformanceLearner;
use App\Services\Brain\PerformanceTracker;
use App\Services\Brain\Projects\CurrentProject;
use App\Services\Brain\Projects\ProjectLists;
use App\Services\Brain\SituationAnalyzer;
use App\Services\Brain\Skills\ResearchSkill;
use App\Services\Brain\TaskScorer;
use App\Services\Brain\Telegram\TelegramBotService;
use App\Services\Brain\WeeklyDigestService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use ReflectionMethod;
use Tests\Feature\Brain\Projects\Concerns\WorksWithProjects;
use Tests\Feature\Concerns\ActivatesGold;
use Tests\TestCase;

/** Inside a project a number is the project's; without one it is the account's, as before. */
class ProjectNumbersTest extends TestCase
{
    use ActivatesGold;
    use RefreshDatabase;
    use WorksWithProjects;

    private const CHAT = '1001';

    private User $user;

    /** @var list<string> the texts sent to the fake Telegram */
    private array $telegram = [];

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->activateGold();
        $this->travelTo('2026-12-28 10:00:00');
        config(['services.telegram.bot_token' => '111:shared-bot-token']);
        Http::fake(['api.telegram.org/*' => function (Request $request) {
            $this->telegram[] = $request['text'] ?? '';

            return Http::response(['ok' => true, 'result' => ['message_id' => 1]]);
        }]);

        $this->user = $this->brainUser();
        $this->fakeModel([]);
    }

    protected function tearDown(): void
    {
        $this->assertNull(CurrentProject::id());

        parent::tearDown();
    }

    // --- Helpers ---

    protected function goalFields(): array
    {
        return ['user_id' => $this->user->id, 'title' => 'Grow', 'status' => 'active', 'target_metric' => 'subscribers', 'target_value' => 1000];
    }

    private function currentValue(AiGoal $goal): int
    {
        return (int) app(GoalOutcomeService::class)->computeMetric($this->user, $goal->target_metric);
    }

    /** Calls a method that is not public, in the project. */
    private function in(?BrainProject $project, object $service, string $method, mixed ...$arguments): mixed
    {
        return CurrentProject::run($project, fn () => (new ReflectionMethod($service, $method))->invoke($service, ...$arguments));
    }

    /** The result of one step of an agent, run in the project. */
    private function outcome(?BrainProject $project, string $agent, string $action, array $config = []): array
    {
        $agent = app($agent);
        $step = $this->planIn($project, $agent->getName(), [[$action, $config]])->steps()->first();
        $result = $this->in($project, $agent, 'executeStepAction', $step, $this->user);
        $step->plan->delete();

        return $result;
    }

    private function advice(?BrainProject $project, string $agent): string
    {
        $this->prompts = [];
        CurrentProject::run($project, fn () => app($agent)->advise(['intent' => 'How are we doing?'], $this->user));

        return implode("\n", $this->prompts);
    }

    /**
     * A sent broadcast. The first people of its first list got it, opened and clicked it.
     *
     * @param  list<ContactList>  $lists
     */
    private function campaign(string $subject, array $lists, int $sent = 2, int $opened = 1, int $clicked = 0): Message
    {
        $message = Message::factory()->create(['user_id' => $this->user->id, 'subject' => $subject, 'status' => 'sent', 'scheduled_at' => now()->subDay()]);
        $message->contactLists()->sync(array_map(fn (ContactList $list) => $list->id, $lists));
        $people = $lists === []
            ? Subscriber::where('user_id', $this->user->id)->orderBy('id')->limit($sent)->pluck('id')
            : $lists[0]->subscribers()->orderBy('subscribers.id')->limit($sent)->pluck('subscribers.id');

        foreach ($people as $i => $id) {
            MessageQueueEntry::create(['message_id' => $message->id, 'subscriber_id' => $id, 'status' => MessageQueueEntry::STATUS_SENT, 'sent_at' => now()->subHours(3)]);
            if ($i < $opened) {
                EmailOpen::create(['message_id' => $message->id, 'subscriber_id' => $id, 'opened_at' => now()]);
            }
            if ($i < $clicked) {
                EmailClick::create(['message_id' => $message->id, 'subscriber_id' => $id, 'url' => 'https://example.com', 'clicked_at' => now()]);
            }
        }

        return $message;
    }

    private function sale(?BrainProject $project, int $amount, array $attributes = []): RevenueEvent
    {
        return RevenueEvent::create([
            'user_id' => $this->user->id, 'source' => 'stripe', 'source_id' => (string) ++$this->sequence,
            'kind' => RevenueEvent::KIND_SALE, 'amount' => $amount, 'currency' => 'PLN', 'occurred_at' => now()->subDay(),
            'brain_project_id' => $project?->id, ...$attributes,
        ]);
    }

    private function snapshot(?BrainProject $project, string $title, float $openRate, array $attributes = []): AiPerformanceSnapshot
    {
        return AiPerformanceSnapshot::create([
            'user_id' => $this->user->id, 'campaign_title' => $title, 'agent_type' => 'campaign', 'sent_count' => 100,
            'open_rate' => $openRate, 'click_rate' => 2, 'review_status' => 'reviewed', 'campaign_sent_at' => now()->subDays(2),
            'captured_at' => now()->subDay(), 'brain_project_id' => $project?->id, ...$attributes,
        ]);
    }

    private function plan(?BrainProject $project, string $status, string $agent = 'campaign'): AiActionPlan
    {
        $plan = $this->planIn($project, $agent, []);
        $plan->update(['status' => $status, 'completed_at' => $status === 'completed' ? now()->subHour() : null]);

        return $plan;
    }

    private function executions(?BrainProject $project, int $count, string $agent = 'campaign', array $attributes = []): void
    {
        for ($i = 0; $i < $count; $i++) {
            AiExecutionLog::create([
                'user_id' => $this->user->id, 'agent_type' => $agent, 'action' => 'cron_task', 'status' => 'success',
                'tokens_input' => 100, 'tokens_output' => 0, 'model_used' => 'claude-opus-4-8', 'duration_ms' => 10,
                'brain_project_id' => $project?->id, ...$attributes,
            ]);
        }
    }

    /** One hot lead on no list and an open deal. */
    private function crm(): void
    {
        $person = Subscriber::factory()->create(['user_id' => $this->user->id, 'email' => 'lead@example.com']);
        CrmContact::create(['user_id' => $this->user->id, 'subscriber_id' => $person->id, 'status' => 'lead', 'score' => 80]);
        $pipeline = CrmPipeline::create(['user_id' => $this->user->id, 'name' => 'Sales', 'is_default' => true]);
        $stage = CrmStage::create(['crm_pipeline_id' => $pipeline->id, 'name' => 'New', 'order' => 1]);
        CrmDeal::create([
            'user_id' => $this->user->id, 'owner_id' => $this->user->id, 'crm_pipeline_id' => $pipeline->id,
            'crm_stage_id' => $stage->id, 'name' => 'Deal', 'value' => 100, 'currency' => 'PLN', 'status' => 'open',
        ]);
    }

    /** People, campaigns, sales and history of another account, which no number may hold. */
    private function anotherAccount(): void
    {
        $owner = $this->user;
        $this->user = User::factory()->create();
        $list = $this->listIn($this->project('Theirs'), 'Theirs', 30);
        $this->campaign('Their news', [$list], 5, 5, 5);
        $this->sale(null, 99900);
        $this->snapshot(null, 'Their campaign', 99);
        $this->plan(null, 'completed');
        $this->executions(null, 9);
        $this->user = $owner;
    }

    /**
     * GAPLI with 7 people and Shop with 3, and 4 people on a list of no project.
     *
     * @return array{0: BrainProject, 1: BrainProject, 2: ContactList, 3: ContactList, 4: ContactList}
     */
    private function twoBusinesses(): array
    {
        $gapli = $this->project('GAPLI');
        $shop = $this->project('Shop');
        $this->anotherAccount();

        return [$gapli, $shop, $this->listIn($gapli, 'Gapli list', 7), $this->listIn($shop, 'Shop list', 3), $this->listIn(null, 'Loose', 4)];
    }

    /** Leaves the list, and with $status the whole account too. */
    private function leaves(ContactList $list, string $pivot = 'unsubscribed', ?string $status = null): Subscriber
    {
        $person = $list->subscribers()->wherePivot('status', 'active')->orderByDesc('subscribers.id')->firstOrFail();
        $list->subscribers()->updateExistingPivot($person->id, ['status' => $pivot]);
        if ($status) {
            $person->update(['status' => $status, 'is_active_global' => false]);
        }

        return $person;
    }

    // --- The measure of a goal ---

    public function test_the_measure_of_a_goal_counts_the_people_of_its_project(): void
    {
        $gapli = $this->project('GAPLI');
        $this->listIn($gapli, 'GAPLI', 7);
        $this->listIn(null, 'Loose', 40);

        $goal = AiGoal::create([...$this->goalFields(), 'brain_project_id' => $gapli->id]);
        $this->assertSame(7, CurrentProject::run($gapli, fn () => $this->currentValue($goal)));
        $this->assertSame(47, $this->currentValue(AiGoal::create($this->goalFields())));
    }

    public function test_who_left_the_list_is_no_subscriber_of_the_project(): void
    {
        [$gapli, , $list] = $this->twoBusinesses();
        $goal = AiGoal::create([...$this->goalFields(), 'brain_project_id' => $gapli->id]);

        $this->leaves($list);

        $this->assertSame(6, CurrentProject::run($gapli, fn () => $this->currentValue($goal)));
        $this->assertSame(14, $this->currentValue($goal));
    }

    public function test_every_metric_of_a_goal_is_the_projects(): void
    {
        [$gapli, $shop, $list, $shopList] = $this->twoBusinesses();
        $this->campaign('Gapli', [$list], sent: 4, opened: 1, clicked: 1);
        $this->campaign('Shop', [$shopList], sent: 2, opened: 2, clicked: 0);
        $this->sale($gapli, 10000);
        $this->sale($shop, 5000);
        $this->sale(null, 700);
        $metrics = fn () => array_map(
            fn (string $metric) => app(GoalOutcomeService::class)->computeMetric($this->user, $metric),
            ['open_rate', 'click_rate', 'revenue_30d'],
        );

        $this->assertSame([25.0, 25.0, 100.0], CurrentProject::run($gapli, $metrics));
        $this->assertSame([100.0, 0.0, 50.0], CurrentProject::run($shop, $metrics));
        $this->assertSame([50.0, 16.67, 157.0], $metrics());
    }

    public function test_the_general_run_measures_the_goal_of_a_switched_off_project_in_that_project(): void
    {
        [$gapli] = $this->twoBusinesses();
        AiBrainSettings::getForUser($this->user->id)->update(['cron_enabled' => true, 'cron_interval_minutes' => 60]);
        $own = AiGoal::create([...$this->goalFields(), 'brain_project_id' => $gapli->id]);
        $general = AiGoal::create($this->goalFields());

        $this->artisan('brain:run-cron')->assertSuccessful();

        $this->assertSame([7.0, 14.0], [(float) $own->fresh()->baseline_value, (float) $general->fresh()->baseline_value]);
    }

    // --- Agents ---

    public function test_the_analytics_agent_reads_the_campaigns_of_the_project(): void
    {
        [$gapli, , $list, , $loose] = $this->twoBusinesses();
        $this->campaign('Gapli promo', [$list]);
        $this->campaign('Loose news', [$loose]);

        $compared = $this->outcome($gapli, AnalyticsAgent::class, 'compare_performance')['message'];

        $this->assertStringContainsString('Gapli promo', $compared);
        $this->assertStringNotContainsString('Loose news', $compared);
    }

    public function test_without_a_project_the_numbers_are_the_accounts(): void
    {
        [, , $list, , $loose] = $this->twoBusinesses();
        $this->campaign('Gapli promo', [$list]);
        $this->campaign('Loose news', [$loose]);

        $compared = $this->outcome(null, AnalyticsAgent::class, 'compare_performance')['message'];

        $this->assertStringContainsString('Gapli promo', $compared);
        $this->assertStringContainsString('Loose news', $compared);
        $this->assertStringNotContainsString('Their news', $compared);
    }

    public function test_a_campaign_to_lists_of_two_projects_counts_in_both(): void
    {
        [$gapli, $shop, $list, $shopList, $loose] = $this->twoBusinesses();
        $this->campaign('Both', [$list, $shopList], sent: 4, opened: 2, clicked: 1);
        $this->campaign('Loose', [$loose], sent: 2, opened: 2);
        $this->campaign('No list', [], sent: 1, opened: 0);
        $stats = fn (?BrainProject $project) => $this->outcome($project, AnalyticsAgent::class, 'fetch_campaign_stats')['data'];
        $ofBoth = ['totalSent' => 1, 'delivered' => 4, 'uniqueOpens' => 2, 'uniqueClicks' => 1, 'openRate' => 50.0, 'clickRate' => 25.0];

        $this->assertSame($ofBoth, $stats($gapli));
        $this->assertSame($ofBoth, $stats($shop));
        $this->assertSame([3, 7, 4, 1], array_slice(array_values($stats(null)), 0, 4));
    }

    public function test_to_project_lists_leaves_the_query_alone_without_a_project(): void
    {
        $this->project('GAPLI');
        $query = Message::where('user_id', $this->user->id);

        $this->assertSame($query->toSql(), app(ProjectLists::class)->toProjectLists($query->clone())->toSql());
    }

    public function test_people_who_left_count_among_those_who_left(): void
    {
        [$gapli, $shop, $list, $shopList] = $this->twoBusinesses();
        $this->leaves($list, 'unsubscribed', 'unsubscribed');
        $this->leaves($list, 'bounced', 'bounced');
        $this->leaves($shopList, 'bounced', 'bounced');
        $stats = fn (?BrainProject $project) => array_slice($this->outcome($project, AnalyticsAgent::class, 'fetch_subscriber_stats')['data'], 0, 5);

        $this->assertSame(['total' => 5, 'active' => 5, 'newSubs' => 5, 'unsubs' => 1, 'bounced' => 1], $stats($gapli));
        $this->assertSame(['total' => 2, 'active' => 2, 'newSubs' => 2, 'unsubs' => 0, 'bounced' => 1], $stats($shop));
        $this->assertSame(['total' => 14, 'active' => 11, 'newSubs' => 14, 'unsubs' => 1, 'bounced' => 2], $stats(null));
    }

    public function test_trends_and_quick_numbers_are_the_projects(): void
    {
        [$gapli, , $list, $shopList] = $this->twoBusinesses();
        $this->campaign('Gapli', [$list], sent: 3, opened: 3);
        $this->campaign('Shop', [$shopList], sent: 2, opened: 1);
        $trends = fn (?BrainProject $project) => $this->outcome($project, AnalyticsAgent::class, 'analyze_trends')['message'];

        $this->assertStringContainsString(__('brain.analytics.trends_opens', ['recent' => 3, 'previous' => 0, 'pct' => 0]), $trends($gapli));
        $this->assertStringContainsString(__('brain.analytics.trends_subs', ['recent' => 7, 'previous' => 0, 'pct' => 0]), $trends($gapli));
        $this->assertStringContainsString(__('brain.analytics.trends_opens', ['recent' => 4, 'previous' => 0, 'pct' => 0]), $trends(null));
        $this->assertStringContainsString(__('brain.analytics.trends_subs', ['recent' => 14, 'previous' => 0, 'pct' => 0]), $trends(null));

        $this->assertStringContainsString('Subscribers: 7 (active: 7), Lists: 1, Sent: 1', $this->advice($gapli, AnalyticsAgent::class));
        $this->assertStringContainsString('Subscribers: 14 (active: 14), Lists: 3, Sent: 2', $this->advice(null, AnalyticsAgent::class));
    }

    public function test_the_ai_usage_is_the_projects(): void
    {
        [$gapli, $shop] = $this->twoBusinesses();
        $this->executions($gapli, 2);
        $this->executions($shop, 3, 'crm');
        $usage = fn (?BrainProject $project) => $this->outcome($project, AnalyticsAgent::class, 'ai_usage_report')['message'];

        $this->assertStringContainsString(__('brain.analytics.ai_usage_exec', ['total' => 2, 'success' => 2, 'errors' => 0]), $usage($gapli));
        $this->assertStringNotContainsString('crm: ', $usage($gapli));
        $this->assertStringContainsString(__('brain.analytics.ai_usage_exec', ['total' => 5, 'success' => 5, 'errors' => 0]), $usage(null));
        $this->assertStringContainsString('crm: 3x', $usage(null));
    }

    public function test_the_revenue_agent_reads_the_ledger_of_the_project(): void
    {
        [$gapli, $shop, $list, $shopList] = $this->twoBusinesses();
        foreach ([[$gapli, $list, 'Gapli promo', 10000], [$shop, $shopList, 'Shop promo', 3000]] as [$project, $of, $subject, $amount]) {
            $this->sale($project, $amount, [
                'attributed_message_id' => $this->campaign($subject, [$of])->id, 'attribution_type' => 'click',
                'subscriber_id' => $of->subscribers()->value('subscribers.id'),
            ]);
        }
        $this->sale(null, 500);

        $this->assertSame(1, $this->outcome($gapli, RevenueAgent::class, 'revenue_summary')['data']['count']);
        $this->assertSame(10000, $this->outcome($gapli, RevenueAgent::class, 'revenue_summary')['data']['attributed_minor']);
        $this->assertSame(3, $this->outcome(null, RevenueAgent::class, 'revenue_summary')['data']['count']);

        $this->assertSame(['Gapli promo'], array_column($this->outcome($gapli, RevenueAgent::class, 'campaign_revenue')['data'], 'subject'));
        $this->assertSame(['Gapli promo', 'Shop promo'], array_column($this->outcome(null, RevenueAgent::class, 'campaign_revenue')['data'], 'subject'));

        $this->assertCount(1, $this->outcome($gapli, RevenueAgent::class, 'subscriber_ltv')['data']);
        $this->assertCount(2, $this->outcome(null, RevenueAgent::class, 'subscriber_ltv')['data']);

        $this->assertStringContainsString('Total: 100.00 (1 transactions), attributed to campaigns: 100.00', $this->advice($gapli, RevenueAgent::class));
        $this->assertStringContainsString('Total: 135.00 (3 transactions), attributed to campaigns: 130.00', $this->advice(null, RevenueAgent::class));
    }

    public function test_crm_numbers_stay_account_numbers_and_say_so(): void
    {
        [$gapli] = $this->twoBusinesses();
        $this->crm();

        $this->assertStringContainsString('- Tags: 0 (whole account), CRM Contacts: 1 (whole account), Automations: 0 (whole account)', $this->advice($gapli, SegmentationAgent::class));
        $this->assertStringContainsString("- Tags: 0, CRM Contacts: 1, Automations: 0\n", $this->advice(null, SegmentationAgent::class));

        // What the owner reads says it in the owner's language
        $texts = [
            [SegmentationAgent::class, 'analyze_score_distribution', __('brain.segmentation.score_segments', ['total' => 1])],
            [CrmAgent::class, 'search_contacts', __('brain.crm.contacts_found', ['count' => 1])],
            [CrmAgent::class, 'score_analysis', __('brain.crm.score_header')],
            [CrmAgent::class, 'pipeline_summary', __('brain.crm.pipeline_header', ['name' => 'Sales'])],
        ];
        foreach ($texts as [$agent, $action, $header]) {
            $this->assertStringStartsWith("{$header} (whole account)\n", $this->outcome($gapli, $agent, $action)['message']);
            $this->assertStringStartsWith("{$header}\n", $this->outcome(null, $agent, $action)['message']);
        }

        foreach (['en', 'pl', 'de', 'es'] as $locale) {
            $this->assertMatchesRegularExpression('/^ \(.+\)$/', trans('brain.projects.of_whole_account', [], $locale));
        }
    }

    public function test_segments_are_suggested_from_the_people_of_the_project(): void
    {
        [$gapli, , $list, $shopList] = $this->twoBusinesses();
        $this->crm();
        $tag = Tag::create(['name' => 'vip', 'user_id' => $this->user->id]);
        $tag->subscribers()->attach([...$list->subscribers()->limit(2)->pluck('subscribers.id'), ...$shopList->subscribers()->pluck('subscribers.id')]);
        $prompt = function (?BrainProject $project) {
            $this->prompts = [];
            $this->outcome($project, SegmentationAgent::class, 'suggest_segments');

            return $this->promptWith('suggest segments');
        };

        $this->assertStringContainsString("Subscribers: 7 (active: 7)\nCRM Contacts: 1 (hot leads: 1) (whole account)\nExisting tags: vip: 2\n", $prompt($gapli));
        $this->assertStringContainsString("Subscribers: 15 (active: 15)\nCRM Contacts: 1 (hot leads: 1)\nExisting tags: vip: 5\n", $prompt(null));

        $this->assertStringContainsString('**vip**: 2 (28.6%)', $this->outcome($gapli, SegmentationAgent::class, 'analyze_tag_distribution')['message']);
        $this->assertStringContainsString('**vip**: 5 (33.3%)', $this->outcome(null, SegmentationAgent::class, 'analyze_tag_distribution')['message']);
    }

    public function test_the_tags_of_a_project_are_those_its_people_carry(): void
    {
        [$gapli, , $list, $shopList] = $this->twoBusinesses();
        $tag = fn (string $name, $people) => Tag::create(['name' => $name, 'user_id' => $this->user->id])->subscribers()->attach($people->pluck('id'));
        // More of the other business's tags than the prompt has room for, and all of them older
        for ($i = 1; $i <= 11; $i++) {
            $tag("shop{$i}", $shopList->subscribers()->get());
        }
        $tag('few', $list->subscribers()->limit(1)->get());
        $tag('many', $list->subscribers()->limit(4)->get());
        $tag('left', collect([$this->leaves($list)]));
        $tags = function (?BrainProject $project) {
            $this->prompts = [];
            $this->outcome($project, SegmentationAgent::class, 'suggest_segments');

            return str($this->promptWith('suggest segments'))->betweenFirst('Existing tags: ', "\n")->toString();
        };

        $this->assertSame('many: 4, few: 1', $tags($gapli));
        $this->assertSame(implode(', ', array_map(fn (int $i) => "shop{$i}: 3", range(1, 10))), $tags(null), 'the first ten, as before');
    }

    public function test_a_person_on_two_lists_of_the_project_is_one_person(): void
    {
        [$gapli, , $list] = $this->twoBusinesses();
        $second = $this->listIn($gapli, 'Second list', 1);
        $second->subscribers()->attach($list->subscribers()->firstOrFail()->id, ['status' => 'active', 'subscribed_at' => now()]);
        $goal = AiGoal::create([...$this->goalFields(), 'brain_project_id' => $gapli->id]);
        $settings = AiBrainSettings::getForUser($this->user->id);

        // 7 on the first list, 2 on the second, one of them on both
        $this->assertSame(8, CurrentProject::run($gapli, fn () => $this->currentValue($goal)));
        $this->assertSame(8, $this->autoContext($gapli, 'list')['total_subscribers']);
        $this->assertSame(8, $this->in($gapli, app(SituationAnalyzer::class), 'gatherContext', $this->user, $settings)['marketing']['total_subscribers']);
        $this->assertSame(8, $this->outcome($gapli, ListAgent::class, 'show_stats')['stats']['total_subscribers']);
        $this->assertSame(16, $this->autoContext(null, 'list')['total_subscribers'], 'the account sums its lists, as before');
    }

    public function test_the_statistics_of_all_lists_are_those_of_the_project(): void
    {
        [$gapli, , $list] = $this->twoBusinesses();
        $this->leaves($list);

        $this->assertSame(['total_lists' => 1, 'total_subscribers' => 6], $this->outcome($gapli, ListAgent::class, 'show_stats')['stats']);
        $this->assertEquals(['total_lists' => 3, 'total_subscribers' => 14], $this->outcome(null, ListAgent::class, 'show_stats')['stats']);
    }

    public function test_the_ab_tests_are_those_of_the_projects_campaigns(): void
    {
        [$gapli, , $list, $shopList] = $this->twoBusinesses();
        $test = fn (string $name, array $lists) => AbTest::create([
            'message_id' => $this->campaign($name, $lists)->id, 'user_id' => $this->user->id, 'name' => $name, 'status' => 'draft',
            'test_type' => 'subject', 'winning_metric' => 'open_rate', 'sample_percentage' => 20, 'test_duration_hours' => 24,
        ]);
        $test('Gapli test', [$list]);
        $test('Draft test', []);
        $this->travel(1)->minutes();
        $test('Shop test', [$shopList]);

        $ofGapli = $this->outcome($gapli, CampaignAgent::class, 'list_ab_tests')['message'];
        $this->assertStringContainsString('Gapli test', $ofGapli);
        $this->assertStringContainsString('Draft test', $ofGapli, 'a draft gets its lists only when it is sent');
        $this->assertStringNotContainsString('Shop test', $ofGapli);
        $this->assertStringContainsString('Shop test', $this->outcome(null, CampaignAgent::class, 'list_ab_tests')['message']);

        $this->assertStringNotContainsString('Shop test', $this->outcome($gapli, CampaignAgent::class, 'check_ab_results')['message']);
        $this->assertStringContainsString('Shop test', $this->outcome(null, CampaignAgent::class, 'check_ab_results')['message']);
    }

    // --- Planning ---

    public function test_the_context_of_the_analysis_is_the_projects(): void
    {
        [$gapli, $shop, $list] = $this->twoBusinesses();
        $this->leaves($list);
        $this->crm();
        foreach ([[$gapli, 1], [$shop, 2], [null, 4]] as [$project, $number]) {
            $name = $project?->name ?? 'none';
            $this->executions($project, $number);
            for ($i = 0; $i < $number; $i++) {
                $this->plan($project, 'completed');
            }
            $this->sale($project, $number * 1000);
            $this->snapshot($project, "Campaign of {$name}", 10 * $number);
            AiGoal::create(['user_id' => $this->user->id, 'title' => "Goal of {$name}", 'status' => 'active', 'brain_project_id' => $project?->id]);
            AiCampaignCalendar::create([
                'user_id' => $this->user->id, 'week_start' => now()->startOfWeek(), 'planned_date' => now()->addDay(), 'campaign_type' => 'newsletter',
                'topic' => "Topic of {$name}", 'status' => 'draft', 'brain_project_id' => $project?->id,
            ]);
            $this->entry("Entry of {$name}", $project);
        }
        $analyzer = app(SituationAnalyzer::class);
        $context = fn (?BrainProject $project) => $this->in($project, $analyzer, 'gatherContext', $this->user, AiBrainSettings::getForUser($this->user->id));

        $own = $context($gapli);
        $this->assertSame(['total_subscribers' => 6, 'list_count' => 1, 'recent_campaigns' => 1], $own['marketing']);
        $this->assertEquals(1, $own['recent_activity']['total_executions']);
        $this->assertSame(1, $own['plans']['completed_recent']);
        $this->assertSame(10.0, $own['revenue']['last_30d_total']);
        $this->assertSame(['Goal of GAPLI'], array_column($own['goals']['goals'], 'title'));
        $this->assertSame(['Campaign of GAPLI'], array_column($own['campaign_performance']['recent_campaigns'], 'title'));
        $this->assertStringContainsString('Topic of GAPLI', $own['campaign_calendar']);
        $this->assertStringNotContainsString('Topic of Shop', $own['campaign_calendar']);
        $this->assertSame(2, $own['knowledge_entries'], 'its own and the shared one');
        $this->assertSame(['total_contacts' => 1, 'hot_leads' => 1, 'open_deals' => 1], $own['crm (whole account)']);
        $this->assertArrayNotHasKey('crm', $own);

        $all = $context(null);
        $this->assertEquals(['total_subscribers' => 14, 'list_count' => 3, 'recent_campaigns' => 7], $all['marketing']);
        $this->assertEquals(7, $all['recent_activity']['total_executions']);
        $this->assertSame(7, $all['plans']['completed_recent']);
        $this->assertSame(70.0, $all['revenue']['last_30d_total']);
        $this->assertCount(3, $all['goals']['goals']);
        $this->assertCount(3, $all['campaign_performance']['recent_campaigns']);
        $this->assertStringContainsString('Topic of Shop', $all['campaign_calendar']);
        $this->assertSame(3, $all['knowledge_entries']);
        $this->assertSame(['total_contacts' => 1, 'hot_leads' => 1, 'open_deals' => 1], $all['crm']);

        $this->prompts = [];
        CurrentProject::run($gapli, fn () => $analyzer->analyze($this->user));
        $this->assertStringContainsString('"crm (whole account)": {', $this->prompts[0]);
    }

    public function test_the_open_plans_and_the_earning_campaigns_of_the_analysis_are_the_projects(): void
    {
        [$gapli, $shop, $list, $shopList] = $this->twoBusinesses();
        foreach ([[$gapli, $list, 1], [$shop, $shopList, 2]] as [$project, $of, $number]) {
            for ($i = 0; $i < $number; $i++) {
                $this->plan($project, 'pending_approval');
                $this->plan($project, 'failed');
            }
            $this->sale($project, $number * 1000, ['attributed_message_id' => $this->campaign("{$project->name} promo", [$of])->id, 'attribution_type' => 'click']);
        }
        $context = fn (?BrainProject $project) => $this->in($project, app(SituationAnalyzer::class), 'gatherContext', $this->user, AiBrainSettings::getForUser($this->user->id));

        $own = $context($gapli);
        $this->assertSame(1, $own['plans']['pending']);
        $this->assertSame(1, $own['plans']['failed_recent']);
        $this->assertSame(10.0, $own['revenue']['attributed_to_campaigns']);
        $this->assertSame(['GAPLI promo'], array_column($own['revenue']['top_earning_campaigns'], 'subject'));

        $all = $context(null);
        $this->assertSame([3, 3], [$all['plans']['pending'], $all['plans']['failed_recent']]);
        $this->assertSame(30.0, $all['revenue']['attributed_to_campaigns']);
        $this->assertSame(['Shop promo', 'GAPLI promo'], array_column($all['revenue']['top_earning_campaigns'], 'subject'));
    }

    public function test_the_week_of_a_project_is_planned_from_its_numbers_and_linked_to_its_goal(): void
    {
        [$gapli, $shop] = $this->twoBusinesses();
        $goals = [];
        foreach ([$gapli, $shop, null] as $project) {
            $name = $project?->name ?? 'none';
            $this->snapshot($project, "Campaign of {$name}", 10);
            $goals[$name] = AiGoal::create(['user_id' => $this->user->id, 'title' => "Goal of {$name}", 'status' => 'active', 'brain_project_id' => $project?->id]);
            $this->travel(1)->minutes();
        }
        $this->fakeModel(["planning the upcoming week's email campaigns" => '[{"planned_day": 2, "campaign_type": "newsletter", "topic": "News"}]']);
        $plan = function (?BrainProject $project) {
            $this->prompts = [];
            CurrentProject::run($project, fn () => app(CampaignCalendarService::class)->generateWeeklyPlan($this->user));

            return [$this->prompts[0], AiCampaignCalendar::latest('id')->first()->ai_goal_id];
        };

        [$prompt, $goalId] = $plan($gapli);
        $this->assertSame($goals['GAPLI']->id, $goalId);
        $this->assertStringContainsString("- Total subscribers: 7\n- Active goals: Goal of GAPLI (medium)\n- Recent performance: Campaign of GAPLI: OR", $prompt);
        $this->assertStringNotContainsString('Campaign of Shop', $prompt);

        [$prompt, $goalId] = $plan(null);
        $this->assertSame($goals['none']->id, $goalId, 'the latest goal of any project, as before');
        $this->assertStringContainsString("- Total subscribers: 14\n", $prompt);
        $this->assertStringContainsString('Goal of Shop', $prompt);
        $this->assertStringContainsString('Campaign of Shop', $prompt);
    }

    public function test_the_allocator_measures_the_campaigns_of_the_project(): void
    {
        [$gapli, $shop, $list, $shopList] = $this->twoBusinesses();
        foreach ([[$gapli, $list, 1000], [$shop, $shopList, 9000]] as [$project, $of, $amount]) {
            $message = $this->campaign('News', [$of]);
            $plan = $this->plan($project, 'completed');
            $this->snapshot($project, 'News', 10, ['ai_action_plan_id' => $plan->id, 'message_id' => $message->id]);
            $this->sale($project, $amount, ['attributed_message_id' => $message->id]);
            AiCampaignCalendar::create([
                'user_id' => $this->user->id, 'week_start' => now()->startOfWeek(), 'planned_date' => now()->subDay(), 'campaign_type' => 'newsletter',
                'topic' => 'News', 'status' => 'completed', 'metadata' => ['plan_id' => $plan->id], 'brain_project_id' => $project->id,
            ]);
        }
        $measured = fn (?BrainProject $project) => $this->in($project, app(AllocationService::class), 'measureArms', $this->user)['newsletter'];

        $this->assertEquals(['rpm_mean' => 100, 'revenue' => 10, 'delivered' => 100, 'sample' => 1], $measured($gapli));
        $this->assertEquals(['rpm_mean' => 500, 'revenue' => 100, 'delivered' => 200, 'sample' => 2], $measured(null));
    }

    public function test_tasks_are_scored_by_the_history_of_the_project(): void
    {
        [$gapli, $shop] = $this->twoBusinesses();
        $this->executions($shop, 2, 'crm');
        $this->executions($gapli, 1, 'list');
        foreach ([$gapli, $shop] as $project) {
            AiGoal::create(['user_id' => $this->user->id, 'title' => "Goal of {$project->name}", 'status' => 'active', 'brain_project_id' => $project->id]);
        }
        $context = fn (?BrainProject $project) => $this->in($project, app(TaskScorer::class), 'gatherScoringContext', $this->user);

        $own = $context($gapli);
        $this->assertSame(['list'], array_keys($own['last_executions']));
        $this->assertSame(['Goal of GAPLI'], array_column($own['active_goals'], 'title'));
        $this->assertSame(['list'], array_column($own['recent_tasks'], 'agent'));
        $this->assertSame(7, $own['total_subscribers']);

        $all = $context(null);
        $this->assertSame(['list', 'crm'], array_keys($all['last_executions']));
        $this->assertCount(2, $all['active_goals']);
        $this->assertCount(3, $all['recent_tasks']);
        $this->assertSame(14, $all['total_subscribers']);
    }

    public function test_the_performance_told_to_a_model_is_the_projects(): void
    {
        [$gapli, $shop] = $this->twoBusinesses();
        $this->snapshot($gapli, 'Gapli', 10);
        $this->snapshot($shop, 'Shop', 30);
        $told = fn () => app(PerformanceTracker::class)->getPerformanceContext($this->user);

        $this->assertSame([10.0, 'Gapli'], [CurrentProject::run($gapli, $told)['avg_open_rate'], CurrentProject::run($gapli, $told)['best_performing']]);
        $this->assertSame([20.0, 'Shop'], [$told()['avg_open_rate'], $told()['best_performing']]);
    }

    public function test_a_campaign_is_compared_with_the_campaigns_of_its_project(): void
    {
        [$gapli, $shop] = $this->twoBusinesses();
        foreach ([[$gapli, 10], [$shop, 40]] as [$project, $rate]) {
            for ($i = 0; $i < 3; $i++) {
                $this->snapshot($project, 'News', $rate);
            }
        }
        $average = fn () => (float) AiPerformanceSnapshot::getUserBenchmarks($this->user->id)['avg_open_rate'];

        $this->assertSame([10.0, 40.0, 25.0], [CurrentProject::run($gapli, $average), CurrentProject::run($shop, $average), $average()]);
    }

    // --- What was learned from sent campaigns ---

    /** @param  list<int>  $hours  one measured campaign for each, sent on that hour of the day */
    private function learned(?BrainProject $project, array $hours, float $openRate, string $agent, string $worked): void
    {
        foreach ($hours as $i => $hour) {
            $sentAt = now()->startOfWeek()->subWeeks($i + 1)->addDays($project ? 1 : 3)->setTime($hour, 0);
            $this->snapshot($project, 'News', $openRate, [
                'agent_type' => $agent, 'campaign_sent_at' => $sentAt, 'what_worked' => [$worked],
                'benchmark_comparison' => ['open_rate' => ['diff' => 5]],
                'experiment_dimensions' => ['send_hour' => $hour, 'send_day' => $sentAt->format('l')],
            ]);
        }
    }

    public function test_the_learned_signals_and_the_best_hour_are_the_projects(): void
    {
        [$gapli, $shop] = $this->twoBusinesses();
        $this->learned($gapli, [9, 9, 9], 20, 'campaign', 'Short subject lines');
        $this->learned($shop, [18, 18, 18], 50, 'message', 'Photos of products');
        $learner = app(PerformanceLearner::class);
        $signals = function (?BrainProject $project) use ($learner) {
            $signals = CurrentProject::run($project, fn () => $learner->getTuningSignals($this->user));

            return [$signals['total_campaigns_analyzed'], $signals['avg_rates']['open_rate'], $signals['best_hours'][0]['hour'], array_column($signals['winning_types'], 'type')];
        };
        $best = fn (?BrainProject $project) => CurrentProject::run($project, fn () => $learner->getBestSendTime($this->user));

        $this->assertSame([3, 20.0, 9, ['campaign']], $signals($gapli));
        $this->assertSame([3, 50.0, 18, ['message']], $signals($shop));
        $this->assertSame([6, 35.0, 18], array_slice($signals(null), 0, 3));

        $this->assertSame([9, 3], [$best($gapli)['hour'], $best($gapli)['sample']]);
        $this->assertSame([18, 3], [$best($shop)['hour'], $best($shop)['sample']]);
        $this->assertSame([18, 6], [$best(null)['hour'], $best(null)['sample']]);
    }

    public function test_a_project_with_too_few_campaigns_learned_nothing_yet(): void
    {
        [$gapli, $shop] = $this->twoBusinesses();
        $this->learned($gapli, [9, 9], 20, 'campaign', 'Short subject lines');
        $this->learned($shop, [18, 18, 18, 18], 50, 'message', 'Photos of products');
        $learner = app(PerformanceLearner::class);

        $this->assertSame(['has_data' => false], CurrentProject::run($gapli, fn () => $learner->getTuningSignals($this->user)));
        $this->assertNull(CurrentProject::run($gapli, fn () => $learner->getBestSendTime($this->user)));
        $this->assertSame(6, $learner->getTuningSignals($this->user)['total_campaigns_analyzed']);
        $this->assertSame(6, $learner->getBestSendTime($this->user)['sample']);
    }

    public function test_the_readers_of_the_learned_signals_get_the_projects(): void
    {
        [$gapli, $shop] = $this->twoBusinesses();
        $new = $this->project('New');
        $this->learned($gapli, [9, 9, 9], 20, 'campaign', 'Short subject lines');
        $this->learned($shop, [18, 18, 18], 50, 'message', 'Photos of products');
        $settings = AiBrainSettings::getForUser($this->user->id);
        $readers = [
            'analyzer' => fn (?BrainProject $project) => $this->in($project, app(SituationAnalyzer::class), 'gatherContext', $this->user, $settings)['performance_insights'] ?? '',
            'calendar' => function (?BrainProject $project) {
                $this->prompts = [];
                CurrentProject::run($project, fn () => app(CampaignCalendarService::class)->generateWeeklyPlan($this->user));

                return $this->prompts[0];
            },
            'scorer' => function (?BrainProject $project) {
                $signals = $this->in($project, app(TaskScorer::class), 'gatherPerformanceSignals', $this->user);

                return app(PerformanceLearner::class)->formatAsPromptContext($signals);
            },
        ];

        foreach ($readers as $name => $read) {
            $own = $read($gapli);
            $this->assertStringContainsString('(from 3 recent campaigns)', $own, $name);
            $this->assertStringContainsString('Best send hours: 9:00', $own, $name);
            $this->assertStringNotContainsString('18:00', $own, $name);
            $this->assertStringNotContainsString('recent campaigns) ---', $read($new), $name);
            $this->assertStringContainsString('(from 6 recent campaigns)', $read(null), $name);
        }
    }

    // --- The context the agents get for a task of a run ---

    private function autoContext(?BrainProject $project, string $agent): array
    {
        return CurrentProject::run($project, fn () => app(AgentOrchestrator::class)->gatherAutoContext($this->user, $agent));
    }

    private function abTest(string $status, array $lists): void
    {
        AbTest::create([
            'message_id' => $this->campaign('Tested', $lists)->id, 'user_id' => $this->user->id, 'name' => 'Test', 'status' => $status,
            'test_type' => 'subject', 'winning_metric' => 'open_rate', 'sample_percentage' => 20, 'test_duration_hours' => 24,
        ]);
    }

    public function test_the_context_of_the_agents_is_the_projects(): void
    {
        [$gapli, $shop, $list, $shopList] = $this->twoBusinesses();
        $this->leaves($list);
        $this->crm();
        foreach ([$gapli, $shop, null] as $project) {
            $this->plan($project, 'completed')->update(['title' => 'Topic of '.($project?->name ?? 'none')]);
        }
        $this->abTest('running', [$list]);
        $this->abTest('completed', []);
        $this->abTest('running', [$shopList]);

        $own = $this->autoContext($gapli, 'analytics');

        $this->assertSame(6, $own['total_subscribers']);
        $this->assertSame(['Gapli list', 'Loose', 'Shop list'], array_column($own['lists'], 'name'), 'every list, the own ones first');
        $this->assertSame(['Topic of GAPLI'], $own['recent_topics']);
        $this->assertSame([1, 1, 1], [$own['hot_leads'], $own['open_deals'], $own['total_contacts']]);
        $this->assertSame('hot_leads, open_deals and total_contacts are CRM numbers (whole account)', $own['crm_note']);
        $this->assertSame(['running' => 1, 'completed' => 1], $own['ab_tests'], 'a draft without a list yet counts too');
        $this->assertSame(['total' => 0, 'active' => 0, 'rules' => []], $own['automations']);
        $this->assertSame('automations are not divided by project (whole account)', $own['automations_note']);

        // No such numbers, no note
        $this->assertArrayNotHasKey('crm_note', $this->autoContext($gapli, 'campaign'));
        $this->assertArrayNotHasKey('automations_note', $this->autoContext($gapli, 'crm'));

        // The model reads it in the prompt of the plan
        $this->prompts = [];
        CurrentProject::run($gapli, fn () => app(AgentOrchestrator::class)->executeCronTask(
            ['agent' => 'segmentation', 'title' => 'Tag people', 'action' => 'Tag people', 'parameters' => []],
            $this->user,
        ));
        $this->assertStringContainsString('CRM numbers (whole account)"', implode("\n", $this->prompts));
        $this->assertStringContainsString('divided by project (whole account)"', implode("\n", $this->prompts));
    }

    /** The whole array, so that nothing is added, renamed or moved. */
    private function accountContext(array $lists): array
    {
        return [
            'lists' => $lists,
            'total_subscribers' => array_sum(array_column($lists, 'subscribers_count')),
            'recent_topics' => ['First topic', 'Second topic'],
            'hot_leads' => 1,
            'open_deals' => 1,
            'total_contacts' => 1,
            'automations' => ['total' => 0, 'active' => 0, 'rules' => []],
            'ab_tests' => ['running' => 2, 'completed' => 0],
        ];
    }

    public function test_the_context_of_the_agents_is_unchanged_without_projects(): void
    {
        [$big, $small] = [$this->listIn(null, 'Big', 3), $this->listIn(null, 'Small', 2)];
        $this->leaves($small);
        $this->crm();
        $this->plan(null, 'completed')->update(['title' => 'First topic']);
        $this->plan(null, 'completed')->update(['title' => 'Second topic']);
        $this->abTest('running', [$big]);
        $this->abTest('running', []);

        $this->assertSame(
            json_encode($this->accountContext([
                ['id' => $big->id, 'name' => 'Big', 'subscribers_count' => 3],
                ['id' => $small->id, 'name' => 'Small', 'subscribers_count' => 2],
            ])),
            json_encode($this->autoContext(null, 'analytics')),
        );
    }

    public function test_the_context_of_the_agents_is_unchanged_without_a_current_project(): void
    {
        $gapli = $this->project('GAPLI');
        [$own, $loose] = [$this->listIn($gapli, 'Gapli list', 3), $this->listIn(null, 'Loose', 2)];
        $this->leaves($own);
        $this->crm();
        $this->plan($gapli, 'completed')->update(['title' => 'First topic']);
        $this->plan(null, 'completed')->update(['title' => 'Second topic']);
        $this->abTest('running', [$own]);
        $this->abTest('running', [$loose]);

        $this->assertSame(
            json_encode($this->accountContext([
                ['id' => $own->id, 'name' => 'Gapli list', 'subscribers_count' => 3, 'suffix' => ' [project: GAPLI]'],
                ['id' => $loose->id, 'name' => 'Loose', 'subscribers_count' => 2],
            ])),
            json_encode($this->autoContext(null, 'analytics')),
        );
    }

    public function test_research_tasks_say_that_the_crm_is_the_whole_accounts(): void
    {
        $gapli = $this->project('GAPLI');
        $this->crm();
        CrmCompany::create(['user_id' => $this->user->id, 'name' => 'Company']);
        AiBrainSettings::getForUser($this->user->id)->update(['serpapi_api_key' => 'test', 'perplexity_api_key' => 'test']);
        $tasks = fn (?BrainProject $project) => CurrentProject::run($project, fn () => ResearchSkill::getSuggestedTasks($this->user));

        [$companies, $leads] = $tasks($gapli);
        $this->assertStringContainsString('1 companies in CRM (whole account) that are', $companies['action']);
        $this->assertStringContainsString('1 hot leads (whole account) to', $leads['action']);
        $this->assertStringEndsWith(' (whole account)', $companies['title']);
        $this->assertStringEndsWith(' (whole account)', $leads['title']);
        $this->assertStringNotContainsString('whole account', json_encode($tasks(null)));
    }

    // --- Goals in an answer ---

    public function test_the_goals_of_an_answer_are_the_projects_or_say_whose_they_are(): void
    {
        $gapli = $this->project('GAPLI [pl]');
        AiGoal::create(['user_id' => $this->user->id, 'title' => 'Own', 'priority' => 'high', 'status' => 'active', 'brain_project_id' => $gapli->id]);
        AiGoal::create(['user_id' => $this->user->id, 'title' => 'General', 'priority' => 'low', 'status' => 'active']);
        $planner = app(GoalPlanner::class);

        $context = CurrentProject::run($gapli, fn () => $planner->getActiveGoalsContext($this->user));
        $this->assertStringContainsString("- [high] Own (0% complete)\n", $context);
        $this->assertStringNotContainsString('General', $context);
        $summary = CurrentProject::run($gapli, fn () => $planner->getGoalsSummary($this->user));
        $this->assertSame([1, ['Own']], [$summary['total'], array_column($summary['goals'], 'title')]);

        $context = $planner->getActiveGoalsContext($this->user);
        $this->assertStringContainsString("- [high] Own [project: GAPLI (pl)] (0% complete)\n- [low] General (0% complete)\n", $context);
        $summary = $planner->getGoalsSummary($this->user);
        $this->assertSame(2, $summary['total']);
        $this->assertSame('GAPLI (pl)', $summary['goals'][0]['project']);
        $this->assertArrayNotHasKey('project', $summary['goals'][1]);
    }

    public function test_an_account_with_only_archived_projects_is_told_no_project_names(): void
    {
        $old = $this->project('Old', ['archived_at' => now()]);
        $this->listIn($old, 'Old list', 2);
        $this->listIn(null, 'Loose', 3);
        AiGoal::create([...$this->goalFields(), 'title' => 'Own', 'brain_project_id' => $old->id]);
        AiGoal::create([...$this->goalFields(), 'title' => 'General']);
        $planner = app(GoalPlanner::class);

        $this->assertStringNotContainsString('[project:', $planner->getActiveGoalsContext($this->user));
        $this->assertStringNotContainsString('"project"', json_encode($planner->getGoalsSummary($this->user)));

        // Work that an archived project left behind counts as before too
        $this->assertSame(2, CurrentProject::run($old, fn () => $planner->getGoalsSummary($this->user))['total']);
        $this->assertSame(5.0, CurrentProject::run($old, fn () => app(GoalOutcomeService::class)->computeMetric($this->user, 'subscribers')));
    }

    // --- The weekly digest ---

    /** @return array{0: BrainProject, 1: BrainProject} two businesses with a different week each */
    private function twoWeeks(): array
    {
        [$gapli, $shop, $list, $shopList] = $this->twoBusinesses();
        $this->campaign('Gapli 1', [$list], sent: 4, opened: 2, clicked: 1);
        $this->campaign('Gapli 2', [$list], sent: 3, opened: 0);
        $this->campaign('Shop 1', [$shopList], sent: 3, opened: 3);
        $this->leaves($shopList, 'unsubscribed', 'unsubscribed');
        foreach ([[$gapli, 1], [$shop, 2], [null, 4]] as [$project, $number]) {
            $this->executions($project, $number);
            $this->plan($project, 'completed');
            $this->sale($project, $number * 1000);
            $this->snapshot($project, 'Campaign of '.($project?->name ?? 'none'), 10);
            AiGoal::create(['user_id' => $this->user->id, 'title' => 'Goal of '.($project?->name ?? 'none'), 'status' => 'completed', 'brain_project_id' => $project?->id]);
        }
        $this->crm();

        return [$gapli, $shop];
    }

    private function digestData(): array
    {
        $digests = array_values(array_filter($this->prompts, fn (string $prompt) => str_contains($prompt, 'performance digest')));
        $this->assertCount(1, $digests);

        return json_decode(str($digests[0])->between("METRICS DATA:\n", "\n\nGenerate a concise")->toString(), true);
    }

    public function test_each_block_of_the_digest_holds_the_numbers_of_its_project(): void
    {
        $this->twoWeeks();

        app(WeeklyDigestService::class)->generateDigest($this->user);

        $data = $this->digestData();
        [$gapli, $shop] = $data['projects'];
        $numbers = fn (array $block) => [
            $block['current']['campaigns']['sent'], $block['current']['campaigns']['opens'], $block['current']['campaigns']['clicks'],
            $block['current']['subscribers']['total'], $block['current']['subscribers']['new'], $block['current']['subscribers']['unsubscribed'],
            $block['current']['ai_usage']['executions'], $block['current']['ai_usage']['plans_completed'], $block['pnl']['revenue_total'],
        ];
        $this->assertSame(['GAPLI', 'Shop'], [$gapli['name'], $shop['name']]);
        $this->assertEquals([2, 2, 1, 7, 7, 0, 1, 1, 10], $numbers($gapli));
        $this->assertEquals([1, 3, 0, 2, 2, 1, 2, 1, 20], $numbers($shop));
        $this->assertEquals([3, 5, 1, 15, 15, 1, 7, 3, 70], $numbers($data));
        $this->assertGreaterThan($gapli['pnl']['ai_cost_usd'], $data['pnl']['ai_cost_usd']);
        $this->assertSame(1, $data['current']['crm']['total_contacts']);
        $this->assertCount(3, $data['top_campaigns']);
        $this->assertSame(3, $data['goal_progress']['total']);
    }

    public function test_a_report_asked_for_in_a_project_is_that_projects_and_not_the_accounts_digest(): void
    {
        [$gapli] = $this->twoWeeks();
        $service = app(WeeklyDigestService::class);

        CurrentProject::run($gapli, fn () => $service->generateDigest($this->user));

        $data = $this->digestData();
        $this->assertSame('GAPLI', $data['project']);
        $this->assertArrayNotHasKey('projects', $data);
        $this->assertSame([2, 7], [$data['current']['campaigns']['sent'], $data['current']['subscribers']['total']]);
        $this->assertSame(['Campaign of GAPLI'], array_column($data['top_campaigns'], 'title'));
        $this->assertSame(['Goal of GAPLI'], $data['goal_progress']['recent_completed']);
        $this->assertSame(1, $data['current']['crm (whole account)']['total_contacts']);
        $this->assertArrayHasKey('crm_new_contacts (whole account)', $data['trends']);
        $this->assertArrayNotHasKey('crm', $data['current']);
        $this->assertStringContainsString("its numbers are that project's only", $this->promptWith('performance digest'));

        // The account's own digest is still due, and the panel does not show this one as the account's
        $this->assertTrue($service->shouldSendDigest($this->user));
        $this->assertNull($service->getLastDigest($this->user));

        $service->generateDigest($this->user);
        $this->assertFalse($service->shouldSendDigest($this->user));
        $this->assertSame(15, $service->getLastDigest($this->user)['metrics']['subscribers']['total']);
        $this->assertSame([$gapli->id, null], AiBrainActivityLog::where('event_type', 'weekly_digest')->orderBy('id')->pluck('brain_project_id')->all());
    }

    public function test_the_activity_in_a_report_is_the_projects(): void
    {
        [$gapli, $shop] = $this->twoBusinesses();
        foreach ([[$gapli, 1], [$shop, 2], [null, 4]] as [$project, $number]) {
            for ($i = 0; $i < $number; $i++) {
                CurrentProject::run($project, fn () => AiBrainActivityLog::logEvent($this->user->id, 'cron_cycle', 'completed'));
            }
        }
        $activity = function (?BrainProject $project) {
            $this->prompts = [];
            CurrentProject::run($project, fn () => app(WeeklyDigestService::class)->generateDigest($this->user));

            return $this->digestData()['brain_activity'];
        };

        $this->assertSame(1, $activity($gapli)['cron_cycles']);
        $this->assertSame(7, $activity(null)['cron_cycles']);
    }

    public function test_a_report_built_without_a_model_names_the_project_and_whose_the_crm_is(): void
    {
        [$gapli] = $this->twoWeeks();
        AiIntegration::query()->delete();

        $report = CurrentProject::run($gapli, fn () => app(WeeklyDigestService::class)->generateDigest($this->user))['ai_report'];

        $this->assertStringStartsWith("📊 **Performance Digest** — GAPLI\n\n**Campaigns**: 2 sent", $report);
        $this->assertStringContainsString('**CRM** (whole account): 1 new contacts', $report);
    }

    // --- What the owner sees ---

    private function kpi(array $query = []): array
    {
        $data = $this->actingAs($this->user)->getJson(route('brain.api.kpi', $query))->assertOk()->json('data');

        return [
            $data['subscribers']['total'], $data['subscribers']['growth_this_week'], $data['campaigns']['count_30d'], $data['campaigns']['avg_open_rate'],
            $data['crm']['pipeline_value'], $data['revenue']['total_30d'], $data['revenue']['rpm_30d'], $data['brain']['plans_total_30d'],
        ];
    }

    public function test_the_kpis_of_the_panel_follow_the_project(): void
    {
        [$gapli, $shop, $list, $shopList] = $this->twoBusinesses();
        $this->crm();
        foreach ([[$gapli, $list, 4, 1000], [$shop, $shopList, 2, 4000]] as [$project, $of, $sent, $amount]) {
            $this->sale($project, $amount, ['attributed_message_id' => $this->campaign('News', [$of], $sent)->id]);
            $this->snapshot($project, 'News', $sent * 10);
            $this->plan($project, 'completed');
        }
        $account = [15, 15, 2, 30, 100, 50, 8333.33, 2];

        $this->assertEquals([7, 7, 1, 40, 100, 10, 2500, 1], $this->kpi(['project' => $gapli->id]));
        $this->assertEquals([3, 3, 1, 20, 100, 40, 20000, 1], $this->kpi(['project' => $shop->id]));
        $this->assertEquals($account, $this->kpi());
        $this->assertEquals($account, $this->kpi(['project' => 'none']));
    }

    public function test_the_comparisons_in_the_kpis_follow_the_project(): void
    {
        [$gapli, $shop, $list, $shopList] = $this->twoBusinesses();
        foreach ([[$gapli, $list, 2, 10, 1000], [$shop, $shopList, 1, 30, 2000]] as [$project, $of, $joined, $rate, $amount]) {
            // Joined last week
            Subscriber::whereKey($of->subscribers()->limit($joined)->pluck('subscribers.id'))->update(['created_at' => now()->subDays(10)]);
            $this->snapshot($project, 'Before', $rate, ['captured_at' => now()->subDays(45), 'click_rate' => $rate / 10]);
            $this->sale($project, $amount);
            $this->sale($project, $amount * 3, ['occurred_at' => now()->subDays(20), 'attributed_message_id' => $this->campaign('News', [$of])->id, 'attribution_type' => 'click']);
            $this->sale($project, $amount * 5, ['occurred_at' => now()->subDays(45)]);
        }
        // Sold by general work, to no campaign
        $this->sale(null, 4000);
        $kpi = function (array $query = []) {
            $data = $this->actingAs($this->user)->getJson(route('brain.api.kpi', $query))->assertOk()->json('data');

            return [
                'last week' => $data['subscribers']['growth_last_week'],
                'previous opens' => $data['campaigns']['prev_avg_open_rate'],
                'previous clicks' => $data['campaigns']['prev_avg_click_rate'],
                '7 days' => $data['revenue']['total_7d'],
                'previous 30 days' => $data['revenue']['prev_30d'],
                'share' => $data['revenue']['attributed_share'],
            ];
        };

        $this->assertEquals(['last week' => 2, 'previous opens' => 10, 'previous clicks' => 1, '7 days' => 10, 'previous 30 days' => 50, 'share' => 75], $kpi(['project' => $gapli->id]));
        $this->assertEquals(['last week' => 3, 'previous opens' => 20, 'previous clicks' => 2, '7 days' => 70, 'previous 30 days' => 150, 'share' => 56.3], $kpi());
    }

    public function test_the_kpis_refuse_what_is_no_active_project_of_the_user(): void
    {
        $archived = $this->project('Old', ['archived_at' => now()]);
        $this->project('GAPLI');

        foreach ([$this->foreignProject()->id, $archived->id, 999999, 'auto', 'GAPLI', ['1']] as $wrong) {
            $this->actingAs($this->user)->getJson(route('brain.api.kpi', ['project' => $wrong]))
                ->assertUnprocessable()->assertJsonValidationErrorFor('project');
        }
    }

    public function test_the_kpis_in_telegram_are_the_projects_and_name_it(): void
    {
        [$gapli] = $this->twoBusinesses();
        $gapli->update(['name' => 'GAPLI_pl']);
        AiBrainSettings::getForUser($this->user->id)->update(['telegram_chat_id' => self::CHAT]);
        foreach ([[$gapli, 10], [null, 30]] as [$project, $rate]) {
            $this->snapshot($project, 'News', $rate);
            $this->plan($project, 'completed');
        }
        $kpi = function (string $choice) {
            foreach (["/project {$choice}", '/kpi'] as $text) {
                app(TelegramBotService::class)->processUpdate(['message' => [
                    'message_id' => ++$this->sequence, 'chat' => ['id' => (int) self::CHAT], 'from' => ['username' => 'owner'], 'text' => $text,
                ]]);
            }

            return end($this->telegram);
        };
        $text = fn (int $people, int $rate, int $plans) => "📈 *KPI Snapshot*\n\n👥 Subscribers: *{$people}* (+{$people} this week)\n"
            ."📧 Open Rate: *{$rate}%* (30d avg)\n🖱️ Click Rate: *2%* (30d avg)\n🧠 Brain Efficiency: *100%* ({$plans}/{$plans} plans)";

        $this->assertSame("Project: GAPLI\\_pl\n".$text(7, 10, 1), $kpi('GAPLI_pl'));
        $this->assertSame($text(14, 20, 2), $kpi('none'));
    }
}

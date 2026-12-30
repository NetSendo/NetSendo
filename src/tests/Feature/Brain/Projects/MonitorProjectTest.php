<?php

namespace Tests\Feature\Brain\Projects;

use App\Models\AiActionPlan;
use App\Models\AiBrainActivityLog;
use App\Models\AiBrainSettings;
use App\Models\AiExecutionLog;
use App\Models\AiGoal;
use App\Models\AiPendingApproval;
use App\Models\AiPerformanceSnapshot;
use App\Models\ApiKey;
use App\Models\BrainProject;
use App\Models\CrmCompany;
use App\Models\CrmContact;
use App\Models\Subscriber;
use App\Models\User;
use App\Services\Brain\Operator\Enums\CallOutcome;
use App\Services\Brain\Projects\CurrentProject;
use App\Services\Brain\Skills\ResearchSkill;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Brain\Operator\Concerns\MakesOperatorRecords;
use Tests\Feature\Brain\Projects\Concerns\WorksWithProjects;
use Tests\Feature\Concerns\ActivatesGold;
use Tests\TestCase;

/** The Monitor shows everything, one project, or what has no project. */
class MonitorProjectTest extends TestCase
{
    use ActivatesGold;
    use MakesOperatorRecords;
    use RefreshDatabase;
    use WorksWithProjects;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        config(['netsendo.brain_tools.enabled' => true]);
        $this->withoutVite();
        $this->activateGold();
        $this->user = $this->brainUser();
    }

    // --- Rows ---

    private function log(?BrainProject $project, string $action, int $tokens = 0, string $status = 'success'): AiExecutionLog
    {
        return AiExecutionLog::create([
            'user_id' => $this->user->id, 'agent_type' => 'campaign', 'action' => $action, 'status' => $status,
            'tokens_input' => $tokens, 'tokens_output' => 0, 'model_used' => 'claude-opus-4-8', 'brain_project_id' => $project?->id,
        ]);
    }

    private function goal(?BrainProject $project, string $title): AiGoal
    {
        return AiGoal::create([...$this->goalFields(), 'title' => $title, 'status' => 'active', 'brain_project_id' => $project?->id]);
    }

    private function plan(?BrainProject $project, string $title, string $status = 'completed'): AiActionPlan
    {
        $plan = $this->planIn($project, 'campaign', [['select_audience', []]]);
        $plan->update(['title' => $title, 'status' => $status]);

        return $plan;
    }

    private function approval(?BrainProject $project, ?AiActionPlan $plan, string $title = ''): AiPendingApproval
    {
        return AiPendingApproval::create([
            'ai_action_plan_id' => $plan?->id, 'user_id' => $this->user->id, 'channel' => 'web', 'status' => 'pending',
            'summary' => $plan ? 'Plan' : json_encode(['type' => 'goal_proposal', 'title' => $title]),
            'expires_at' => now()->addDay(), 'brain_project_id' => $project?->id,
        ]);
    }

    private function activity(?BrainProject $project, string $type, string $status = 'completed'): AiBrainActivityLog
    {
        return AiBrainActivityLog::create([
            'user_id' => $this->user->id, 'event_type' => $type, 'status' => $status, 'brain_project_id' => $project?->id,
        ]);
    }

    private function snapshot(?BrainProject $project, string $title): AiPerformanceSnapshot
    {
        return AiPerformanceSnapshot::create([
            'user_id' => $this->user->id, 'campaign_title' => $title, 'agent_type' => 'campaign', 'sent_count' => 10,
            'open_rate' => 20, 'click_rate' => 2, 'captured_at' => now(), 'brain_project_id' => $project?->id,
        ]);
    }

    /**
     * One row of every kind for each of A, B and no project, and the same for another account.
     *
     * @return array{0: BrainProject, 1: BrainProject}
     */
    private function rowsOfThree(): array
    {
        [$a, $b] = [$this->project('A'), $this->project('B')];
        $owner = $this->user;

        foreach ([[$a, 'in A'], [$b, 'in B'], [null, 'loose']] as [$project, $title]) {
            $this->rows($project, $title);
        }

        $foreign = $this->foreignProject();
        $this->user = User::findOrFail($foreign->user_id);
        $this->rows($foreign, 'foreign');
        $this->rows(null, 'foreign');
        $this->user = $owner;

        return [$a, $b];
    }

    private function rows(?BrainProject $project, string $title): void
    {
        $this->log($project, $title);
        $this->goal($project, $title);
        $this->approval($project, $this->plan($project, $title));
        $this->activity($project, $title);
        $this->snapshot($project, $title);
    }

    /** What the lists of the Monitor hold: list => titles, sorted. */
    private function titles(array $query = []): array
    {
        $this->actingAs($this->user);
        $get = fn (string $route) => $this->getJson(route($route, $query))->assertOk();
        $monitor = $get('brain.api.monitor');
        $approvals = collect($get('brain.api.approvals.index')->json('approvals'));

        return array_map(fn ($titles) => collect($titles)->sort()->values()->all(), [
            'logs' => $get('brain.api.monitor.logs')->json('data.*.action'),
            'goals' => $get('brain.api.goals.index')->json('data.*.title'),
            'approvals' => $approvals->pluck('plan.title'),
            'plans' => $get('brain.api.plans.index')->json('data.*.title'),
            'activity' => $monitor->json('recent_activity.*.event_type'),
            'recent logs' => $monitor->json('recent_logs.*.action'),
            'snapshots' => $monitor->json('performance_snapshots.*.campaign_title'),
        ]);
    }

    /** @return array<string, array{string}> */
    public static function endpoints(): array
    {
        return [
            'monitor' => ['brain.api.monitor'],
            'logs' => ['brain.api.monitor.logs'],
            'goals' => ['brain.api.goals.index'],
            'approvals' => ['brain.api.approvals.index'],
            'plans' => ['brain.api.plans.index'],
            'tool state' => ['brain.operator.state'],
            'tool calls' => ['brain.operator.calls'],
        ];
    }

    // --- The filter ---

    public function test_the_monitor_shows_one_project_when_asked(): void
    {
        [$a, $b] = $this->rowsOfThree();

        foreach ([
            [['project' => $a->id], ['in A']],
            [['project' => $b->id], ['in B']],
            [['project' => 'none'], ['loose']],
            [[], ['in A', 'in B', 'loose']],
        ] as [$query, $expected]) {
            foreach ($this->titles($query) as $list => $titles) {
                $this->assertSame($expected, $titles, $list.' '.json_encode($query));
            }
        }
    }

    #[DataProvider('endpoints')]
    public function test_a_project_that_is_no_active_one_of_the_user_is_refused(string $route): void
    {
        $this->project('A');
        $archived = $this->project('Old', ['archived_at' => now()]);
        $this->actingAs($this->user);

        foreach ([$this->foreignProject()->id, $archived->id, 999999, 'auto', 'A', ['1']] as $wrong) {
            $this->getJson(route($route, ['project' => $wrong]))->assertUnprocessable()->assertJsonValidationErrorFor('project');
        }
    }

    public static function filteredEndpoints(): array
    {
        return [...self::endpoints(), 'numbers' => ['brain.api.kpi']];
    }

    /** A GET may carry a body, and input() of such a request prefers it to the address. */
    #[DataProvider('filteredEndpoints')]
    public function test_the_project_of_the_address_is_the_one_that_is_checked(string $route): void
    {
        $own = $this->project('A');
        $foreign = $this->foreignProject();
        $this->actingAs($this->user);
        $get = fn (int $address, int $body) => $this->json('GET', route($route, ['project' => $address]), ['project' => $body]);

        $refused = $this->getJson(route($route, ['project' => 999999]))->assertUnprocessable()->json();
        $this->assertSame($refused, $get($foreign->id, $own->id)->assertUnprocessable()->json());
        $get($own->id, $foreign->id)->assertOk();
    }

    public function test_goals_and_approvals_name_their_project(): void
    {
        $a = $this->project('A');
        $this->goal($a, 'Grow');
        $this->approval($a, $this->plan($a, 'Mail'));
        $this->approval($a, null, 'Win back');
        $this->actingAs($this->user);

        foreach ([[], ['project' => $a->id]] as $query) {
            $goals = $this->getJson(route('brain.api.goals.index', $query))->assertOk()->assertJsonCount(1, 'data');
            $this->assertSame('A', $goals->json('data.0.project'));
            $approvals = $this->getJson(route('brain.api.approvals.index', $query))->assertOk()->assertJsonCount(2, 'approvals');
            $this->assertSame(['A', 'A'], $approvals->json('approvals.*.project'));
            $this->assertEqualsCanonicalizing(['plan', 'goal_proposal'], $approvals->json('approvals.*.type'));
        }

        $this->getJson(route('brain.api.goals.index', ['project' => 'none']))->assertOk()->assertJsonCount(0, 'data');
        $this->getJson(route('brain.api.approvals.index', ['project' => 'none']))->assertOk()->assertJsonCount(0, 'approvals');
    }

    public function test_every_row_names_its_project_also_an_archived_one(): void
    {
        $this->project('A');
        $archived = $this->project('Old', ['archived_at' => now()]);
        $this->rows($archived, 'old');
        $this->rows(null, 'loose');
        $this->actingAs($this->user);
        $monitor = $this->getJson(route('brain.api.monitor'))->assertOk();

        foreach ([
            'logs' => $this->getJson(route('brain.api.monitor.logs'))->json('data'),
            'goals' => $this->getJson(route('brain.api.goals.index'))->json('data'),
            'approvals' => $this->getJson(route('brain.api.approvals.index'))->json('approvals'),
            'plans' => $this->getJson(route('brain.api.plans.index'))->json('data'),
            'activity' => $monitor->json('recent_activity'),
            'recent logs' => $monitor->json('recent_logs'),
            'snapshots' => $monitor->json('performance_snapshots'),
        ] as $list => $rows) {
            $this->assertCount(2, $rows, $list);
            $this->assertEqualsCanonicalizing(['Old', null], array_column($rows, 'project'), $list);
            $this->assertArrayNotHasKey('brain_project_id', $rows[0], $list);
        }
    }

    public function test_the_filter_works_together_with_the_others(): void
    {
        [$a, $b] = [$this->project('A'), $this->project('B')];
        $this->log($a, 'good');
        $this->log($a, 'bad', status: 'error');
        $this->log($b, 'bad in B', status: 'error');
        $this->goal($a, 'Active');
        $this->goal($a, 'Paused')->update(['status' => 'paused']);
        $this->plan($a, 'Done');
        $this->plan($a, 'Failed', 'failed');
        $this->plan($b, 'Failed in B', 'failed');
        $this->actingAs($this->user);

        $this->assertSame(['bad'], $this->getJson(route('brain.api.monitor.logs', ['project' => $a->id, 'status' => 'error']))->json('data.*.action'));
        $this->assertSame(['Paused'], $this->getJson(route('brain.api.goals.index', ['project' => $a->id, 'status' => 'paused']))->json('data.*.title'));
        $this->assertSame(['Failed'], $this->getJson(route('brain.api.plans.index', ['project' => $a->id, 'status' => 'failed']))->json('data.*.title'));
    }

    // --- Numbers of the monitor ---

    public function test_the_numbers_are_the_projects_and_without_one_the_accounts(): void
    {
        // At noon an hour ago is still today
        $this->travelTo(now()->startOfDay()->addHours(12));
        [$a, $b] = [$this->project('A'), $this->project('B')];
        AiBrainSettings::getForUser($this->user->id)->update(['last_activity_at' => now()]);
        foreach ([[$a, 100], [$b, 20], [null, 3]] as [$project, $tokens]) {
            $this->plan($project, 'Plan');
            $this->log($project, 'work', $tokens);
        }
        $this->plan($b, 'Broken', 'failed');
        $numbers = function (array $query) {
            $monitor = $this->actingAs($this->user)->getJson(route('brain.api.monitor', $query))->assertOk();
            $agent = collect($monitor->json('agents'))->firstWhere('name', 'campaign');

            return [
                $monitor->json('plan_stats.total'), $monitor->json('plan_stats.failed_today'), $monitor->json('tokens_today.total'),
                $monitor->json('tokens_today.by_model.0.total'), $agent['tasks_today'], $monitor->json('brain.is_active'),
            ];
        };

        AiExecutionLog::where('brain_project_id', $a->id)->update(['created_at' => $old = now()->subHour()]);

        $this->assertSame([1, 0, 100, 100, 1, false], $numbers(['project' => $a->id]));
        $this->assertSame([2, 1, 20, 20, 1, true], $numbers(['project' => $b->id]));
        $this->assertSame([4, 1, 123, 123, 3, true], $numbers([]));
        $this->assertSame([4, 1, 123, 123, 3, true], $numbers(['project' => 'none']));

        // The stored time is the account's
        $last = fn (array $query) => $this->getJson(route('brain.api.monitor', $query))->json('brain.last_activity_at');
        $this->assertTrue($old->equalTo($last(['project' => $a->id])));
        $this->assertTrue(now()->equalTo($last([])));
    }

    public function test_the_task_under_way_and_the_last_analysis_are_the_projects(): void
    {
        [$a, $b] = [$this->project('A'), $this->project('B')];
        $this->plan($a, 'Under way', 'executing')->update(['started_at' => now(), 'description' => 'Under way in A']);
        foreach ([[$a, 'about A'], [null, 'about the account']] as [$project, $summary]) {
            $this->activity($project, 'situation_analysis')->update(['metadata' => ['summary' => $summary]]);
        }
        $seen = function (array $query) {
            $monitor = $this->actingAs($this->user)->getJson(route('brain.api.monitor', $query))->assertOk();

            return [$monitor->json('current_task.description'), $monitor->json('situation_analysis.last_report.summary')];
        };

        $this->assertSame(['Under way in A', 'about A'], $seen(['project' => $a->id]));
        $this->assertSame([null, null], $seen(['project' => $b->id]));
        $this->assertSame(['Under way in A', 'about the account'], $seen(['project' => 'none']));
    }

    public function test_under_a_filter_the_feed_leaves_out_the_start_of_an_answer(): void
    {
        $a = $this->project('A');
        // Written before the project of the conversation is known
        $this->activity(null, 'brain_start', 'started');
        $this->activity($a, 'brain_stop');
        $this->activity(null, 'cron_run');
        $feed = fn (array $query) => collect($this->actingAs($this->user)->getJson(route('brain.api.monitor', $query))->assertOk()
            ->json('recent_activity.*.event_type'))->sort()->values()->all();

        $this->assertSame(['brain_stop'], $feed(['project' => $a->id]));
        $this->assertSame(['cron_run'], $feed(['project' => 'none']));
        $this->assertSame(['brain_start', 'brain_stop', 'cron_run'], $feed([]));
    }

    // --- Suggested tasks ---

    private function crmOfTheAccount(): void
    {
        CrmCompany::create(['user_id' => $this->user->id, 'name' => 'Company']);
        $person = Subscriber::factory()->create(['user_id' => $this->user->id, 'email' => 'lead@example.com']);
        CrmContact::create(['user_id' => $this->user->id, 'subscriber_id' => $person->id, 'status' => 'lead', 'score' => 80]);
        AiBrainSettings::getForUser($this->user->id)->update(['serpapi_api_key' => 'test', 'perplexity_api_key' => 'test']);
    }

    public function test_research_suggests_work_on_the_crm_only_without_a_project(): void
    {
        $a = $this->project('A');
        $this->crmOfTheAccount();
        $tasks = fn (?BrainProject $project) => array_column(
            CurrentProject::run($project, fn () => ResearchSkill::getSuggestedTasks($this->user)), 'id',
        );

        $this->assertSame(['research_industry_trends'], $tasks($a));
        $this->assertSame(['research_enrich_companies', 'research_hot_leads', 'research_industry_trends'], $tasks(null));
    }

    public function test_the_suggested_tasks_follow_the_filter(): void
    {
        $a = $this->project('A');
        $this->listIn($a, 'Readers of A', 12);
        $this->listIn($this->project('B'), 'Readers of B', 15);
        $this->crmOfTheAccount();
        $suggested = fn (array $query) => collect($this->actingAs($this->user)
            ->getJson(route('brain.api.monitor', $query))->assertOk()->json('suggested_tasks'));

        $ofA = $suggested(['project' => $a->id]);
        $campaign = $ofA->firstWhere('category', 'promotional_blast');
        $this->assertStringContainsString('Readers of A', $campaign['action']);
        $this->assertStringContainsString('Project A has', $campaign['description']);
        $this->assertEmpty($ofA->whereIn('category', ['crm_pipeline', 'company_research']));

        foreach ([[], ['project' => 'none']] as $query) {
            $general = $suggested($query);
            $this->assertStringContainsString('Readers of B', $general->firstWhere('category', 'promotional_blast')['action']);
            $this->assertCount(2, $general->where('category', 'company_research'));
            $this->assertNotEmpty($general->where('category', 'crm_pipeline'));
        }

        $this->assertNull(CurrentProject::get());
    }

    // --- Calls of the connected tools ---

    public function test_the_tool_calls_follow_the_filter(): void
    {
        [$a, $b] = [$this->project('A'), $this->project('B')];
        foreach ([[$a, 'in A'], [$b, 'in B'], [null, 'loose']] as [$project, $name]) {
            $task = $this->operatorTask($this->user, ['brain_project_id' => $project?->id]);
            $this->toolCall($task, ['tool_name' => $name]);
            $this->toolCall($task, ['tool_name' => "waits {$name}", 'outcome' => CallOutcome::Pending]);
        }
        $foreign = $this->foreignProject();
        foreach ([$foreign->id, null] as $project) {
            $task = $this->operatorTask(User::findOrFail($foreign->user_id), ['brain_project_id' => $project]);
            $this->toolCall($task, ['tool_name' => 'foreign']);
            $this->toolCall($task, ['tool_name' => 'waits foreign', 'outcome' => CallOutcome::Pending]);
        }
        $seen = function (array $query) {
            $this->actingAs($this->user);

            return [
                $this->getJson(route('brain.operator.calls', $query))->assertOk()->json('data.*.label'),
                $this->getJson(route('brain.operator.state', $query))->assertOk()->json('pending.*.label'),
            ];
        };

        $this->assertSame([['waits in A', 'in A'], ['waits in A']], $seen(['project' => $a->id]));
        $this->assertSame([['waits loose', 'loose'], ['waits loose']], $seen(['project' => 'none']));
        $this->assertSame(['waits in A', 'waits in B', 'waits loose'], $seen([])[1]);
        $this->assertEqualsCanonicalizing(['in A', 'waits in A', 'in B', 'waits in B', 'loose', 'waits loose'], $seen([])[0]);
    }

    // --- An account without projects ---

    public function test_the_rows_of_an_account_without_projects_have_the_keys_they_had(): void
    {
        $plan = $this->plan(null, 'Plan');
        $this->approval(null, $plan);
        $this->goal(null, 'Goal');
        $this->log(null, 'work');
        $this->activity(null, 'brain_start', 'started');
        $this->snapshot(null, 'News');
        $this->actingAs($this->user);
        $keys = function () {
            $monitor = $this->getJson(route('brain.api.monitor'))->assertOk();

            return [
                'log' => array_keys($this->getJson(route('brain.api.monitor.logs'))->assertOk()->json('data.0')),
                'goal' => array_keys($this->getJson(route('brain.api.goals.index'))->assertOk()->json('data.0')),
                'approval' => array_keys($this->getJson(route('brain.api.approvals.index'))->assertOk()->json('approvals.0')),
                'plan' => array_keys($this->getJson(route('brain.api.plans.index'))->assertOk()->json('data.0')),
                'activity' => array_keys($monitor->json('recent_activity.0')),
                'recent log' => array_keys($monitor->json('recent_logs.0')),
                'snapshot' => array_keys($monitor->json('performance_snapshots.0')),
            ];
        };
        // MySQL and SQLite keep added columns in another order
        $same = function (array $expected) use ($keys) {
            foreach ($keys() as $row => $names) {
                $this->assertEqualsCanonicalizing($expected[$row], $names, $row);
            }
        };
        $before = [
            'log' => [
                'id', 'user_id', 'ai_action_plan_id', 'ai_action_plan_step_id', 'agent_type', 'action', 'status', 'input_data',
                'output_data', 'error_message', 'tokens_input', 'tokens_output', 'model_used', 'duration_ms', 'created_at',
                'updated_at', 'plan', 'step',
            ],
            'goal' => [
                'id', 'user_id', 'ai_conversation_id', 'title', 'description', 'status', 'priority', 'success_criteria', 'context',
                'total_plans', 'completed_plans', 'failed_plans', 'progress_percent', 'target_date', 'completed_at', 'created_at',
                'updated_at', 'target_metric', 'target_value', 'baseline_value', 'plans_count',
            ],
            'approval' => ['id', 'type', 'channel', 'created_at', 'expires_at', 'summary', 'goal', 'plan'],
            // The panel's plans name their project for every account
            'plan' => [
                'id', 'user_id', 'ai_conversation_id', 'ai_goal_id', 'agent_type', 'intent', 'title', 'description', 'status',
                'work_mode', 'plan_data', 'execution_summary', 'total_steps', 'completed_steps', 'failed_steps', 'approved_at',
                'started_at', 'completed_at', 'created_at', 'updated_at', 'steps', 'pending_approval', 'project', 'sender', 'outside_project',
            ],
            'activity' => ['id', 'user_id', 'event_type', 'agent_name', 'status', 'metadata', 'duration_ms', 'created_at', 'updated_at'],
            'recent log' => ['id', 'agent', 'action', 'status', 'created_at', 'plan_desc'],
            'snapshot' => [
                'id', 'campaign_title', 'sent_count', 'open_rate', 'click_rate', 'unsubscribe_rate', 'above_average',
                'benchmark_comparison', 'lessons_learned', 'what_worked', 'what_to_improve', 'campaign_sent_at', 'captured_at',
            ],
        ];

        $same($before);

        // An archived project alone changes nothing either
        $project = $this->project('A', ['archived_at' => now()]);
        $this->app->forgetScopedInstances();
        $same($before);

        $project->update(['archived_at' => null]);
        $this->app->forgetScopedInstances();
        $same(array_map(fn (array $names) => array_unique([...$names, 'project']), $before));
    }

    public function test_the_public_list_of_plans_takes_the_filter_only_with_projects(): void
    {
        $this->plan(null, 'loose');
        $key = ApiKey::generate($this->user->id, 'Integration', ['brain:read'])['key'];
        $plans = fn (mixed $project) => $this->withToken($key)->getJson('/api/v1/brain/plans?'.http_build_query(['project' => $project]));

        // The parameter meant nothing before projects
        $this->assertSame(['loose'], $plans('whatever')->assertOk()->assertJsonMissingPath('data.0.project')->json('data.*.title'));

        $a = $this->project('A');
        $this->plan($a, 'in A');
        $this->app->forgetScopedInstances();

        $this->assertSame(['in A'], $plans($a->id)->assertOk()->assertJsonPath('data.0.project', 'A')->json('data.*.title'));
        $this->assertSame(['loose'], $plans('none')->assertOk()->json('data.*.title'));
        $plans('whatever')->assertUnprocessable()->assertJsonValidationErrorFor('project');
    }

    // --- The page ---

    public function test_the_page_gets_the_active_projects_and_the_switch(): void
    {
        $this->actingAs($this->user)->get(route('brain.monitor'))->assertOk()
            ->assertInertia(fn ($page) => $page->component('Brain/Monitor')->where('projects', [])->where('settings.general_work_enabled', true));

        $a = $this->project('A');
        $this->project('Old', ['archived_at' => now()]);
        $this->foreignProject();
        AiBrainSettings::getForUser($this->user->id)->update(['general_work_enabled' => false]);
        $this->app->forgetScopedInstances();

        // The page itself reads the address, so a project that is gone is no error
        foreach ([[], ['project' => $a->id], ['project' => 999999]] as $query) {
            $this->get(route('brain.monitor', $query))->assertOk()
                ->assertInertia(fn ($page) => $page->where('projects', [['id' => $a->id, 'name' => 'A']])->where('settings.general_work_enabled', false));
        }
    }

    public function test_the_switch_of_general_work_is_saved_and_returned(): void
    {
        $this->project('A');
        $this->actingAs($this->user);

        foreach ([false, true] as $on) {
            $this->putJson(route('brain.api.monitor.cron'), ['cron_enabled' => true, 'cron_interval_minutes' => 60, 'general_work_enabled' => $on])
                ->assertOk()->assertJsonPath('general_work_enabled', $on);
            $this->getJson(route('brain.api.monitor'))->assertJsonPath('cron.general_work_enabled', $on);
            $this->assertSame($on, AiBrainSettings::getForUser($this->user->id)->general_work_enabled);
        }
    }

    public function test_a_goal_of_the_form_shows_up_in_its_project(): void
    {
        $a = $this->project('A');
        $this->actingAs($this->user);

        $this->postJson(route('brain.api.goals.store'), ['title' => 'Grow', 'project_id' => $a->id])->assertCreated();
        $this->postJson(route('brain.api.goals.store'), ['title' => 'Loose', 'project_id' => null])->assertCreated();
        $this->postJson(route('brain.api.goals.store'), ['title' => 'Wrong', 'project_id' => $this->foreignProject()->id])
            ->assertUnprocessable()->assertJsonValidationErrors(['project_id' => 'The selected project is invalid.']);

        $this->assertSame(['Grow'], $this->getJson(route('brain.api.goals.index', ['project' => $a->id]))->json('data.*.title'));
        $this->assertSame(['Loose'], $this->getJson(route('brain.api.goals.index', ['project' => 'none']))->json('data.*.title'));
        $this->assertSame(2, AiGoal::count());
    }
}

<?php

namespace Tests\Feature\Brain\Projects;

use App\Jobs\ContinueBrainGoalJob;
use App\Jobs\ContinueOperatorTask;
use App\Jobs\ExecuteBrainPlanJob;
use App\Models\AiActionPlan;
use App\Models\AiActionPlanStep;
use App\Models\AiBrainActivityLog;
use App\Models\AiBrainSettings;
use App\Models\AiExecutionLog;
use App\Models\AiGoal;
use App\Models\AiPendingApproval;
use App\Models\BrainOperatorTask;
use App\Models\BrainProject;
use App\Models\BrainToolCall;
use App\Models\User;
use App\Services\Brain\AgentOrchestrator;
use App\Services\Brain\Operator\Contracts\ToolModel;
use App\Services\Brain\Operator\Enums\CallOutcome;
use App\Services\Brain\Operator\Enums\TaskStatus;
use App\Services\Brain\Operator\OperatorDecisions;
use App\Services\Brain\Operator\OperatorRefused;
use App\Services\Brain\Projects\CurrentProject;
use App\Services\Brain\Telegram\TelegramBotService;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Feature\Brain\Operator\Concerns\RunsOperatorTasks;
use Tests\Feature\Brain\Projects\Concerns\WorksWithProjects;
use Tests\TestCase;

/** Work on a stored row runs in the project of that row, whatever the process held before. */
class EntryPointsTest extends TestCase
{
    // RunsOperatorTasks brings ActivatesGold
    use RefreshDatabase, RunsOperatorTasks, WorksWithProjects;

    private const STATS_PLAN = '{"title": "Stats", "steps": [{"action_type": "fetch_campaign_stats", "title": "Fetch stats", "config": {"days": 30}}]}';

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->activateGold();
        $this->user = $this->brainUser();
        $this->fakeModel(['You are a marketing analytics expert. The user wants' => self::STATS_PLAN]);
    }

    /** An approved plan with one fetch_campaign_stats step. */
    private function analyticsPlan(array $attributes = []): AiActionPlan
    {
        $plan = AiActionPlan::create([
            'user_id' => $this->user->id, 'agent_type' => 'analytics', 'intent' => 'Stats', 'title' => 'Stats',
            'plan_data' => ['steps' => []], 'work_mode' => 'autonomous', 'status' => 'approved', 'total_steps' => 1,
            ...$attributes,
        ]);

        AiActionPlanStep::create([
            'ai_action_plan_id' => $plan->id, 'step_order' => 1, 'action_type' => 'fetch_campaign_stats',
            'title' => 'Fetch stats', 'config' => ['days' => 30],
        ]);

        return $plan;
    }

    /** The row RunBrainCronCommand::proposeGoalForApproval() makes. */
    private function goalProposal(array $attributes = []): AiPendingApproval
    {
        return AiPendingApproval::create([
            'user_id' => $this->user->id, 'channel' => 'telegram', 'status' => 'pending',
            'summary' => json_encode([
                'type' => 'goal_proposal', 'title' => 'Win back readers', 'description' => 'They stopped opening', 'priority' => 'high',
            ]),
            'expires_at' => now()->addHours(48),
            ...$attributes,
        ]);
    }

    /** From here on the user of the test is the owner of a tool server with a scripted model. */
    private function useOperator(): void
    {
        $this->setUpOperator();
        $this->user = $this->owner;
    }

    /** A task of the project whose call to `send` waits for the owner. */
    private function waitingCall(BrainProject $project): BrainToolCall
    {
        $this->model->then($this->calls($this->mail()));
        $task = CurrentProject::run($project, fn () => $this->start());
        $this->assertSame(TaskStatus::Waiting, $this->advance($task)->status);

        return $task->calls()->sole();
    }

    /** Runs $entry while the process holds $held and checks that it still does afterwards. */
    private function holding(BrainProject $held, Closure $entry): mixed
    {
        return CurrentProject::run($held, function () use ($held, $entry) {
            $this->assertSame($held->id, CurrentProject::id());

            try {
                return $entry();
            } finally {
                $this->assertSame($held->id, CurrentProject::id());
            }
        });
    }

    /** The owner deletes the project while the model answers. */
    private function deleteDuringTheAnswer(BrainProject $project): void
    {
        Event::listen(ResponseReceived::class, fn () => BrainProject::whereKey($project->id)->delete());
    }

    private function assertBreaks(BrainProject $held, Closure $entry): void
    {
        try {
            $this->holding($held, $entry);
        } catch (RuntimeException $e) {
            $this->assertSame('broken on purpose', $e->getMessage());

            return;
        }

        $this->fail('The entry did not throw.');
    }

    // --- Plans ----------------------------------------------------------------------------

    public function test_a_plan_runs_in_its_own_project_whatever_the_process_holds(): void
    {
        [$a, $b] = [$this->project('A'), $this->project('B')];
        $plan = $this->analyticsPlan(['brain_project_id' => $a->id]);

        $this->holding($b, fn () => app(AgentOrchestrator::class)->executePlan($plan, $this->user));

        $this->assertSame('completed', $plan->fresh()->status);
        $this->assertSame([$a->id], AiExecutionLog::where('ai_action_plan_id', $plan->id)->pluck('brain_project_id')->unique()->values()->all());
    }

    public function test_a_plan_without_a_project_runs_in_none_whatever_the_process_holds(): void
    {
        $plan = $this->analyticsPlan();

        $this->holding($this->project('B'), fn () => app(AgentOrchestrator::class)->executePlan($plan, $this->user));

        $this->assertSame([null], AiExecutionLog::where('ai_action_plan_id', $plan->id)->pluck('brain_project_id')->unique()->values()->all());
    }

    public function test_a_plan_of_a_deleted_project_still_runs(): void
    {
        $plan = $this->analyticsPlan(['brain_project_id' => $this->project('A')->id]);
        BrainProject::query()->delete();

        app(AgentOrchestrator::class)->executePlan($plan->fresh(), $this->user);

        $this->assertSame('completed', $plan->fresh()->status);
        $this->assertNull($plan->fresh()->brain_project_id);
    }

    public function test_a_plan_that_throws_gives_the_process_its_project_back(): void
    {
        [$a, $b] = [$this->project('A'), $this->project('B')];
        $plan = $this->analyticsPlan(['brain_project_id' => $a->id]);
        $seen = null;
        AiActionPlan::updating(function () use (&$seen) {
            $seen = CurrentProject::id();
            throw new RuntimeException('broken on purpose');
        });

        $this->assertBreaks($b, fn () => app(AgentOrchestrator::class)->executePlan($plan, $this->user));

        $this->assertSame($a->id, $seen);
    }

    // --- Goals ----------------------------------------------------------------------------

    public function test_a_goal_step_plans_in_the_project_of_the_goal(): void
    {
        [$a, $b] = [$this->project('A'), $this->project('B')];
        $goal = AiGoal::create([...$this->goalFields(), 'brain_project_id' => $a->id]);

        $this->holding($b, fn () => app(AgentOrchestrator::class)
            ->startGoalStep($goal, ['agent' => 'analytics', 'title' => 'Stats'], $this->user));

        $this->assertSame([$a->id], AiActionPlan::where('ai_goal_id', $goal->id)->pluck('brain_project_id')->all());
        $this->assertSame([$a->id], AiPendingApproval::pluck('brain_project_id')->all());
    }

    public function test_a_goal_step_of_an_archived_project_runs_in_that_project(): void
    {
        $archived = $this->project('A', ['archived_at' => now()]);
        $goal = AiGoal::create([...$this->goalFields(), 'brain_project_id' => $archived->id]);

        app(AgentOrchestrator::class)->startGoalStep($goal, ['agent' => 'analytics', 'title' => 'Stats'], $this->user);

        $this->assertSame([$archived->id], AiActionPlan::where('ai_goal_id', $goal->id)->pluck('brain_project_id')->all());
    }

    public function test_a_goal_step_that_throws_gives_the_process_its_project_back(): void
    {
        [$a, $b] = [$this->project('A'), $this->project('B')];
        $goal = AiGoal::create([...$this->goalFields(), 'brain_project_id' => $a->id]);
        $seen = null;
        AiPendingApproval::creating(function () use (&$seen) {
            $seen = CurrentProject::id();
            throw new RuntimeException('broken on purpose');
        });

        $this->assertBreaks($b, fn () => app(AgentOrchestrator::class)
            ->startGoalStep($goal, ['agent' => 'analytics', 'title' => 'Stats'], $this->user));

        $this->assertSame($a->id, $seen);
    }

    public function test_a_goal_from_an_approved_proposal_takes_the_project_of_the_proposal(): void
    {
        [$a, $b] = [$this->project('A'), $this->project('B')];
        $approval = $this->goalProposal(['brain_project_id' => $a->id]);

        $this->holding($b, fn () => $this->actingAs($this->user)
            ->postJson(route('brain.api.approvals.decide', $approval->id), ['approved' => true])->assertOk());

        $goal = AiGoal::sole();
        $this->assertSame(['Win back readers', $a->id], [$goal->title, $goal->brain_project_id]);
        $this->assertSame('approved', $approval->fresh()->status);
    }

    public function test_a_goal_approved_in_telegram_takes_the_project_of_the_proposal(): void
    {
        config(['services.telegram.bot_token' => '111:shared-bot-token']);
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => true])]);
        AiBrainSettings::getForUser($this->user->id)->update(['telegram_chat_id' => '1001', 'telegram_linked_at' => now()]);
        [$a, $b] = [$this->project('A'), $this->project('B')];
        $approval = $this->goalProposal(['brain_project_id' => $a->id]);

        $this->holding($b, fn () => $this->postJson('/api/telegram/webhook', [
            'update_id' => 1,
            'callback_query' => ['id' => 'cb-1', 'message' => ['message_id' => 5, 'chat' => ['id' => 1001]], 'data' => "approve_goal:{$approval->id}"],
        ], [TelegramBotService::SECRET_HEADER => TelegramBotService::webhookSecret('111:shared-bot-token')])->assertOk());

        $goal = AiGoal::sole();
        $this->assertSame(['Win back readers', $a->id], [$goal->title, $goal->brain_project_id]);
        $this->assertSame('approved', $approval->fresh()->status);
    }

    public function test_a_goal_from_the_form_takes_the_chosen_project_and_refuses_a_foreign_one(): void
    {
        $a = $this->project('A');
        $foreign = $this->foreignProject();

        $this->actingAs($this->user)->postJson(route('brain.api.goals.store'), ['title' => 'Grow', 'project_id' => $a->id])
            ->assertCreated()->assertJsonMissingPath('brain_project_id');
        $this->assertSame($a->id, AiGoal::sole()->brain_project_id);

        $this->actingAs($this->user)->postJson(route('brain.api.goals.store'), ['title' => 'Grow', 'project_id' => $foreign->id])
            ->assertStatus(422)->assertJsonValidationErrors('project_id');
        $this->assertSame(1, AiGoal::count());
    }

    public function test_the_goal_form_refuses_an_archived_project_and_values_that_are_no_id(): void
    {
        $archived = $this->project('A', ['archived_at' => now()]);

        foreach ([$archived->id, 999, 'abc', true, [$archived->id]] as $value) {
            $this->actingAs($this->user)->postJson(route('brain.api.goals.store'), ['title' => 'Grow', 'project_id' => $value])
                ->assertStatus(422)->assertJsonValidationErrors('project_id');
        }

        $this->assertSame(0, AiGoal::count());
    }

    public function test_a_goal_from_the_form_without_a_project_has_none(): void
    {
        $b = $this->project('B');

        foreach ([[], ['project_id' => null], ['project_id' => '']] as $choice) {
            $this->holding($b, fn () => $this->actingAs($this->user)
                ->postJson(route('brain.api.goals.store'), ['title' => 'Grow', ...$choice])->assertCreated());
        }

        $this->assertSame([null, null, null], AiGoal::pluck('brain_project_id')->all());
    }

    // --- Queued jobs ----------------------------------------------------------------------

    /** @return array<string, ?int> the project of every activity row, by event */
    private function activityProjects(): array
    {
        $projects = AiBrainActivityLog::orderBy('id')->pluck('brain_project_id', 'event_type')->all();
        // A second row of the same event would hide the first
        $this->assertCount(AiBrainActivityLog::count(), $projects);

        return $projects;
    }

    public function test_the_plan_job_writes_everything_in_the_project_of_the_plan(): void
    {
        [$a, $b] = [$this->project('A'), $this->project('B')];
        $plan = $this->analyticsPlan(['brain_project_id' => $a->id]);

        $this->holding($b, fn () => $this->app->call([new ExecuteBrainPlanJob($plan->id, $this->user->id), 'handle']));

        $this->assertSame('completed', $plan->fresh()->status);
        $this->assertSame([
            'plan_execution_started' => $a->id, 'agent_dispatch' => $a->id,
            'agent_complete' => $a->id, 'plan_execution_finished' => $a->id,
        ], $this->activityProjects());
    }

    public function test_a_queued_plan_runs_in_its_project_after_its_conversation_has_moved(): void
    {
        [$a, $b] = [$this->project('A'), $this->project('B')];
        $conversation = $this->conversation(['brain_project_id' => $a->id]);
        $plan = $this->analyticsPlan(['brain_project_id' => $a->id, 'ai_conversation_id' => $conversation->id]);
        $conversation->update(['brain_project_id' => $b->id]);

        $this->app->call([new ExecuteBrainPlanJob($plan->id, $this->user->id), 'handle']);

        $this->assertSame('completed', $plan->fresh()->status);
        $this->assertSame([$a->id], array_values(array_unique($this->activityProjects())));
        $this->assertSame([$a->id], AiExecutionLog::where('ai_action_plan_id', $plan->id)->pluck('brain_project_id')->unique()->values()->all());
        $this->assertSame($b->id, $conversation->fresh()->brain_project_id);
    }

    public function test_the_plan_job_writes_no_project_for_a_plan_without_one(): void
    {
        $plan = $this->analyticsPlan();

        $this->holding($this->project('B'), fn () => $this->app->call([new ExecuteBrainPlanJob($plan->id, $this->user->id), 'handle']));

        $this->assertSame([
            'plan_execution_started' => null, 'agent_dispatch' => null,
            'agent_complete' => null, 'plan_execution_finished' => null,
        ], $this->activityProjects());
    }

    public function test_the_goal_job_writes_everything_in_the_project_of_the_goal(): void
    {
        [$a, $b] = [$this->project('A'), $this->project('B')];
        $goal = AiGoal::create([
            ...$this->goalFields(), 'status' => 'active', 'brain_project_id' => $a->id,
            'context' => ['decomposition' => [['order' => 1, 'agent' => 'analytics', 'title' => 'Stats']]],
        ]);

        $this->holding($b, fn () => $this->app->call([new ContinueBrainGoalJob($goal->id, $this->user->id), 'handle']));

        $this->assertSame([$a->id], AiActionPlan::where('ai_goal_id', $goal->id)->pluck('brain_project_id')->all());
        $this->assertSame($a->id, $this->activityProjects()['goal_step_started'] ?? null);
        $this->assertSame([$a->id], array_values(array_unique($this->activityProjects())));
    }

    public function test_the_goal_job_leaves_the_goal_of_an_archived_project_until_it_is_back(): void
    {
        $a = $this->project('A', ['archived_at' => now()]);
        $goal = AiGoal::create([
            ...$this->goalFields(), 'status' => 'active', 'brain_project_id' => $a->id,
            'context' => ['decomposition' => [['order' => 1, 'agent' => 'analytics', 'title' => 'Stats']]],
        ]);
        $before = $goal->fresh()->getAttributes();
        $run = fn () => $this->app->call([new ContinueBrainGoalJob($goal->id, $this->user->id), 'handle']);

        $run();

        $this->assertSame(0, AiActionPlan::count());
        $this->assertSame([], $this->prompts);
        $this->assertSame(0, AiBrainActivityLog::count());
        $this->assertSame($before, $goal->fresh()->getAttributes());

        $a->update(['archived_at' => null]);
        $run();

        $this->assertSame([$a->id], AiActionPlan::where('ai_goal_id', $goal->id)->pluck('brain_project_id')->all());
    }

    public function test_a_project_deleted_during_a_plan_does_not_break_the_run(): void
    {
        $a = $this->project('A');
        $plan = $this->analyticsPlan(['brain_project_id' => $a->id]);
        // A step that asks the model, so that there is a moment in the middle of it
        $plan->steps()->update(['action_type' => 'generate_report']);
        $this->deleteDuringTheAnswer($a);

        $this->app->call([new ExecuteBrainPlanJob($plan->id, $this->user->id), 'handle']);

        $this->assertFalse(BrainProject::whereKey($a->id)->exists());
        $this->assertSame(['completed', null], [$plan->fresh()->status, $plan->fresh()->brain_project_id]);
        $this->assertCount(1, $this->prompts);
        $step = AiExecutionLog::where('action', 'execute_step:generate_report')->sole();
        $this->assertSame(['success', 1, null], [$step->status, $step->output_data['attempts'], $step->brain_project_id]);
        // The rows from before lost the project with it, the later ones never had it
        $this->assertSame([
            'plan_execution_started' => null, 'agent_dispatch' => null,
            'agent_complete' => null, 'plan_execution_finished' => null,
        ], $this->activityProjects());
        $this->assertSame('completed', AiBrainActivityLog::where('event_type', 'plan_execution_finished')->sole()->status);
    }

    // --- Tasks with tools -----------------------------------------------------------------

    /** @return array<string, array{bool}> */
    public static function projectStates(): array
    {
        return ['an active project' => [false], 'an archived project' => [true]];
    }

    #[DataProvider('projectStates')]
    public function test_an_operator_task_runs_in_its_own_project(bool $archived): void
    {
        $this->useOperator();
        // The real model records its usage; the provider behind it is the fake of setUp()
        $this->app->forgetInstance(ToolModel::class);
        [$a, $b] = [$this->project('A', ['archived_at' => $archived ? now() : null]), $this->project('B')];
        $task = CurrentProject::run($a, fn () => $this->start());
        $this->assertSame($a->id, $task->brain_project_id);

        $done = $this->holding($b, fn () => $this->advance($task));

        $this->assertSame(TaskStatus::Completed, $done->status);
        $this->assertSame([$a->id], AiExecutionLog::where('action', 'operator_turn')->pluck('brain_project_id')->all());
    }

    public function test_a_project_deleted_during_an_operator_run_does_not_break_it(): void
    {
        $this->useOperator();
        $this->app->forgetInstance(ToolModel::class);
        $a = $this->project('A');
        $task = CurrentProject::run($a, fn () => $this->start());
        $this->deleteDuringTheAnswer($a);

        $done = $this->advance($task);

        $this->assertFalse(BrainProject::whereKey($a->id)->exists());
        $this->assertSame([TaskStatus::Completed, null], [$done->status, $done->brain_project_id]);
        $this->assertCount(1, $this->prompts);
        // The usage of the answer is counted, without the project
        $this->assertSame([null], AiExecutionLog::where('action', 'operator_turn')->pluck('brain_project_id')->all());
    }

    public function test_an_operator_run_that_throws_gives_the_process_its_project_back(): void
    {
        $this->useOperator();
        [$a, $b] = [$this->project('A'), $this->project('B')];
        $task = CurrentProject::run($a, fn () => $this->start());
        $seen = null;
        BrainOperatorTask::retrieved(function () use (&$seen) {
            $seen = CurrentProject::id();
            throw new RuntimeException('broken on purpose');
        });

        $this->assertBreaks($b, fn () => $this->advance($task));

        $this->assertSame($a->id, $seen);
    }

    public function test_a_tool_task_resumed_from_the_queue_stays_in_its_project_after_its_conversation_has_moved(): void
    {
        $this->useOperator();
        // The real model records its usage; the provider behind it is the fake of setUp()
        $this->app->forgetInstance(ToolModel::class);
        [$a, $b] = [$this->project('A'), $this->project('B')];
        $this->conversation->update(['brain_project_id' => $a->id]);
        $task = CurrentProject::run($a, fn () => $this->start());
        $this->conversation->update(['brain_project_id' => $b->id]);

        $this->app->call([new ContinueOperatorTask($task->id), 'handle']);

        $this->assertSame(TaskStatus::Completed, $task->fresh()->status);
        $this->assertSame([$a->id], AiExecutionLog::where('action', 'operator_turn')->pluck('brain_project_id')->all());
        $this->assertNull(CurrentProject::id());
    }

    public function test_an_approved_call_is_made_in_the_project_of_its_task(): void
    {
        $this->useOperator();
        Queue::fake();
        [$a, $b] = [$this->project('A'), $this->project('B')];
        $call = $this->waitingCall($a);
        $seen = [];
        $this->gateway->during(function () use (&$seen) {
            $seen[] = CurrentProject::id();
        });

        $decided = $this->holding($b, fn () => app(OperatorDecisions::class)->approve($call, $this->owner));

        $this->assertSame([CallOutcome::Approved, 'Sent'], [$decided->outcome, $decided->result]);
        $this->assertSame([$a->id], $seen);
    }

    public function test_a_rejection_and_the_waking_of_a_task_run_in_the_project_of_the_task(): void
    {
        $this->useOperator();
        Queue::fake();
        [$a, $b] = [$this->project('A'), $this->project('B')];
        $call = $this->waitingCall($a);
        $seen = [];
        BrainOperatorTask::updating(function () use (&$seen) {
            $seen[] = CurrentProject::id();
        });
        // The time of the last progress has whole seconds, and an unchanged row is not updated
        $this->travel(1)->minutes();

        $this->holding($b, fn () => app(OperatorDecisions::class)->reject($call, $this->owner));

        // The decision, then the task that goes on
        $this->assertSame([$a->id, $a->id], $seen);
        $this->assertSame(TaskStatus::Running, $call->task->fresh()->status);

        $call->task->fresh()->update(['status' => TaskStatus::Waiting]);
        $seen = [];
        $this->holding($b, fn () => app(OperatorDecisions::class)->resume($call->brain_operator_task_id));

        $this->assertSame([$a->id], $seen);
    }

    public function test_a_decision_that_throws_gives_the_process_its_project_back(): void
    {
        $this->useOperator();
        Queue::fake();
        [$a, $b] = [$this->project('A'), $this->project('B')];
        $call = $this->waitingCall($a);
        $decisions = app(OperatorDecisions::class);
        $seen = [];
        BrainOperatorTask::updating(function () use (&$seen) {
            $seen[] = CurrentProject::id();
            throw new RuntimeException('broken on purpose');
        });

        $this->assertBreaks($b, fn () => $decisions->approve($call, $this->owner));
        $this->assertBreaks($b, fn () => $decisions->reject($call, $this->owner));

        $call->update(['outcome' => CallOutcome::Rejected]);
        $this->assertBreaks($b, fn () => $decisions->resume($call->brain_operator_task_id));
        $this->assertSame([$a->id, $a->id, $a->id], $seen);

        try {
            $this->holding($b, fn () => $decisions->reject($call, User::factory()->create()));
            $this->fail('A stranger decided.');
        } catch (OperatorRefused $e) {
            $this->assertSame('not_owner', $e->reason);
        }
    }
}

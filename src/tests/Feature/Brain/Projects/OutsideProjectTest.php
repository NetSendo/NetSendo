<?php

namespace Tests\Feature\Brain\Projects;

use App\Jobs\ExecuteBrainPlanJob;
use App\Models\AiActionPlan;
use App\Models\AiActionPlanStep;
use App\Models\AiBrainSettings;
use App\Models\AiPendingApproval;
use App\Models\ApiKey;
use App\Models\BrainProject;
use App\Models\ContactList;
use App\Models\Message;
use App\Models\User;
use App\Services\Brain\AgentOrchestrator;
use App\Services\Brain\Projects\CurrentProject;
use App\Services\Brain\Projects\ProjectLists;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Brain\Projects\Concerns\WorksWithProjects;
use Tests\Feature\Concerns\ActivatesGold;
use Tests\TestCase;

/**
 * A plan may reach outside its project when the request says so. The plan, its approval and the
 * report then name what was outside. It is information: nothing asks because of it.
 */
class OutsideProjectTest extends TestCase
{
    use ActivatesGold;
    use RefreshDatabase;
    use WorksWithProjects;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->activateGold();
        $this->user = $this->brainUser();
        $this->fakeModel([]);
    }

    /** @param  list<array{0: string, 1: mixed}>  $steps  action type and config, as a model gives them */
    private function modelPlans(array $steps, string $agent = 'campaign'): void
    {
        $plan = json_encode(['title' => 'Test plan', 'steps' => array_map(
            fn (array $step) => ['action_type' => $step[0], 'title' => $step[0], 'config' => $step[1]], $steps,
        )]);

        $this->fakeModel([
            "Classify the user's intent" => json_encode([
                'requires_agent' => true, 'agent' => $agent, 'intent' => $agent, 'task_type' => $agent,
                'has_user_details' => true, 'parameters' => ['topic' => 'News'],
            ]),
            'marketing message content' => '{"subject": "News", "preview_text": "Read", "content": "<p>Our news of this week</p>"}',
            'email marketing copywriter' => '{"subject": "Welcome", "preheader": "Hi", "content": "<p>Good to see you</p>"}',
            'Create a detailed campaign plan' => $plan,
            'Create a funnel plan' => $plan,
            'expert' => $plan,
        ]);
    }

    /** The steps of a whole campaign. */
    private function campaign(array $audience): array
    {
        return [
            ['select_audience', $audience],
            ['generate_content', ['topic' => 'News']],
            ['create_message', ['subject' => 'News']],
            ['schedule_send', ['send_at' => 'immediate']],
        ];
    }

    /** A plan as the agent makes it for the project, before anything runs. */
    private function planned(?BrainProject $project, array $steps, string $agent = 'campaign'): AiActionPlan
    {
        $this->modelPlans($steps, $agent);
        $plan = CurrentProject::run($project, fn () => app(AgentOrchestrator::class)->getAgents()[$agent]
            ->plan(['intent' => 'Test', 'parameters' => []], $this->user));

        $this->assertNotNull($plan);

        return $plan->fresh();
    }

    private function runPlan(AiActionPlan $plan): array
    {
        return app(AgentOrchestrator::class)->executePlan($plan, $this->user);
    }

    private function audienceStep(): AiActionPlanStep
    {
        return AiActionPlanStep::where('action_type', 'select_audience')->latest('id')->firstOrFail();
    }

    private function mode(string $mode): void
    {
        AiBrainSettings::getForUser($this->user->id)->setWorkMode($mode);
    }

    /** Asks for a campaign in a conversation of the project and gets what the chat shows. */
    private function ask(?BrainProject $project, array $steps, string $mode = 'semi_auto'): TestResponse
    {
        $this->mode($mode);
        $this->modelPlans($steps);
        $conversation = $this->conversation($project ? ['brain_project_id' => $project->id, 'project_choice' => 'manual'] : []);

        return $this->chat('Send the news to them', ['conversation_id' => $conversation->id])->assertOk();
    }

    public function test_a_plan_that_names_another_projects_list_runs_and_says_so(): void
    {
        $gapli = $this->project('GAPLI');
        $foreign = $this->listIn($this->project('NetSendo'), 'Old licence', 5);

        $plan = $this->planned($gapli, $this->campaign(['list_ids' => [$foreign->id]]));
        $this->runPlan($plan);

        $this->assertSame(['Old licence (project NetSendo)'], $plan->fresh()->plan_data['outside_project']);
        $this->assertSame('completed', $plan->fresh()->status);
        $this->assertSame(0, AiPendingApproval::count());
        $this->assertSame(['Old licence (project NetSendo)'], AgentOrchestrator::planCard($plan->fresh())['outside_project']);
        $this->assertSame('GAPLI', AgentOrchestrator::planCard($plan->fresh())['project']);
        $this->assertSame(['Old licence (project NetSendo)'], $this->audienceStep()->result['outside_project']);
    }

    public function test_inside_the_project_and_without_a_project_there_is_no_such_line(): void
    {
        $gapli = $this->project('GAPLI');
        $own = $this->listIn($gapli, 'GAPLI readers', 1);
        $foreign = $this->listIn($this->project('NetSendo'), 'Old licence', 1);

        foreach ([[$gapli, $own], [null, $foreign]] as [$project, $list]) {
            $plan = $this->planned($project, $this->campaign(['list_ids' => [$list->id]]));
            $report = $this->runPlan($plan)['message'];

            $this->assertSame(['steps'], array_keys($plan->fresh()->plan_data));
            $this->assertArrayNotHasKey('outside_project', $this->audienceStep()->result);
            $this->assertSame([], AgentOrchestrator::planCard($plan->fresh())['outside_project']);
            $this->assertStringNotContainsString('Outside the project', $report);
        }
    }

    public function test_a_general_campaign_names_the_projects_of_the_lists_it_took(): void
    {
        $this->listIn($this->project('GAPLI'), 'GAPLI big', 4, ['description' => 'Only offers']);
        $this->listIn($this->project('NetSendo'), 'Old licence', 3);
        $this->listIn(null, 'Loose', 2);
        $this->listIn(null, 'Small', 1);
        $this->modelPlans([]);

        $this->runCampaignIn(null);

        $this->assertStringEndsWith(
            '(GAPLI big [project: GAPLI], Old licence [project: NetSendo], Loose)',
            $this->audienceStep()->result['message'],
        );

        App::setLocale('pl');
        $this->runCampaignIn(null);

        $this->assertStringEndsWith(
            '(GAPLI big [projekt: GAPLI], Old licence [projekt: NetSendo], Loose)',
            $this->audienceStep()->result['message'],
        );
    }

    public function test_a_campaign_of_a_project_names_its_lists_as_before(): void
    {
        $gapli = $this->project('GAPLI');
        $this->listIn($gapli, 'GAPLI readers', 2, ['description' => 'Only offers']);
        $this->modelPlans([]);

        $this->runCampaignIn($gapli);

        $this->assertSame('Selected 1 lists with 2 subscribers (GAPLI readers)', $this->audienceStep()->result['message']);
    }

    public function test_an_account_without_projects_keeps_its_texts(): void
    {
        $this->listIn(null, 'Loose', 2);
        $this->listIn(null, 'Small', 1);
        // A project of somebody else changes nothing here
        $this->foreignProject();

        $answer = $this->ask(null, $this->campaign([]));
        $plan = AiActionPlan::firstOrFail();

        $this->assertSame(
            "📋 **Plan: Test plan**\n\n**Steps to execute:**\n"
            ."  1. select_audience\n  2. generate_content\n  3. create_message\n  4. schedule_send\n"
            ."\n🔄 Mode: Semi-Auto (Plan + Approval)\n\n✅ Approve | ❌ Reject",
            $answer->json('message'),
        );
        $this->assertSame(['steps'], array_keys($plan->plan_data));

        $report = $this->runPlan($plan)['message'];

        $this->assertSame('Selected 2 lists with 3 subscribers (Loose, Small)', $this->audienceStep()->result['message']);
        // MySQL keeps the keys of a JSON column in an order of its own
        $this->assertEqualsCanonicalizing(
            ['status', 'selected_lists', 'total_subscribers', 'crm_contact_ids', 'crm_subscriber_ids', 'message'],
            array_keys($this->audienceStep()->result),
        );
        // The report ends with its last step
        $this->assertStringEndsWith(AiActionPlanStep::latest('id')->firstOrFail()->result['message'], $report);
    }

    public function test_the_approval_text_says_what_is_outside_and_who_sends(): void
    {
        $gapli = $this->project('GAPLI');
        $netsendo = $this->project('NetSendo', ['default_mailbox_id' => $this->mailbox('hello@netsendo.example')->id]);
        $foreign = $this->listIn($netsendo, 'Old licence', 1);
        $steps = "  4. schedule_send\n";

        $answer = $this->ask($gapli, $this->campaign(['list_ids' => [$foreign->id]]));

        $this->assertStringContainsString(
            "{$steps}\nSender: hello@netsendo.example\nOutside the project: Old licence (project NetSendo)\n\n🔄 Mode:",
            $answer->json('message'),
        );
        $answer->assertJsonPath('plan.project', 'GAPLI')
            ->assertJsonPath('plan.sender', 'hello@netsendo.example')
            ->assertJsonPath('plan.outside_project', ['Old licence (project NetSendo)']);

        $inside = $this->ask($netsendo, $this->campaign(['list_ids' => [$foreign->id]]))->json('message');

        $this->assertStringContainsString("{$steps}\nSender: hello@netsendo.example\n\n🔄 Mode:", $inside);
        $this->assertStringNotContainsString('Outside', $inside);
    }

    public function test_the_owner_reads_the_line_in_their_language_and_the_plan_keeps_its_data(): void
    {
        $this->user->update(['locale' => 'pl']);
        $gapli = $this->project('GAPLI');
        $foreign = $this->listIn($this->project('NetSendo'), 'Old licence', 1);
        $loose = $this->listIn(null, 'Loose', 1);

        $answer = $this->ask($gapli, $this->campaign(['list_ids' => [$foreign->id, $loose->id]]));

        $this->assertStringContainsString(
            "\nPoza projektem: Old licence (projekt NetSendo), Loose (bez projektu)\n", $answer->json('message'),
        );
        $answer->assertJsonPath('plan.outside_project', ['Old licence (projekt NetSendo)', 'Loose (bez projektu)']);
        $this->assertSame(
            ['Old licence (project NetSendo)', 'Loose (no project)'],
            AiActionPlan::firstOrFail()->plan_data['outside_project'],
        );
    }

    public function test_a_name_that_looks_like_a_label_is_shown_whole(): void
    {
        $gapli = $this->project('GAPLI');
        $odd = $this->listIn($this->project('Net (EU) :list'), 'A (project B) :project', 1);
        $label = 'A (project B) :project (project Net (EU) :list)';

        $this->assertSame([$label], CurrentProject::run($gapli, fn () => app(ProjectLists::class)->outside($this->user, [$odd->id])));
        $this->assertSame('A (project B) :project (projekt Net (EU) :list)', ProjectLists::ownerLabel($label, 'pl'));
        $this->assertSame('Something else', ProjectLists::ownerLabel('Something else', 'pl'));
    }

    public function test_a_list_without_a_project_keeps_a_name_that_looks_like_a_label(): void
    {
        $loose = $this->listIn(null, 'X (project Y)', 1);

        $this->assertSame(
            ['X (project Y) (no project)'],
            CurrentProject::run($this->project('GAPLI'), fn () => app(ProjectLists::class)->outside($this->user, [$loose->id])),
        );
        $this->assertSame(
            __('brain.projects.outside_label.none', ['list' => 'X (project Y)'], 'pl'),
            ProjectLists::ownerLabel('X (project Y) (no project)', 'pl'),
        );
    }

    public function test_a_list_of_an_archived_project_counts_as_a_list_of_none(): void
    {
        $gapli = $this->project('GAPLI');
        $ended = $this->project('Ended', ['archived_at' => now()]);
        $list = $this->listIn($ended, 'Leftovers', 1);

        $plan = $this->planned($gapli, $this->campaign(['list_ids' => [$list->id]]));

        $this->assertSame(['Leftovers (no project)'], $plan->plan_data['outside_project']);
    }

    public function test_the_plan_of_a_project_archived_since_still_names_it(): void
    {
        $gapli = $this->project('GAPLI');
        $foreign = $this->listIn($this->project('NetSendo'), 'Old licence', 1);
        $plan = $this->planned($gapli, $this->campaign(['list_ids' => [$foreign->id]]));

        $gapli->update(['archived_at' => now()]);
        $this->assertSame('GAPLI', AgentOrchestrator::planCard($plan->fresh())['project']);

        $gapli->delete();
        $this->assertNull(AgentOrchestrator::planCard($plan->fresh())['project']);
        $this->assertSame(['Old licence (project NetSendo)'], AgentOrchestrator::planCard($plan->fresh())['outside_project']);
    }

    public function test_foreign_deleted_and_senseless_list_ids_are_ignored(): void
    {
        $gapli = $this->project('GAPLI');
        $stranger = ContactList::create(['user_id' => User::factory()->create()->id, 'name' => 'Not yours', 'type' => 'email']);
        $deleted = $this->listIn($this->project('NetSendo'), 'Deleted', 1);
        $deleted->delete();
        $loose = $this->listIn(null, 'Loose', 1);

        $plan = $this->planned($gapli, [
            ['select_audience', ['list_ids' => [$stranger->id, $deleted->id, 999999, 'all', null, [1], (string) $loose->id]]],
            ['generate_content', 'no config'],
            ['schedule_send', ['list_ids' => $loose->id]],
        ]);
        $this->assertSame(['Loose (no project)'], $plan->plan_data['outside_project']);

        $plan = $this->planned($gapli, [['select_audience', ['list_ids' => [$stranger->id, $deleted->id, 'all']]]]);
        $this->assertSame(['steps'], array_keys($plan->plan_data));
    }

    public function test_a_single_list_id_counts_too(): void
    {
        $gapli = $this->project('GAPLI');
        $netsendo = $this->project('NetSendo', ['default_mailbox_id' => $this->mailbox('hello@netsendo.example')->id]);
        $list = $this->listIn($netsendo, 'Old licence', 1);

        $plan = $this->planned($gapli, [['create_funnel_from_playbook', ['playbook' => 'welcome', 'list_id' => $list->id]]], 'funnel');

        $this->assertSame(['Old licence (project NetSendo)'], $plan->plan_data['outside_project']);
        $this->assertSame('hello@netsendo.example', $plan->plan_data['sender']);

        $report = $this->runPlan($plan)['message'];
        $this->assertStringEndsWith("\n\nSender: hello@netsendo.example\nOutside the project: Old licence (project NetSendo)", $report);
    }

    public static function plansThatWriteNoSender(): array
    {
        return [
            'nothing is sent' => ['list', [['show_stats', ['list_id' => 'LIST']]]],
            'a draft only' => ['campaign', [['select_audience', ['list_ids' => ['LIST']]], ['create_message', ['subject' => 'News']]]],
            'a text message' => ['campaign', [
                ['select_audience', ['list_ids' => ['LIST']]], ['create_message', ['type' => 'sms']], ['schedule_send', []],
            ]],
            'a funnel that follows a tag' => ['funnel', [['create_funnel_from_playbook', ['playbook' => 'winback', 'list_id' => 'LIST']]]],
        ];
    }

    #[DataProvider('plansThatWriteNoSender')]
    public function test_a_plan_that_writes_no_mailbox_names_no_sender(string $agent, array $steps): void
    {
        $netsendo = $this->project('NetSendo', ['default_mailbox_id' => $this->mailbox('hello@netsendo.example')->id]);
        $list = $this->listIn($netsendo, 'Old licence', 1);
        $steps = json_decode(str_replace('"LIST"', (string) $list->id, json_encode($steps)), true);

        $this->assertArrayNotHasKey('sender', $this->planned($netsendo, $steps, $agent)->plan_data);
    }

    public function test_the_card_shows_the_planned_sender_and_after_the_run_the_real_one(): void
    {
        $netsendo = $this->project('NetSendo', ['default_mailbox_id' => $this->mailbox('hello@netsendo.example')->id]);
        $list = $this->listIn($netsendo, 'Old licence', 1);
        $plan = $this->planned(null, $this->campaign(['list_ids' => [$list->id]]));

        $this->assertSame('hello@netsendo.example', $plan->plan_data['sender']);
        $this->assertSame('hello@netsendo.example', AgentOrchestrator::planCard($plan)['sender']);

        // The project gets another mailbox before the plan runs
        $netsendo->update(['default_mailbox_id' => $this->mailbox('new@netsendo.example')->id]);
        $report = $this->runPlan($plan)['message'];

        $this->assertSame('new@netsendo.example', AgentOrchestrator::planCard($plan->fresh())['sender']);
        $this->assertStringEndsWith("\n\nSender: new@netsendo.example", $report);
    }

    public function test_a_plan_that_sends_an_existing_message_names_its_sender_only_after_the_run(): void
    {
        $netsendo = $this->project('NetSendo', ['default_mailbox_id' => $this->mailbox('hello@netsendo.example')->id]);
        $list = $this->listIn($netsendo, 'Old licence', 1);
        $draft = fn (array $attributes = []) => Message::create([
            'user_id' => $this->user->id, 'subject' => 'Draft', 'content' => '<p>Our news of this week</p>',
            'channel' => 'email', 'type' => 'broadcast', 'status' => 'draft', ...$attributes,
        ])->id;
        $messages = [
            [$draft(), 'hello@netsendo.example'],
            [$draft(['mailbox_id' => $this->mailbox('chosen@netsendo.example')->id]), null],
        ];

        foreach ($messages as [$message, $real]) {
            $plan = $this->planned($netsendo, [['schedule_send', ['send_at' => 'immediate', 'list_ids' => [$list->id], 'message_id' => $message]]]);

            $this->assertArrayNotHasKey('sender', $plan->plan_data);
            $this->assertNull(AgentOrchestrator::planCard($plan)['sender']);

            $this->runPlan($plan);

            $this->assertSame('completed', $plan->fresh()->status);
            $this->assertSame($real, AgentOrchestrator::planCard($plan->fresh())['sender']);
        }
    }

    public function test_a_message_the_plan_writes_itself_keeps_its_expected_sender(): void
    {
        $netsendo = $this->project('NetSendo', ['default_mailbox_id' => $this->mailbox('hello@netsendo.example')->id]);
        $steps = $this->campaign(['list_ids' => [$this->listIn($netsendo, 'Old licence', 1)->id]]);
        // Planners put the number of the create_message step here; the run ignores it too
        $steps[3][1]['message_id'] = 3;

        $this->assertSame('hello@netsendo.example', $this->planned($netsendo, $steps)->plan_data['sender']);
    }

    public function test_after_a_run_that_wrote_no_mailbox_the_expected_sender_is_gone(): void
    {
        $box = $this->mailbox('hello@netsendo.example');
        $netsendo = $this->project('NetSendo', ['default_mailbox_id' => $box->id]);
        $list = $this->listIn($netsendo, 'Old licence', 1);
        $plan = $this->planned($netsendo, $this->campaign(['list_ids' => [$list->id]]));
        $this->assertSame('hello@netsendo.example', AgentOrchestrator::planCard($plan)['sender']);

        // Reached its limit before the plan ran
        $box->update(['daily_limit' => 5, 'sent_today' => 5, 'sent_today_date' => today()]);
        $this->runPlan($plan);

        $this->assertSame('completed', AiActionPlanStep::where('action_type', 'schedule_send')->firstOrFail()->status);
        $this->assertSame('hello@netsendo.example', $plan->fresh()->plan_data['sender']);
        $this->assertNull(AgentOrchestrator::planCard($plan->fresh())['sender']);
        $this->actingAs($this->user)->getJson(route('brain.api.plans.show', $plan->id))->assertOk()->assertJsonPath('sender', null);
        $this->getJson(route('brain.api.plans.index'))->assertOk()->assertJsonPath('data.0.sender', null);
    }

    public function test_the_expected_sender_stays_until_the_send_has_run(): void
    {
        $plan = $this->planIn(null, 'campaign', [['select_audience', []], ['schedule_send', []]]);
        $plan->update(['plan_data' => ['steps' => [], 'sender' => 'hello@netsendo.example']]);
        [$audience, $send] = $plan->steps()->get()->all();
        $sender = fn () => AgentOrchestrator::planCard($plan)['sender'];

        $audience->markCompleted([]);
        $this->assertSame('hello@netsendo.example', $sender());

        $send->markExecuting();
        $this->assertSame('hello@netsendo.example', $sender());

        // It ran and was refused
        $send->markFailed('Blocked');
        $this->assertNull($sender());

        // Skipped because the step before it failed: stored as failed too, but it never ran
        $audience->markFailed('No lists');
        $this->assertSame('hello@netsendo.example', $sender());

        // A model may answer with text where the settings belong
        $send->update(['config' => 'send it now']);
        $this->assertSame('hello@netsendo.example', $sender());
    }

    public function test_a_list_with_its_own_mailbox_leaves_the_sender_out(): void
    {
        $netsendo = $this->project('NetSendo', ['default_mailbox_id' => $this->mailbox('hello@netsendo.example')->id]);
        $list = $this->listIn($netsendo, 'Own', 1, ['default_mailbox_id' => $this->mailbox('own@netsendo.example')->id]);
        $plan = $this->planned($netsendo, $this->campaign(['list_ids' => [$list->id]]));

        $this->assertSame(['steps'], array_keys($plan->plan_data));
        $this->assertNull(AgentOrchestrator::planCard($plan)['sender']);
        $this->assertStringNotContainsString('Sender:', $this->runPlan($plan)['message']);
    }

    public function test_the_report_reaches_the_conversation_in_the_owners_language(): void
    {
        $this->user->update(['locale' => 'pl']);
        $gapli = $this->project('GAPLI');
        $netsendo = $this->project('NetSendo', ['default_mailbox_id' => $this->mailbox('hello@netsendo.example')->id]);
        $foreign = $this->listIn($netsendo, 'Old licence', 1);
        $plan = $this->planned($gapli, $this->campaign(['list_ids' => [$foreign->id]]));
        $conversation = $this->conversation(['brain_project_id' => $gapli->id]);
        $plan->update(['ai_conversation_id' => $conversation->id, 'status' => 'approved']);

        // A queue worker has no locale of the owner
        App::setLocale('en');
        app()->call([new ExecuteBrainPlanJob($plan->id, $this->user->id), 'handle']);

        $this->assertStringEndsWith(
            "\n\nNadawca: hello@netsendo.example\nPoza projektem: Old licence (projekt NetSendo)",
            $conversation->messages()->latest('id')->firstOrFail()->content,
        );
    }

    public function test_a_failed_run_says_what_was_outside_and_names_no_sender_it_did_not_write(): void
    {
        $gapli = $this->project('GAPLI');
        $netsendo = $this->project('NetSendo', ['default_mailbox_id' => $this->mailbox('hello@netsendo.example')->id]);
        $foreign = $this->listIn($netsendo, 'Old licence', 1);
        $steps = $this->campaign(['list_ids' => [$foreign->id]]);
        $plan = $this->planned($gapli, $steps);
        $this->fakeModel(['marketing message content' => 'nothing useful']);

        $result = $this->runPlan($plan);

        $this->assertTrue($result['failed']);
        $this->assertStringContainsString("\n\nOutside the project: Old licence (project NetSendo)", $result['message']);
        $this->assertStringNotContainsString('Sender:', $result['message']);
    }

    public function test_the_card_joins_what_the_plan_named_with_what_the_run_took(): void
    {
        $plan = $this->planIn($this->project('GAPLI'), 'campaign', [['select_audience', []]]);
        $plan->update(['plan_data' => ['steps' => [], 'outside_project' => ['A (no project)', 'B (project X)']]]);
        $plan->steps()->first()->markCompleted(['outside_project' => ['B (project X)', 'C (no project)']]);

        $this->assertSame(['A (no project)', 'B (project X)', 'C (no project)'], AgentOrchestrator::planCard($plan)['outside_project']);
    }

    public function test_the_line_creates_no_approval_and_changes_no_mode(): void
    {
        $gapli = $this->project('GAPLI');
        $own = $this->listIn($gapli, 'GAPLI readers', 1);
        $foreign = $this->listIn($this->project('NetSendo'), 'Old licence', 1);

        foreach (['semi_auto' => 1, 'autonomous' => 0] as $mode => $approvals) {
            foreach ([$own, $foreign] as $list) {
                AiPendingApproval::query()->delete();
                $this->ask($gapli, $this->campaign(['list_ids' => [$list->id]]), $mode);

                $this->assertSame($approvals, AiPendingApproval::count(), "{$mode}, {$list->name}");
                $this->assertSame($mode, AiActionPlan::latest('id')->firstOrFail()->work_mode);
            }
        }
    }

    public function test_the_plan_endpoints_return_the_project_the_sender_and_what_is_outside(): void
    {
        $gapli = $this->project('GAPLI');
        $netsendo = $this->project('NetSendo', ['default_mailbox_id' => $this->mailbox('hello@netsendo.example')->id]);
        $foreign = $this->listIn($netsendo, 'Old licence', 1);
        $id = $this->ask($gapli, $this->campaign(['list_ids' => [$foreign->id]]))->json('plan_id');
        $expected = ['project' => 'GAPLI', 'sender' => 'hello@netsendo.example', 'outside_project' => ['Old licence (project NetSendo)']];

        $bodies = [
            $this->getJson(route('brain.api.plans.index'))->assertOk()->assertJsonCount(4, 'data.0.steps')->json('data.0'),
            $this->getJson(route('brain.api.plans.show', $id))->assertOk()->assertJsonCount(4, 'steps')->json(),
            $this->getJson(route('brain.api.approvals.index'))->assertOk()->json('approvals.0.plan'),
        ];

        foreach ($bodies as $body) {
            $this->assertSame($expected, array_intersect_key($body, $expected));
            $this->assertArrayNotHasKey('brain_project_id', $body);
        }
    }

    public function test_plans_without_a_project_return_empty_fields_in_the_panel(): void
    {
        $plan = $this->planIn(null, 'campaign', [['select_audience', []]]);

        $this->actingAs($this->user)->getJson(route('brain.api.plans.show', $plan->id))->assertOk()
            ->assertJsonPath('project', null)->assertJsonPath('sender', null)->assertJsonPath('outside_project', []);
    }

    public function test_the_public_api_adds_the_fields_only_for_an_account_with_projects(): void
    {
        $plan = $this->planIn(null, 'campaign', [['select_audience', []]]);
        $key = ApiKey::generate($this->user->id, 'Integration', ['brain:read'])['key'];
        $read = fn () => [
            $this->withToken($key)->getJson('/api/v1/brain/plans')->assertOk()->json('data.0'),
            $this->withToken($key)->getJson("/api/v1/brain/plans/{$plan->id}")->assertOk()->json(),
        ];

        foreach ($read() as $body) {
            $this->assertEmpty(array_intersect(['project', 'sender', 'outside_project'], array_keys($body)));
        }

        $this->project('GAPLI');

        foreach ($read() as $body) {
            $this->assertSame([], $body['outside_project']);
            $this->assertArrayHasKey('project', $body);
            $this->assertArrayHasKey('sender', $body);
        }
    }

    public function test_the_plan_card_in_the_public_api_has_the_fields_only_for_an_account_with_projects(): void
    {
        $this->mode('semi_auto');
        $this->modelPlans($this->campaign(['list_ids' => [$this->listIn(null, 'Loose', 1)->id]]));
        $key = ApiKey::generate($this->user->id, 'Integration', ['brain:read', 'brain:write'])['key'];
        $cards = function () use ($key) {
            $answer = $this->withToken($key)
                ->postJson('/api/v1/brain/chat', ['message' => 'Send the news to them', 'force_new' => true])
                ->assertOk()->assertJsonPath('type', 'approval_request')->json();
            $messages = $this->withToken($key)
                ->getJson("/api/v1/brain/conversations/{$answer['conversation_id']}")->assertOk()->json('messages');

            return [$answer['plan'], collect($messages)->pluck('plan')->filter()->sole()];
        };

        foreach ($cards() as $card) {
            $this->assertSame(['id', 'title', 'steps'], array_keys($card));
        }

        $project = $this->project('GAPLI');

        foreach ($cards() as $card) {
            $this->assertSame(['id', 'title', 'project', 'sender', 'outside_project', 'steps'], array_keys($card));
        }

        $project->update(['archived_at' => now()]);

        foreach ($cards() as $card) {
            $this->assertSame(['id', 'title', 'steps'], array_keys($card));
        }
    }

    public function test_the_plan_card_in_the_panel_always_has_the_fields(): void
    {
        $answer = $this->ask(null, $this->campaign(['list_ids' => [$this->listIn(null, 'Loose', 1)->id]]));
        $messages = $this->getJson(route('brain.api.conversations.show', $answer->json('conversation_id')))->assertOk()->json('messages');

        foreach ([$answer->json('plan'), collect($messages)->pluck('plan')->filter()->sole()] as $card) {
            $this->assertSame(['id', 'title', 'project', 'sender', 'outside_project', 'steps'], array_keys($card));
        }
    }

    public function test_the_list_of_plans_reads_the_projects_once(): void
    {
        $gapli = $this->project('GAPLI');
        $queries = function () {
            $count = 0;
            DB::listen(function () use (&$count) {
                $count++;
            });
            $this->actingAs($this->user)->getJson(route('brain.api.plans.index'))->assertOk();
            $this->actingAs($this->user)->getJson(route('brain.api.approvals.index'))->assertOk();

            return $count;
        };
        $waiting = fn () => AiPendingApproval::create([
            'ai_action_plan_id' => $this->planIn($gapli, 'campaign', [['select_audience', []]])->id,
            'user_id' => $this->user->id, 'channel' => 'web', 'status' => 'pending', 'summary' => 'Plan', 'expires_at' => now()->addDay(),
        ]);

        $waiting();
        $queries();
        $one = $queries();
        array_map(fn () => $waiting(), range(1, 5));

        $this->assertSame($one, $queries());
    }
}

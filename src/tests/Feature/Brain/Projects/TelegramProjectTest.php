<?php

namespace Tests\Feature\Brain\Projects;

use App\Models\AiBrainActivityLog;
use App\Models\AiBrainSettings;
use App\Models\AiCampaignCalendar;
use App\Models\AiConversation;
use App\Models\AiGoal;
use App\Models\BrainProject;
use App\Models\KnowledgeEntry;
use App\Services\Brain\AgentOrchestrator;
use App\Services\Brain\Projects\CurrentProject;
use App\Services\Brain\Telegram\TelegramBotService;
use App\Services\Brain\WeeklyDigestService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\Feature\Brain\Projects\Concerns\WorksWithProjects;
use Tests\Feature\Concerns\ActivatesGold;
use Tests\TestCase;

/** The Telegram bot shows and chooses the project, and its commands work inside it. */
class TelegramProjectTest extends TestCase
{
    use ActivatesGold;
    use RefreshDatabase;
    use WorksWithProjects;

    private const CHAT = '1001';

    /** /help as it was before projects */
    private const HELP = "📖 **NetSendo Brain Commands:**\n\n"
        ."🔗 `/connect CODE` — Link NetSendo account\n"
        ."🔌 `/disconnect` — Unlink account\n"
        ."🔧 `/mode [mode]` — Change work mode\n"
        ."📊 `/status` — Account status and tokens\n"
        ."🆕 `/new` — Start a new conversation\n"
        ."📝 `/knowledge [text]` — Add to knowledge base\n"
        ."🎯 `/goals` — View active goals with progress\n"
        ."📈 `/kpi` — Quick KPI snapshot\n"
        ."📊 `/report` — Weekly performance report\n"
        ."📅 `/calendar` — Upcoming planned campaigns\n"
        ."❓ `/help` — This help\n\n"
        ."**Work modes:**\n"
        ."🤖 `autonomous` — AI does everything automatically\n"
        ."🤝 `semi_auto` — AI proposes, you approve\n"
        ."👤 `manual` — AI advises, you execute\n\n"
        ."**Example commands:**\n"
        ."• \"Create a welcome campaign\"\n"
        ."• \"Show my lists\"\n"
        ."• \"Write a newsletter about a new product\"\n"
        ."• \"Clean bounced from the main list\"";

    private \App\Models\User $user;

    /** @var list<Request> requests to the fake Telegram */
    private array $sentToTelegram = [];

    private int $messageId = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->activateGold();
        config(['services.telegram.bot_token' => '111:shared-bot-token']);

        Http::preventStrayRequests();
        Http::fake(['api.telegram.org/*' => function (Request $request) {
            $this->sentToTelegram[] = $request;

            return Http::response(['ok' => true, 'result' => ['message_id' => 1]]);
        }]);

        $this->user = $this->brainUser();
        AiBrainSettings::getForUser($this->user->id)->update(['telegram_chat_id' => self::CHAT]);
        $this->fakeModel([]);
    }

    protected function tearDown(): void
    {
        $this->assertNull(CurrentProject::id());

        parent::tearDown();
    }

    public function test_project_by_name_sets_it_by_hand_and_the_next_answer_runs_in_it(): void
    {
        $gapli = $this->project('GAPLI', ['aliases' => ['gapli.com']]);

        $this->telegram('/project gapli.com');

        $conversation = $this->current();
        $this->assertSame([$gapli->id, 'manual'], [$conversation->brain_project_id, $conversation->project_choice]);
        $this->assertSame('Project: GAPLI (chosen by hand).', $this->lastTelegramText());

        $this->telegram('/project auto');
        $this->assertSame('auto', $conversation->fresh()->project_choice);
        $this->assertSame('Project: GAPLI (automatic).', $this->lastTelegramText());

        $this->telegram('/project none');
        $this->assertSame([null, 'manual'], [$conversation->fresh()->brain_project_id, $conversation->fresh()->project_choice]);
        $this->assertSame('This conversation works without a project.', $this->lastTelegramText());
    }

    public function test_a_recognised_project_is_the_first_line_of_the_answer(): void
    {
        $gapli = $this->project('GAPLI');
        $this->fakeModel([
            'HIGH-LEVEL GOAL' => '{"is_goal": false, "project_id": '.$gapli->id.'}',
            "Classify the user's intent" => '{"requires_agent": false, "intent": "question", "project_id": '.$gapli->id.'}',
        ]);

        $this->telegram('what sells best in GAPLI?');

        $this->assertSame("Brain took this as project GAPLI.\nBrain answer", $this->lastTelegramText());
    }

    public function test_a_goal_from_telegram_takes_its_project_with_no_extra_model_call(): void
    {
        $goal = fn (string $more = '') => [
            'HIGH-LEVEL GOAL' => '{"is_goal": true, "title": "Grow", "confidence": 0.9'.$more.'}',
            'Decompose this goal' => '{"plans": []}',
        ];
        $this->fakeModel($goal());
        $this->telegram('grow the GAPLI list to 1000 people');
        $callsWithoutProjects = count($this->prompts);
        $this->assertSame(1, AiGoal::count());
        AiConversation::query()->delete();
        AiGoal::query()->delete();

        $gapli = $this->project('GAPLI');
        $this->prompts = [];
        $this->fakeModel($goal(', "project_id": '.$gapli->id));
        $this->telegram('grow the GAPLI list to 1000 people');

        $this->assertCount($callsWithoutProjects, $this->prompts);
        $this->assertSame([$gapli->id, 'auto'], [$this->current()->brain_project_id, $this->current()->project_choice ?? 'auto']);
        $this->assertSame($gapli->id, AiGoal::sole()->brain_project_id);
        $this->assertStringStartsWith("Brain took this as project GAPLI.\n", $this->lastTelegramText());
    }

    public function test_the_first_line_speaks_the_language_of_the_user_and_does_not_break_the_formatting(): void
    {
        AiBrainSettings::getForUser($this->user->id)->update(['preferred_language' => 'pl']);
        $project = $this->project('my_shop *new*');
        $this->fakeModel([
            'HIGH-LEVEL GOAL' => '{"is_goal": false, "project_id": '.$project->id.'}',
            "Classify the user's intent" => '{"requires_agent": false, "intent": "question", "project_id": '.$project->id.'}',
        ]);

        $this->telegram('what sells best?');

        $this->assertSame("Brain przyjął projekt my\\_shop \\*new\\*.\nBrain answer", $this->lastTelegramText());
    }

    public function test_a_plan_to_approve_starts_with_the_project_too(): void
    {
        $this->app->instance(AgentOrchestrator::class, Mockery::mock(AgentOrchestrator::class, function ($mock) {
            $mock->shouldReceive('processMessage')->andReturn([
                'type' => 'approval_request', 'message' => 'The plan', 'approval_id' => 7,
                'project' => ['notice_text' => 'Brain moved to project GAPLI.'],
            ]);
        }));

        $this->telegram('send it');

        $this->assertSame("Brain moved to project GAPLI.\nThe plan", $this->lastTelegramText());
        $this->assertSame(['approve:7', 'reject:7'], $this->lastButtons());
    }

    public function test_knowledge_added_from_telegram_goes_to_the_current_project(): void
    {
        $gapli = $this->project('GAPLI');
        $this->telegram('/project GAPLI');

        $this->telegram('/knowledge Our returns take 14 days');

        $entry = KnowledgeEntry::latest('id')->first();
        $this->assertSame([$gapli->id, 'Our returns take 14 days'], [$entry->brain_project_id, $entry->content]);

        $this->telegram('/project none');
        $this->telegram('/knowledge We answer within a day');
        $this->assertNull(KnowledgeEntry::latest('id')->first()->brain_project_id);
    }

    public function test_projects_lists_the_active_projects_and_marks_the_current_one(): void
    {
        $this->project('GAPLI');
        $this->project('Net_Sendo');
        $this->project('Old shop', ['archived_at' => now()]);
        $this->foreignProject();

        $this->telegram('/projects');
        $this->assertSame("Your projects:\n▫️ GAPLI\n▫️ Net\\_Sendo", $this->lastTelegramText());

        $this->telegram('/project GAPLI');
        $this->telegram('/projects');
        $this->assertSame("Your projects:\n✅ GAPLI\n▫️ Net\\_Sendo", $this->lastTelegramText());
    }

    public function test_project_alone_shows_the_state_with_a_button_for_each_choice(): void
    {
        $gapli = $this->project('GAPLI');
        $netsendo = $this->project('NetSendo');
        $this->foreignProject();

        $this->telegram('/project');

        $this->assertSame('Project: automatic. None recognised yet.', $this->lastTelegramText());
        $this->assertSame(["project:{$gapli->id}", "project:{$netsendo->id}", 'project:auto', 'project:none'], $this->lastButtons());
    }

    public function test_the_buttons_choose_the_project(): void
    {
        $gapli = $this->project('GAPLI');

        $this->press("project:{$gapli->id}");
        $conversation = $this->current();
        $this->assertSame([$gapli->id, 'manual'], [$conversation->brain_project_id, $conversation->project_choice]);
        $this->assertSame('Project: GAPLI (chosen by hand).', $this->lastTelegramText());
        $this->assertStringEndsWith('/answerCallbackQuery', $this->sentToTelegram[0]->url());

        $this->press('project:auto');
        $this->assertSame('auto', $conversation->fresh()->project_choice);

        $this->press('project:none');
        $this->assertSame([null, 'manual'], [$conversation->fresh()->brain_project_id, $conversation->fresh()->project_choice]);
    }

    public function test_a_button_for_a_project_that_cannot_be_chosen_says_so_and_changes_nothing(): void
    {
        $gapli = $this->project('GAPLI');
        $ended = $this->project('Old shop');
        $ended->update(['archived_at' => now()]);
        $foreign = $this->foreignProject();
        $this->telegram('/project GAPLI');

        foreach ([$ended->id, $foreign->id, 999999, 'x', ''] as $id) {
            $this->press("project:{$id}");

            $this->assertSame("That project is no longer available.\nProject: GAPLI (chosen by hand).", $this->lastTelegramText());
            $this->assertSame(["project:{$gapli->id}", 'project:auto', 'project:none'], $this->lastButtons());
            $this->assertSame($gapli->id, $this->current()->brain_project_id);
        }
    }

    public function test_a_button_of_the_only_project_says_so_after_the_project_has_ended(): void
    {
        foreach (['archived', 'deleted'] as $end) {
            $project = $this->project("Shop {$end}");
            $this->telegram("/project Shop {$end}");
            $end === 'archived' ? $project->update(['archived_at' => now()]) : $project->delete();

            $this->press("project:{$project->id}");

            $this->assertStringStartsWith("That project is no longer available.\n", $this->lastTelegramText());
            $this->assertStringContainsString(
                $end === 'archived' ? 'Project: automatic. None recognised yet.' : 'Project: automatic.',
                $this->lastTelegramText(),
            );
            $this->assertArrayNotHasKey('reply_markup', $this->lastMessage()->data());

            foreach (['project:auto', 'project:none'] as $button) {
                $this->press($button);
                $this->assertSame('Projects are set up in the NetSendo panel.', $this->lastTelegramText());
            }
        }
    }

    public function test_goals_and_the_calendar_of_a_project_name_it(): void
    {
        $project = $this->project('my_shop');
        $this->project('NetSendo');
        $this->telegram('/project my_shop');

        $this->telegram('/goals');
        $this->assertSame('🎯 Project my\_shop has no active goals.', $this->lastTelegramText());
        $this->telegram('/calendar');
        $this->assertSame('📅 Project my\_shop has no planned campaigns.', $this->lastTelegramText());

        AiGoal::create([...$this->goalFields(), 'brain_project_id' => $project->id]);
        AiCampaignCalendar::create([
            'user_id' => $this->user->id, 'brain_project_id' => $project->id,
            'planned_date' => now()->addDay()->toDateString(), 'week_start' => now()->startOfWeek()->toDateString(),
            'campaign_type' => 'newsletter', 'topic' => 'Spring', 'target_audience' => 'all', 'status' => 'draft',
        ]);

        foreach (['/goals', '/calendar'] as $command) {
            $this->telegram($command);
            $this->assertStringStartsWith('Project: my\_shop'."\n", $this->lastTelegramText());
        }
    }

    public function test_without_projects_the_empty_calendar_and_goals_read_as_before(): void
    {
        $this->telegram('/goals');
        $this->assertSame("🎯 No active goals.\n\nCreate one in the Brain Monitor or via chat.", $this->lastTelegramText());

        $this->telegram('/calendar');
        $this->assertSame('📅 No planned campaigns. The Brain will generate a calendar during the next CRON cycle.', $this->lastTelegramText());

        AiCampaignCalendar::create([
            'user_id' => $this->user->id, 'planned_date' => now()->addDay()->toDateString(), 'week_start' => now()->startOfWeek()->toDateString(),
            'campaign_type' => 'newsletter', 'topic' => 'Spring', 'target_audience' => 'all', 'status' => 'draft',
        ]);
        $this->telegram('/calendar');
        $this->assertStringStartsWith("📅 *Upcoming Campaigns*\n", $this->lastTelegramText());
    }

    public function test_a_name_typed_exactly_wins_over_the_names_found_in_the_text(): void
    {
        $ai = $this->project('AI', ['aliases' => ['X']]);
        $shop = $this->project('Shop');
        $outlet = $this->project('Shop outlet', ['aliases' => ['outlet']]);

        foreach (['  ai ' => $ai, 'x' => $ai, 'SHOP' => $shop, 'shop outlet' => $outlet, 'the outlet please' => $outlet] as $argument => $project) {
            $this->telegram('/project none');
            $this->telegram("/project {$argument}");

            $this->assertSame($project->id, $this->current()->brain_project_id, $argument);
        }
    }

    public function test_a_stored_row_with_broken_other_names_does_not_break_the_choice_by_name(): void
    {
        $broken = $this->project('Broken');
        DB::table('brain_projects')->where('id', $broken->id)->update(['aliases' => json_encode('not a list')]);
        $shop = $this->project('Shop');

        foreach (['shop' => $shop, 'broken' => $broken] as $argument => $project) {
            $this->telegram("/project {$argument}");

            $this->assertSame($project->id, $this->current()->brain_project_id, $argument);
        }
    }

    public function test_a_name_that_fits_no_project_or_several_answers_with_the_list(): void
    {
        $this->project('GAPLI');
        $this->project('NetSendo');
        $this->foreignProject();
        $list = "Your projects:\n▫️ GAPLI\n▫️ NetSendo";

        foreach (['Foreign', 'nothing like it', 'GAPLI and NetSendo'] as $argument) {
            $this->telegram("/project {$argument}");

            $this->assertSame($list, $this->lastTelegramText());
            $conversation = $this->current();
            $this->assertSame([null, 'auto'], [$conversation->brain_project_id, $conversation->project_choice]);
        }
    }

    public function test_auto_and_none_are_choices_even_when_a_project_has_that_name(): void
    {
        $this->project('Auto');
        $this->project('None');

        $this->telegram('/project Auto');
        $this->assertSame([null, 'auto'], [$this->current()->brain_project_id, $this->current()->project_choice]);

        $this->telegram('/project NONE');
        $this->assertSame([null, 'manual'], [$this->current()->brain_project_id, $this->current()->project_choice]);
    }

    public function test_a_new_conversation_keeps_the_project_chosen_by_hand_and_says_so(): void
    {
        $gapli = $this->project('GAPLI');
        $this->telegram('/project GAPLI');
        $first = $this->current();
        $this->travel(1)->minutes();

        $this->telegram('/new');
        $this->telegram('hello');

        $conversation = $this->current();
        $this->assertNotSame($first->id, $conversation->id);
        $this->assertSame([$gapli->id, 'manual'], [$conversation->brain_project_id, $conversation->project_choice]);
        $this->assertSame("Continuing in project GAPLI.\nBrain answer", $this->lastTelegramText());
    }

    public function test_without_projects_the_project_commands_say_where_to_set_them_up(): void
    {
        $this->foreignProject();

        foreach (['/projects', '/project', '/project auto', '/project Foreign'] as $command) {
            $this->telegram($command);
            $this->assertSame('Projects are set up in the NetSendo panel.', $this->lastTelegramText());
        }

        $this->press('project:auto');
        $this->assertSame('Projects are set up in the NetSendo panel.', $this->lastTelegramText());
        $this->assertSame(0, AiConversation::count());
    }

    public function test_a_chat_that_is_not_linked_learns_nothing(): void
    {
        $this->project('GAPLI');
        AiBrainSettings::getForUser($this->user->id)->update(['telegram_chat_id' => null]);
        AiBrainSettings::getForUser($this->user->id)->update(['telegram_bot_token' => '222:own']);

        foreach (['/projects', '/project GAPLI'] as $command) {
            $this->telegram($command);
            $this->assertSame('⚠️ Not connected.', $this->lastTelegramText());
        }

        $this->assertSame(0, AiConversation::count());
    }

    public function test_help_names_the_project_commands_only_with_a_project(): void
    {
        $this->telegram('/help');
        $this->assertSame(self::HELP, $this->lastTelegramText());

        $this->project('GAPLI');
        $this->telegram('/help');

        $this->assertSame(str_replace(
            '❓ `/help`',
            "📁 `/projects` — Your projects\n📂 `/project [name]` — Show or change the project of this conversation\n❓ `/help`",
            self::HELP,
        ), $this->lastTelegramText());
    }

    public function test_without_projects_goals_and_a_message_read_as_before(): void
    {
        AiGoal::create([...$this->goalFields(), 'priority' => 'high', 'progress_percent' => 0]);

        $this->telegram('/goals');
        $this->assertSame("🎯 *Active Goals*\n\n🔴 *Grow the newsletter*\n   ░░░░░░░░░░ 0%\n", $this->lastTelegramText());
        $this->assertSame(0, AiConversation::count());

        $this->telegram('hello');
        $this->assertSame('Brain answer', $this->lastTelegramText());
    }

    public function test_goals_and_the_calendar_are_those_of_the_project(): void
    {
        $gapli = $this->project('GAPLI');
        $other = $this->project('NetSendo');

        foreach (['gapli' => $gapli, 'netsendo' => $other, 'general' => null] as $name => $project) {
            AiGoal::create([...$this->goalFields(), 'title' => "Goal {$name}", 'brain_project_id' => $project?->id]);
            AiCampaignCalendar::create([
                'user_id' => $this->user->id, 'brain_project_id' => $project?->id,
                'planned_date' => now()->addDay()->toDateString(), 'week_start' => now()->startOfWeek()->toDateString(),
                'campaign_type' => 'newsletter', 'topic' => "Topic {$name}", 'target_audience' => 'all', 'status' => 'draft',
            ]);
        }

        foreach (['/goals' => 'Goal', '/calendar' => 'Topic'] as $command => $word) {
            // Without a project everything of the account is listed, as before
            $this->telegram('/project none');
            $this->telegram($command);
            foreach (['gapli', 'netsendo', 'general'] as $name) {
                $this->assertStringContainsString("{$word} {$name}", $this->lastTelegramText());
            }

            $this->telegram('/project GAPLI');
            $this->telegram($command);
            $this->assertStringContainsString("{$word} gapli", $this->lastTelegramText());
            $this->assertStringNotContainsString("{$word} netsendo", $this->lastTelegramText());
            $this->assertStringNotContainsString("{$word} general", $this->lastTelegramText());
        }
    }

    public function test_the_report_and_the_numbers_run_inside_the_project(): void
    {
        $gapli = $this->project('GAPLI');
        $this->telegram('/project GAPLI');

        $this->telegram('/report');
        $this->assertSame($gapli->id, AiBrainActivityLog::where('event_type', 'weekly_digest')->sole()->brain_project_id);

        // The snapshot writes nothing, so the project is read while it counts the campaigns
        $during = [];
        DB::listen(function (QueryExecuted $query) use (&$during) {
            if (str_contains($query->sql, 'ai_performance_snapshots')) {
                $during[] = CurrentProject::id();
            }
        });
        $this->telegram('/kpi');

        $this->assertNotEmpty($during);
        $this->assertSame([$gapli->id], array_values(array_unique($during)));
        $this->assertStringContainsString('KPI Snapshot', $this->lastTelegramText());
    }

    public function test_the_project_is_left_also_when_a_command_fails(): void
    {
        $gapli = $this->project('GAPLI');
        $this->telegram('/project GAPLI');
        $during = null;
        $this->app->instance(WeeklyDigestService::class, Mockery::mock(WeeklyDigestService::class, function ($mock) use (&$during) {
            $mock->shouldReceive('generateDigest')->andReturnUsing(function () use (&$during) {
                $during = CurrentProject::id();

                // Not an Exception, so the command does not catch it
                throw new \Error('broken');
            });
        }));

        try {
            $this->telegram('/report');
            $this->fail('The error should have left the service.');
        } catch (\Error $e) {
            $this->assertSame('broken', $e->getMessage());
        }

        $this->assertSame($gapli->id, $during);
        $this->assertNull(CurrentProject::id());
    }

    public function test_the_commands_ignore_a_project_that_has_ended(): void
    {
        $gapli = $this->project('GAPLI');
        $this->project('NetSendo');
        $this->telegram('/project GAPLI');
        $gapli->update(['archived_at' => now()]);

        $this->telegram('/knowledge Our returns take 14 days');
        $this->assertNull(KnowledgeEntry::latest('id')->first()->brain_project_id);

        $this->telegram('/project');
        $this->assertSame('Project: automatic. None recognised yet.', $this->lastTelegramText());
    }

    private function telegram(string $text): void
    {
        app(TelegramBotService::class)->processUpdate(['message' => [
            'message_id' => ++$this->messageId, 'chat' => ['id' => (int) self::CHAT],
            'from' => ['username' => 'owner'], 'text' => $text,
        ]]);
    }

    private function press(string $data): void
    {
        $this->sentToTelegram = [];

        app(TelegramBotService::class)->processUpdate(['callback_query' => [
            'id' => (string) ++$this->messageId, 'data' => $data,
            'message' => ['chat' => ['id' => (int) self::CHAT]],
        ]]);
    }

    private function lastMessage(): Request
    {
        return collect($this->sentToTelegram)
            ->last(fn (Request $request) => str_ends_with($request->url(), '/sendMessage'));
    }

    private function lastTelegramText(): string
    {
        return $this->lastMessage()['text'];
    }

    /** @return list<string> the callback data of the buttons under the last message */
    private function lastButtons(): array
    {
        $keyboard = json_decode($this->lastMessage()['reply_markup'], true)['inline_keyboard'];

        return array_column(array_merge(...$keyboard), 'callback_data');
    }

    private function current(): AiConversation
    {
        return AiConversation::forUser($this->user->id)->forChannel('telegram')->latest('id')->firstOrFail();
    }
}

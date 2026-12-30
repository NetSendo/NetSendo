<?php

namespace Tests\Feature\Brain\Projects;

use App\Console\Commands\RunBrainCronCommand;
use App\Models\AiBrainSettings;
use App\Models\AiCampaignCalendar;
use App\Models\BrainProject;
use App\Models\Message;
use App\Models\User;
use App\Services\Brain\AgentOrchestrator;
use App\Services\Brain\CampaignCalendarService;
use App\Services\Brain\PreSendSafetyService;
use App\Services\Brain\Projects\CurrentProject;
use App\Services\Brain\Projects\SendQuota;
use Illuminate\Console\OutputStyle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Tests\Feature\Brain\Projects\Concerns\WorksWithProjects;
use Tests\Feature\Concerns\ActivatesGold;
use Tests\TestCase;

/**
 * The weekly send limit is one number, counted apart for the lists of each project and for the
 * lists of no project. The recipient lists decide, never the conversation.
 */
class SendQuotaTest extends TestCase
{
    use ActivatesGold;
    use RefreshDatabase;
    use WorksWithProjects;

    private User $user;

    private SendQuota $quota;

    protected function setUp(): void
    {
        parent::setUp();

        // A Wednesday morning: inside the send window and away from the edges of the week
        $this->travelTo('2027-01-13 10:00:00');
        $this->activateGold();
        $this->user = $this->brainUser();
        $this->quota = app(SendQuota::class);
        $this->fakeModel([
            'marketing message content' => '{"subject": "News", "preview_text": "Read", "content": "<p>Our news of this week</p>"}',
            'planning the upcoming week' => '[{"planned_day": 2, "campaign_type": "newsletter", "topic": "New topic"}]',
        ]);
    }

    /** A broadcast of this week. */
    private function broadcast(array $listIds, string $status, array $attributes = []): Message
    {
        $message = Message::create([
            'user_id' => $this->user->id, 'subject' => 'News', 'content' => '<p>Our news of this week</p>',
            'channel' => 'email', 'type' => 'broadcast', 'status' => $status, 'scheduled_at' => now(), ...$attributes,
        ]);
        $message->contactLists()->sync($listIds);

        return $message;
    }

    private function violations(Message $message): array
    {
        return app(PreSendSafetyService::class)->check($this->user, $message, 1)['violations'];
    }

    public function test_a_full_project_does_not_stop_another_one(): void
    {
        [$a, $b] = [$this->project('A'), $this->project('B')];
        [$listA, $listB] = [$this->listIn($a, 'A', 1), $this->listIn($b, 'B', 1)];
        foreach (range(1, 5) as $i) {
            $this->broadcast([$listA->id], 'sent');
        }

        $this->assertNull($this->quota->full($this->user, $this->broadcast([$listB->id], 'draft'), 5));
        $full = $this->quota->full($this->user, $this->broadcast([$listA->id], 'draft'), 5);
        $this->assertSame(['A', 5, 5], [$full['project']->name, $full['sent'], $full['max']]);
    }

    public function test_the_limit_follows_the_lists_not_the_conversation_and_counts_manual_sends(): void
    {
        [$a, $b] = [$this->project('A'), $this->project('B')];
        $listA = $this->listIn($a, 'A', 1);
        $this->listIn($b, 'B', 1);
        foreach (range(1, 5) as $i) {
            $this->broadcast([$listA->id], $i % 2 ? 'sent' : 'scheduled');
        }
        $send = $this->broadcast([$listA->id], 'draft');

        $violations = CurrentProject::run($b, fn () => $this->violations($send));

        $this->assertSame(['Weekly send limit of project A reached (5 of 5).'], $violations);
    }

    public function test_a_campaign_to_lists_of_two_projects_takes_a_place_in_both(): void
    {
        [$a, $b] = [$this->project('A'), $this->project('B')];
        [$listA, $listB] = [$this->listIn($a, 'A'), $this->listIn($b, 'B')];
        $this->broadcast([$listA->id, $listB->id], 'sent');

        $this->assertSame(1, $this->quota->sentThisWeek($this->user, $a));
        $this->assertSame(1, $this->quota->sentThisWeek($this->user, $b));
        $this->assertSame(0, $this->quota->sentThisWeek($this->user, null));
        $full = $this->quota->full($this->user, $this->broadcast([$listB->id], 'draft'), 1);
        $this->assertSame('B', $full['project']->name);
    }

    public function test_the_first_full_group_in_the_order_of_the_lists_is_named(): void
    {
        [$a, $b] = [$this->project('A'), $this->project('B')];
        [$listA, $listB] = [$this->listIn($a, 'A'), $this->listIn($b, 'B')];
        $loose = $this->listIn(null, 'Loose');
        $this->broadcast([$listA->id, $listB->id, $loose->id], 'sent');
        $send = $this->broadcast([], 'draft');

        $named = function (array $lists) use ($send) {
            $send->setRelation('contactLists', collect($lists));

            return $this->quota->full($this->user, $send, 1)['project']?->name;
        };

        $this->assertSame('B', $named([$listB, $listA]));
        $this->assertSame('A', $named([$listA, $listB]));
        $this->assertNull($named([$loose, $listA]));
        $this->assertSame('A', $named([$listA, $loose]));
    }

    public function test_lists_without_a_project_form_a_group_of_their_own(): void
    {
        $a = $this->project('A');
        $listA = $this->listIn($a, 'A');
        [$loose, $other] = [$this->listIn(null, 'Loose'), $this->listIn(null, 'Other')];
        foreach (range(1, 5) as $i) {
            $this->broadcast([$loose->id], 'sent');
        }

        $this->assertNull($this->quota->full($this->user, $this->broadcast([$listA->id], 'draft'), 5));
        $full = $this->quota->full($this->user, $this->broadcast([$other->id], 'draft'), 5);
        $this->assertSame([null, 5, 5], [$full['project'], $full['sent'], $full['max']]);
        $this->assertSame(
            ['Weekly campaign limit reached (5/5 this week)'],
            $this->violations($this->broadcast([$other->id], 'draft')),
        );
    }

    public function test_a_list_of_an_archived_project_is_a_list_of_no_project(): void
    {
        $this->project('A');
        $old = $this->project('Old');
        $list = $this->listIn($old, 'Old list');
        $old->update(['archived_at' => now()]);
        $this->broadcast([$list->id], 'sent');

        $this->assertSame(1, $this->quota->sentThisWeek($this->user, null));
        $full = $this->quota->full($this->user, $this->broadcast([$list->id], 'draft'), 1);
        $this->assertNull($full['project']);
    }

    public function test_broadcasts_without_any_list_left_count_in_the_group_of_no_project(): void
    {
        $a = $this->project('A');
        [$gone, $kept] = [$this->listIn($a, 'Gone'), $this->listIn($a, 'Kept')];
        $this->broadcast([$gone->id], 'sent');
        $this->broadcast([], 'sent');
        $gone->delete();

        $this->assertSame(2, $this->quota->sentThisWeek($this->user, null));
        $this->assertSame(0, $this->quota->sentThisWeek($this->user, $a));
        $this->assertNull($this->quota->full($this->user, $this->broadcast([$kept->id], 'draft'), 1));
        // A message with no list at all, such as one to CRM contacts, asks the group of no project
        $this->assertSame(2, $this->quota->full($this->user, $this->broadcast([], 'draft'), 2)['sent']);
    }

    public function test_only_scheduled_and_sent_broadcasts_of_this_week_count(): void
    {
        $a = $this->project('A');
        $list = $this->listIn($a, 'A');
        $loose = $this->listIn(null, 'Loose');

        foreach ([[$list->id], [$loose->id]] as $lists) {
            $this->broadcast($lists, 'draft');
            $this->broadcast($lists, 'sent', ['scheduled_at' => now()->subWeek()]);
            $this->broadcast($lists, 'scheduled', ['scheduled_at' => now()->addWeek()]);
            $this->broadcast($lists, 'sent', ['type' => 'autoresponder']);
            $this->broadcast($lists, 'sent')->delete();
        }

        $this->assertSame(0, $this->quota->sentThisWeek($this->user, $a));
        $this->assertSame(0, $this->quota->sentThisWeek($this->user, null));
    }

    public function test_the_checked_message_does_not_count_itself(): void
    {
        $list = $this->listIn($this->project('A'), 'A');
        $send = $this->broadcast([$list->id], 'scheduled');

        $this->assertNull($this->quota->full($this->user, $send, 1));
    }

    public function test_the_broadcasts_of_another_account_are_never_counted(): void
    {
        $a = $this->project('A');
        $list = $this->listIn($a, 'A');
        $stranger = User::factory()->create();
        $this->broadcast([], 'sent', ['user_id' => $stranger->id]);
        $this->broadcast([$list->id], 'sent', ['user_id' => $stranger->id]);

        $this->assertSame(0, $this->quota->sentThisWeek($this->user, $a));
        $this->assertSame(0, $this->quota->sentThisWeek($this->user, null));
    }

    public static function workModes(): array
    {
        return [['autonomous'], ['semi_auto']];
    }

    #[DataProvider('workModes')]
    public function test_a_campaign_is_refused_in_a_full_project_and_leaves_in_one_with_room(string $mode): void
    {
        [$a, $b] = [$this->project('A'), $this->project('B')];
        [$listA, $listB] = [$this->listIn($a, 'A', 1), $this->listIn($b, 'B', 1)];
        foreach (range(1, 5) as $i) {
            $this->broadcast([$listA->id], 'sent');
        }

        $refused = $this->runCampaignIn($a, mode: $mode);

        $this->assertStringContainsString('Weekly send limit of project A reached (5 of 5).', json_encode($refused));
        $this->assertSame(5, Message::whereIn('status', ['scheduled', 'sent'])->count());

        $this->runCampaignIn($b, mode: $mode);

        $sent = Message::latest('id')->first();
        $this->assertSame('scheduled', $sent->status);
        $this->assertSame([$listB->id], $sent->contactLists()->pluck('contact_lists.id')->all());
    }

    public function test_a_full_project_refuses_a_campaign_of_no_project_to_its_lists(): void
    {
        $listA = $this->listIn($this->project('A'), 'A', 1);
        foreach (range(1, 5) as $i) {
            $this->broadcast([$listA->id], 'sent');
        }

        $refused = $this->runCampaignIn(null, ['list_ids' => [$listA->id]]);

        $this->assertStringContainsString('Weekly send limit of project A reached (5 of 5).', json_encode($refused));
        $this->assertSame(5, Message::whereIn('status', ['scheduled', 'sent'])->count());
    }

    public function test_an_account_without_projects_counts_as_before(): void
    {
        BrainProject::query()->delete();
        foreach (range(1, 5) as $i) {
            $this->broadcast([], 'sent');
        }
        $send = $this->broadcast([], 'draft');

        DB::enableQueryLog();
        $violations = $this->violations($send);
        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        $this->assertSame([__('brain.campaign.safety_weekly_limit', ['sent' => 5, 'max' => 5])], $violations);
        $this->assertSame(['Weekly campaign limit reached (5/5 this week)'], $violations);
        $about = fn (string $table) => count(array_filter($queries, fn (string $sql) => preg_match('/\b'.$table.'\b/', $sql)));
        $this->assertSame(1, $about('brain_projects'));
        $this->assertSame(0, $about('brain_project_resources'));
        $this->assertSame(0, $about('contact_list_message'));
    }

    public function test_the_refusal_exists_in_the_four_languages(): void
    {
        foreach (['en', 'pl', 'de', 'es'] as $locale) {
            $text = __('brain.campaign.safety_weekly_limit_project', ['project' => 'Voxiora', 'sent' => 7, 'max' => 9], $locale);

            foreach (['Voxiora', '7', '9'] as $part) {
                $this->assertStringContainsString($part, $text, $locale);
            }
        }

        $this->assertSame(
            'Tygodniowy limit wysyłek projektu A wyczerpany (5 z 5).',
            __('brain.campaign.safety_weekly_limit_project', ['project' => 'A', 'sent' => 5, 'max' => 5], 'pl'),
        );
    }

    private function calendarEntry(?BrainProject $project, string $status, array $attributes = []): AiCampaignCalendar
    {
        return AiCampaignCalendar::create([
            'user_id' => $this->user->id, 'week_start' => now()->startOfWeek(), 'planned_date' => now(),
            'campaign_type' => 'newsletter', 'topic' => 'Planned', 'status' => $status,
            'brain_project_id' => $project?->id, ...$attributes,
        ]);
    }

    /** The calendar step of the background run. With approval it only queues, so no model is asked. */
    private function runDueEntries(): void
    {
        $settings = AiBrainSettings::getForUser($this->user->id);
        $settings->setWorkMode('semi_auto');

        $command = app(RunBrainCronCommand::class);
        $command->setLaravel($this->app);
        $command->setOutput(new OutputStyle(new ArrayInput([]), new NullOutput));

        (new ReflectionMethod($command, 'executeDueCalendarEntries'))
            ->invoke($command, app(AgentOrchestrator::class), $this->user, $settings->fresh());
    }

    public function test_a_full_week_of_one_project_does_not_hold_back_the_calendar_of_another(): void
    {
        [$a, $b] = [$this->project('A'), $this->project('B')];
        foreach (range(1, 5) as $i) {
            $this->calendarEntry($a, 'completed');
        }
        $held = $this->calendarEntry($a, 'draft');
        $free = $this->calendarEntry($b, 'draft');
        $loose = $this->calendarEntry(null, 'draft');

        $this->runDueEntries();

        $this->assertSame('draft', $held->fresh()->status);
        $this->assertSame('pending_approval', $free->fresh()->status);
        $this->assertSame('pending_approval', $loose->fresh()->status);
    }

    public function test_the_due_entries_of_one_project_share_the_places_left_in_it(): void
    {
        $a = $this->project('A');
        foreach (range(1, 4) as $i) {
            $this->calendarEntry($a, 'completed');
        }
        $first = $this->calendarEntry($a, 'draft', ['planned_date' => now()->subDay()]);
        $second = $this->calendarEntry($a, 'draft');

        $this->runDueEntries();

        $this->assertSame('pending_approval', $first->fresh()->status);
        $this->assertSame('draft', $second->fresh()->status);
    }

    public function test_an_entry_of_no_project_is_held_only_by_entries_of_no_project(): void
    {
        // Also when the only project is archived: its entries are not entries of no project
        $old = $this->project('Old');
        foreach (range(1, 5) as $i) {
            $this->calendarEntry($old, 'completed');
        }
        $old->update(['archived_at' => now()]);
        $due = $this->calendarEntry(null, 'draft');

        $this->runDueEntries();

        $this->assertSame('pending_approval', $due->fresh()->status);
    }

    public function test_the_calendar_of_an_account_without_projects_counts_as_before(): void
    {
        foreach (range(1, 5) as $i) {
            $this->calendarEntry(null, 'completed');
        }
        $due = $this->calendarEntry(null, 'draft');

        $this->runDueEntries();

        $this->assertSame('draft', $due->fresh()->status);
    }

    private function plannedNextWeek(?BrainProject $project): AiCampaignCalendar
    {
        $nextWeek = now()->startOfWeek()->addWeek();

        return $this->calendarEntry($project, 'draft', ['week_start' => $nextWeek, 'planned_date' => $nextWeek]);
    }

    private function plansNextWeek(?BrainProject $project): bool
    {
        return CurrentProject::run($project, fn () => app(CampaignCalendarService::class)->generateWeeklyPlan($this->user))['generated'];
    }

    public function test_a_week_a_project_planned_does_not_stop_general_work(): void
    {
        $this->plannedNextWeek($this->project('A'));

        $this->assertTrue($this->plansNextWeek(null));
        $this->assertSame(1, AiCampaignCalendar::whereNull('brain_project_id')->count());
        $this->assertFalse($this->plansNextWeek(null));
    }

    public function test_general_work_counts_the_entries_of_no_project(): void
    {
        $this->project('A');
        $this->plannedNextWeek(null);

        $this->assertFalse($this->plansNextWeek(null));
        $this->assertSame(1, AiCampaignCalendar::count());
    }

    public function test_a_project_counts_only_its_own_entries_of_the_week(): void
    {
        [$a, $b] = [$this->project('A'), $this->project('B')];
        $this->plannedNextWeek(null);
        $this->plannedNextWeek($b);

        $this->assertTrue($this->plansNextWeek($a));
        $this->assertSame(1, AiCampaignCalendar::inProject($a->id)->count());
        $this->assertFalse($this->plansNextWeek($a));
    }

    public function test_an_account_without_projects_counts_the_planned_week_as_before(): void
    {
        $this->plannedNextWeek(null);
        $this->plannedNextWeek(null);
        $week = fn () => AiCampaignCalendar::forUser($this->user->id)->forWeek(now()->startOfWeek()->addWeek());

        $this->assertSame(2, $week()->count());
        $this->assertSame($week()->count(), $week()->inProject(CurrentProject::id())->count());
        $this->assertFalse($this->plansNextWeek(null));
        $this->assertSame(2, AiCampaignCalendar::count());
    }

    public function test_an_account_without_projects_plans_a_week_once(): void
    {
        $this->assertTrue($this->plansNextWeek(null));
        $this->assertFalse($this->plansNextWeek(null));
        $this->assertSame([null], AiCampaignCalendar::pluck('brain_project_id')->all());
    }
}

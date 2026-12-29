<?php

namespace Tests\Feature\Brain\Projects;

use App\Models\AiActionPlan;
use App\Models\AiActionPlanStep;
use App\Models\AiPendingApproval;
use App\Models\BrainProject;
use App\Models\ContactList;
use App\Models\CrmContact;
use App\Models\Message;
use App\Models\Subscriber;
use App\Models\Tag;
use App\Models\User;
use App\Services\Brain\AgentOrchestrator;
use App\Services\Brain\Agents\CampaignAgent;
use App\Services\Brain\Projects\CurrentProject;
use App\Services\Brain\Projects\ProjectLists;
use App\Services\Brain\Projects\ProjectResources;
use App\Services\Brain\Skills\MarketingSalesSkill;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Brain\Projects\Concerns\WorksWithProjects;
use Tests\Feature\Concerns\ActivatesGold;
use Tests\TestCase;

/**
 * What Brain picks by itself when a request names nothing: inside a project only the project's
 * lists and the people on them, without one the same as before projects existed.
 */
class ProjectDefaultsTest extends TestCase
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
        $this->fakeModel([
            'marketing message content' => '{"subject": "News", "preview_text": "Read", "content": "<p>Our news of this week</p>"}',
        ]);
    }

    private function lists(): ProjectLists
    {
        return app(ProjectLists::class);
    }

    private function person(string $email, ?ContactList $list, string $status = 'active', ?User $owner = null): Subscriber
    {
        $person = Subscriber::create([
            'user_id' => ($owner ?? $this->user)->id, 'email' => $email, 'status' => $status, 'is_active_global' => true,
        ]);

        if ($list) {
            $person->contactLists()->attach($list->id, ['status' => 'active', 'subscribed_at' => now()]);
        }

        return $person;
    }

    private function contact(Subscriber $person, string $status = 'lead', int $score = 10): CrmContact
    {
        return CrmContact::create([
            'user_id' => $this->user->id, 'subscriber_id' => $person->id, 'status' => $status, 'score' => $score,
        ]);
    }

    private function draft(string $subject, ?ContactList $list, int $minutesAgo): Message
    {
        $message = Message::create([
            'user_id' => $this->user->id, 'subject' => $subject, 'content' => '<p>Text</p>',
            'channel' => 'email', 'type' => 'broadcast', 'status' => 'draft',
        ]);
        $message->forceFill(['created_at' => now()->subMinutes($minutesAgo)])->save();
        $message->contactLists()->sync($list ? [$list->id] : []);

        return $message;
    }

    /**
     * Run one step of an agent as the plan of a project.
     */
    private function runStepIn(?BrainProject $project, string $agent, string $action, array $config = []): AiActionPlanStep
    {
        $plan = $this->planIn($project, $agent, [[$action, $config]]);
        app(AgentOrchestrator::class)->executePlan($plan, $this->user);

        return $plan->steps()->first();
    }

    /** The people who carry a tag. */
    private function tagged(string $name): array
    {
        return Tag::where('user_id', $this->user->id)->where('name', $name)->firstOrFail()
            ->subscribers()->orderBy('email')->pluck('email')->all();
    }

    private function audienceOfLastMessage(): array
    {
        return Message::latest('id')->first()->contactLists()->orderBy('contact_lists.id')->pluck('contact_lists.id')->all();
    }

    /** @return array{0: ContactList, 1: ContactList, 2: ContactList, 3: ContactList} from the smallest to the largest */
    private function fourLists(?BrainProject ...$projects): array
    {
        return [
            $this->listIn($projects[0] ?? null, 'Tiny', 1),
            $this->listIn($projects[1] ?? null, 'Small', 2),
            $this->listIn($projects[2] ?? null, 'Medium', 3),
            $this->listIn($projects[3] ?? null, 'Large', 4),
        ];
    }

    // --- A campaign -----------------------------------------------------------------------

    public function test_a_campaign_with_no_lists_named_goes_to_the_projects_lists_only(): void
    {
        $gapli = $this->project('GAPLI');
        $mine = $this->listIn($gapli, 'GAPLI — Newsletter', 5);
        $this->listIn($this->project('NetSendo'), 'Old licence', 500);
        $this->listIn(null, 'Loose', 300);

        $this->runCampaignIn($gapli);

        $this->assertSame([$mine->id], Message::latest('id')->first()->contactLists()->pluck('contact_lists.id')->all());
        $this->assertSame('scheduled', Message::latest('id')->first()->status);
    }

    public function test_a_campaign_in_a_project_takes_its_three_largest_lists(): void
    {
        $gapli = $this->project('GAPLI');
        [, $small, $medium, $large] = $this->fourLists($gapli, $gapli, $gapli, $gapli);
        $this->listIn(null, 'Loose', 6);

        $this->runCampaignIn($gapli);

        $this->assertSame([$small->id, $medium->id, $large->id], $this->audienceOfLastMessage());
    }

    public static function workModes(): array
    {
        return ['with approval' => ['semi_auto'], 'full automatic' => ['autonomous']];
    }

    #[DataProvider('workModes')]
    public function test_a_project_without_lists_sends_nothing_and_says_why(string $mode): void
    {
        $this->listIn(null, 'Loose', 3);
        $telofia = $this->project('Telofia');

        $result = $this->runCampaignIn($telofia, mode: $mode);

        $this->assertStringContainsString('Project Telofia has no contact lists', json_encode($result));
        $this->assertSame(0, Message::whereIn('status', ['scheduled', 'sent'])->count());
        $this->assertSame(0, DB::table('contact_list_message')->count());
        $this->assertSame(0, AiPendingApproval::count());

        $plan = AiActionPlan::latest('id')->first();
        $this->assertSame('failed', $plan->status);
        $audience = $plan->steps()->where('action_type', 'select_audience')->first();
        $this->assertSame('failed', $audience->status);
        $this->assertSame(
            'Project Telofia has no contact lists, so nothing was sent. Add lists to the project or name the lists in the request.',
            $audience->error_message,
        );
    }

    public function test_a_project_whose_only_list_is_deleted_sends_nothing(): void
    {
        $telofia = $this->project('Telofia');
        $this->listIn($telofia, 'Gone', 2)->delete();
        $this->listIn(null, 'Loose', 3);

        $result = $this->runCampaignIn($telofia);

        $this->assertStringContainsString('Project Telofia has no contact lists', $result['message']);
        $this->assertSame(0, Message::whereIn('status', ['scheduled', 'sent'])->count());
    }

    public function test_the_refusal_exists_in_the_four_languages(): void
    {
        $texts = array_map(fn (string $locale) => __('brain.projects.no_lists', ['name' => 'Telofia'], $locale), ['en', 'pl', 'de', 'es']);

        $this->assertSame('Projekt Telofia nie ma list kontaktów, więc nic nie zostało wysłane. Dodaj listy do projektu albo wskaż listy w poleceniu.', $texts[1]);
        $this->assertCount(4, array_unique($texts));

        foreach ($texts as $text) {
            $this->assertStringContainsString('Telofia', $text);
        }
    }

    public function test_without_a_project_the_three_largest_lists_are_taken_as_before(): void
    {
        [, $small, $medium, $large] = $this->fourLists(
            null, $this->project('GAPLI', ['autonomous' => true]), $this->project('NetSendo'), $this->project('Telofia'),
        );

        $this->runCampaignIn(null);

        $this->assertSame([$small->id, $medium->id, $large->id], $this->audienceOfLastMessage());
    }

    public function test_an_account_without_projects_sends_to_its_three_largest_lists(): void
    {
        [, $small, $medium, $large] = $this->fourLists();

        $this->runCampaignIn(null);

        $this->assertSame([$small->id, $medium->id, $large->id], $this->audienceOfLastMessage());
    }

    public function test_lists_named_in_the_request_are_used_whatever_their_project(): void
    {
        $gapli = $this->project('GAPLI');
        $this->listIn($gapli, 'GAPLI — Newsletter', 5);
        $theirs = $this->listIn($this->project('NetSendo'), 'Old licence', 2);

        $this->runCampaignIn($gapli, ['list_ids' => [$theirs->id]]);

        $this->assertSame([$theirs->id], $this->audienceOfLastMessage());
    }

    public function test_a_list_of_another_account_is_never_picked(): void
    {
        $gapli = $this->project('GAPLI');
        $mine = $this->listIn($gapli, 'GAPLI — Newsletter', 1);
        $stranger = User::factory()->create();
        $foreign = ContactList::create(['user_id' => $stranger->id, 'name' => 'Foreign', 'type' => 'email']);
        $this->person('one@foreign.example', $foreign, owner: $stranger);
        $this->person('two@foreign.example', $foreign, owner: $stranger);
        // A row that should not exist: the list is still read through the owner's own lists
        DB::table('brain_project_resources')->insert([
            'brain_project_id' => $gapli->id, 'user_id' => $this->user->id, 'resource_type' => 'list',
            'resource_id' => $foreign->id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->runCampaignIn($gapli);

        $this->assertSame([$mine->id], $this->audienceOfLastMessage());
    }

    // --- CRM contacts of a campaign -------------------------------------------------------

    public function test_a_crm_segment_in_a_project_takes_only_people_on_its_lists(): void
    {
        $gapli = $this->project('GAPLI');
        $mine = $this->contact($this->person('mine@example.com', $this->listIn($gapli, 'Mine')), score: 80);
        $cold = $this->contact($this->person('cold@example.com', ContactList::where('name', 'Mine')->first()));
        $this->contact($this->person('loose@example.com', $this->listIn(null, 'Loose')), score: 90);
        $this->contact($this->person('nowhere@example.com', null), score: 90);

        $all = $this->runStepIn($gapli, 'campaign', 'select_audience', ['crm_segment' => 'all']);
        $hot = $this->runStepIn($gapli, 'campaign', 'select_audience', ['crm_segment' => 'hot_leads']);

        $this->assertEqualsCanonicalizing([$mine->id, $cold->id], $all->result['crm_contact_ids']);
        $this->assertSame([$mine->id], $hot->result['crm_contact_ids']);
        $this->assertSame([], $all->result['selected_lists']);
    }

    public function test_a_crm_segment_mails_only_the_projects_people(): void
    {
        $gapli = $this->project('GAPLI');
        $mine = $this->contact($this->person('mine@example.com', $this->listIn($gapli, 'Mine')));
        $this->contact($this->person('loose@example.com', $this->listIn(null, 'Loose')));

        $this->runCampaignIn($gapli, ['crm_segment' => 'all']);

        $message = Message::latest('id')->first();
        $this->assertSame('scheduled', $message->status);
        $this->assertSame([$mine->id], $message->crmContacts()->pluck('crm_contacts.id')->all());
        $this->assertSame(0, $message->contactLists()->count());
    }

    public function test_a_crm_segment_without_projects_takes_the_whole_account(): void
    {
        $contacts = [
            $this->contact($this->person('listed@example.com', $this->listIn(null, 'Loose')))->id,
            $this->contact($this->person('nowhere@example.com', null))->id,
        ];

        $step = $this->runStepIn(null, 'campaign', 'select_audience', ['crm_segment' => 'all']);

        $this->assertEqualsCanonicalizing($contacts, $step->result['crm_contact_ids']);
    }

    public function test_crm_contacts_named_in_the_request_are_used_whatever_their_lists(): void
    {
        $gapli = $this->project('GAPLI');
        $this->contact($this->person('mine@example.com', $this->listIn($gapli, 'Mine')));
        $named = $this->contact($this->person('loose@example.com', $this->listIn(null, 'Loose')));

        $step = $this->runStepIn($gapli, 'campaign', 'select_audience', ['crm_contact_ids' => [$named->id]]);

        $this->assertSame([$named->id], $step->result['crm_contact_ids']);
    }

    public function test_the_campaign_prompt_counts_the_crm_contacts_a_segment_would_take(): void
    {
        $this->contact($this->person('loose@example.com', $this->listIn(null, 'Loose')));
        $prompt = function (?BrainProject $project): string {
            $this->prompts = [];
            CurrentProject::run($project, fn () => app(CampaignAgent::class)->plan(['intent' => 'Write to our leads'], $this->user));

            return $this->promptWith('email marketing expert');
        };

        $header = 'CRM CONTACT SEGMENTS (can be targeted via crm_segment in select_audience):';
        $this->assertStringContainsString("{$header}\n  - all: 1 total CRM contacts\n", $prompt(null));

        $gapli = $this->project('GAPLI');
        $list = $this->listIn($gapli, 'Mine');
        $this->assertStringContainsString("CRM CONTACTS: none on this project's lists", $prompt($gapli));

        $this->contact($this->person('mine@example.com', $list));
        $this->assertStringContainsString(
            "CRM CONTACT SEGMENTS on this project's lists (can be targeted via crm_segment in select_audience):\n  - all: 1 total CRM contacts\n",
            $prompt($gapli),
        );
        $this->assertStringContainsString("{$header}\n  - all: 2 total CRM contacts\n", $prompt(null));
    }

    // --- People who left a list -----------------------------------------------------------

    /**
     * One person who unsubscribed from the project's list and still reads another project's, and
     * one who reads the project's.
     *
     * @return array{0: BrainProject, 1: Subscriber, 2: Subscriber}
     */
    private function oneLeftOneStays(): array
    {
        $gapli = $this->project('GAPLI');
        $mine = $this->listIn($gapli, 'Mine');
        $left = $this->person('left@example.com', $mine);
        $left->contactLists()->updateExistingPivot($mine->id, ['status' => 'unsubscribed', 'unsubscribed_at' => now()]);
        $left->contactLists()->attach($this->listIn($this->project('NetSendo'), 'Old licence')->id, ['status' => 'active']);

        return [$gapli, $left, $this->person('stays@example.com', $mine)];
    }

    public function test_a_crm_segment_does_not_mail_people_who_unsubscribed_from_the_projects_list(): void
    {
        [$gapli, $left, $stays] = $this->oneLeftOneStays();
        $this->contact($left);
        $kept = $this->contact($stays);

        $this->runCampaignIn($gapli, ['crm_segment' => 'all']);

        $message = Message::latest('id')->first();
        $this->assertSame('scheduled', $message->status);
        $this->assertSame([$kept->id], $message->crmContacts()->pluck('crm_contacts.id')->all());
        $this->assertSame(['stays@example.com'], $message->getUniqueRecipients()->pluck('email')->all());

        $this->prompts = [];
        CurrentProject::run($gapli, fn () => app(CampaignAgent::class)->plan(['intent' => 'Write to our leads'], $this->user));
        $this->assertStringContainsString('  - all: 1 total CRM contacts', $this->promptWith('email marketing expert'));
    }

    #[DataProvider('taggingSteps')]
    public function test_tagging_in_a_project_leaves_out_people_who_unsubscribed_from_its_list(string $agent, string $action): void
    {
        [$gapli] = $this->oneLeftOneStays();

        $this->runStepIn($gapli, $agent, $action, ['tag_name' => 'picked']);

        $this->assertSame(['stays@example.com'], $this->tagged('picked'));
    }

    public function test_cleaning_bounces_in_a_project_reaches_people_no_longer_active_on_its_list(): void
    {
        $gapli = $this->project('GAPLI');
        $mine = $this->listIn($gapli, 'Mine');
        $bounced = $this->person('bounced@example.com', $mine, 'bounced');
        $bounced->contactLists()->updateExistingPivot($mine->id, ['status' => 'bounced']);

        $this->runStepIn($gapli, 'list', 'clean_bounced');

        $this->assertSame('unsubscribed', $bounced->fresh()->status);
    }

    public function test_general_background_work_also_leaves_out_people_who_left_an_autonomous_projects_list(): void
    {
        [$gapli, $left] = $this->oneLeftOneStays();
        $gapli->update(['autonomous' => true]);
        $this->contact($left);
        $loose = $this->contact($this->person('loose@example.com', $this->listIn(null, 'Loose')));

        $step = CurrentProject::run(null, fn () => $this->runStepIn(null, 'campaign', 'select_audience', ['crm_segment' => 'all']), true);

        $this->assertSame([$loose->id], $step->result['crm_contact_ids']);
    }

    // --- The list agent -------------------------------------------------------------------

    public function test_cleaning_bounces_in_a_project_touches_only_people_on_its_lists(): void
    {
        $gapli = $this->project('GAPLI');
        $mine = $this->person('mine@example.com', $this->listIn($gapli, 'Mine'), 'bounced');
        $loose = $this->person('loose@example.com', $this->listIn(null, 'Loose'), 'bounced');
        $nowhere = $this->person('nowhere@example.com', null, 'complained');

        $step = $this->runStepIn($gapli, 'list', 'clean_bounced');

        $this->assertSame('completed', $step->status, (string) $step->error_message);
        $this->assertSame(1, $step->result['cleaned_count']);
        $this->assertSame('unsubscribed', $mine->fresh()->status);
        $this->assertSame('bounced', $loose->fresh()->status);
        $this->assertSame('complained', $nowhere->fresh()->status);
    }

    public function test_cleaning_a_named_list_works_whatever_its_project(): void
    {
        $gapli = $this->project('GAPLI');
        $mine = $this->person('mine@example.com', $this->listIn($gapli, 'Mine'), 'bounced');
        $list = $this->listIn($this->project('NetSendo'), 'Old licence');
        $theirs = $this->person('theirs@example.com', $list, 'bounced');

        $this->runStepIn($gapli, 'list', 'clean_bounced', ['list_id' => $list->id]);

        $this->assertSame('unsubscribed', $theirs->fresh()->status);
        $this->assertSame('bounced', $mine->fresh()->status);
    }

    public function test_cleaning_without_projects_covers_the_whole_account_and_no_other(): void
    {
        $listed = $this->person('listed@example.com', $this->listIn(null, 'Loose'), 'bounced');
        $nowhere = $this->person('nowhere@example.com', null, 'complained');
        $foreign = $this->person('foreign@example.com', null, 'bounced', User::factory()->create());

        $step = $this->runStepIn(null, 'list', 'clean_bounced');

        $this->assertSame(2, $step->result['cleaned_count']);
        $this->assertSame('unsubscribed', $listed->fresh()->status);
        $this->assertSame('unsubscribed', $nowhere->fresh()->status);
        $this->assertSame('bounced', $foreign->fresh()->status);
    }

    #[DataProvider('taggingSteps')]
    public function test_tagging_in_a_project_reaches_only_people_on_its_lists(string $agent, string $action): void
    {
        $gapli = $this->project('GAPLI');
        $this->person('mine@example.com', $this->listIn($gapli, 'Mine'));
        $this->person('loose@example.com', $this->listIn(null, 'Loose'));
        $this->person('nowhere@example.com', null);

        $step = $this->runStepIn($gapli, $agent, $action, ['tag_name' => 'picked']);

        $this->assertSame('completed', $step->status, (string) $step->error_message);
        $this->assertSame(['mine@example.com'], $this->tagged('picked'));
    }

    #[DataProvider('taggingSteps')]
    public function test_tagging_without_projects_reaches_the_whole_account(string $agent, string $action): void
    {
        $this->person('listed@example.com', $this->listIn(null, 'Loose'));
        $this->person('nowhere@example.com', null);
        $this->person('foreign@example.com', null, owner: User::factory()->create());

        $this->runStepIn(null, $agent, $action, ['tag_name' => 'picked']);

        $this->assertSame(['listed@example.com', 'nowhere@example.com'], $this->tagged('picked'));
    }

    public static function taggingSteps(): array
    {
        return ['list agent' => ['list', 'tag_subscribers'], 'segmentation agent' => ['segmentation', 'apply_tag']];
    }

    public function test_tagging_a_named_list_works_whatever_its_project(): void
    {
        $gapli = $this->project('GAPLI');
        $this->person('mine@example.com', $this->listIn($gapli, 'Mine'));
        $list = $this->listIn($this->project('NetSendo'), 'Old licence');
        $this->person('theirs@example.com', $list);

        $this->runStepIn($gapli, 'list', 'tag_subscribers', ['tag_name' => 'picked', 'list_id' => $list->id]);

        $this->assertSame(['theirs@example.com'], $this->tagged('picked'));
    }

    public function test_a_score_criterion_is_applied_within_the_project(): void
    {
        $gapli = $this->project('GAPLI');
        $list = $this->listIn($gapli, 'Mine');
        $this->contact($this->person('hot@example.com', $list), score: 80);
        $this->contact($this->person('cold@example.com', $list), score: 5);
        $this->contact($this->person('loose@example.com', $this->listIn(null, 'Loose')), score: 90);

        $this->runStepIn($gapli, 'segmentation', 'apply_tag', ['tag_name' => 'picked', 'criteria' => ['min_score' => 50]]);

        $this->assertSame(['hot@example.com'], $this->tagged('picked'));
    }

    // --- Deliverability -------------------------------------------------------------------

    public function test_the_latest_draft_is_the_latest_one_of_the_project(): void
    {
        $gapli = $this->project('GAPLI');
        $mine = $this->listIn($gapli, 'Mine');
        $this->draft('Older', $mine, 30);
        $expected = $this->draft('Newer', $mine, 20);
        $newest = $this->draft('Loose', $this->listIn(null, 'Loose'), 10);

        $this->assertSame($expected->id, $this->runStepIn($gapli, 'deliverability', 'spam_check_message')->result['data']['message_id']);
        $this->assertSame($newest->id, $this->runStepIn(null, 'deliverability', 'spam_check_message')->result['data']['message_id']);

        // A message the request names is checked whatever its lists
        $named = $this->runStepIn($gapli, 'deliverability', 'spam_check_message', ['message_id' => $newest->id]);
        $this->assertSame($newest->id, $named->result['data']['message_id']);
    }

    public function test_a_draft_brain_has_just_written_in_a_project_is_the_one_checked(): void
    {
        $gapli = $this->project('GAPLI');
        $this->draft('Older', $this->listIn($gapli, 'Mine'), 30);

        $this->runStepIn($gapli, 'campaign', 'create_message', ['subject' => 'Just written', 'content' => '<p>Text</p>']);
        $written = Message::where('subject', 'Just written')->firstOrFail();
        $this->assertSame(0, $written->contactLists()->count());

        // Newer still, but addressed to other people
        $this->draft('Theirs', $this->listIn($this->project('NetSendo'), 'Old licence'), -5);

        $step = $this->runStepIn($gapli, 'deliverability', 'spam_check_message');
        $this->assertSame($written->id, $step->result['data']['message_id']);
    }

    public function test_a_draft_addressed_to_a_deleted_list_is_not_one_without_lists(): void
    {
        $gapli = $this->project('GAPLI');
        $gone = $this->listIn($this->project('NetSendo'), 'Gone');
        $this->draft('Theirs', $gone, 10);
        $gone->delete();

        $this->assertSame('failed', $this->runStepIn($gapli, 'deliverability', 'spam_check_message')->status);
    }

    public function test_a_project_without_a_draft_gets_none_of_another_project(): void
    {
        $gapli = $this->project('GAPLI');
        $this->listIn($gapli, 'Mine');
        $this->draft('Theirs', $this->listIn($this->project('NetSendo'), 'Old licence'), 10);

        $step = $this->runStepIn($gapli, 'deliverability', 'spam_check_message');

        $this->assertSame('failed', $step->status);
        $this->assertSame(__('brain.deliverability.no_message'), $step->error_message);
    }

    public function test_an_account_without_projects_checks_its_latest_draft(): void
    {
        $this->draft('Older', $this->listIn(null, 'Loose'), 20);
        $newest = $this->draft('Newer', null, 10);

        $step = $this->runStepIn(null, 'deliverability', 'spam_check_message');

        $this->assertSame($newest->id, $step->result['data']['message_id']);
    }

    public function test_the_mailbox_report_covers_the_projects_mailboxes_when_it_has_any(): void
    {
        $mine = $this->mailbox('hello@gapli.example');
        $this->mailbox('hello@loose.example');
        $reported = fn (?BrainProject $project) => array_column(
            $this->runStepIn($project, 'deliverability', 'deliverability_status')->result['data']['mailboxes'],
            'from_email',
        );
        $everything = ['hello@gapli.example', 'hello@loose.example'];

        $this->assertEqualsCanonicalizing($everything, $reported(null));

        $gapli = $this->project('GAPLI');
        $this->assertEqualsCanonicalizing($everything, $reported($gapli));

        app(ProjectResources::class)->sync($gapli, 'mailbox', [$mine->id]);
        $this->assertSame(['hello@gapli.example'], $reported($gapli));
        $this->assertEqualsCanonicalizing($everything, $reported(null));

        // The assignment outlives the mailbox
        $mine->delete();
        $this->assertSame(['hello@loose.example'], $reported($gapli));
    }

    // --- The suggested tasks --------------------------------------------------------------

    private function suggested(?BrainProject $project, string $category, ?bool $background = null): ?array
    {
        return CurrentProject::run(
            $project,
            fn () => collect(MarketingSalesSkill::getSuggestedTasks($this->user))->firstWhere('category', $category),
            $background,
        );
    }

    public function test_the_suggested_tasks_count_and_target_the_projects_lists(): void
    {
        $gapli = $this->project('GAPLI');
        $small = $this->listIn($gapli, 'Small', 8);
        $large = $this->listIn($gapli, 'Larger', 14);
        $this->listIn(null, 'Loose', 30);

        $campaign = $this->suggested($gapli, 'promotional_blast');
        $this->assertSame([$large->id], $campaign['parameters']['list_ids']);
        $this->assertSame('Project GAPLI has 2 lists with 22 subscribers and no campaigns in the last 7 days.', $campaign['description']);

        $segmentation = $this->suggested($gapli, 'segmentation');
        $this->assertEqualsCanonicalizing([$small->id, $large->id], $segmentation['parameters']['list_ids']);
        $this->assertSame(22, $segmentation['parameters']['total_subscribers']);

        $this->assertNull($this->suggested($this->project('Telofia'), 'promotional_blast'));
    }

    public function test_the_suggested_tasks_without_projects_count_the_whole_account(): void
    {
        $small = $this->listIn(null, 'Small', 8);
        $large = $this->listIn(null, 'Larger', 14);

        $campaign = $this->suggested(null, 'promotional_blast');
        $this->assertSame([$large->id], $campaign['parameters']['list_ids']);
        $this->assertSame('You have 2 lists with 22 subscribers and no campaigns in the last 7 days.', $campaign['description']);
        $segmentation = $this->suggested(null, 'segmentation');
        $this->assertSame([$small->id, $large->id], $segmentation['parameters']['list_ids']);
        $this->assertSame(22, $segmentation['parameters']['total_subscribers']);
    }

    public function test_the_suggested_tasks_of_general_background_work_leave_autonomous_projects_out(): void
    {
        $this->listIn($this->project('GAPLI', ['autonomous' => true]), 'GAPLI — Newsletter', 15);
        $loose = $this->listIn(null, 'Loose', 12);

        $campaign = $this->suggested(null, 'promotional_blast', background: true);

        $this->assertSame([$loose->id], $campaign['parameters']['list_ids']);
        $this->assertSame(
            'Outside the projects that Brain works on by itself, there are 1 lists with 12 subscribers and no campaigns in the last 7 days.',
            $campaign['description'],
        );

        // A conversation without a project speaks of the whole account, as before
        $this->assertSame(
            'You have 2 lists with 27 subscribers and no campaigns in the last 7 days.',
            $this->suggested(null, 'promotional_blast')['description'],
        );
    }

    // --- General background work ----------------------------------------------------------

    private function defaultIds(?BrainProject $project, ?bool $background = null, int $limit = 3): ?array
    {
        return CurrentProject::run($project, fn () => $this->lists()->defaults($this->user, $limit)?->pluck('id')->all(), $background);
    }

    public function test_general_background_work_leaves_the_lists_of_autonomous_projects_out(): void
    {
        $gapli = $this->project('GAPLI', ['autonomous' => true]);
        [$tiny, $small, $medium, $large] = $this->fourLists(null, $this->project('NetSendo'), null, $gapli);

        $this->assertSame([$medium->id, $small->id, $tiny->id], $this->defaultIds(null, true));
        $this->assertSame([$medium->id], $this->defaultIds(null, true, 1));
        // The project's own background run takes the project's lists
        $this->assertSame([$large->id], $this->defaultIds($gapli, true));
        // A conversation without a project keeps today's pick
        $this->assertNull($this->defaultIds(null));
    }

    public function test_general_background_work_with_nothing_to_leave_out_keeps_todays_pick(): void
    {
        $this->fourLists(null, $this->project('NetSendo'));
        $this->project('Telofia', ['autonomous' => true]);

        $this->assertNull($this->defaultIds(null, true));
    }

    public function test_a_general_background_campaign_skips_them_and_never_falls_back_to_them(): void
    {
        $gapli = $this->project('GAPLI', ['autonomous' => true]);
        $this->listIn($gapli, 'GAPLI — Newsletter', 5);

        CurrentProject::run(null, fn () => $this->runCampaignIn(null), true);
        $audience = AiActionPlan::latest('id')->first()->steps()->where('action_type', 'select_audience')->first();
        $this->assertSame('failed', $audience->status);
        $this->assertSame(__('brain.campaign.send_no_lists'), $audience->error_message);
        $this->assertSame(0, Message::whereIn('status', ['scheduled', 'sent'])->count());

        $loose = $this->listIn(null, 'Loose', 2);
        CurrentProject::run(null, fn () => $this->runCampaignIn(null), true);
        $this->assertSame([$loose->id], $this->audienceOfLastMessage());
    }

    /** @return array{0: CrmContact, 1: CrmContact, 2: CrmContact, 3: CrmContact} hot leads; the first on an autonomous project's list */
    private function hotLeads(): array
    {
        return [
            $this->contact($this->person('own-run@example.com', $this->listIn($this->project('GAPLI', ['autonomous' => true]), 'GAPLI')), score: 80),
            $this->contact($this->person('loose@example.com', $this->listIn(null, 'Loose')), score: 80),
            $this->contact($this->person('by-hand@example.com', $this->listIn($this->project('NetSendo'), 'NetSendo')), score: 80),
            $this->contact($this->person('nowhere@example.com', null), score: 80),
        ];
    }

    public function test_a_crm_segment_in_general_background_work_leaves_people_of_autonomous_projects_out(): void
    {
        [$ownRun, $loose, $byHand, $nowhere] = $this->hotLeads();
        // On a loose list too: the project's own run still writes to this person
        $ownRun->subscriber->contactLists()->attach(ContactList::where('name', 'Loose')->value('id'), ['status' => 'active']);
        $picked = fn (?bool $background) => CurrentProject::run(
            null,
            fn () => $this->runStepIn(null, 'campaign', 'select_audience', ['crm_segment' => 'hot_leads'])->result['crm_contact_ids'],
            $background,
        );

        $this->assertEqualsCanonicalizing([$loose->id, $byHand->id, $nowhere->id], $picked(true));
        $this->assertEqualsCanonicalizing([$ownRun->id, $loose->id, $byHand->id, $nowhere->id], $picked(null));
    }

    public function test_the_campaign_prompt_of_general_background_work_counts_the_same_people(): void
    {
        $this->hotLeads();
        $prompt = function (?bool $background): string {
            $this->prompts = [];
            CurrentProject::run(null, fn () => app(CampaignAgent::class)->plan(['intent' => 'Write to our leads'], $this->user), $background);

            return $this->promptWith('email marketing expert');
        };

        $this->assertStringContainsString(
            "CRM CONTACT SEGMENTS outside the projects that work by themselves (can be targeted via crm_segment in select_audience):\n  - all: 3 total CRM contacts\n  - hot_leads: 3 contacts",
            $prompt(true),
        );
        $this->assertStringContainsString(
            "CRM CONTACT SEGMENTS (can be targeted via crm_segment in select_audience):\n  - all: 4 total CRM contacts\n  - hot_leads: 4 contacts",
            $prompt(null),
        );
    }

    public function test_crm_contacts_named_in_general_background_work_are_used_as_named(): void
    {
        [$ownRun] = $this->hotLeads();

        $step = CurrentProject::run(null, fn () => $this->runStepIn(null, 'campaign', 'select_audience', ['crm_contact_ids' => [$ownRun->id]]), true);

        $this->assertSame([$ownRun->id], $step->result['crm_contact_ids']);
    }

    public function test_general_work_skips_only_active_projects_that_work_by_themselves(): void
    {
        $skipped = $this->listIn($this->project('GAPLI', ['autonomous' => true]), 'GAPLI — Newsletter');
        $this->listIn($this->project('NetSendo'), 'Old licence');
        $this->listIn($this->project('Voxiora', ['autonomous' => true, 'archived_at' => now()]), 'Archived');
        $this->listIn(null, 'Loose');

        $this->assertSame([$skipped->id], $this->lists()->skippedByGeneralWork($this->user));
        $this->assertSame([], $this->lists()->skippedByGeneralWork(User::factory()->create()));
    }

    public function test_the_lists_left_out_are_read_once_however_many_projects_there_are(): void
    {
        $expected = [];

        foreach (['One', 'Two', 'Three'] as $name) {
            $expected[] = $this->listIn($this->project($name, ['autonomous' => true]), $name)->id;
        }

        $reads = function (callable $work): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $work();
            DB::disableQueryLog();

            return collect(DB::getQueryLog())->filter(fn (array $query) => str_contains($query['query'], 'brain_project_resources'))->count();
        };

        $this->assertSame(1, $reads(function () use ($expected) {
            $this->assertEqualsCanonicalizing($expected, $this->lists()->skippedByGeneralWork($this->user));
            CurrentProject::run(null, fn () => app(CampaignAgent::class)->plan(['intent' => 'Write'], $this->user), true);
        }));

        // An assignment made in the same request is seen
        $expected[] = $this->listIn(BrainProject::where('name', 'One')->first(), 'Late')->id;
        $this->assertEqualsCanonicalizing($expected, $this->lists()->skippedByGeneralWork($this->user));
    }

    // --- An account without active projects -----------------------------------------------

    public function test_an_account_without_projects_costs_one_cached_query_and_changes_no_query(): void
    {
        $this->listIn(null, 'Loose', 1);
        $people = Subscriber::where('user_id', $this->user->id);
        $before = $people->toRawSql();

        DB::enableQueryLog();
        $this->assertNull($this->lists()->defaults($this->user, 3));
        $this->assertNull(CurrentProject::run(null, fn () => $this->lists()->defaults($this->user, 3), true));
        $this->assertSame($people, $this->lists()->onProjectLists($people));
        $this->assertSame($people, $this->lists()->everOnProjectLists($people));
        $this->assertSame($people, $this->lists()->onProjectListsOrNone($people));
        $this->assertSame($people, CurrentProject::run(null, fn () => $this->lists()->withoutPeopleOfAutonomousProjects($people, $this->user), true));
        $this->assertSame('', CurrentProject::run(null, fn () => $this->lists()->pickedFrom($this->user), true));
        $this->assertCount(1, DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame($before, $people->toRawSql());
    }

    public function test_an_account_whose_projects_are_all_archived_picks_as_before(): void
    {
        $archived = $this->project('GAPLI', ['archived_at' => now()]);
        $this->listIn($archived, 'Tiny', 1);
        $loose = $this->person('loose@example.com', $this->listIn(null, 'Loose', 2), 'bounced');

        $this->assertNull($this->defaultIds($archived));
        $this->runStepIn($archived, 'list', 'clean_bounced');
        $this->assertSame('unsubscribed', $loose->fresh()->status);
    }

    public function test_a_project_of_another_account_is_no_project(): void
    {
        $this->project('GAPLI');
        $this->listIn(null, 'Loose', 1);

        $this->assertNull($this->defaultIds($this->foreignProject()));
    }
}

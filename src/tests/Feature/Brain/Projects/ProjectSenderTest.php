<?php

namespace Tests\Feature\Brain\Projects;

use App\Models\ActivityLog;
use App\Models\AiActionPlanStep;
use App\Models\AiBrainSettings;
use App\Models\BrainProject;
use App\Models\ContactList;
use App\Models\Mailbox;
use App\Models\Message;
use App\Models\Subscriber;
use App\Models\User;
use App\Services\Brain\AgentOrchestrator;
use App\Services\Brain\Projects\CurrentProject;
use App\Services\Brain\Projects\ProjectSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Brain\Projects\Concerns\WorksWithProjects;
use Tests\Feature\Concerns\ActivatesGold;
use Tests\TestCase;

/**
 * The From address of Brain's mail follows the recipients: lists without a mailbox of their own
 * send from their project's mailbox, whatever project the conversation or the task is in.
 */
class ProjectSenderTest extends TestCase
{
    use ActivatesGold;
    use RefreshDatabase;
    use WorksWithProjects;

    private User $user;

    private ProjectSender $sender;

    protected function setUp(): void
    {
        parent::setUp();

        $this->activateGold();
        $this->user = $this->brainUser();
        $this->fakeModel([
            'marketing message content' => '{"subject": "News", "preview_text": "Read", "content": "<p>Our news of this week</p>"}',
            'email marketing copywriter' => '{"subject": "Welcome", "preheader": "Hi", "content": "<p>Good to see you</p>"}',
        ]);
        $this->sender = app(ProjectSender::class);
    }

    /** A project with a mailbox and one list of it that has none of its own. */
    private function business(string $name, string $address, array $list = []): array
    {
        $box = $this->mailbox($address);
        $project = $this->project($name, ['default_mailbox_id' => $box->id]);

        return [$project, $box, $this->listIn($project, "{$name} readers", 1, $list)];
    }

    private function sendStep(): AiActionPlanStep
    {
        return AiActionPlanStep::where('action_type', 'schedule_send')->latest('id')->firstOrFail();
    }

    private function written(): Message
    {
        return Message::latest('id')->firstOrFail();
    }

    private function runPlan(?BrainProject $project, string $agent, array $steps): void
    {
        app(AgentOrchestrator::class)->executePlan($this->planIn($project, $agent, $steps), $this->user);
    }

    private function playbook(?BrainProject $project, ContactList $list): AiActionPlanStep
    {
        $this->runPlan($project, 'funnel', [['create_funnel_from_playbook', ['playbook' => 'welcome', 'list_id' => $list->id]]]);

        return AiActionPlanStep::where('action_type', 'create_funnel_from_playbook')->latest('id')->firstOrFail();
    }

    public function test_lists_without_a_mailbox_send_from_their_projects_mailbox_also_with_no_project_in_the_chat(): void
    {
        $netsendo = $this->project('NetSendo', ['default_mailbox_id' => ($box = $this->mailbox('hello@netsendo.example'))->id]);
        $list = $this->listIn($netsendo, 'Old licence', 10);
        $this->assertSame($box->id, $this->sender->mailboxId($this->user, [$list->id]));
        $this->assertSame($box->id, CurrentProject::run($this->project('GAPLI'), fn () => $this->sender->mailboxId($this->user, [$list->id])));
    }

    public function test_nothing_is_written_when_a_list_has_its_own_mailbox_or_the_lists_are_of_two_projects_or_of_none(): void
    {
        $a = $this->project('A', ['default_mailbox_id' => $this->mailbox('a@a.example')->id]);
        $b = $this->project('B', ['default_mailbox_id' => $this->mailbox('b@b.example')->id]);
        $own = $this->listIn($a, 'Own', 1, ['default_mailbox_id' => $this->mailbox('own@a.example')->id]);
        $inA = $this->listIn($a, 'In A', 1);
        $inB = $this->listIn($b, 'In B', 1);
        $loose = $this->listIn(null, 'Loose', 1);

        $this->assertNull($this->sender->mailboxId($this->user, [$own->id, $inA->id]));
        $this->assertNull($this->sender->mailboxId($this->user, [$inA->id, $inB->id]));
        $this->assertNull($this->sender->mailboxId($this->user, [$inA->id, $loose->id]));
        $this->assertNull($this->sender->mailboxId($this->user, []));
    }

    public static function unusableMailboxes(): array
    {
        return [
            'inactive' => [['is_active' => false]],
            'broadcasts not allowed' => [['allowed_types' => [Mailbox::TYPE_AUTORESPONDER]]],
            'daily limit reached' => [['daily_limit' => 5, 'sent_today' => 5]],
            'of another user' => [['user_id' => 'foreign']],
        ];
    }

    #[DataProvider('unusableMailboxes')]
    public function test_a_mailbox_that_cannot_send_the_campaign_is_never_written(array $mailbox): void
    {
        if (($mailbox['user_id'] ?? null) === 'foreign') {
            $mailbox['user_id'] = User::factory()->create()->id;
        }

        if (isset($mailbox['sent_today'])) {
            $mailbox['sent_today_date'] = today();
        }

        $project = $this->project('A', ['default_mailbox_id' => $this->mailbox('a@a.example', $mailbox)->id]);
        $this->assertNull($this->sender->mailboxId($this->user, [$this->listIn($project, 'L', 1)->id]));
    }

    public function test_a_lists_mailbox_that_cannot_send_this_type_does_not_count_as_its_own(): void
    {
        $autoresponderOnly = $this->mailbox('list@a.example', ['allowed_types' => [Mailbox::TYPE_AUTORESPONDER]]);
        [, $box, $list] = $this->business('A', 'a@a.example', ['default_mailbox_id' => $autoresponderOnly->id]);

        $this->assertSame($box->id, $this->sender->mailboxId($this->user, [$list->id]));
        $this->assertNull($this->sender->mailboxId($this->user, [$list->id], Mailbox::TYPE_AUTORESPONDER));

        $list->update(['broadcast_mailbox_id' => $this->mailbox('campaigns@a.example')->id]);

        $this->assertNull($this->sender->mailboxId($this->user, [$list->id]));
    }

    public function test_an_archived_projects_list_and_a_list_that_is_not_the_users_own_give_nothing(): void
    {
        [, $box, $list] = $this->business('A', 'a@a.example');
        [$old, , $oldList] = $this->business('Old', 'old@old.example');
        $old->update(['archived_at' => now()]);
        $foreign = ContactList::create(['user_id' => User::factory()->create()->id, 'name' => 'Theirs', 'type' => 'email']);
        $deleted = $this->listIn(null, 'Gone', 0);
        $deleted->delete();

        $this->assertNull($this->sender->mailboxId($this->user, [$oldList->id]));
        $this->assertNull($this->sender->mailboxId($this->user, [$list->id, $foreign->id]));
        $this->assertNull($this->sender->mailboxId($this->user, [$list->id, $deleted->id]));
        $this->assertNull($this->sender->mailboxId($this->user, [$list->id, 999999]));
        $this->assertSame($box->id, $this->sender->mailboxId($this->user, [(string) $list->id, $list->id]));
    }

    public function test_a_default_mailbox_deleted_since_is_not_written_and_one_of_another_project_is(): void
    {
        [$a, $box, $list] = $this->business('A', 'a@a.example');
        $b = $this->project('B');
        [, $shared] = $this->business('C', 'shared@c.example');
        $b->update(['default_mailbox_id' => $shared->id]);
        $inB = $this->listIn($b, 'In B', 1);

        $this->assertSame($shared->id, $this->sender->mailboxId($this->user, [$inB->id]));

        $box->delete();

        $this->assertNull($this->sender->mailboxId($this->user, [$list->id]));
    }

    public function test_an_account_without_active_projects_asks_nothing_after_the_first_check(): void
    {
        $list = $this->listIn(null, 'Loose', 1);
        $this->assertNull($this->sender->mailboxId($this->user, [$list->id]));

        DB::enableQueryLog();
        $this->assertNull($this->sender->mailboxId($this->user, [$list->id]));

        $this->assertSame([], DB::getQueryLog());
    }

    public function test_brains_campaign_carries_the_projects_mailbox_and_the_plan_shows_it(): void
    {
        [$netsendo, $box] = $this->business('NetSendo', 'hello@netsendo.example');

        $this->runCampaignIn($netsendo);

        $this->assertSame($box->id, $this->written()->mailbox_id);
        $this->assertSame('completed', $this->sendStep()->status);
        $this->assertSame('hello@netsendo.example', $this->sendStep()->result['sender']);
    }

    public function test_a_campaign_with_no_project_in_the_chat_writes_the_mailbox_only_where_one_project_answers_for_the_lists(): void
    {
        [, $boxA, $inA] = $this->business('A', 'a@a.example');
        [, , $inB] = $this->business('B', 'b@b.example');
        [, , $own] = $this->business('C', 'c@c.example', ['default_mailbox_id' => $this->mailbox('own@c.example')->id]);
        $written = function (array $lists): ?int {
            $this->runCampaignIn(null, ['list_ids' => $lists]);
            $this->assertSame('completed', $this->sendStep()->status);
            $this->assertEqualsCanonicalizing($lists, $this->written()->contactLists()->pluck('contact_lists.id')->all());

            return $this->written()->mailbox_id;
        };

        $this->assertSame($boxA->id, $written([$inA->id]));
        // A list with a mailbox of its own, and lists of two projects: Brain writes nothing
        $this->assertNull($written([$own->id]));
        $this->assertNull($written([$inA->id, $inB->id]));
    }

    public function test_a_task_of_one_project_writing_to_anothers_lists_sends_from_their_mailbox(): void
    {
        [$a] = $this->business('A', 'a@a.example');
        [, $boxB, $inB] = $this->business('B', 'b@b.example');

        $this->runCampaignIn($a, ['list_ids' => [$inB->id]]);

        $this->assertSame($boxB->id, $this->written()->mailbox_id);
        $this->assertSame('b@b.example', $this->sendStep()->result['sender']);
    }

    public function test_a_dry_run_names_the_sender_and_leaves_the_draft_as_it_was(): void
    {
        [$a] = $this->business('A', 'a@a.example');
        $settings = AiBrainSettings::getForUser($this->user->id);
        $settings->update(['preferences' => [...($settings->preferences ?? []), 'dry_run_mode' => true]]);

        $this->runCampaignIn($a);

        $this->assertNull($this->written()->mailbox_id);
        $this->assertTrue($this->sendStep()->result['dry_run']);
        $this->assertSame('a@a.example', $this->sendStep()->result['sender']);
    }

    public function test_a_mailbox_already_on_the_message_is_kept(): void
    {
        [$a, , $list] = $this->business('A', 'a@a.example');
        $chosen = $this->mailbox('chosen@a.example');
        $draft = Message::create([
            'user_id' => $this->user->id, 'subject' => 'Chosen', 'content' => '<p>Text</p>',
            'channel' => 'email', 'type' => 'broadcast', 'status' => 'draft', 'mailbox_id' => $chosen->id,
        ]);

        $this->runPlan($a, 'campaign', [['schedule_send', ['message_id' => $draft->id, 'list_ids' => [$list->id]]]]);

        $this->assertSame('completed', $this->sendStep()->status);
        $this->assertSame($chosen->id, $draft->fresh()->mailbox_id);
        $this->assertArrayNotHasKey('sender', $this->sendStep()->result);
    }

    /** The message agent knows no recipients, so its draft gets the mailbox when it is addressed. */
    public function test_a_draft_of_the_message_agent_gets_the_mailbox_when_it_gets_its_lists(): void
    {
        [$a, $box, $list] = $this->business('A', 'a@a.example');

        $this->runPlan($a, 'message', [['create_message', ['subject' => 'Saved', 'type' => 'email']]]);
        $draft = $this->written();
        $this->assertNull($draft->mailbox_id);
        $draft->update(['content' => '<p>Text</p>']);

        $this->runPlan($a, 'campaign', [['schedule_send', ['message_id' => $draft->id, 'list_ids' => [$list->id]]]]);

        $this->assertSame($box->id, $draft->fresh()->mailbox_id);
        $this->assertSame('a@a.example', $this->sendStep()->result['sender']);
    }

    /** A draft of Brain that nobody addressed yet, with the mailbox somebody may already have put on it. */
    private function draft(?Mailbox $mailbox = null): Message
    {
        return Message::create([
            'user_id' => $this->user->id, 'subject' => 'Again', 'content' => '<p>Text</p>',
            'channel' => 'email', 'type' => 'broadcast', 'status' => 'draft', 'mailbox_id' => $mailbox?->id,
        ]);
    }

    /** Brain sends or schedules an existing message to these lists. */
    private function address(Message $message, array $lists, array $config = [], ?BrainProject $project = null): AiActionPlanStep
    {
        $this->runPlan($project, 'campaign', [['schedule_send', [
            'message_id' => $message->id,
            'list_ids' => array_map(fn (ContactList $list) => $list->id, $lists),
            ...$config,
        ]]]);

        return $this->sendStep();
    }

    public function test_a_message_addressed_again_gets_the_mailbox_of_the_new_lists(): void
    {
        [, $boxA, $inA] = $this->business('A', 'a@a.example');
        [, $boxB, $inB] = $this->business('B', 'b@b.example');
        $message = $this->draft();

        $this->address($message, [$inA]);
        $this->assertSame($boxA->id, $message->fresh()->mailbox_id);

        $step = $this->address($message, [$inB]);

        $this->assertSame('completed', $step->status);
        $this->assertSame($boxB->id, $message->fresh()->mailbox_id);
        $this->assertSame('b@b.example', $step->result['sender']);
    }

    public function test_the_automatic_mailbox_is_cleared_when_the_new_lists_have_none(): void
    {
        [, $boxA, $inA] = $this->business('A', 'a@a.example');
        [, , $inB] = $this->business('B', 'b@b.example');
        $message = $this->draft();
        $this->address($message, [$inA]);
        $this->assertSame($boxA->id, $message->fresh()->mailbox_id);

        $step = $this->address($message, [$inA, $inB]);

        $this->assertSame('completed', $step->status);
        $this->assertNull($message->fresh()->mailbox_id);
        $this->assertArrayNotHasKey('sender', $step->result);
    }

    /** @return array<string, array{0: string}> */
    public static function changesSinceTheFirstSend(): array
    {
        return [
            'its daily limit is reached' => ['limit'],
            'it was switched off' => ['off'],
            'the list got a mailbox of its own' => ['own'],
        ];
    }

    #[DataProvider('changesSinceTheFirstSend')]
    public function test_an_automatic_mailbox_is_decided_again_whatever_happened_to_it_since(string $change): void
    {
        [, $boxA, $inA] = $this->business('A', 'a@a.example');
        [, $boxB, $inB] = $this->business('B', 'b@b.example');
        $message = $this->draft();
        $this->address($message, [$inA]);
        $this->assertSame($boxA->id, $message->fresh()->mailbox_id);

        match ($change) {
            'limit' => $boxA->update(['daily_limit' => 1, 'sent_today' => 1, 'sent_today_date' => today()]),
            'off' => $boxA->update(['is_active' => false]),
            'own' => $inA->update(['default_mailbox_id' => $this->mailbox('own@a.example')->id]),
        };

        $step = $this->address($message, [$inB]);

        $this->assertSame('completed', $step->status);
        $this->assertSame($boxB->id, $message->fresh()->mailbox_id);
        $this->assertSame('b@b.example', $step->result['sender']);
    }

    /** @return array<string, array{0: bool}> */
    public static function deletedLists(): array
    {
        return ['one of its lists' => [false], 'all of its lists' => [true]];
    }

    /** A deleted list still says whose mailbox the rule wrote: its project keeps it. */
    #[DataProvider('deletedLists')]
    public function test_the_mailbox_of_the_first_project_does_not_follow_a_message_whose_list_was_deleted(bool $all): void
    {
        [$a, $boxA, $inA] = $this->business('A', 'a@a.example');
        [, $boxB, $inB] = $this->business('B', 'b@b.example');
        $gone = $this->listIn($a, 'Gone', 0);
        $message = $this->draft($boxA);
        $message->contactLists()->sync([$inA->id, $gone->id]);
        $gone->delete();
        if ($all) {
            $inA->delete();
        }

        $step = $this->address($message, [$inB]);

        $this->assertSame($boxB->id, $message->fresh()->mailbox_id);
        $this->assertSame('b@b.example', $step->result['sender']);
    }

    public function test_a_mailbox_the_owner_chose_stays_when_the_message_is_addressed_again(): void
    {
        [, , $inA] = $this->business('A', 'a@a.example');
        [, , $inB] = $this->business('B', 'b@b.example');
        $chosen = $this->mailbox('chosen@a.example');
        $message = $this->draft($chosen);
        $message->contactLists()->sync([$inA->id]);

        $step = $this->address($message, [$inB]);

        $this->assertSame('completed', $step->status);
        $this->assertSame($chosen->id, $message->fresh()->mailbox_id);
        $this->assertArrayNotHasKey('sender', $step->result);
    }

    public function test_a_mailbox_the_steps_config_names_stays(): void
    {
        [, , $inA] = $this->business('A', 'a@a.example');
        [, , $inB] = $this->business('B', 'b@b.example');
        $named = $this->mailbox('named@a.example');
        $message = $this->draft($named);
        $message->contactLists()->sync([$inA->id]);

        $step = $this->address($message, [$inB], ['mailbox_id' => $named->id]);

        $this->assertSame($named->id, $message->fresh()->mailbox_id);
        $this->assertArrayNotHasKey('sender', $step->result);
    }

    public function test_an_account_without_projects_keeps_a_mailbox_when_addressing_again_and_asks_nothing(): void
    {
        $box = $this->mailbox('account@example.com');
        $first = $this->listIn(null, 'First', 1);
        $second = $this->listIn(null, 'Second', 1);
        $message = $this->draft($box);
        $message->contactLists()->sync([$first->id]);

        $step = $this->address($message, [$second]);

        $this->assertSame('completed', $step->status);
        $this->assertSame($box->id, $message->fresh()->mailbox_id);
        $this->assertArrayNotHasKey('sender', $step->result);

        $message = $message->fresh();
        $this->sender->readdress($this->user, $message, fn () => $this->fail('the lists were read'), [$second->id]);
        DB::enableQueryLog();

        $answer = $this->sender->readdress($this->user, $message, fn () => $this->fail('the lists were read'), [$second->id]);

        $this->assertSame([$box->id, false], $answer);
        $this->assertSame([], DB::getQueryLog());
    }

    public function test_a_lists_mailbox_that_is_inactive_does_not_count_as_its_own(): void
    {
        $inactive = $this->mailbox('list@a.example', ['is_active' => false]);
        [, $box, $list] = $this->business('A', 'a@a.example', ['default_mailbox_id' => $inactive->id]);
        $message = $this->draft();

        $this->address($message, [$list]);

        $this->assertSame($box->id, $message->fresh()->mailbox_id);
    }

    public function test_a_send_scheduled_for_later_stores_the_mailbox(): void
    {
        [, $box, $list] = $this->business('A', 'a@a.example');
        $message = $this->draft();

        $step = $this->address($message, [$list], ['send_at' => now()->addDays(3)->format('Y-m-d H:i')]);

        $this->assertSame('completed', $step->status);
        $this->assertTrue($message->fresh()->send_at->isFuture());
        $this->assertSame($box->id, $message->fresh()->mailbox_id);
        $this->assertSame('a@a.example', $step->result['sender']);
    }

    public function test_a_blocked_send_saves_no_mailbox(): void
    {
        [, , $list] = $this->business('A', 'a@a.example');
        $this->listIn(null, 'Other', 0);
        Subscriber::factory()->create(['user_id' => $this->user->id])
            ->contactLists()->attach($list->id, ['status' => 'active', 'subscribed_at' => now()]);
        AiBrainSettings::getForUser($this->user->id)->update([
            'strategy_settings' => ['campaign' => ['max_audience_per_campaign' => 1]],
        ]);
        $message = $this->draft();

        $step = $this->address($message, [$list]);

        $this->assertSame('failed', $step->status);
        $this->assertNull($message->fresh()->mailbox_id);
    }

    public function test_an_sms_message_gets_no_mailbox(): void
    {
        [$a, , $list] = $this->business('A', 'a@a.example');
        $list->subscribers()->first()->update(['phone' => '+48600100200']);
        $sms = Message::create([
            'user_id' => $this->user->id, 'subject' => 'Text', 'content' => 'Hello',
            'channel' => 'sms', 'type' => 'broadcast', 'status' => 'draft',
        ]);

        $this->runPlan($a, 'campaign', [['schedule_send', ['message_id' => $sms->id, 'list_ids' => [$list->id]]]]);

        $this->assertSame('completed', $this->sendStep()->status);
        $this->assertNull($sms->fresh()->mailbox_id);
        $this->assertArrayNotHasKey('sender', $this->sendStep()->result);
    }

    public function test_a_campaign_of_an_account_without_projects_is_as_before(): void
    {
        $this->mailbox('account@example.com', ['is_default' => true]);
        $this->listIn(null, 'Readers', 1);

        $this->runCampaignIn(null);

        $this->assertSame('completed', $this->sendStep()->status);
        $this->assertNull($this->written()->mailbox_id);
        $this->assertArrayNotHasKey('sender', $this->sendStep()->result);
    }

    public function test_the_emails_of_a_welcome_funnel_carry_the_mailbox_of_its_lists_project(): void
    {
        [$a] = $this->business('A', 'a@a.example');
        [, $boxB, $inB] = $this->business('B', 'b@b.example');

        $step = $this->playbook($a, $inB);

        $this->assertSame('completed', $step->status);
        $this->assertNotEmpty($step->result['message_ids']);
        $this->assertSame(
            [$boxB->id],
            Message::whereIn('id', $step->result['message_ids'])->pluck('mailbox_id')->unique()->all(),
        );
        $this->assertSame('b@b.example', $step->result['sender']);
        // One write per e-mail: the activity log has its creation and no update after it
        $this->assertSame(
            ['message.created'],
            ActivityLog::where('model_type', Message::class)->pluck('action')->unique()->values()->all(),
        );
    }

    public function test_the_emails_of_a_welcome_funnel_of_an_account_without_projects_are_as_before(): void
    {
        $step = $this->playbook(null, $this->listIn(null, 'Readers', 1));

        $this->assertSame('completed', $step->status);
        $this->assertNotEmpty($step->result['message_ids']);
        $this->assertSame(
            [null],
            Message::whereIn('id', $step->result['message_ids'])->pluck('mailbox_id')->unique()->all(),
        );
        $this->assertArrayNotHasKey('sender', $step->result);
    }

    public function test_the_emails_of_a_funnel_that_starts_from_a_tag_get_no_mailbox(): void
    {
        [$a, , $list] = $this->business('A', 'a@a.example');

        $this->runPlan($a, 'funnel', [['create_funnel_from_playbook', ['playbook' => 'winback', 'list_id' => $list->id]]]);
        $step = AiActionPlanStep::where('action_type', 'create_funnel_from_playbook')->firstOrFail();

        $this->assertNotEmpty($step->result['message_ids']);
        $this->assertSame(
            [null],
            Message::whereIn('id', $step->result['message_ids'])->pluck('mailbox_id')->unique()->all(),
        );
        $this->assertArrayNotHasKey('sender', $step->result);
    }
}

<?php

namespace Tests\Feature;

use App\Events\SubscriberSignedUp;
use App\Jobs\SendEmailJob;
use App\Models\AutomationRule;
use App\Models\ContactList;
use App\Models\Funnel;
use App\Models\FunnelSubscriber;
use App\Models\Message;
use App\Models\Tag;
use App\Models\CrmContact;
use App\Models\CrmDeal;
use App\Models\CrmPipeline;
use App\Models\CrmStage;
use App\Models\CrmTask;
use App\Models\Subscriber;
use App\Models\User;
use App\Services\Automation\AutomationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * The actions of an automation take the id of an email, a list, a tag, a funnel, a CRM
 * contact, deal, stage or owner from the rule's stored config, which is saved as sent.
 * The actions used any row those ids named. Both accounts hold the same rows; the other
 * account's are the older ones.
 */
class AutomationActionAccountIsolationTest extends TestCase
{
    use RefreshDatabase;

    private User $other;

    private User $owner;

    private CrmStage $theirStage;

    private CrmStage $theirSecondStage;

    private CrmDeal $theirDeal;

    private CrmContact $theirContact;

    private CrmStage $myStage;

    private CrmStage $mySecondStage;

    private CrmDeal $myDeal;

    private CrmContact $myContact;

    protected function setUp(): void
    {
        parent::setUp();

        // Only the signup event: a blanket fake would also stop model events such as the funnel slug
        Event::fake([SubscriberSignedUp::class]);
        Bus::fake([SendEmailJob::class]);

        $this->other = User::factory()->create();
        $this->owner = User::factory()->create();

        [$this->theirStage, $this->theirSecondStage, $this->theirDeal, $this->theirContact] = $this->crmOf($this->other);
        [$this->myStage, $this->mySecondStage, $this->myDeal, $this->myContact] = $this->crmOf($this->owner);
    }

    private function crmOf(User $accountOwner): array
    {
        $pipeline = CrmPipeline::create(['user_id' => $accountOwner->id, 'name' => 'Sales', 'is_default' => true]);
        $first = $pipeline->stages()->create(['name' => 'New', 'order' => 1]);
        $second = $pipeline->stages()->create(['name' => 'Offer', 'order' => 2]);

        $deal = CrmDeal::create([
            'user_id' => $accountOwner->id,
            'crm_pipeline_id' => $pipeline->id,
            'crm_stage_id' => $first->id,
            'owner_id' => $accountOwner->id,
            'name' => 'Website',
            'status' => 'open',
        ]);

        $subscriber = Subscriber::factory()->create(['user_id' => $accountOwner->id, 'email' => 'anna@example.com']);
        $contact = CrmContact::create([
            'subscriber_id' => $subscriber->id,
            'user_id' => $accountOwner->id,
            'owner_id' => $accountOwner->id,
            'status' => 'lead',
            'score' => 10,
        ]);

        return [$first, $second, $deal, $contact];
    }

    private function runActions(array $actions, ?Subscriber $subscriber = null): void
    {
        $rule = AutomationRule::create([
            'user_id' => $this->owner->id,
            'name' => 'CRM actions',
            'trigger_event' => 'subscriber_signup',
            'trigger_config' => [],
            'actions' => $actions,
            'is_active' => true,
        ]);

        app(AutomationService::class)->executeRule($rule, $subscriber, ['user_id' => $this->owner->id], 'subscriber_signup');
    }

    /** An email, a list, a tag and a funnel of one account. */
    private function marketingOf(User $user): array
    {
        return [
            Message::factory()->create(['user_id' => $user->id, 'subject' => 'Offer']),
            ContactList::factory()->create(['user_id' => $user->id, 'name' => 'Customers']),
            Tag::create(['user_id' => $user->id, 'name' => 'VIP']),
            Funnel::create([
                'user_id' => $user->id,
                'name' => 'Welcome',
                'status' => Funnel::STATUS_ACTIVE,
                'trigger_type' => Funnel::TRIGGER_MANUAL,
            ]),
        ];
    }

    private function mySubscriber(): Subscriber
    {
        return Subscriber::create([
            'user_id' => $this->owner->id,
            'email' => 'jan@example.com',
            'status' => 'active',
            'is_active_global' => true,
        ]);
    }

    public function test_an_automation_never_uses_another_accounts_email_list_tag_or_funnel(): void
    {
        [$message, $list, $tag, $funnel] = $this->marketingOf($this->other);
        $this->marketingOf($this->owner);
        $subscriber = $this->mySubscriber();

        $this->runActions([
            ['type' => 'send_email', 'config' => ['message_id' => $message->id]],
            ['type' => 'copy_to_list', 'config' => ['list_id' => $list->id]],
            ['type' => 'move_to_list', 'config' => ['list_id' => $list->id]],
            ['type' => 'add_tag', 'config' => ['tag_id' => $tag->id]],
            ['type' => 'start_funnel', 'config' => ['funnel_id' => $funnel->id]],
        ], $subscriber);

        Bus::assertNotDispatched(SendEmailJob::class);
        $this->assertSame(0, $list->subscribers()->count());
        $this->assertSame(0, $subscriber->tags()->count());
        $this->assertSame(0, FunnelSubscriber::count());
    }

    public function test_an_automation_uses_the_accounts_own_email_list_tag_and_funnel(): void
    {
        $this->marketingOf($this->other);
        [$message, $list, $tag, $funnel] = $this->marketingOf($this->owner);
        $subscriber = $this->mySubscriber();

        $this->runActions([
            ['type' => 'send_email', 'config' => ['message_id' => $message->id]],
            ['type' => 'copy_to_list', 'config' => ['list_id' => $list->id]],
            ['type' => 'add_tag', 'config' => ['tag_id' => $tag->id]],
            ['type' => 'start_funnel', 'config' => ['funnel_id' => $funnel->id]],
        ], $subscriber);

        Bus::assertDispatched(SendEmailJob::class, 1);
        $this->assertSame([$subscriber->id], $list->subscribers()->pluck('subscribers.id')->all());
        $this->assertSame([$tag->id], $subscriber->tags()->pluck('tags.id')->all());
        $this->assertTrue(FunnelSubscriber::where('funnel_id', $funnel->id)->where('subscriber_id', $subscriber->id)->exists());
    }

    public function test_the_crm_actions_leave_another_accounts_rows_alone(): void
    {
        // Creating a contact is scored by itself, so the score is read before the rule runs
        $scoreBefore = $this->theirContact->fresh()->score;

        $this->runActions([
            ['type' => 'crm_update_score', 'config' => ['contact_id' => $this->theirContact->id, 'score_delta' => 50]],
            ['type' => 'crm_update_contact_status', 'config' => ['contact_id' => $this->theirContact->id, 'status' => 'lost']],
            ['type' => 'crm_move_deal', 'config' => ['deal_id' => $this->theirDeal->id, 'stage_id' => $this->theirSecondStage->id]],
            ['type' => 'crm_assign_owner', 'config' => [
                'deal_id' => $this->theirDeal->id,
                'contact_id' => $this->theirContact->id,
                'owner_id' => $this->owner->id,
            ]],
            ['type' => 'crm_log_activity', 'config' => ['deal_id' => $this->theirDeal->id, 'content' => 'Seen']],
            ['type' => 'crm_log_activity', 'config' => ['contact_id' => $this->theirContact->id, 'content' => 'Seen']],
        ]);

        $contact = $this->theirContact->fresh();
        $deal = $this->theirDeal->fresh();

        $this->assertSame($scoreBefore, $contact->score);
        $this->assertSame('lead', $contact->status);
        $this->assertSame($this->other->id, $contact->owner_id);
        $this->assertSame($this->theirStage->id, $deal->crm_stage_id);
        $this->assertSame($this->other->id, $deal->owner_id);
        $this->assertSame(0, $deal->activities()->count());
        $this->assertSame(0, $contact->activities()->count());
    }

    public function test_a_deal_is_not_moved_to_another_accounts_stage(): void
    {
        $this->runActions([
            ['type' => 'crm_move_deal', 'config' => ['deal_id' => $this->myDeal->id, 'stage_id' => $this->theirSecondStage->id]],
        ]);

        $this->assertSame($this->myStage->id, $this->myDeal->fresh()->crm_stage_id);
    }

    public function test_another_accounts_user_is_not_made_the_owner(): void
    {
        $this->runActions([
            ['type' => 'crm_assign_owner', 'config' => [
                'deal_id' => $this->myDeal->id,
                'contact_id' => $this->myContact->id,
                'owner_id' => $this->other->id,
            ]],
            ['type' => 'crm_create_task', 'config' => ['title' => 'Call', 'owner_id' => $this->other->id]],
            ['type' => 'crm_create_deal', 'config' => ['name' => 'Upsell', 'owner_id' => $this->other->id]],
        ]);

        $this->assertSame($this->owner->id, $this->myDeal->fresh()->owner_id);
        $this->assertSame($this->owner->id, $this->myContact->fresh()->owner_id);
        $this->assertSame(0, CrmTask::where('owner_id', $this->other->id)->count());
        $this->assertSame(0, CrmDeal::where('user_id', $this->owner->id)->where('owner_id', $this->other->id)->count());
    }

    public function test_the_crm_actions_work_on_the_accounts_own_rows(): void
    {
        $member = User::factory()->create(['admin_user_id' => $this->owner->id]);

        $scoreBefore = $this->myContact->fresh()->score;

        $this->runActions([
            ['type' => 'crm_update_score', 'config' => ['contact_id' => $this->myContact->id, 'score_delta' => 50]],
            ['type' => 'crm_update_contact_status', 'config' => ['contact_id' => $this->myContact->id, 'status' => 'client']],
            ['type' => 'crm_move_deal', 'config' => ['deal_id' => $this->myDeal->id, 'stage_id' => $this->mySecondStage->id]],
            ['type' => 'crm_assign_owner', 'config' => [
                'deal_id' => $this->myDeal->id,
                'contact_id' => $this->myContact->id,
                'owner_id' => $member->id,
            ]],
            ['type' => 'crm_log_activity', 'config' => ['deal_id' => $this->myDeal->id, 'content' => 'Seen']],
        ]);

        $contact = $this->myContact->fresh();
        $deal = $this->myDeal->fresh();

        // A status change may be scored as well: at least the 50 points of the action
        $this->assertGreaterThanOrEqual($scoreBefore + 50, $contact->score);
        $this->assertSame('client', $contact->status);
        $this->assertSame($member->id, $contact->owner_id);
        $this->assertSame($this->mySecondStage->id, $deal->crm_stage_id);
        $this->assertSame($member->id, $deal->owner_id);
        $this->assertSame(1, $deal->activities()->where('content', 'Seen')->count());
    }
}

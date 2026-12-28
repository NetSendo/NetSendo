<?php

namespace Tests\Feature;

use App\Jobs\ProcessCalendlyWebhook;
use App\Models\CalendlyEvent;
use App\Models\CalendlyIntegration;
use App\Models\ContactList;
use App\Models\CrmActivity;
use App\Models\CrmContact;
use App\Models\CrmTask;
use App\Models\Funnel;
use App\Models\FunnelSubscriber;
use App\Models\Message;
use App\Models\MessageQueueEntry;
use App\Models\Subscriber;
use App\Models\SuppressionList;
use App\Models\User;
use App\Models\Webhook;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Bookings, cancellations and no-shows sent by Calendly, from the webhook address to the CRM.
 *
 * `crm_tasks.status` and `crm_activities.type` are enums on MySQL. SQLite lost the check on the
 * task's status in a later migration and takes any word there, so the tests compare exact values.
 */
class CalendlyBookingTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $otherOwner;

    private CalendlyIntegration $integration;

    private CalendlyIntegration $otherIntegration;

    protected function setUp(): void
    {
        parent::setUp();

        // The other account is the older one: a lookup without an account finds its rows first
        $this->otherOwner = User::factory()->create();
        $this->owner = User::factory()->create();

        $this->otherIntegration = $this->connectCalendly($this->otherOwner, 'OTHER');
        $this->integration = $this->connectCalendly($this->owner, 'MINE');

        // Only the Calendly webhook itself is processed; what it hands over to the queue is kept
        Queue::fake()->except([ProcessCalendlyWebhook::class]);
        $this->withoutExceptionHandling();
    }

    private function connectCalendly(User $user, string $calendlyUser): CalendlyIntegration
    {
        return CalendlyIntegration::create([
            'user_id' => $user->id,
            'access_token' => 'token',
            'refresh_token' => 'refresh',
            'is_active' => true,
            'calendly_user_uri' => "https://api.calendly.com/users/{$calendlyUser}",
            'webhook_signing_key' => "key-of-{$calendlyUser}",
            'settings' => CalendlyIntegration::getDefaultSettings(),
        ]);
    }

    /** A person at a group event has an address of their own under the same event. */
    private function guest(string $name, string $booking = 'B1'): array
    {
        return [
            'uri' => "https://api.calendly.com/scheduled_events/{$booking}/invitees/I-{$name}",
            'email' => "{$name}@example.com",
            'name' => ucfirst($name),
        ];
    }

    private function deliver(string $event, CalendlyIntegration $integration, string $booking = 'B1', array $extra = []): void
    {
        $delivery = [
            'event' => $event,
            'created_by' => $integration->calendly_user_uri,
            'payload' => array_replace([
                'uri' => "https://api.calendly.com/scheduled_events/{$booking}/invitees/I-{$booking}",
                'email' => 'jan@example.com',
                'name' => 'Jan Kowalski',
                'scheduled_event' => [
                    'uri' => "https://api.calendly.com/scheduled_events/{$booking}",
                    'name' => 'Demo call',
                    'event_type' => 'https://api.calendly.com/event_types/T1',
                    'start_time' => '2027-01-10T10:00:00.000000Z',
                    'end_time' => '2027-01-10T10:30:00.000000Z',
                    'location' => ['type' => 'zoom', 'join_url' => 'https://zoom.us/j/123456'],
                ],
            ], $extra),
        ];

        // Signed as Calendly does it, over the exact body that is sent
        $time = time();
        $signature = hash_hmac('sha256', $time . '.' . json_encode($delivery), $integration->webhook_signing_key);

        $this->postJson(route('api.webhooks.calendly'), $delivery, [
            'Calendly-Webhook-Signature' => "t={$time},v1={$signature}",
        ])->assertOk();
    }

    /** The person who books by default, already known to the account. */
    private function knownPerson(?User $user = null, array $attributes = []): Subscriber
    {
        return Subscriber::factory()->create($attributes + [
            'user_id' => ($user ?? $this->owner)->id,
            'email' => 'jan@example.com',
        ]);
    }

    /** The person's status on each of their lists, by the list's id. */
    private function memberships(Subscriber $person): array
    {
        return $person->contactLists()->get()->pluck('pivot.status', 'id')->all();
    }

    /** What the queue got, by name: jobs and queued listeners alike. */
    private function queued(): array
    {
        $names = [];

        foreach (Queue::pushedJobs() as $class => $jobs) {
            foreach ($jobs as $job) {
                if ($class !== ProcessCalendlyWebhook::class) {
                    $names[] = class_basename($job['job']->class ?? $class);
                }
            }
        }

        $counts = array_count_values($names);
        ksort($counts);

        return $counts;
    }

    public function test_a_booking_creates_one_task_with_default_settings(): void
    {
        $this->deliver('invitee.created', $this->integration);

        $contact = CrmContact::sole();
        $task = CrmTask::sole();

        $this->assertSame($this->owner->id, $task->user_id);
        $this->assertSame($contact->id, $task->crm_contact_id);
        $this->assertSame('meeting', $task->type);
        $this->assertSame('pending', $task->status);
        $this->assertSame('Meeting: Demo call', $task->title);
        $this->assertStringContainsString('https://zoom.us/j/123456', $task->description);
        $this->assertSame('2027-01-10 10:00:00', $task->due_date->format('Y-m-d H:i:s'));

        $event = CalendlyEvent::sole();
        $this->assertSame($task->id, $event->crm_task_id);
        $this->assertSame($contact->id, $event->crm_contact_id);
    }

    public function test_a_booking_shows_as_a_meeting_in_the_contacts_history(): void
    {
        $this->deliver('invitee.created', $this->integration);

        $activity = CrmActivity::sole();

        $this->assertSame('meeting', $activity->type);
        $this->assertSame('Meeting booked via Calendly', $activity->content);
        $this->assertTrue($activity->subject->is(CrmContact::sole()));
        $this->assertSame('calendly_booking', $activity->metadata['calendly_action']);
    }

    public function test_the_same_booking_sent_again_changes_nothing(): void
    {
        $list = ContactList::factory()->create(['user_id' => $this->owner->id]);
        $this->integration->updateSetting('mailing_lists.default_list_ids', [$list->id]);
        Webhook::create([
            'user_id' => $this->owner->id,
            'name' => 'Bookings',
            'url' => 'https://example.test/hook',
            'events' => ['calendly.booking_created'],
            'is_active' => true,
        ]);

        $this->deliver('invitee.created', $this->integration);
        $queued = $this->queued();
        $this->assertSame(1, $queued['DispatchWebhookJob']);

        $this->deliver('invitee.created', $this->integration);

        $this->assertSame(1, CalendlyEvent::count());
        $this->assertSame(1, Subscriber::count());
        $this->assertSame(1, CrmContact::count());
        $this->assertSame(1, CrmActivity::count());
        $this->assertSame(1, CrmTask::count());
        $this->assertSame($queued, $this->queued());
    }

    public function test_a_booking_repeated_after_its_cancellation_stays_canceled(): void
    {
        $this->deliver('invitee.created', $this->integration);
        $this->deliver('invitee.canceled', $this->integration);
        $this->deliver('invitee.created', $this->integration);

        $this->assertSame(CalendlyEvent::STATUS_CANCELED, CalendlyEvent::sole()->status);
        $this->assertSame('cancelled', CrmTask::sole()->status);
    }

    public function test_a_second_booking_of_the_same_person_gets_its_own_task(): void
    {
        $this->deliver('invitee.created', $this->integration, 'B1');
        $this->deliver('invitee.created', $this->integration, 'B2');

        $this->assertSame(1, CrmContact::count());
        $this->assertSame(2, CrmTask::count());
    }

    public function test_an_attempt_that_failed_leaves_nothing_for_the_retry_to_repeat(): void
    {
        $list = ContactList::factory()->create(['user_id' => $this->owner->id]);
        $this->integration->updateSetting('mailing_lists.default_list_ids', [$list->id]);

        $fail = true;
        CrmTask::creating(function () use (&$fail) {
            if ($fail) {
                throw new \RuntimeException('Connection lost');
            }
        });

        try {
            $this->deliver('invitee.created', $this->integration);
            $this->fail('The first attempt was meant to fail.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Connection lost', $e->getMessage());
        }

        $this->assertSame(0, Subscriber::count());
        $this->assertSame(0, CrmContact::count());
        // Queued mail, autoresponders and webhooks are outside the database's rollback
        $this->assertSame([], $this->queued());

        $fail = false;
        $this->deliver('invitee.created', $this->integration);

        $this->assertSame(1, Subscriber::count());
        $this->assertSame(1, CrmContact::count());
        $this->assertSame(1, CrmTask::count());
        $this->assertSame(1, $this->queued()['SendNewSubscriberNotification']);
        $this->assertSame(1, $this->queued()['CreateAutoresponderQueueEntries']);
    }

    public function test_the_default_owner_gets_the_contact_and_the_task(): void
    {
        $member = User::factory()->create(['admin_user_id' => $this->owner->id]);
        $this->integration->updateSetting('crm.default_owner_id', $member->id);

        $this->deliver('invitee.created', $this->integration);

        $this->assertSame($member->id, CrmContact::sole()->owner_id);
        $this->assertSame($member->id, CrmTask::sole()->owner_id);
    }

    public function test_a_default_owner_from_another_account_is_not_used(): void
    {
        $this->integration->updateSetting('crm.default_owner_id', $this->otherOwner->id);

        $this->deliver('invitee.created', $this->integration);

        $this->assertNull(CrmContact::sole()->owner_id);
        $this->assertSame($this->owner->id, CrmTask::sole()->owner_id);
    }

    public function test_without_a_default_owner_the_task_goes_to_the_contacts_owner(): void
    {
        $member = User::factory()->create(['admin_user_id' => $this->owner->id]);
        $subscriber = Subscriber::factory()->create(['user_id' => $this->owner->id, 'email' => 'jan@example.com']);
        CrmContact::createFromSubscriber($subscriber, ['owner_id' => $member->id]);

        $this->deliver('invitee.created', $this->integration);

        $this->assertSame($member->id, CrmTask::sole()->owner_id);
    }

    public function test_without_any_owner_the_task_goes_to_the_user_who_connected_calendly(): void
    {
        $this->deliver('invitee.created', $this->integration);

        $this->assertNull(CrmContact::sole()->owner_id);
        $this->assertSame($this->owner->id, CrmTask::sole()->owner_id);
    }

    public function test_the_same_person_booking_with_two_accounts_stays_two_contacts(): void
    {
        $this->deliver('invitee.created', $this->otherIntegration, 'B1');
        $this->deliver('invitee.created', $this->integration, 'B2');

        foreach ([$this->otherOwner, $this->owner] as $user) {
            $contact = CrmContact::where('user_id', $user->id)->sole();
            $task = CrmTask::where('user_id', $user->id)->sole();

            $this->assertSame($user->id, $contact->subscriber->user_id);
            $this->assertSame($contact->id, $task->crm_contact_id);
            $this->assertSame($user->id, $task->owner_id);
        }
    }

    public function test_a_booking_by_a_deleted_person_brings_them_back_with_a_task(): void
    {
        $person = $this->knownPerson();
        $person->delete();

        $this->deliver('invitee.created', $this->integration);

        $this->assertSame($person->id, Subscriber::sole()->id);

        $contact = CrmContact::sole();
        $this->assertSame($person->id, $contact->subscriber_id);
        $this->assertSame($contact->id, CrmTask::sole()->crm_contact_id);
        $this->assertSame($person->id, CalendlyEvent::sole()->subscriber_id);
    }

    public function test_a_booking_by_a_person_whose_crm_contact_was_deleted_brings_the_contact_back(): void
    {
        $member = User::factory()->create(['admin_user_id' => $this->owner->id]);
        $deleted = CrmContact::createFromSubscriber($this->knownPerson(), ['status' => 'client', 'owner_id' => $member->id]);
        $deleted->delete();

        $this->deliver('invitee.created', $this->integration);

        $contact = CrmContact::sole();
        $this->assertSame($deleted->id, $contact->id);
        $this->assertSame('client', $contact->status);
        $this->assertSame($member->id, $contact->owner_id);

        $task = CrmTask::sole();
        $this->assertSame($contact->id, $task->crm_contact_id);
        $this->assertSame($member->id, $task->owner_id);

        $this->assertSame(
            [
                'contact_created' => 'Contact restored by a Calendly booking',
                'meeting' => 'Meeting booked via Calendly',
            ],
            CrmActivity::orderBy('id')->pluck('content', 'type')->all()
        );
    }

    public function test_a_booking_brings_back_a_person_deleted_together_with_their_crm_contact(): void
    {
        $person = $this->knownPerson();
        $contact = CrmContact::createFromSubscriber($person);
        $contact->delete();
        $person->delete();

        $this->deliver('invitee.created', $this->integration);

        $this->assertSame($person->id, Subscriber::sole()->id);
        $this->assertSame($contact->id, CrmContact::sole()->id);
        $this->assertSame($contact->id, CrmTask::sole()->crm_contact_id);
    }

    public function test_a_person_who_comes_back_is_only_on_the_booking_lists_they_never_left(): void
    {
        [$newsletter, $meetings, $left, $bounced, $unconfirmed] = ContactList::factory()
            ->count(5)->create(['user_id' => $this->owner->id])->all();
        $this->integration->updateSetting(
            'mailing_lists.default_list_ids',
            [$meetings->id, $left->id, $bounced->id, $unconfirmed->id]
        );

        $leftAt = now()->subYear()->startOfDay();
        $person = $this->knownPerson();
        $person->contactLists()->attach($newsletter, ['status' => 'active']);
        $person->contactLists()->attach($left, ['status' => 'unsubscribed', 'unsubscribed_at' => $leftAt]);
        $person->contactLists()->attach($bounced, ['status' => 'bounced']);
        $person->contactLists()->attach($unconfirmed, ['status' => 'pending']);
        $person->delete();

        $this->deliver('invitee.created', $this->integration);

        $this->assertEquals([
            $meetings->id => 'active',
            $left->id => 'unsubscribed',
            $bounced->id => 'bounced',
            $unconfirmed->id => 'pending',
        ], $this->memberships(Subscriber::sole()));
        $this->assertEquals($leftAt, $person->contactLists()->find($left->id)->pivot->unsubscribed_at);

        // Only the list they joined starts its sequence
        $this->assertSame(1, $this->queued()['CreateAutoresponderQueueEntries']);
    }

    public function test_mail_from_before_the_deletion_does_not_resume(): void
    {
        $person = $this->knownPerson();
        MessageQueueEntry::create([
            'message_id' => Message::factory()->create(['user_id' => $this->owner->id])->id,
            'subscriber_id' => $person->id,
            'status' => MessageQueueEntry::STATUS_PLANNED,
            'planned_at' => now(),
        ]);

        $unfinished = [
            FunnelSubscriber::STATUS_WAITING,
            FunnelSubscriber::STATUS_WAITING_CONDITION,
            FunnelSubscriber::STATUS_PAUSED,
        ];
        $enrollments = [];
        foreach ([...$unfinished, FunnelSubscriber::STATUS_COMPLETED] as $status) {
            $enrollments[$status] = FunnelSubscriber::create([
                'funnel_id' => Funnel::factory()->create(['user_id' => $this->owner->id])->id,
                'subscriber_id' => $person->id,
                'status' => $status,
                'next_action_at' => $status === FunnelSubscriber::STATUS_COMPLETED ? null : now()->addWeek(),
                'entered_at' => now(),
            ]);
        }
        $person->delete();

        $this->deliver('invitee.created', $this->integration);

        $this->assertSame($person->id, Subscriber::sole()->id);
        $this->assertSame(0, MessageQueueEntry::count());

        foreach ($unfinished as $status) {
            $enrollment = $enrollments[$status]->fresh();
            $this->assertSame(FunnelSubscriber::STATUS_EXITED, $enrollment->status);
            $this->assertNull($enrollment->next_action_at);
        }
        $this->assertSame(FunnelSubscriber::STATUS_COMPLETED, $enrollments[FunnelSubscriber::STATUS_COMPLETED]->fresh()->status);
    }

    #[DataProvider('statusesWithoutMail')]
    public function test_a_person_who_got_no_mail_before_the_deletion_gets_none_after_it(string $status, bool $isActive): void
    {
        $this->knownPerson(attributes: ['status' => $status, 'is_active_global' => $isActive])->delete();

        $this->deliver('invitee.created', $this->integration);

        $person = Subscriber::sole();
        $this->assertSame($status, $person->status);
        $this->assertSame($isActive, $person->is_active_global);
        $this->assertFalse($person->isDeliverable());
        $this->assertSame(1, CrmTask::count());
    }

    public static function statusesWithoutMail(): array
    {
        return [
            'unsubscribed' => [Subscriber::STATUS_UNSUBSCRIBED, true],
            'bounced' => [Subscriber::STATUS_BOUNCED, true],
            'inactive' => [Subscriber::STATUS_ACTIVE, false],
        ];
    }

    #[DataProvider('waysToBeGone')]
    public function test_a_booking_takes_the_address_off_the_blocklist(string $how): void
    {
        $list = ContactList::factory()->create(['user_id' => $this->owner->id]);
        $this->integration->updateSetting('mailing_lists.default_list_ids', [$list->id]);

        match ($how) {
            'deleted' => $this->knownPerson()->delete(),
            // Erasure leaves no row, only the blocked address
            'erased' => $this->knownPerson()->forceDelete(),
        };
        SuppressionList::suppress($this->owner->id, 'jan@example.com');
        SuppressionList::suppress($this->otherOwner->id, 'jan@example.com');

        // Calendly passes the address as the person typed it
        $this->deliver('invitee.created', $this->integration, extra: [
            'email' => $how === 'erased' ? 'Jan@Example.com' : 'jan@example.com',
            'created_at' => now()->addMinute()->toISOString(),
        ]);

        $this->assertSame([$list->id => 'active'], $this->memberships(Subscriber::sole()));
        $this->assertSame(1, $this->queued()['CreateAutoresponderQueueEntries']);
        $this->assertSame(1, CrmTask::count());
        // They booked with one account: the other one's block is not theirs to lift
        $this->assertSame([$this->otherOwner->id], SuppressionList::pluck('user_id')->all());
    }

    public function test_a_booking_made_before_the_block_does_not_lift_it(): void
    {
        $list = ContactList::factory()->create(['user_id' => $this->owner->id]);
        $this->integration->updateSetting('mailing_lists.default_list_ids', [$list->id]);
        SuppressionList::suppress($this->owner->id, 'jan@example.com');

        // A webhook that failed can be run again days later
        $this->deliver('invitee.created', $this->integration, extra: ['created_at' => now()->subDay()->toISOString()]);

        $this->assertTrue(SuppressionList::isSuppressed($this->owner->id, 'jan@example.com'));
        $this->assertSame([], $this->memberships(Subscriber::sole()));
        $this->assertArrayNotHasKey('CreateAutoresponderQueueEntries', $this->queued());
        $this->assertSame(1, CrmTask::count());
    }

    public function test_lifting_the_block_does_not_undo_an_unsubscription(): void
    {
        $list = ContactList::factory()->create(['user_id' => $this->owner->id]);
        $this->integration->updateSetting('mailing_lists.default_list_ids', [$list->id]);
        $this->knownPerson()->contactLists()->attach($list, ['status' => 'unsubscribed']);
        SuppressionList::suppress($this->owner->id, 'jan@example.com');

        $this->deliver('invitee.created', $this->integration);

        $this->assertFalse(SuppressionList::isSuppressed($this->owner->id, 'jan@example.com'));
        $this->assertSame([$list->id => 'unsubscribed'], $this->memberships(Subscriber::sole()));
    }

    public static function waysToBeGone(): array
    {
        return ['deleted' => ['deleted'], 'erased' => ['erased']];
    }

    public function test_a_booking_brings_the_person_back_only_in_the_account_they_booked_with(): void
    {
        $people = [];
        foreach ([$this->otherOwner, $this->owner] as $user) {
            $person = $people[$user->id] = $this->knownPerson($user);
            $person->contactLists()->attach(ContactList::factory()->create(['user_id' => $user->id]), ['status' => 'active']);
            CrmContact::createFromSubscriber($person)->delete();
            $person->delete();
        }

        $this->deliver('invitee.created', $this->integration);

        $this->assertSame($people[$this->owner->id]->id, Subscriber::sole()->id);
        $this->assertSame($this->owner->id, CrmContact::sole()->user_id);
        $this->assertSame($this->owner->id, CrmTask::sole()->user_id);

        // The other account's person stays deleted, as they were left
        $this->assertCount(1, $this->memberships($people[$this->otherOwner->id]));
        $this->assertSame([], $this->memberships($people[$this->owner->id]));
    }

    public function test_a_booking_sent_again_does_not_bring_back_a_person_deleted_since(): void
    {
        $this->deliver('invitee.created', $this->integration);
        CrmContact::sole()->delete();
        Subscriber::sole()->delete();

        $this->deliver('invitee.created', $this->integration);

        $this->assertSame(0, Subscriber::count());
        $this->assertSame(0, CrmContact::count());
        $this->assertSame(1, CrmTask::count());
    }

    public function test_new_contacts_get_the_client_status_saved_under_its_old_name(): void
    {
        // The settings page offered "customer", a status the CRM does not have
        $this->integration->updateSetting('crm.default_status', 'customer');

        $this->deliver('invitee.created', $this->integration);

        $this->assertSame('client', CrmContact::sole()->status);
    }

    public function test_a_cancellation_cancels_the_task(): void
    {
        $this->deliver('invitee.created', $this->otherIntegration, 'B1');
        $this->deliver('invitee.created', $this->integration, 'B2');

        $this->deliver('invitee.canceled', $this->integration, 'B2', [
            'cancellation' => ['reason' => 'Found another date', 'canceled_by' => 'Jan Kowalski'],
        ]);

        $task = CrmTask::where('user_id', $this->owner->id)->sole();
        $this->assertSame('cancelled', $task->status);
        $this->assertStringContainsString('Found another date', $task->notes);
        $this->assertSame('pending', CrmTask::where('user_id', $this->otherOwner->id)->sole()->status);

        $activity = CrmActivity::where('user_id', $this->owner->id)->latest('id')->first();
        $this->assertSame('meeting', $activity->type);
        $this->assertSame('Meeting canceled', $activity->content);
        $this->assertSame('calendly_canceled', $activity->metadata['calendly_action']);
    }

    public function test_a_no_show_closes_the_task(): void
    {
        $this->deliver('invitee.created', $this->integration);
        $this->deliver('invitee_no_show.created', $this->integration);

        $this->assertSame('completed', CrmTask::sole()->status);

        $activity = CrmActivity::latest('id')->first();
        $this->assertSame('meeting', $activity->type);
        $this->assertSame('calendly_no_show', $activity->metadata['calendly_action']);
    }

    public function test_every_person_at_a_group_event_has_their_own_booking(): void
    {
        $this->deliver('invitee.created', $this->integration, extra: $this->guest('anna'));
        $this->deliver('invitee.created', $this->integration, extra: $this->guest('bob'));
        // Sent again after somebody else booked the same event
        $this->deliver('invitee.created', $this->integration, extra: $this->guest('anna'));

        $this->assertSame(['anna@example.com', 'bob@example.com'], CalendlyEvent::orderBy('id')->pluck('invitee_email')->all());
        $this->assertSame(2, CrmTask::count());

        $this->deliver('invitee.canceled', $this->integration, extra: $this->guest('anna'));

        $statuses = CrmTask::with('contact.subscriber')->get()->pluck('status', 'contact.subscriber.email');
        $this->assertSame('cancelled', $statuses['anna@example.com']);
        $this->assertSame('pending', $statuses['bob@example.com']);
    }

    public function test_one_booking_sent_to_two_accounts_is_kept_in_both(): void
    {
        // A meeting with two hosts, each with a NetSendo account of their own
        $this->deliver('invitee.created', $this->otherIntegration);
        $this->deliver('invitee.created', $this->integration);

        $this->assertSame(
            [$this->otherOwner->id, $this->owner->id],
            CalendlyEvent::orderBy('id')->pluck('user_id')->all()
        );

        $this->deliver('invitee.canceled', $this->integration);

        $this->assertSame('pending', CrmTask::where('user_id', $this->otherOwner->id)->sole()->status);
        $this->assertSame('cancelled', CrmTask::where('user_id', $this->owner->id)->sole()->status);

        $this->deliver('invitee_no_show.created', $this->otherIntegration);

        $this->assertSame('completed', CrmTask::where('user_id', $this->otherOwner->id)->sole()->status);
        $this->assertSame('cancelled', CrmTask::where('user_id', $this->owner->id)->sole()->status);
    }

    public function test_a_long_cancellation_reason_does_not_stop_the_cancellation(): void
    {
        $reason = str_repeat('ż', 300);

        $this->deliver('invitee.created', $this->integration);
        $this->deliver('invitee.canceled', $this->integration, extra: ['cancellation' => ['reason' => $reason]]);

        // The column holds 255 characters: MySQL refuses more, SQLite does not
        $this->assertSame(255, mb_strlen(CalendlyEvent::sole()->cancellation_reason));
        $this->assertStringContainsString($reason, CrmTask::sole()->notes);
    }
}

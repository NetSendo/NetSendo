<?php

namespace Tests\Feature;

use App\Jobs\SendSmsJob;
use App\Models\ContactList;
use App\Models\Message;
use App\Models\MessageFieldFilter;
use App\Models\MessageQueueEntry;
use App\Models\SmsProvider;
use App\Models\Subscriber;
use App\Models\User;
use App\Services\CronScheduleService;
use App\Services\PlaceholderService;
use App\Services\Segmentation\SubscriberFieldFilterService;
use App\Services\Sms\SmsProviderInterface;
use App\Services\Sms\SmsProviderService;
use App\Services\Sms\SmsResult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\TestCase;

/**
 * An audience used to count people by e-mail address: recipients were made
 * unique by it, exclusions were lists of addresses and the reach estimate
 * counted distinct addresses. A contact without an e-mail has to stay one
 * person of its own in all three.
 */
class PhoneOnlyAudienceTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private ContactList $smsList;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();

        $this->user = User::factory()->create();
        $this->smsList = ContactList::factory()->sms()->create(['user_id' => $this->user->id]);
    }

    private function contact(?string $email, ?string $phone, ContactList ...$lists): Subscriber
    {
        $subscriber = Subscriber::factory()->create([
            'user_id' => $this->user->id,
            'email' => $email,
            'phone' => $phone,
        ]);
        foreach ($lists as $list) {
            $subscriber->contactLists()->attach($list->id, ['status' => 'active', 'subscribed_at' => now()]);
        }

        return $subscriber;
    }

    private function message(string $channel, ContactList $list, ?ContactList $excluded = null): Message
    {
        $message = Message::create([
            'user_id' => $this->user->id,
            'channel' => $channel,
            'type' => 'broadcast',
            'subject' => 'Hello',
            'content' => 'Body',
            'status' => 'scheduled',
            'scheduled_at' => now(),
        ]);
        $message->contactLists()->attach($list->id);
        if ($excluded) {
            $message->excludedLists()->attach($excluded->id);
        }

        return $message->fresh();
    }

    private function recipientIds(Message $message): array
    {
        return $message->getUniqueRecipients()->pluck('id')->sort()->values()->all();
    }

    public function test_every_phone_only_contact_of_an_sms_list_is_a_recipient(): void
    {
        $first = $this->contact(null, '+48600100201', $this->smsList);
        $second = $this->contact(null, '+48600100202', $this->smsList);
        $third = $this->contact(null, '+48600100203', $this->smsList);

        $this->assertSame(
            [$first->id, $second->id, $third->id],
            $this->recipientIds($this->message('sms', $this->smsList))
        );
    }

    public function test_the_cron_plans_one_sms_for_each_phone_only_contact(): void
    {
        $this->contact(null, '+48600100201', $this->smsList);
        $this->contact(null, '+48600100202', $this->smsList);
        $message = $this->message('sms', $this->smsList);

        app(CronScheduleService::class)->processSmsQueue();

        $this->assertSame(2, $message->queueEntries()->count());
        $this->assertSame(2, $message->fresh()->planned_recipients_count);
        Queue::assertPushed(SendSmsJob::class, 2);
    }

    public function test_the_sms_goes_to_the_provider_for_a_contact_without_an_e_mail(): void
    {
        $subscriber = $this->contact(null, '+48600100201', $this->smsList);
        $subscriber->update(['first_name' => 'Anna']);
        $message = $this->message('sms', $this->smsList);
        $message->update(['content' => 'Hi [[fname]], your address: [[email]].']);
        $entry = MessageQueueEntry::create([
            'message_id' => $message->id,
            'subscriber_id' => $subscriber->id,
            'status' => MessageQueueEntry::STATUS_QUEUED,
        ]);

        $asked = [];
        $provider = Mockery::mock(SmsProvider::class)->makePartial();
        $provider->shouldReceive('hasReachedDailyLimit')->andReturn(false);
        $provider->shouldReceive('incrementSentCount');
        $driver = Mockery::mock(SmsProviderInterface::class);
        $driver->shouldReceive('send')->once()->andReturnUsing(function (string $to, string $content) use (&$asked) {
            $asked = [$to, $content];

            return SmsResult::success('sms-1');
        });
        $this->mock(SmsProviderService::class, function ($service) use ($provider, $driver) {
            $service->shouldReceive('getBestProvider')->andReturn($provider);
            $service->shouldReceive('getProvider')->andReturn($driver);
        });

        (new SendSmsJob($message, $subscriber->fresh(), null, $entry->id))
            ->handle(app(SmsProviderService::class), app(PlaceholderService::class));

        $this->assertSame(['+48600100201', 'Hi Anna, your address: .'], $asked);
        $this->assertSame(MessageQueueEntry::STATUS_SENT, $entry->fresh()->status);
    }

    public function test_the_queue_schedule_counts_each_phone_only_contact(): void
    {
        // The schedule of a queue (autoresponder) message tells people apart by
        // the same key as the audience does
        $sent = $this->contact(null, '+48600100201', $this->smsList);
        $waiting = $this->contact(null, '+48600100202', $this->smsList);
        $this->contact(null, '+48600100203', $this->smsList);
        $message = $this->message('sms', $this->smsList);
        $message->update(['type' => 'autoresponder', 'day' => 1, 'is_active' => true]);
        MessageQueueEntry::create([
            'message_id' => $message->id,
            'subscriber_id' => $sent->id,
            'status' => MessageQueueEntry::STATUS_SENT,
            'sent_at' => now(),
        ]);
        MessageQueueEntry::create([
            'message_id' => $message->id,
            'subscriber_id' => $waiting->id,
            'status' => MessageQueueEntry::STATUS_PLANNED,
            'scheduled_for' => now()->addDay(),
        ]);

        $stats = $message->fresh()->getQueueScheduleStats();

        $this->assertSame(1, $stats['sent']);
        $this->assertSame(1, $stats['pending']);
        // The contact with the planned entry and the one still to be planned
        $this->assertSame(2, $stats['total_scheduled']);
        $this->assertSame(0, $stats['missed']);
    }

    public function test_a_phone_only_contact_on_an_excluded_list_is_left_out(): void
    {
        $excluded = ContactList::factory()->sms()->create(['user_id' => $this->user->id]);
        $stays = $this->contact(null, '+48600100201', $this->smsList);
        $this->contact(null, '+48600100202', $this->smsList, $excluded);
        $alsoStays = $this->contact('anna@example.com', '+48600100203', $this->smsList);

        $this->assertSame(
            [$stays->id, $alsoStays->id],
            $this->recipientIds($this->message('sms', $this->smsList, $excluded))
        );
    }

    public function test_an_excluded_list_with_a_phone_only_contact_does_not_empty_an_e_mail_audience(): void
    {
        // "NOT IN (NULL, …)" is never true in SQL, so one contact without an
        // address on the excluded list would drop every recipient
        $emailList = ContactList::factory()->create(['user_id' => $this->user->id]);
        $excluded = ContactList::factory()->sms()->create(['user_id' => $this->user->id]);
        $anna = $this->contact('anna@example.com', null, $emailList);
        $jan = $this->contact('jan@example.com', null, $emailList);
        $this->contact('ola@example.com', null, $emailList, $excluded);
        $this->contact(null, '+48600100202', $excluded);

        $this->assertSame(
            [$anna->id, $jan->id],
            $this->recipientIds($this->message('email', $emailList, $excluded))
        );
    }

    public function test_an_e_mail_campaign_has_no_recipient_without_an_address(): void
    {
        // The panel never puts a phone-only contact on an e-mail list, but
        // bulk actions, the API and automations attach by id
        $emailList = ContactList::factory()->create(['user_id' => $this->user->id]);
        $anna = $this->contact('anna@example.com', null, $emailList);
        $this->contact(null, '+48600100202', $emailList);

        $this->assertSame([$anna->id], $this->recipientIds($this->message('email', $emailList)));
    }

    public function test_the_reach_estimate_counts_every_phone_only_contact(): void
    {
        $excluded = ContactList::factory()->sms()->create(['user_id' => $this->user->id]);
        $this->contact(null, '+48600100201', $this->smsList);
        $this->contact(null, '+48600100202', $this->smsList);
        $this->contact(null, '+48600100203', $this->smsList, $excluded);
        $this->contact('anna@example.com', '+48600100204', $this->smsList);

        $estimate = fn (string ...$channel) => app(SubscriberFieldFilterService::class)->estimate(
            [$this->smsList->id],
            [$excluded->id],
            [],
            MessageFieldFilter::MATCH_ALL,
            [],
            MessageFieldFilter::MATCH_ALL,
            null,
            ...$channel
        );

        $this->assertSame(['base' => 4, 'total' => 3, 'excluded' => 1], $estimate('sms'));
        // The e-mail editor asks without a channel: only an address can get an e-mail
        $this->assertSame(['base' => 1, 'total' => 1, 'excluded' => 0], $estimate());
    }
}

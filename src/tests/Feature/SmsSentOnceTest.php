<?php

namespace Tests\Feature;

use App\Jobs\SendFunnelSmsJob;
use App\Jobs\SendSmsJob;
use App\Models\Message;
use App\Models\MessageQueueEntry;
use App\Models\SmsProvider;
use App\Models\Subscriber;
use App\Models\User;
use App\Services\Sms\SmsProviderInterface;
use App\Services\Sms\SmsProviderService;
use App\Services\Sms\SmsResult;
use App\Services\WebhookDispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Vonage, MessageBird and Plivo built their "sent" answer with the details of the
 * message where the price belongs, which PHP refuses with a TypeError. It came
 * right after the provider had accepted the text, nothing caught it, and the queue
 * ran the job again: the recipient could get the same text three times while the
 * panel showed it as failed.
 *
 * A text is asked of the provider once. Whatever breaks from that moment on is
 * recorded, and the job does not run again.
 */
class SmsSentOnceTest extends TestCase
{
    use RefreshDatabase;

    /** What the provider's API answers, in the shape its documentation gives. */
    private array $answer = [];

    private int $status = 200;

    /** @var array<int, array{event: string, data: array}> */
    private array $webhooks = [];

    /** How often a faked driver was asked to send. */
    private int $asked = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake(fn () => Http::response($this->answer, $this->status));

        $this->mock(WebhookDispatcher::class, function ($dispatcher) {
            $dispatcher->shouldReceive('dispatch')->andReturnUsing(function (int $userId, string $event, array $data) {
                $this->webhooks[] = ['event' => $event, 'data' => $data];
            });
        });
    }

    // ===== The answers of the providers =====

    /**
     * An accepted text as each API documents it: [HTTP status, body, the id in it,
     * the details kept with the result].
     */
    private static function accepted(string $type): array
    {
        return match ($type) {
            'twilio' => [201, [
                'sid' => 'SM9f2c1d3e4b5a69788796a5b4c3d2e1f0',
                'status' => 'queued',
                'direction' => 'outbound-api',
                'num_segments' => '1',
                'to' => '+48600100200',
                'error_code' => null,
            ], 'SM9f2c1d3e4b5a69788796a5b4c3d2e1f0', ['status' => 'queued', 'direction' => 'outbound-api']],

            'smsapi' => [200, [
                'count' => 1,
                'list' => [[
                    'id' => '1460969715572091219',
                    'points' => 0.16,
                    'number' => '48600100200',
                    'date_sent' => 1460969712,
                    'submitted_number' => '48600100200',
                    'status' => 'QUEUE',
                    'error' => null,
                    'idx' => null,
                    'parts' => 1,
                ]],
            ], '1460969715572091219', ['status' => 'QUEUE', 'number' => '48600100200']],

            'vonage' => [200, [
                'message-count' => '1',
                'messages' => [[
                    'to' => '48600100200',
                    'message-id' => 'aaaaaaaa-bbbb-cccc-dddd-0123456789ab',
                    'status' => '0',
                    'remaining-balance' => '3.14159265',
                    'message-price' => '0.03330000',
                    'network' => '26001',
                ]],
            ], 'aaaaaaaa-bbbb-cccc-dddd-0123456789ab', [
                'remaining_balance' => '3.14159265',
                'message_price' => '0.03330000',
                'network' => '26001',
            ]],

            'messagebird' => [201, [
                'id' => 'e8077d803532c0b5937c639b60216938',
                'href' => 'https://rest.messagebird.com/messages/e8077d803532c0b5937c639b60216938',
                'direction' => 'mt',
                'type' => 'sms',
                'originator' => 'Shop',
                'body' => 'Hi',
                'recipients' => [
                    'totalCount' => 1,
                    'totalSentCount' => 1,
                    'items' => [[
                        'recipient' => 48600100200,
                        'status' => 'sent',
                        'statusDatetime' => '2026-12-31T10:00:00+00:00',
                        'messagePartCount' => 1,
                    ]],
                ],
            ], 'e8077d803532c0b5937c639b60216938', ['recipient_status' => 'sent', 'message_parts' => 1]],

            'plivo' => [202, [
                'message' => 'message(s) queued',
                'message_uuid' => ['db3ce55a-7f1d-11e1-8ea7-1231380bc196'],
                'api_id' => 'db342550-7f1d-11e1-8ea7-1231380bc196',
            ], 'db3ce55a-7f1d-11e1-8ea7-1231380bc196', [
                'api_id' => 'db342550-7f1d-11e1-8ea7-1231380bc196',
                'message' => 'message(s) queued',
            ]],
        };
    }

    private function providerAccepts(string $type): string
    {
        [$this->status, $this->answer, $id] = self::accepted($type);

        return $id;
    }

    public static function providers(): array
    {
        return [
            'Twilio' => ['twilio'],
            'SMSAPI' => ['smsapi'],
            'Vonage' => ['vonage'],
            'MessageBird' => ['messagebird'],
            'Plivo' => ['plivo'],
        ];
    }

    /** The three that threw after the provider had accepted the text. */
    public static function providersThatBroke(): array
    {
        return [
            'Vonage' => ['vonage'],
            'MessageBird' => ['messagebird'],
            'Plivo' => ['plivo'],
        ];
    }

    private function owner(): User
    {
        return User::factory()->create(['timezone' => 'Europe/Warsaw']);
    }

    private function account(string $type, User $owner): SmsProvider
    {
        $provider = new SmsProvider([
            'name' => 'Main',
            'provider' => $type,
            'from_name' => 'Shop',
            'from_number' => '+15005550006',
            'is_active' => true,
            'is_default' => true,
        ]);
        $provider->user_id = $owner->id;
        $provider->setCredentials([
            'account_sid' => 'AC123',
            'auth_token' => 'token',
            'api_token' => 'token',
            'api_key' => 'key',
            'api_secret' => 'secret',
            'access_key' => 'key',
            'auth_id' => 'MA123',
        ]);
        $provider->save();

        return $provider;
    }

    private function driver(string $type): SmsProviderInterface
    {
        return app(SmsProviderService::class)->getProvider($this->account($type, $this->owner()));
    }

    #[DataProvider('providers')]
    public function test_a_text_the_provider_accepted_is_a_success_with_the_providers_id(string $type): void
    {
        $id = $this->providerAccepts($type);
        $details = self::accepted($type)[3];

        $result = $this->driver($type)->send('600 100 200', 'Hi');

        $this->assertCount(1, Http::recorded(), 'The provider is asked once');
        $this->assertTrue($result->success, (string) $result->errorMessage);
        $this->assertSame($id, $result->messageId);
        $this->assertNull($result->errorCode);
        $this->assertSame($details, array_intersect_key($result->metadata, $details));
    }

    #[DataProvider('providersThatBroke')]
    public function test_a_text_accepted_without_an_id_is_still_a_success(string $type): void
    {
        $this->providerAccepts($type);
        unset($this->answer['id'], $this->answer['message_uuid'], $this->answer['messages'][0]['message-id']);

        $result = $this->driver($type)->send('600 100 200', 'Hi');

        $this->assertTrue($result->success, (string) $result->errorMessage);
        $this->assertNull($result->messageId);
    }

    public function test_a_messagebird_batch_accepted_without_an_id_is_still_a_success(): void
    {
        $this->providerAccepts('messagebird');
        unset($this->answer['id']);

        $results = $this->driver('messagebird')->sendBatch(['600 100 200'], 'Hi');

        $this->assertTrue($results['48600100200']->success);
        $this->assertNull($results['48600100200']->messageId);
    }

    public function test_a_plivo_batch_answered_with_fewer_ids_than_recipients_is_still_a_success_for_each(): void
    {
        $id = $this->providerAccepts('plivo');

        $results = $this->driver('plivo')->sendBatch(['600 100 200', '+49 151 12345678'], 'Hi');

        $this->assertSame($id, $results['600 100 200']->messageId);
        $this->assertTrue($results['+49 151 12345678']->success);
        $this->assertNull($results['+49 151 12345678']->messageId);
    }

    // ===== The jobs, on a real queue =====

    /**
     * Push the job onto the database queue and run a worker until the queue is
     * empty, moving the clock past each retry's backoff. Returns how often the job ran.
     */
    private function workTheQueue(SendSmsJob|SendFunnelSmsJob $job): int
    {
        config(['queue.default' => 'database']);
        dispatch($job);

        $runs = 0;
        while (Queue::connection('database')->size() > 0 && $runs < 5) {
            $this->artisan('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0])->assertSuccessful();
            $runs++;
            $this->travel(16)->minutes();
        }

        return $runs;
    }

    private function events(): array
    {
        return array_column($this->webhooks, 'event');
    }

    private function subscriber(User $owner): Subscriber
    {
        return Subscriber::factory()->create(['user_id' => $owner->id, 'phone' => '+48600100200']);
    }

    private function campaign(User $owner): Message
    {
        return Message::factory()->sms()->create(['user_id' => $owner->id, 'content' => 'Hi', 'status' => 'scheduled']);
    }

    private function entry(Message $message, Subscriber $subscriber, array $attributes = []): MessageQueueEntry
    {
        return MessageQueueEntry::create($attributes + [
            'message_id' => $message->id,
            'subscriber_id' => $subscriber->id,
            'status' => MessageQueueEntry::STATUS_QUEUED,
        ]);
    }

    #[DataProvider('providersThatBroke')]
    public function test_a_campaign_text_the_provider_accepted_is_sent_once_and_shown_as_sent(string $type): void
    {
        $owner = $this->owner();
        $this->account($type, $owner);
        $subscriber = $this->subscriber($owner);
        $message = $this->campaign($owner);
        $entry = $this->entry($message, $subscriber);
        $id = $this->providerAccepts($type);

        $runs = $this->workTheQueue(new SendSmsJob($message, $subscriber, null, $entry->id));

        $this->assertCount(1, Http::recorded(), 'The provider is asked to send the text exactly once');
        $this->assertSame(1, $runs);
        $this->assertSame(MessageQueueEntry::STATUS_SENT, $entry->refresh()->status);
        $this->assertSame(['sms.sent'], $this->events());
        $this->assertSame($id, $this->webhooks[0]['data']['provider_message_id']);
        $this->assertDatabaseCount('failed_jobs', 0);
    }

    #[DataProvider('providersThatBroke')]
    public function test_a_funnel_text_the_provider_accepted_is_sent_once(string $type): void
    {
        $owner = $this->owner();
        $this->account($type, $owner);
        $id = $this->providerAccepts($type);

        $runs = $this->workTheQueue(new SendFunnelSmsJob($this->subscriber($owner), 'Hi', $owner->id, 42));

        $this->assertCount(1, Http::recorded(), 'The provider is asked to send the text exactly once');
        $this->assertSame(1, $runs);
        $this->assertSame(['sms.sent'], $this->events());
        $this->assertSame($id, $this->webhooks[0]['data']['provider_message_id']);
        $this->assertDatabaseCount('failed_jobs', 0);
    }

    // ===== Our own code breaks around the send =====

    /**
     * The account's SMS provider "SMSAPI" with a driver that gives $answer to every
     * send (a Throwable is thrown) and counts how often it was asked.
     */
    private function fakeDriver(SmsResult|\Throwable $answer, ?\Throwable $countingFails = null): void
    {
        $provider = Mockery::mock(SmsProvider::class)->makePartial();
        $provider->name = 'SMSAPI';
        $provider->shouldReceive('hasReachedDailyLimit')->andReturn(false);
        $counting = $provider->shouldReceive('incrementSentCount');
        if ($countingFails) {
            $counting->andThrow($countingFails);
        }

        $driver = Mockery::mock(SmsProviderInterface::class);
        $driver->shouldReceive('send')->andReturnUsing(function () use ($answer) {
            $this->asked++;

            return $answer instanceof \Throwable ? throw $answer : $answer;
        });

        $this->mock(SmsProviderService::class, function ($service) use ($provider, $driver) {
            $service->shouldReceive('getBestProvider')->andReturn($provider);
            $service->shouldReceive('getProvider')->andReturn($driver);
        });
    }

    /**
     * @return array{0: SendSmsJob|SendFunnelSmsJob, 1: ?MessageQueueEntry}
     */
    private function jobOfKind(string $kind): array
    {
        $owner = $this->owner();
        $subscriber = $this->subscriber($owner);

        if ($kind === 'funnel') {
            return [new SendFunnelSmsJob($subscriber, 'Hi', $owner->id, 42), null];
        }

        $message = $this->campaign($owner);
        $entry = $this->entry($message, $subscriber);

        return [new SendSmsJob($message, $subscriber, null, $entry->id), $entry];
    }

    public static function jobKinds(): array
    {
        return ['campaign or API SMS' => ['campaign'], 'funnel SMS' => ['funnel']];
    }

    #[DataProvider('jobKinds')]
    public function test_an_accepted_text_is_not_sent_again_when_counting_it_fails(string $kind): void
    {
        $this->fakeDriver(SmsResult::success('sms-1'), countingFails: new \RuntimeException('Deadlock found'));
        [$job, $entry] = $this->jobOfKind($kind);

        $runs = $this->workTheQueue($job);

        $this->assertSame(1, $this->asked, 'The provider is asked to send the text exactly once');
        $this->assertSame(1, $runs);
        $this->assertSame(['sms.sent'], $this->events());
        $this->assertSame(MessageQueueEntry::STATUS_SENT, $entry?->refresh()->status ?? MessageQueueEntry::STATUS_SENT);
        $this->assertDatabaseCount('failed_jobs', 0);
    }

    public static function jobKindsAndWhatTheDriverThrows(): array
    {
        $cases = [];
        foreach (array_keys(self::jobKinds()) as $name) {
            $kind = self::jobKinds()[$name][0];
            $cases["{$name}, an error in our code"] = [$kind, new \TypeError('Argument #2 ($credits) must be of type ?float, array given')];
            $cases["{$name}, an exception"] = [$kind, new \RuntimeException('Connection reset by peer')];
        }

        return $cases;
    }

    /**
     * Nobody can tell whether the request reached the provider, so the text is not
     * asked for a second time; it fails once and says why.
     */
    #[DataProvider('jobKindsAndWhatTheDriverThrows')]
    public function test_a_text_is_not_asked_for_again_when_the_driver_breaks_while_sending(string $kind, \Throwable $thrown): void
    {
        $this->fakeDriver($thrown);
        [$job, $entry] = $this->jobOfKind($kind);

        $runs = $this->workTheQueue($job);

        $this->assertSame(1, $this->asked, 'The provider is asked to send the text exactly once');
        $this->assertSame(1, $runs);
        $this->assertSame(['sms.failed'], $this->events());
        $this->assertSame('UNCONFIRMED', $this->webhooks[0]['data']['error_code']);
        $this->assertStringContainsString($thrown->getMessage(), $this->webhooks[0]['data']['error']);
        $this->assertDatabaseCount('failed_jobs', 0);

        if ($entry) {
            $this->assertSame(MessageQueueEntry::STATUS_FAILED, $entry->refresh()->status);
            $this->assertStringContainsString($thrown->getMessage(), (string) $entry->error_message);
        }
    }

    // ===== The reason on the queue entry =====

    public function test_a_text_the_provider_refused_keeps_the_reason_on_its_queue_entry(): void
    {
        $this->fakeDriver(SmsResult::failure('Insufficient credits', '103'));
        [$job, $entry] = $this->jobOfKind('campaign');

        $this->workTheQueue($job);

        $this->assertSame(MessageQueueEntry::STATUS_FAILED, $entry->refresh()->status);
        $this->assertSame('Insufficient credits', $entry->error_message);
    }

    public function test_a_text_sent_after_an_earlier_failure_no_longer_shows_the_old_reason(): void
    {
        $this->fakeDriver(SmsResult::success('sms-2'));
        [$job, $entry] = $this->jobOfKind('campaign');
        $entry->update(['error_message' => 'Insufficient credits']);

        $this->workTheQueue($job);

        $this->assertSame(MessageQueueEntry::STATUS_SENT, $entry->refresh()->status);
        $this->assertNull($entry->error_message);
    }
}

<?php

namespace Tests\Feature;

use App\Jobs\SendSmsJob;
use App\Models\Message;
use App\Models\MessageQueueEntry;
use App\Models\SmsProvider;
use App\Models\Subscriber;
use App\Models\User;
use App\Services\Phone\PhoneCountry;
use App\Services\PlaceholderService;
use App\Services\Sms\SmsProviderInterface;
use App\Services\Sms\SmsProviderService;
use App\Services\Sms\SmsResult;
use App\Services\WebhookDispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Every SMS provider read a number without a country code in its own way, and the
 * two that added a country code added Poland's: nine digits became +48… in any
 * account, and a national number from another country went out with a bare plus
 * in front, to nobody or to a stranger.
 *
 * The recipient now comes from one place and the country from the account. Where
 * the country is not known and the number carries no country code, nothing is sent.
 */
class SmsRecipientNumberTest extends TestCase
{
    use RefreshDatabase;

    /** How each provider wants to be given +48600100200. */
    private const WITH_PLUS = ['twilio', 'messagebird'];

    /** What the provider's API answers. By default it refuses: only what was asked of it matters. */
    private array $answer = ['message' => 'refused', 'error' => 13];

    private int $status = 400;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake(fn () => Http::response($this->answer, $this->status));
    }

    private function providerAnswers(array $answer, int $status = 200): void
    {
        $this->answer = $answer;
        $this->status = $status;
    }

    public static function providers(): array
    {
        return [
            'Twilio' => ['twilio'],
            'SMSAPI.pl' => ['smsapi'],
            'SMSAPI.com' => ['smsapi_com'],
            'Vonage' => ['vonage'],
            'MessageBird' => ['messagebird'],
            'Plivo' => ['plivo'],
        ];
    }

    private function owner(?string $timezone = null, ?string $country = null): User
    {
        return User::factory()->create(array_filter([
            'timezone' => $timezone,
            'settings' => $country === null ? null : [PhoneCountry::SETTING => $country],
        ]));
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

    private function driver(string $type, User $owner): SmsProviderInterface
    {
        return app(SmsProviderService::class)->getProvider($this->account($type, $owner));
    }

    /** The recipient in the one request the provider's API was sent. */
    private function askedToSendTo(): string
    {
        $recorded = Http::recorded();
        $this->assertCount(1, $recorded, 'Exactly one request goes to the provider');

        /** @var Request $request */
        $request = $recorded[0][0];
        $data = $request->data();
        $recipient = $data['To'] ?? $data['to'] ?? $data['dst'] ?? $data['recipients'][0] ?? null;
        $this->assertIsString($recipient);

        return $recipient;
    }

    private function lastRequest(): Request
    {
        return Http::recorded()->last()[0];
    }

    private function inTheFormOf(string $type, string $e164): string
    {
        return in_array($type, self::WITH_PLUS, true) ? $e164 : ltrim($e164, '+');
    }

    private function assertRefusedWithoutAsking(SmsResult $result, string $number): void
    {
        Http::assertNothingSent();
        $this->assertFalse($result->success);
        $this->assertSame('INVALID_NUMBER', $result->errorCode);
        $this->assertNotSame('', (string) $result->errorMessage);
        $this->assertStringNotContainsString($number, (string) $result->errorMessage);
    }

    // ===== The account's country decides =====

    #[DataProvider('providers')]
    public function test_a_polish_account_sends_nine_digits_to_poland(string $type): void
    {
        $this->driver($type, $this->owner('Europe/Warsaw'))->send('600 100 200', 'Hi');

        $this->assertSame($this->inTheFormOf($type, '+48600100200'), $this->askedToSendTo());
    }

    #[DataProvider('providers')]
    public function test_a_brazilian_account_sends_a_national_number_to_brazil(string $type): void
    {
        $this->driver($type, $this->owner(country: 'BR'))->send('(11) 91234-5678', 'Oi');

        $this->assertSame($this->inTheFormOf($type, '+5511912345678'), $this->askedToSendTo());
    }

    #[DataProvider('providers')]
    public function test_a_german_account_sends_a_national_number_to_germany(string $type): void
    {
        $this->driver($type, $this->owner('Europe/Berlin'))->send('0151 12345678', 'Hallo');

        $this->assertSame($this->inTheFormOf($type, '+4915112345678'), $this->askedToSendTo());
    }

    public function test_the_country_chosen_for_the_account_wins_over_its_time_zone(): void
    {
        $this->driver('twilio', $this->owner('Europe/Berlin', 'PL'))->send('600100200', 'Hi');

        $this->assertSame('+48600100200', $this->askedToSendTo());
    }

    public function test_a_team_members_provider_uses_the_account_owners_country(): void
    {
        $owner = $this->owner(country: 'BR');
        $member = User::factory()->create(['admin_user_id' => $owner->id, 'timezone' => 'Europe/Warsaw']);

        $this->driver('twilio', $member)->send('11912345678', 'Oi');

        $this->assertSame('+5511912345678', $this->askedToSendTo());
    }

    // ===== A number that says its country is sent as written =====

    public static function providersAndWrittenNumbers(): array
    {
        $cases = [];
        foreach (self::providers() as $name => [$type]) {
            $cases["{$name}, plus"] = [$type, '+49 151 1234-5678'];
            $cases["{$name}, double zero"] = [$type, '0049 151 1234 5678'];
        }

        return $cases;
    }

    #[DataProvider('providersAndWrittenNumbers')]
    public function test_a_number_with_a_country_code_goes_out_as_written_from_a_polish_account(string $type, string $number): void
    {
        $this->driver($type, $this->owner('Europe/Warsaw'))->send($number, 'Hi');

        $this->assertSame($this->inTheFormOf($type, '+4915112345678'), $this->askedToSendTo());
    }

    #[DataProvider('providersAndWrittenNumbers')]
    public function test_a_number_with_a_country_code_goes_out_as_written_when_the_country_is_unknown(string $type, string $number): void
    {
        $this->driver($type, $this->owner())->send($number, 'Hi');

        $this->assertSame($this->inTheFormOf($type, '+4915112345678'), $this->askedToSendTo());
    }

    // ===== No guessing =====

    #[DataProvider('providers')]
    public function test_nothing_is_sent_when_the_country_is_unknown_and_the_number_has_no_country_code(string $type): void
    {
        $result = $this->driver($type, $this->owner())->send('600100200', 'Hi');

        $this->assertRefusedWithoutAsking($result, '600100200');
    }

    #[DataProvider('providers')]
    public function test_nothing_is_sent_for_a_number_that_is_not_one_of_the_accounts_country(string $type): void
    {
        // Nine digits are a whole number in Poland; in Brazil the area code is missing.
        $result = $this->driver($type, $this->owner(country: 'BR'))->send('912345678', 'Oi');

        $this->assertRefusedWithoutAsking($result, '912345678');
    }

    public function test_the_refusal_says_whether_the_country_or_the_number_is_the_trouble(): void
    {
        $unknown = $this->driver('twilio', $this->owner())->send('600100200', 'Hi');
        $wrong = $this->driver('twilio', $this->owner(country: 'BR'))->send('912345678', 'Oi');

        $this->assertStringContainsString('default country', (string) $unknown->errorMessage);
        $this->assertStringContainsString('BR', (string) $wrong->errorMessage);
        $this->assertNotSame($unknown->errorMessage, $wrong->errorMessage);
    }

    // ===== Several recipients in one call =====

    public function test_smsapi_sends_a_batch_to_the_readable_numbers_and_reports_the_others(): void
    {
        $this->providerAnswers(['count' => 2, 'list' => [
            ['id' => 'a1', 'points' => 0.16, 'number' => '48600100200', 'status' => 'QUEUE'],
            ['id' => 'a2', 'points' => 0.16, 'number' => '4915112345678', 'status' => 'QUEUE'],
        ]]);

        $results = $this->batch('smsapi', ['600 100 200', '12345', '+49 151 12345678']);

        $this->assertSame('48600100200,4915112345678', $this->lastRequest()->data()['to']);
        $this->assertTrue($results['48600100200']->success);
        $this->assertTrue($results['4915112345678']->success);
        $this->assertSame('INVALID_NUMBER', $results['12345']->errorCode);
    }

    public function test_plivo_keeps_each_answer_with_its_own_recipient_when_one_is_left_out(): void
    {
        $this->providerAnswers(['message_uuid' => ['uuid-pl', 'uuid-de']], 202);

        $results = $this->batch('plivo', ['12345', '600 100 200', '+49 151 12345678']);

        $this->assertSame('48600100200<4915112345678', $this->lastRequest()->data()['dst']);
        $this->assertSame('uuid-pl', $results['600 100 200']->messageId);
        $this->assertSame('uuid-de', $results['+49 151 12345678']->messageId);
        $this->assertSame('INVALID_NUMBER', $results['12345']->errorCode);
    }

    public function test_messagebird_sends_a_batch_to_the_readable_numbers_and_reports_the_others(): void
    {
        $this->providerAnswers([
            'id' => 'mb-1',
            'recipients' => ['items' => [['recipient' => 48600100200, 'status' => 'sent']]],
        ], 201);

        $results = $this->batch('messagebird', ['600 100 200', '12345']);

        $this->assertSame(['+48600100200'], $this->lastRequest()->data()['recipients']);
        $this->assertTrue($results['48600100200']->success);
        $this->assertSame('INVALID_NUMBER', $results['12345']->errorCode);
    }

    #[DataProvider('providers')]
    public function test_a_batch_with_no_readable_number_asks_the_provider_for_nothing(string $type): void
    {
        $results = $this->driver($type, $this->owner())->sendBatch(['600100200', '500 200 300'], 'Hi');

        Http::assertNothingSent();
        // PHP turns an all-digit array key into an integer
        $this->assertSame(['600100200', '500 200 300'], array_map('strval', array_keys($results)));
        foreach ($results as $result) {
            $this->assertSame('INVALID_NUMBER', $result->errorCode);
        }
    }

    /**
     * @return array<string, SmsResult>
     */
    private function batch(string $type, array $recipients): array
    {
        return $this->driver($type, $this->owner('Europe/Warsaw'))->sendBatch($recipients, 'Hi');
    }

    // ===== The campaign job =====

    public function test_a_campaign_sms_to_a_number_nobody_can_place_fails_once_and_is_not_retried(): void
    {
        $failures = [];
        $this->mock(WebhookDispatcher::class, function ($dispatcher) use (&$failures) {
            $dispatcher->shouldReceive('dispatch')->andReturnUsing(function (int $userId, string $event, array $data) use (&$failures) {
                $failures[] = [$event, $data['error_code'] ?? null];
            });
        });
        $owner = $this->owner();
        $this->account('smsapi', $owner);
        $subscriber = Subscriber::factory()->create(['user_id' => $owner->id, 'phone' => '600100200']);
        $message = Message::factory()->sms()->create(['user_id' => $owner->id, 'content' => 'Hi', 'status' => 'scheduled']);
        $entry = MessageQueueEntry::create([
            'message_id' => $message->id,
            'subscriber_id' => $subscriber->id,
            'status' => MessageQueueEntry::STATUS_QUEUED,
        ]);

        // No exception leaves the job, so the queue does not try it again.
        (new SendSmsJob($message, $subscriber, null, $entry->id))
            ->handle(app(SmsProviderService::class), app(PlaceholderService::class));

        Http::assertNothingSent();
        $this->assertSame(MessageQueueEntry::STATUS_FAILED, $entry->refresh()->status);
        $this->assertSame([['sms.failed', 'INVALID_NUMBER']], $failures);
    }
}

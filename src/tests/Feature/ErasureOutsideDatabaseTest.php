<?php

namespace Tests\Feature;

use App\Events\SubscriberUnsubscribed;
use App\Jobs\ProcessCalendlyWebhook;
use App\Jobs\SendSmsJob;
use App\Models\CronJobLog;
use App\Services\CronScheduleService;
use Illuminate\Support\Facades\Bus;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Models\ApiKey;
use App\Models\CalendlyIntegration;
use App\Models\CardIntelScan;
use App\Models\MessageQueueEntry;
use App\Models\PixelEvent;
use App\Models\SalesFunnel;
use App\Models\SmsProvider;
use App\Services\Automation\AutomationService;
use App\Services\Brain\RevenueEventService;
use App\Services\CalendlyWebhookHandler;
use App\Services\CardIntel\CardIntelOcrService;
use App\Services\CardIntel\CardIntelService;
use App\Services\LiveVisitorService;
use App\Services\Mail\BounceProcessingService;
use App\Services\SalesFunnelService;
use App\Services\Sms\SmsProviderInterface;
use App\Services\Sms\SmsProviderService;
use App\Services\Sms\SmsResult;
use App\Services\WebhookDispatcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Mockery;
use App\Jobs\SendEmailJob;
use App\Models\ContactList;
use App\Models\Mailbox;
use App\Models\Message;
use App\Models\Subscriber;
use App\Models\SubscriptionForm;
use App\Models\SuppressionList;
use App\Models\TeamInvitation;
use App\Models\User;
use App\Services\Erasure\AddressMatcher;
use App\Services\Forms\FormSubmissionService;
use App\Services\Mail\GmailOAuthService;
use App\Services\Mail\MailProviderInterface;
use App\Services\Mail\MailProviderService;
use App\Services\Mail\Providers\SmtpProvider;
use App\Services\PlaceholderService;
use App\Services\SubscriberErasureService;
use App\Services\SystemEmailService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Tests\TestCase;

/**
 * What lives outside the database: log lines, upload and export files. And a team member
 * added after an erasure, who must not be able to bring the person back. Another account
 * holds the same person and its rows are the older ones.
 */
class ErasureOutsideDatabaseTest extends TestCase
{
    use RefreshDatabase;

    private const EMAIL = 'anna@example.com';

    private User $other;

    private Subscriber $theirs;

    private User $owner;

    private ContactList $list;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();

        $this->other = User::factory()->create();
        $this->theirs = $this->person($this->list($this->other));

        $this->owner = User::factory()->create();
        $this->list = $this->list($this->owner);
    }

    private function list(User $user): ContactList
    {
        return ContactList::create(['user_id' => $user->id, 'name' => 'Newsletter', 'type' => 'email']);
    }

    private function person(ContactList $list): Subscriber
    {
        $subscriber = Subscriber::create([
            'user_id' => $list->user_id,
            'email' => self::EMAIL,
            'status' => 'active',
            'is_active_global' => true,
        ]);
        $subscriber->contactLists()->attach($list->id, ['status' => 'active', 'subscribed_at' => now()]);

        return $subscriber;
    }

    /** @return \ArrayObject<int, MessageLogged> filled with every log line from now on */
    private function recordLog(): \ArrayObject
    {
        $lines = new \ArrayObject();
        Event::listen(MessageLogged::class, fn (MessageLogged $line) => $lines->append($line));

        return $lines;
    }

    private function assertNoAddressIn(\ArrayObject $lines): void
    {
        foreach ($lines as $line) {
            $context = $line->context;
            array_walk_recursive($context, function (&$value) {
                if ($value instanceof \Throwable) {
                    $value = (string) $value;
                }
            });

            $this->assertStringNotContainsStringIgnoringCase(
                self::EMAIL,
                $line->message.' '.json_encode($context, JSON_UNESCAPED_SLASHES),
            );
        }
    }

    private function assertLogged(\ArrayObject $lines, string $message, array $context = []): void
    {
        foreach ($lines as $line) {
            if (str_contains($line->message, $message) && array_intersect_key($line->context, $context) == $context) {
                $this->addToAssertionCount(1);

                return;
            }
        }

        $this->fail("No log line \"{$message}\" with ".json_encode($context));
    }

    private function mailbox(): Mailbox
    {
        return Mailbox::create([
            'user_id' => $this->owner->id,
            'name' => 'Main',
            'provider' => 'smtp',
            'from_email' => 'news@example.com',
            'from_name' => 'News',
            'is_default' => true,
            'is_active' => true,
            'allowed_types' => ['broadcast', 'autoresponder', 'system'],
            'credentials' => ['host' => 'localhost', 'port' => 1025],
        ]);
    }

    /** The real SMTP provider, with a server that repeats the recipient in its refusal. */
    private function rejectRecipientsOverSmtp(): void
    {
        $transport = $this->createStub(TransportInterface::class);
        $transport->method('send')->willThrowException(new TransportException('Recipient '.self::EMAIL.' rejected'));

        $provider = new SmtpProvider('localhost', 1025, 'none', '', '', 'news@example.com', 'News');
        (new \ReflectionProperty($provider, 'mailer'))->setValue($provider, new Mailer($transport));

        $this->app->instance(MailProviderService::class, new class(app(GmailOAuthService::class), $provider) extends MailProviderService {
            public function __construct(GmailOAuthService $oauth, private MailProviderInterface $provider)
            {
                parent::__construct($oauth);
            }

            public function getProvider(Mailbox $mailbox): MailProviderInterface
            {
                return $this->provider;
            }
        });
    }

    public function test_a_failed_send_does_not_log_the_address(): void
    {
        $subscriber = $this->person($this->list);
        $mailbox = $this->mailbox();
        $this->rejectRecipientsOverSmtp();

        $message = Message::create([
            'user_id' => $this->owner->id,
            'channel' => 'email',
            'type' => 'broadcast',
            'subject' => 'Hello',
            'content' => '<p>Body</p>',
            'status' => 'scheduled',
        ]);
        $message->contactLists()->attach($this->list->id);

        $lines = $this->recordLog();

        (new SendEmailJob($message->fresh(), $subscriber->fresh(), $mailbox))
            ->handle(app(MailProviderService::class), app(PlaceholderService::class));
        app(SystemEmailService::class)->sendToSubscriber($subscriber, $this->list, 'Subject', '<p>Body</p>');

        $this->assertNoAddressIn($lines);
        $this->assertLogged($lines, 'Failed to send email', ['subscriber_id' => $subscriber->id]);
        $this->assertLogged($lines, 'Failed to send custom email', ['subscriber_id' => $subscriber->id]);
        $this->assertLogged($lines, 'SmtpProvider send failed: Recipient [address] rejected');
        $this->assertLogged($lines, 'Bounce received', ['user_id' => $this->owner->id]);
    }

    public function test_signing_up_again_does_not_log_the_address(): void
    {
        $this->person($this->list)->delete();
        SuppressionList::suppress($this->owner->id, self::EMAIL);
        $form = SubscriptionForm::create([
            'user_id' => $this->owner->id,
            'contact_list_id' => $this->list->id,
            'name' => 'Sign-up',
        ]);

        $lines = $this->recordLog();

        app(FormSubmissionService::class)->createOrUpdateSubscriber(['email' => self::EMAIL], $this->list, $form);

        $this->assertNoAddressIn($lines);
        $this->assertLogged($lines, 'Previously suppressed email re-subscribed', ['user_id' => $this->owner->id]);
        $this->assertLogged($lines, 'Subscriber re-subscribed after GDPR deletion', ['user_id' => $this->owner->id]);
        $this->assertLogged($lines, 'Restored and reset soft-deleted subscriber via form');
    }

    public function test_adding_and_deleting_in_the_panel_does_not_log_the_address(): void
    {
        SuppressionList::suppress($this->owner->id, self::EMAIL);
        $this->person($this->list)->delete();
        $form = ['email' => self::EMAIL, 'contact_list_ids' => [$this->list->id], 'status' => 'active'];

        $lines = $this->recordLog();

        $this->actingAs($this->owner)->post(route('subscribers.store'), $form)->assertSessionHasNoErrors();
        $subscriber = Subscriber::where('user_id', $this->owner->id)->sole();
        $this->post(route('subscribers.advanced-delete', $subscriber), ['list_ids' => [$this->list->id]])
            ->assertSessionHas('success');
        $this->post(route('subscribers.advanced-delete', $subscriber), ['gdpr_forget' => true])
            ->assertSessionHas('success');

        $this->assertNoAddressIn($lines);
        $this->assertLogged($lines, 'Manually added subscriber was previously GDPR-forgotten', ['added_by_user_id' => $this->owner->id]);
        $this->assertLogged($lines, 'Restored and reset soft-deleted subscriber', ['subscriber_id' => $subscriber->id]);
        $this->assertLogged($lines, 'Subscriber removed from all lists', ['subscriber_id' => $subscriber->id]);
        $this->assertLogged($lines, 'GDPR deletion completed via admin panel');
    }

    public function test_the_error_text_of_the_database_loses_the_address(): void
    {
        $error = new QueryException(
            'sqlite',
            'insert into subscribers (email) values (?)',
            [self::EMAIL],
            new \PDOException("Duplicate entry 'ANNA@example.com' for key"),
        );

        $this->assertSame("Duplicate entry '[address]' for key", AddressMatcher::withoutAddress($error, ' '.self::EMAIL.' '));
        $this->assertSame('No address here', AddressMatcher::withoutAddress(new \RuntimeException('No address here'), ''));
    }

    /** @return array<string, array{string, string, string, string}> */
    public static function cronQueues(): array
    {
        return [
            'mail' => ['email', 'processQueue', 'Cannot send to '.self::EMAIL, 'Cannot send to [address]'],
            'sms' => ['sms', 'processSmsQueue', 'Cannot send to +48600100200', 'Cannot send to [phone]'],
        ];
    }

    #[DataProvider('cronQueues')]
    public function test_the_cron_log_holds_the_same_cleaned_error_as_the_log_file(
        string $channel,
        string $run,
        string $error,
        string $cleaned,
    ): void {
        $subscriber = Subscriber::factory()->create([
            'user_id' => $this->owner->id, 'email' => self::EMAIL, 'phone' => '+48600100200',
        ]);
        $subscriber->contactLists()->attach($this->list->id, ['status' => 'active', 'subscribed_at' => now()]);
        $message = Message::create([
            'user_id' => $this->owner->id, 'channel' => $channel, 'type' => 'broadcast',
            'subject' => 'News', 'content' => 'Hello', 'status' => 'scheduled', 'scheduled_at' => now(),
        ]);
        $message->contactLists()->attach($this->list->id);
        Bus::shouldReceive('dispatch')->andThrow(new \RuntimeException($error));

        app(CronScheduleService::class)->$run();

        $stored = CronJobLog::latest('id')->firstOrFail()->errors;
        $this->assertStringContainsString($cleaned, $stored);
        $this->assertStringNotContainsString($error, $stored);
    }

    public function test_a_team_member_added_later_gets_the_erased_addresses(): void
    {
        $this->travelTo(now()->subMonth()->startOfSecond());
        SuppressionList::suppress($this->other->id, 'theirs@example.com');
        app(SubscriberErasureService::class)->eraseAddress($this->owner->id, self::EMAIL);
        $erasedAt = now();
        $this->travelBack();

        $this->actingAs($this->owner)->post(route('settings.users.create-user'), [
            'name' => 'Added',
            'email' => 'added@example.com',
            'password' => 'Secret-pass-123',
            'password_confirmation' => 'Secret-pass-123',
        ])->assertSessionHasNoErrors();

        // The second way, on another account: without a licence a team has one member
        $secondOwner = User::factory()->create();
        app(SubscriberErasureService::class)->eraseAddress($secondOwner->id, self::EMAIL);
        TeamInvitation::create([
            'admin_user_id' => $secondOwner->id,
            'email' => 'invited@example.com',
            'name' => 'Invited',
            'token' => 'invitation-token',
        ]);
        auth()->logout();
        $this->post(route('invitation.complete', 'invitation-token'), [
            'password' => 'Secret-pass-123',
            'password_confirmation' => 'Secret-pass-123',
        ])->assertSessionHasNoErrors();

        $added = User::where('email', 'added@example.com')->sole();
        $invited = User::where('email', 'invited@example.com')->sole();

        $this->assertSame([self::EMAIL], SuppressionList::where('user_id', $added->id)->pluck('email')->all());
        $this->assertSame([self::EMAIL], SuppressionList::where('user_id', $invited->id)->pluck('email')->all());
        $this->assertEquals($erasedAt, SuppressionList::where('user_id', $added->id)->sole()->suppressed_at);

        $memberList = $this->list($added);
        $path = tempnam(sys_get_temp_dir(), 'imp');
        File::put($path, "email\n".self::EMAIL."\n");
        $this->actingAs($added)->post(route('subscribers.import.store'), [
            'file' => new UploadedFile($path, 'people.csv', 'text/csv', null, true),
            'contact_list_id' => $memberList->id,
        ])->assertSessionHasNoErrors();

        $this->assertFalse(Subscriber::where('user_id', $added->id)->exists());
        $this->assertNotNull($this->theirs->fresh());
    }

    public function test_another_reason_is_not_copied(): void
    {
        SuppressionList::suppress($this->owner->id, 'bounced@example.com', 'bounce');
        SuppressionList::suppress($this->owner->id, self::EMAIL);

        $member = User::factory()->create(['admin_user_id' => $this->owner->id]);

        $this->assertSame([self::EMAIL], SuppressionList::where('user_id', $member->id)->pluck('email')->all());
    }

    public function test_an_entry_the_member_already_has_stays_as_it_is(): void
    {
        $member = User::factory()->create(['admin_user_id' => $this->owner->id]);
        SuppressionList::suppress($member->id, self::EMAIL, 'bounce');
        SuppressionList::suppress($this->owner->id, self::EMAIL);

        SuppressionList::copyErasuresTo($this->owner->id, $member->id);

        $this->assertSame('bounce', SuppressionList::where('user_id', $member->id)->sole()->reason);
    }

    public function test_a_user_without_an_account_owner_gets_no_addresses(): void
    {
        SuppressionList::suppress($this->owner->id, self::EMAIL);

        $user = User::factory()->create();

        $this->assertFalse(SuppressionList::where('user_id', $user->id)->exists());
    }

    public function test_old_export_and_import_files_are_removed_daily(): void
    {
        Storage::fake('local');
        Storage::fake('spare');
        config(['filesystems.default' => 'spare']);

        $age = function (string $disk, string $path, int $hours): void {
            Storage::disk($disk)->put($path, 'email');
            touch(Storage::disk($disk)->path($path), now()->subHours($hours)->getTimestamp());
        };
        $age('spare', 'exports/old.csv', 49);
        $age('spare', 'exports/new.csv', 47);
        $age('spare', 'exports/kept/old.csv', 49);
        $age('spare', 'other/old.csv', 49);
        $age('local', 'crm-imports/7/old.csv', 25);
        $age('local', 'crm-imports/old.csv', 25);
        $age('local', 'crm-imports/7/new.csv', 23);
        $age('local', 'other/old.csv', 49);

        $this->artisan('cron:daily-maintenance', ['--force' => true])->assertSuccessful();

        $this->assertEqualsCanonicalizing(
            ['exports/new.csv', 'exports/kept/old.csv', 'other/old.csv'],
            Storage::disk('spare')->allFiles(),
        );
        $this->assertEqualsCanonicalizing(
            ['crm-imports/7/new.csv', 'other/old.csv'],
            Storage::disk('local')->allFiles(),
        );
    }

    /**
     * Sends one campaign SMS to the number as stored; the provider answers as given.
     * With $beforeAsking the driver cannot be built, so the provider is never asked.
     */
    private function sendSms(string $stored, SmsResult|\Throwable $answer, ?\Throwable $beforeAsking = null): MessageQueueEntry
    {
        $subscriber = Subscriber::create([
            'user_id' => $this->owner->id,
            'email' => Str::random().'@example.com',
            'phone' => $stored,
            'status' => 'active',
        ]);
        $message = Message::create([
            'user_id' => $this->owner->id,
            'channel' => 'sms',
            'type' => 'broadcast',
            'subject' => 'SMS',
            'content' => 'Hi',
            'status' => 'scheduled',
        ]);
        $entry = MessageQueueEntry::create(['message_id' => $message->id, 'subscriber_id' => $subscriber->id, 'status' => 'queued']);

        $provider = Mockery::mock(SmsProvider::class)->makePartial();
        $provider->shouldReceive('hasReachedDailyLimit')->andReturn(false);
        $driver = Mockery::mock(SmsProviderInterface::class);
        $driver->shouldReceive('send')->andReturnUsing(fn () => $answer instanceof \Throwable ? throw $answer : $answer);
        $this->mock(SmsProviderService::class, function ($service) use ($provider, $driver, $beforeAsking) {
            $service->shouldReceive('getBestProvider')->andReturn($provider);
            $service->shouldReceive('getProvider')->andReturnUsing(fn () => $beforeAsking ? throw $beforeAsking : $driver);
        });

        // Only what breaks before the provider is asked leaves the job, to be retried
        try {
            (new SendSmsJob($message, $subscriber, null, $entry->id))
                ->handle(app(SmsProviderService::class), app(PlaceholderService::class));
        } catch (\Throwable $e) {
            $this->assertSame($beforeAsking, $e);
        }

        return $entry->fresh();
    }

    public function test_a_rejected_sms_does_not_log_the_number(): void
    {
        $webhooks = new \ArrayObject();
        $this->mock(WebhookDispatcher::class)->shouldReceive('dispatch')
            ->andReturnUsing(fn (int $userId, string $event, array $data) => $webhooks->append($data));
        $lines = $this->recordLog();

        $rejected = $this->sendSms('+48 600 700 800', SmsResult::failure('Invalid number +48600700800', '13'));
        $broken = $this->sendSms('+48600700801', new \RuntimeException('Cannot reach 48600700801'));
        $notAsked = $this->sendSms(
            '+48600700802',
            SmsResult::success('sms-1'),
            beforeAsking: new \RuntimeException('No driver for 48600700802'),
        );

        foreach ($lines as $line) {
            $this->assertStringNotContainsString('60070080', $line->message.json_encode($line->context));
        }
        $this->assertLogged($lines, 'SMS sending failed', ['reason' => 'Invalid number [phone]']);
        // A driver that breaks while sending: the SMS fails once and is not asked for again
        $this->assertLogged($lines, 'SMS driver broke while sending', ['error' => 'Cannot reach [phone]']);
        // A failure before the provider is asked, which the queue retries
        $this->assertLogged($lines, 'SMS sending failed', ['reason' => 'No driver for [phone]']);
        $this->assertLogged($lines, 'SendSmsJob failed', ['error' => 'No driver for [phone]']);
        // What the account is told about the send stays whole
        $errors = array_column($webhooks->getArrayCopy(), 'error');
        $this->assertCount(2, $errors);
        $this->assertSame('Invalid number +48600700800', $errors[0]);
        $this->assertStringContainsString('Cannot reach 48600700801', $errors[1]);
        $this->assertSame('failed', $rejected->status);
        $this->assertSame('failed', $broken->status);
        $this->assertSame('failed', $notAsked->status);
    }

    public function test_pixel_events_are_logged_without_what_they_carry(): void
    {
        // Redis is not there in tests
        $this->mock(LiveVisitorService::class)->shouldIgnoreMissing();
        $page = 'https://shop.example.com/thanks?email='.self::EMAIL;
        $event = ['user_id' => $this->owner->id, 'visitor_token' => 'token', 'event_type' => 'page_view', 'page_url' => $page];
        $lines = $this->recordLog();

        $this->postJson(route('pixel.event'), $event)->assertOk();
        $this->postJson(route('pixel.batch'), ['user_id' => $this->owner->id, 'visitor_token' => 'token', 'events' => [
            ['event_type' => 'page_view', 'page_url' => $page],
        ]])->assertOk();
        PixelEvent::creating(fn () => throw new \RuntimeException('Disk full'));
        $this->postJson(route('pixel.event'), $event)->assertStatus(500);

        $this->assertNoAddressIn($lines);
        $this->assertLogged($lines, 'Pixel trackEvent called', ['user_id' => $this->owner->id, 'event_type' => 'page_view']);
        $this->assertLogged($lines, 'Pixel batchEvents called', ['user_id' => $this->owner->id, 'events_count' => 1]);
        $this->assertLogged($lines, 'Pixel tracking error', ['user_id' => $this->owner->id, 'error' => 'Disk full']);
    }

    public function test_an_error_while_adding_a_contact_does_not_log_the_address(): void
    {
        $key = ApiKey::generate($this->owner->id, 'Shop', ['subscribers:write'])['key'];
        $scan = CardIntelScan::create(['user_id' => $this->owner->id, 'file_path' => 'card.jpg']);
        $scan->extraction()->create(['fields_json' => ['email' => self::EMAIL], 'confidence_json' => []]);
        $integration = CalendlyIntegration::create(['user_id' => $this->owner->id, 'is_active' => true]);
        $error = new \RuntimeException('Refused for '.self::EMAIL);
        $this->mock(RevenueEventService::class)->shouldReceive('recordWebhookRevenue')->andThrow($error);
        $this->mock(CalendlyWebhookHandler::class)->shouldReceive('handleInviteeCreated')->andThrow($error);
        $lines = $this->recordLog();

        $this->withToken($key)->postJson('/webhooks/woocommerce', [
            'event' => 'order_completed',
            'email' => self::EMAIL,
            'list_id' => $this->list->id,
            'order_id' => 5,
            'order_total' => '10.00',
        ])->assertOk();

        $job = new ProcessCalendlyWebhook(['event' => 'invitee.created', 'payload' => ['email' => self::EMAIL]], $integration->id);
        try {
            $job->handle(app(CalendlyWebhookHandler::class));
            $this->fail('The job is retried');
        } catch (\RuntimeException $e) {
            $job->failed($e);
        }

        Subscriber::where('user_id', $this->owner->id)->forceDelete();
        Subscriber::creating(fn () => throw $error);
        $this->assertFalse(app(CardIntelService::class)->addToEmailList($scan, $this->list->id));

        $this->assertNoAddressIn($lines);
        $this->assertLogged($lines, 'WooCommerce revenue event failed', ['error' => 'Refused for [address]']);
        $this->assertLogged($lines, 'Error processing Calendly webhook', ['error' => 'Refused for [address]']);
        $this->assertLogged($lines, 'Calendly webhook job failed', ['error' => 'Refused for [address]']);
        $this->assertLogged($lines, 'CardIntel addToEmailList failed', ['error' => 'Refused for [address]']);
    }

    public function test_an_unreadable_card_is_not_copied_into_the_log(): void
    {
        $lines = $this->recordLog();
        $answer = 'Anna Nowak, '.self::EMAIL;

        (fn () => $this->parseOcrResponse($answer))->call(app(CardIntelOcrService::class));

        $this->assertNoAddressIn($lines);
        $this->assertLogged($lines, 'CardIntel OCR: Failed to parse JSON response', ['response_length' => strlen($answer)]);
    }

    public function test_a_failed_unsubscribe_logs_the_place_and_no_trace(): void
    {
        $subscriber = $this->person($this->list);
        Event::listen(SubscriberUnsubscribed::class, fn () => throw new \RuntimeException('No'));
        $lines = $this->recordLog();

        $this->get(URL::signedRoute('subscriber.unsubscribe.process', ['subscriber' => $subscriber->id, 'list' => $this->list->id]));

        $this->assertLogged($lines, 'Unsubscribe process failed', ['subscriber_id' => $subscriber->id, 'file' => __FILE__]);
        foreach ($lines as $line) {
            $this->assertArrayNotHasKey('trace', $line->context);
        }
    }

    public function test_lines_without_the_address_still_say_what_they_are_about(): void
    {
        $funnel = SalesFunnel::create([
            'user_id' => $this->owner->id,
            'name' => 'Sales',
            'target_list_id' => $this->list->id,
        ]);
        $lines = $this->recordLog();

        app(AutomationService::class)->processEvent('purchase', [
            'user_id' => $this->owner->id,
            'list_id' => $this->list->id,
            'list_ids' => [$this->list->id],
            'order_id' => '1001',
            'subscriber_email' => self::EMAIL,
        ]);
        app(BounceProcessingService::class)->processBounce(self::EMAIL, 'hard', 'No such user', '77', 'ses', $this->owner->id + 100);
        DB::listen(function ($query) {
            if (str_starts_with($query->sql, 'insert') && str_contains($query->sql, 'contact_list_subscriber')) {
                throw new \RuntimeException('Failed for '.self::EMAIL);
            }
        });
        app(SalesFunnelService::class)->processPurchase($funnel, self::EMAIL);

        $this->assertNoAddressIn($lines);
        $this->assertLogged($lines, 'AutomationService: Processing event', [
            'list_id' => $this->list->id,
            'list_ids' => [$this->list->id],
            'order_id' => '1001',
        ]);
        $this->assertLogged($lines, 'Bounce for unknown subscriber', ['message_id' => '77', 'provider' => 'ses']);
        $this->assertLogged($lines, 'Sales funnel: failed to subscribe to list', [
            'list_id' => $this->list->id,
            'subscriber_id' => Subscriber::where('user_id', $this->owner->id)->sole()->id,
        ]);
    }

    public function test_the_address_written_into_a_page_address_is_hidden_too(): void
    {
        $this->assertSame(
            'GET /by-email/[address] and ?to=[address]',
            AddressMatcher::hideAddress('GET /by-email/anna%40example.com and ?to=ANNA%40EXAMPLE.COM', self::EMAIL),
        );
    }

    public function test_a_team_member_is_not_created_without_the_blocklist(): void
    {
        SuppressionList::suppress($this->owner->id, self::EMAIL);
        TeamInvitation::create([
            'admin_user_id' => $this->owner->id,
            'email' => 'invited@example.com',
            'name' => 'Invited',
            'token' => 'invitation-token',
        ]);
        DB::listen(function ($query) {
            if (str_starts_with($query->sql, 'insert') && str_contains($query->sql, 'suppression_list')) {
                throw new \RuntimeException('The copy failed');
            }
        });
        $password = ['password' => 'Secret-pass-123', 'password_confirmation' => 'Secret-pass-123'];

        $this->postJson(route('invitation.complete', 'invitation-token'), $password)->assertStatus(500);
        $this->assertNull(TeamInvitation::sole()->accepted_at);
        // A pending invitation takes the one place a team has without a licence
        TeamInvitation::query()->delete();
        $this->actingAs($this->owner)->postJson(route('settings.users.create-user'), $password + [
            'name' => 'Added',
            'email' => 'added@example.com',
        ])->assertStatus(500);

        $this->assertFalse(User::whereIn('email', ['invited@example.com', 'added@example.com'])->exists());
    }

    public function test_an_unreachable_export_disk_does_not_stop_the_clean_up(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('crm-imports/7/old.csv', 'email');
        touch(Storage::disk('local')->path('crm-imports/7/old.csv'), now()->subHours(25)->getTimestamp());
        config(['filesystems.default' => 'gone']);
        $lines = $this->recordLog();

        $this->artisan('cron:daily-maintenance', ['--force' => true])->assertSuccessful();

        Storage::disk('local')->assertMissing('crm-imports/7/old.csv');
        $this->assertLogged($lines, 'Old files could not be listed', ['folder' => 'exports']);
    }
}

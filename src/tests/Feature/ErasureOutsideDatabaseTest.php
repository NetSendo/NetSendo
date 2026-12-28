<?php

namespace Tests\Feature;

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
}

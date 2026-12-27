<?php

namespace Tests\Feature\DirectMail;

use App\Jobs\SendEmailJob;
use App\Models\ContactList;
use App\Models\CrmActivity;
use App\Models\CrmContact;
use App\Models\DirectThreadMessage;
use App\Models\Mailbox;
use App\Models\Subscriber;
use App\Models\User;
use App\Services\Mail\DirectMail\DirectMailService;
use App\Services\Mail\InboundEmail;
use App\Services\Mail\MailProviderService;
use App\Services\Mail\ReplyProcessingService;
use App\Services\PlaceholderService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Concerns\RecordsSentMail;
use Tests\TestCase;

/**
 * A customer's reply to a one-to-one mail is kept in full in its thread, not
 * only as the short excerpt in the CRM history.
 */
class ThreadReplyTest extends TestCase
{
    use RecordsSentMail;
    use RefreshDatabase;

    private const QUOTED = "\n\nOn Mon, 14 Dec 2026, Sales <sales@example.com> wrote:\n> Hello";

    private User $user;
    private Mailbox $mailbox;
    private Subscriber $subscriber;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        $this->recordSentMail();

        // SQLite keeps the enums of the create_* migrations
        Schema::table('crm_activities', fn (Blueprint $table) => $table->string('type')->change());
        Schema::table('automation_rules', fn (Blueprint $table) => $table->string('trigger_event')->change());

        $this->user = User::factory()->create();
        $this->mailbox = $this->mailbox($this->user, 'sales@example.com', default: true);
        $this->subscriber = $this->subscriber($this->user, 'anna@client.test');
    }

    public function test_a_reply_pointing_at_our_message_is_stored_in_full(): void
    {
        $tm = $this->deliveredMail('Offer');
        $long = str_repeat('a', 1200);

        $this->replies()->process($this->mailbox, $this->reply(
            ['in-reply-to' => "<{$tm->rfc_message_id}>"],
            textBody: $long . self::QUOTED,
        ));

        $in = $tm->thread->messages()->where('direction', 'inbound')->sole();
        $this->assertSame(1200, mb_strlen($in->body));
        $this->assertStringNotContainsString('wrote:', $in->body);
        $this->assertSame('received', $in->status);
        $this->assertSame('r1@client.test', $in->rfc_message_id);
        $this->assertSame($tm->rfc_message_id, $in->in_reply_to);
        $this->assertSame('Re: Offer', $in->subject);
        $this->assertSame($this->mailbox->id, $in->mailbox_id);

        $contact = CrmContact::where('subscriber_id', $this->subscriber->id)->sole();
        $thread = $tm->thread->fresh();
        $this->assertNotNull($thread->last_inbound_at);
        $this->assertSame($contact->id, $thread->crm_contact_id);

        $a = CrmActivity::where('type', 'email_reply')->sole();
        $this->assertSame($in->id, $a->metadata['direct_thread_message_id']);
        $this->assertSame($thread->id, $a->metadata['direct_thread_id']);
        $this->assertLessThanOrEqual(320, mb_strlen($a->content));
    }

    public function test_a_reply_without_our_message_id_joins_the_recent_thread(): void
    {
        $older = $this->deliveredMail('Older');
        $older->thread->update(['last_outbound_at' => now()->subDays(20)]);
        $recent = $this->deliveredMail('Recent');
        $recent->thread->update(['last_outbound_at' => now()->subDays(10)]);

        $this->replies()->process($this->mailbox, $this->reply(['in-reply-to' => '<rewritten@amazonses.com>']));

        $in = $this->inbound()->sole();
        $this->assertSame($recent->direct_thread_id, $in->direct_thread_id);
        $this->assertSame('rewritten@amazonses.com', $in->in_reply_to);
    }

    public function test_a_reply_after_30_days_without_our_id_is_not_a_thread_reply(): void
    {
        $tm = $this->deliveredMail('Offer');
        $tm->thread->update(['last_outbound_at' => now()->subDays(31)]);

        $this->replies()->process($this->mailbox, $this->reply(['in-reply-to' => '<rewritten@amazonses.com>']));

        $this->assertSame(0, $this->inbound()->count());
        $this->assertNull($tm->thread->fresh()->last_inbound_at);
        $a = CrmActivity::where('type', 'email_reply')->sole();
        $this->assertArrayNotHasKey('direct_thread_message_id', $a->metadata);
    }

    public function test_the_same_reply_read_twice_is_stored_once(): void
    {
        // Older than the fallback window: only our id in References can match
        $tm = $this->deliveredMail('Offer');
        $tm->thread->update(['last_outbound_at' => now()->subDays(60)]);
        $second = $this->mailbox($this->user, 'office@example.com');
        $reply = $this->reply(['references' => "<other@client.test> <{$tm->rfc_message_id}>"]);

        $this->replies()->process($this->mailbox, $reply);
        $this->replies()->process($this->mailbox, $reply);
        $this->replies()->process($second, $reply);

        $this->assertSame($tm->direct_thread_id, $this->inbound()->sole()->direct_thread_id);
    }

    public function test_a_reply_to_another_account_never_joins_this_thread(): void
    {
        $tm = $this->deliveredMail('Offer');
        $other = User::factory()->create();
        $otherMailbox = $this->mailbox($other, 'sales@other.test', default: true);
        $this->subscriber($other, $this->subscriber->email);

        $contact = $this->replies()->process($otherMailbox, $this->reply(['in-reply-to' => "<{$tm->rfc_message_id}>"]));

        $this->assertSame($other->id, $contact->user_id);
        $this->assertSame(0, $this->inbound()->count());
    }

    public function test_an_out_of_office_reply_is_not_stored(): void
    {
        $tm = $this->deliveredMail('Offer');

        $this->replies()->process($this->mailbox, $this->reply([
            'in-reply-to' => "<{$tm->rfc_message_id}>",
            'auto-submitted' => 'auto-replied',
        ]));

        $this->assertSame(0, $this->inbound()->count());
    }

    public function test_an_html_only_reply_is_stored_as_text_and_capped(): void
    {
        $tm = $this->deliveredMail('Offer');

        $this->replies()->process($this->mailbox, $this->reply(
            ['in-reply-to' => "<{$tm->rfc_message_id}>"],
            htmlBody: '<p>' . str_repeat('a', 60000) . '</p>',
        ));

        $in = $this->inbound()->sole();
        $this->assertSame(50000, mb_strlen($in->body));
        $this->assertStringNotContainsString('<p>', $in->body);
    }

    public function test_a_person_without_threads_keeps_todays_behaviour(): void
    {
        $this->replies()->process($this->mailbox, $this->reply(['in-reply-to' => '<offer-1@example.com>']));

        $this->assertSame(0, DirectThreadMessage::count());
        $a = CrmActivity::where('type', 'email_reply')->sole();
        $this->assertArrayNotHasKey('direct_thread_message_id', $a->metadata);
        $this->assertArrayNotHasKey('direct_thread_id', $a->metadata);
    }

    public function test_a_reply_written_under_the_quote_is_not_stored_empty(): void
    {
        $tm = $this->deliveredMail('Offer');
        $headers = ['in-reply-to' => "<{$tm->rfc_message_id}>"];
        $intro = 'On Mon, 14 Dec 2026, Sales <sales@example.com> wrote:';

        $this->replies()->process($this->mailbox, $this->reply(
            $headers,
            textBody: "{$intro}\n> Hello\n\nYes, please send the invoice.",
        ));
        $this->replies()->process($this->mailbox, $this->reply(
            $headers + ['message-id' => '<r2@client.test>'],
            htmlBody: '<div class="gmail_quote">' . e($intro) . '<blockquote>Hello</blockquote>'
                . '<p>Yes, please send the invoice.</p></div>',
        ));

        [$plain, $html] = $this->inbound()->orderBy('id')->get()->all();
        $this->assertStringContainsString('Yes, please send the invoice.', $plain->body);
        $this->assertStringContainsString('Yes, please send the invoice.', $html->body);
        $this->assertStringNotContainsString('<p>', $html->body);
        $this->assertStringContainsString("Hello\n", $html->body);

        // The history line stays as it was: nothing above the quote, so only the subject
        $this->assertSame(['Re: Offer', 'Re: Offer'], CrmActivity::where('type', 'email_reply')->pluck('content')->all());
    }

    public function test_answers_inside_the_quote_are_kept_in_the_full_body(): void
    {
        $tm = $this->deliveredMail('Offer');

        $this->replies()->process($this->mailbox, $this->reply(
            ['in-reply-to' => "<{$tm->rfc_message_id}>"],
            textBody: "Hi Anna, answers below.\n\nOn Mon, 14 Dec 2026, Sales <sales@example.com> wrote:\n"
                . "> How many seats?\nTwelve.\n> From when?\nFrom March.",
        ));
        $this->replies()->process($this->mailbox, $this->reply(
            ['in-reply-to' => "<{$tm->rfc_message_id}>", 'message-id' => '<r2@client.test>'],
            htmlBody: '<p>Hi Anna, answers below.</p><div class="gmail_quote">On Mon, 14 Dec 2026, Sales wrote:'
                . '<blockquote>How many seats?</blockquote><p>Twelve.</p></div>',
        ));

        [$plain, $html] = $this->inbound()->orderBy('id')->get()->all();
        $this->assertSame('Hi Anna, answers below.', $plain->body);
        $this->assertStringContainsString("> How many seats?\nTwelve.\n> From when?\nFrom March.", $plain->body_full);
        $this->assertStringStartsWith('Hi Anna, answers below.', $plain->body_full);
        $this->assertSame('Hi Anna, answers below.', $html->body);
        $this->assertStringContainsString('Twelve.', $html->body_full);
        $this->assertStringNotContainsString('<p>', $html->body_full);

        // Next to the mail sent from here, which never has one
        $mails = app(DirectMailService::class)->threadsFor($this->subscriber)[0]['messages'];
        $this->assertSame([false, true, true], array_column($mails, 'has_full_body'));
        $this->assertSame([null, $plain->body_full, $html->body_full], array_column($mails, 'body_full'));
    }

    public function test_a_reply_above_the_quoted_original_keeps_the_whole_text_too(): void
    {
        $tm = $this->deliveredMail('Offer');

        $this->replies()->process($this->mailbox, $this->reply(
            ['in-reply-to' => "<{$tm->rfc_message_id}>"],
            textBody: 'Yes, please.' . self::QUOTED,
        ));

        $in = $this->inbound()->sole();
        $this->assertSame('Yes, please.', $in->body);
        $this->assertSame('Yes, please.' . self::QUOTED, $in->body_full);
    }

    public function test_a_reply_with_nothing_cut_off_has_no_full_body(): void
    {
        $tm = $this->deliveredMail('Offer');
        $bodies = [
            ['textBody' => 'Yes, please.'],
            // Only the spacing differs from the stored text
            ['textBody' => "Hello,  \n\n\n\n  yes, please.\n"],
            ['htmlBody' => "<div>Hello,</div>\n<div> yes, please.</div>"],
            ['textBody' => str_repeat("word  \n", 12000)],
            // Written under the quote: the body is the whole text already
            ['textBody' => trim(self::QUOTED) . "\n\nYes, please."],
        ];

        foreach ($bodies as $i => $body) {
            $this->replies()->process($this->mailbox, $this->reply(
                ['in-reply-to' => "<{$tm->rfc_message_id}>", 'message-id' => "<n{$i}@client.test>"],
                ...$body,
            ));
        }

        $this->assertSame(array_fill(0, 5, null), $this->inbound()->pluck('body_full')->all());
        $mails = app(DirectMailService::class)->threadsFor($this->subscriber)[0]['messages'];
        $this->assertSame(array_fill(0, 6, false), array_column($mails, 'has_full_body'));
    }

    public function test_the_full_body_is_capped(): void
    {
        $tm = $this->deliveredMail('Offer');

        $this->replies()->process($this->mailbox, $this->reply(
            ['in-reply-to' => "<{$tm->rfc_message_id}>"],
            textBody: 'Yes, please.' . self::QUOTED . str_repeat('a', 60000),
        ));

        $this->assertSame(50000, mb_strlen($this->inbound()->sole()->body_full));
    }

    public function test_a_reply_without_any_text_is_stored_with_an_empty_body(): void
    {
        $tm = $this->deliveredMail('Offer');

        $this->replies()->process($this->mailbox, $this->reply(['in-reply-to' => "<{$tm->rfc_message_id}>"], textBody: ''));

        $this->assertSame('', $this->inbound()->sole()->body);
    }

    public function test_raw_bytes_in_in_reply_to_are_stored_as_valid_utf8(): void
    {
        $this->deliveredMail('Offer');

        $reply = $this->reply(['in-reply-to' => "<bad\xFF@client.test>"]);
        // The matcher's query reads these too, not only the stored column
        $this->assertTrue(mb_check_encoding($reply->referencedIds('in-reply-to')[0], 'UTF-8'));

        $this->replies()->process($this->mailbox, $reply);

        $stored = $this->inbound()->sole()->in_reply_to;
        $this->assertTrue(mb_check_encoding($stored, 'UTF-8'));
        $this->assertStringEndsWith('@client.test', $stored);
    }

    public function test_raw_bytes_in_the_message_id_are_stored_as_valid_utf8(): void
    {
        $tm = $this->deliveredMail('Offer');

        $this->replies()->process($this->mailbox, $this->reply([
            'in-reply-to' => "<{$tm->rfc_message_id}>",
            'message-id' => "<bad\xFF@client.test>",
        ]));

        $stored = $this->inbound()->sole()->rfc_message_id;
        $this->assertTrue(mb_check_encoding($stored, 'UTF-8'));
        $this->assertStringEndsWith('@client.test', $stored);
        // The history keeps the same id: it is what a second scan is compared with
        $this->assertSame($stored, CrmActivity::where('type', 'email_reply')->sole()->metadata['message_id']);
    }

    public function test_another_person_naming_our_message_id_does_not_join_the_thread(): void
    {
        $tm = $this->deliveredMail('Offer');
        $piotr = $this->subscriber($this->user, 'piotr@client.test');

        $contact = $this->replies()->process($this->mailbox, $this->reply(
            ['in-reply-to' => "<{$tm->rfc_message_id}>"],
            from: $piotr->email,
        ));

        $this->assertSame($piotr->id, $contact->subscriber_id);
        $this->assertSame(0, $this->inbound()->count());
    }

    public function test_a_thread_keeps_the_crm_contact_it_already_has(): void
    {
        $tm = $this->deliveredMail('Offer');
        $first = CrmContact::createFromSubscriber($this->subscriber($this->user, 'piotr@client.test'));
        $tm->thread->update(['crm_contact_id' => $first->id]);

        $contact = $this->replies()->process($this->mailbox, $this->reply(['in-reply-to' => "<{$tm->rfc_message_id}>"]));

        $this->assertNotSame($first->id, $contact->id);
        $this->assertSame($first->id, $tm->thread->fresh()->crm_contact_id);
    }

    public function test_zero_match_days_turns_the_recent_thread_fallback_off(): void
    {
        // Same second as the send: a zero-day window would still match it
        $this->freezeSecond();
        config(['netsendo.direct_mail.reply_match_days' => 0]);
        $this->deliveredMail('Offer');

        $this->replies()->process($this->mailbox, $this->reply(['in-reply-to' => '<rewritten@amazonses.com>']));

        $this->assertSame(0, $this->inbound()->count());
    }

    public function test_the_excerpt_is_unchanged(): void
    {
        // Both expected strings were produced by excerpt() before replyText() existed
        $long = "Hello,\r\n\r\n\r\n\r\n" . str_repeat('I would like to know more about the offer. ', 10)
            . "\r\n\r\nOn Mon, 14 Dec 2026, Sales <sales@example.com> wrote:\r\n> Hello";
        $short = "Yes\u{00A0}please, call me.  \r\n> old line\r\nAnna\r\n-- \r\nAnna Kowalska";

        $this->assertSame(
            "Hello,\n\n" . str_repeat('I would like to know more about the offer. ', 6) . 'I would like to know more about…',
            $this->reply([], textBody: $long)->excerpt(),
        );
        $this->assertSame("Yes please, call me.\nAnna", $this->reply([], textBody: $short)->excerpt());
    }

    private function replies(): ReplyProcessingService
    {
        return app(ReplyProcessingService::class);
    }

    private function reply(
        array $headers,
        string $textBody = 'Yes, please.',
        string $htmlBody = '',
        ?string $from = null,
    ): InboundEmail {
        return new InboundEmail(
            fromEmail: $from ?? $this->subscriber->email,
            subject: 'Re: Offer',
            headers: $headers + ['message-id' => '<r1@client.test>'],
            textBody: $htmlBody === '' ? $textBody : '',
            htmlBody: $htmlBody,
        );
    }

    private function inbound()
    {
        return DirectThreadMessage::where('direction', DirectThreadMessage::DIRECTION_INBOUND);
    }

    private function mailbox(User $user, string $from, bool $default = false): Mailbox
    {
        return Mailbox::create([
            'user_id' => $user->id,
            'name' => $from,
            'provider' => 'smtp',
            'from_email' => $from,
            'from_name' => 'Firma',
            'is_default' => $default,
            'is_active' => true,
            'allowed_types' => ['broadcast', 'autoresponder', 'system'],
            'credentials' => ['host' => 'localhost', 'port' => 1025],
        ]);
    }

    private function subscriber(User $user, string $email): Subscriber
    {
        $subscriber = Subscriber::factory()->create(['user_id' => $user->id, 'email' => $email]);
        $list = ContactList::factory()->create(['user_id' => $user->id]);
        $subscriber->contactLists()->attach($list->id, ['status' => 'active']);

        return $subscriber;
    }

    /**
     * A thread whose first mail has left: queued by the service, then delivered
     * by the send job as the queue worker would.
     */
    private function deliveredMail(string $subject): DirectThreadMessage
    {
        $tm = app(DirectMailService::class)->send($this->subscriber, $subject, 'Hello');
        $entry = $tm->message->queueEntries()->firstOrFail();

        (new SendEmailJob($tm->message->fresh(), $this->subscriber->fresh(), null, $entry->id))
            ->handle(app(MailProviderService::class), app(PlaceholderService::class));

        $tm = $tm->fresh();
        $this->assertSame(DirectThreadMessage::STATUS_SENT, $tm->status);

        return $tm;
    }
}

<?php

namespace Tests\Feature;

use App\Models\CrmContact;
use App\Models\DirectThread;
use App\Models\DirectThreadMessage;
use App\Models\ErasureRequest;
use App\Models\Message;
use App\Models\MessageAttachment;
use App\Models\MessageQueueEntry;
use App\Models\Subscriber;
use App\Models\User;
use App\Services\Erasure\ErasureScope;
use App\Services\ErasureRequestService;
use App\Services\SubscriberErasureService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Erasing a person removes the one-to-one mail exchanged with them, and leaves the
 * conversations of other people and other accounts alone.
 */
class ErasureScopeDirectMailTest extends TestCase
{
    use RefreshDatabase;

    private const EMAIL = 'anna@example.com';

    private User $other;

    private Subscriber $theirs;

    private User $owner;

    private User $member;

    private Subscriber $owners;

    private Subscriber $members;

    private Subscriber $jan;

    protected function setUp(): void
    {
        parent::setUp();

        $this->other = User::factory()->create();
        $this->theirs = $this->person($this->other, self::EMAIL);

        $this->owner = User::factory()->create();
        $this->member = User::factory()->create(['admin_user_id' => $this->owner->id]);
        $this->owners = $this->person($this->owner, self::EMAIL);
        $this->members = $this->person($this->member, self::EMAIL);
        $this->jan = $this->person($this->owner, 'jan@example.com');
    }

    private function person(User $user, string $email): Subscriber
    {
        return Subscriber::factory()->create(['user_id' => $user->id, 'email' => $email]);
    }

    /** @return array<string, int> */
    private function erase(): array
    {
        return app(SubscriberErasureService::class)->eraseAddress($this->owner->id, self::EMAIL)['removed'];
    }

    private function thread(User $user, Subscriber $subscriber, ?CrmContact $contact = null): DirectThread
    {
        return DirectThread::create([
            'user_id' => $user->id,
            'subscriber_id' => $subscriber->id,
            'crm_contact_id' => $contact?->id,
            'subject' => 'Offer',
        ]);
    }

    /** A mail of the thread as DirectMailService stores it; no status, no queue entry. */
    private function sent(DirectThread $thread, ?string $entryStatus = MessageQueueEntry::STATUS_SENT): DirectThreadMessage
    {
        $message = Message::factory()->create(['user_id' => $thread->user_id, 'is_individual' => true]);

        if ($entryStatus) {
            $message->queueEntries()->create(['subscriber_id' => $thread->subscriber_id, 'status' => $entryStatus]);
        }

        return $thread->messages()->create([
            'direction' => DirectThreadMessage::DIRECTION_OUTBOUND,
            'status' => $entryStatus === MessageQueueEntry::STATUS_QUEUED
                ? DirectThreadMessage::STATUS_QUEUED
                : DirectThreadMessage::STATUS_SENT,
            'message_id' => $message->id,
        ]);
    }

    private function reply(DirectThread $thread): DirectThreadMessage
    {
        return $thread->messages()->create([
            'direction' => DirectThreadMessage::DIRECTION_INBOUND,
            'status' => DirectThreadMessage::STATUS_RECEIVED,
            'rfc_message_id' => Str::random(20) . '@example.com',
            'body' => 'Yes, please',
        ]);
    }

    /** @return array<int, object> the thread, its mails and their `messages` rows */
    private function conversation(User $user, Subscriber $subscriber): array
    {
        $thread = $this->thread($user, $subscriber);
        $sent = $this->sent($thread);

        return [$thread, $sent, $sent->message, $this->reply($thread)];
    }

    private function assertStored(object ...$rows): void
    {
        foreach ($rows as $row) {
            $this->assertDatabaseHas($row->getTable(), ['id' => $row->getKey()]);
        }
    }

    private function assertGone(object ...$rows): void
    {
        foreach ($rows as $row) {
            $this->assertDatabaseMissing($row->getTable(), ['id' => $row->getKey()]);
        }
    }

    public function test_the_conversation_goes_with_the_person(): void
    {
        $thread = $this->thread($this->owner, $this->owners);
        $sent = $this->sent($thread);
        $waiting = $this->sent($thread, MessageQueueEntry::STATUS_QUEUED);
        $reply = $this->reply($thread);
        $rows = [$thread, $sent, $sent->message, $waiting, $waiting->message, $reply];

        $removed = $this->erase();

        // 2 sent mails, 1 reply
        $this->assertSame(3, $removed['messages']);
        // For good: a soft-deleted `messages` row would fail this too
        $this->assertGone(...$rows);
    }

    public function test_a_conversation_opened_from_the_crm_goes(): void
    {
        $contact = CrmContact::createFromSubscriber($this->members, ['user_id' => $this->owner->id]);
        $this->assertSame($this->owner->id, $contact->user_id);
        $thread = $this->thread($this->owner, $this->members, $contact);
        $sent = $this->sent($thread);
        $rows = [$thread, $sent, $sent->message, $this->reply($thread)];

        $removed = $this->erase();

        $this->assertSame(2, $removed['messages']);
        $this->assertGone(...$rows);
    }

    public function test_a_sent_mail_known_only_to_the_thread_goes_too(): void
    {
        $owners = $this->sent($this->thread($this->owner, $this->owners), null);
        // The owner's conversation on the member's row: deleting that subscriber purges no thread
        $members = $this->sent($this->thread($this->owner, $this->members), null);
        $attachment = MessageAttachment::create([
            'message_id' => $members->message_id,
            'user_id' => $this->owner->id,
            'original_name' => 'offer.pdf',
            'stored_path' => 'attachments/offer.pdf',
            'size' => 3,
        ]);
        $messages = [$owners->message, $members->message];

        $leftovers = ErasureScope::forPerson($this->owner->id, self::EMAIL)->leftovers();
        $removed = $this->erase();

        $this->assertEqualsCanonicalizing([$owners->message_id, $members->message_id], $leftovers['message_ids']);
        $this->assertContains(['disk' => 'local', 'path' => $attachment->stored_path], $leftovers['files']);
        $this->assertSame(2, $removed['messages']);
        $this->assertGone(...$messages);
    }

    public function test_the_subscribers_are_deleted_through_the_model(): void
    {
        $seen = [];
        Subscriber::deleting(function (Subscriber $subscriber) use (&$seen) {
            $seen[] = $subscriber->id;
        });

        $this->erase();

        $this->assertEqualsCanonicalizing([$this->owners->id, $this->members->id], $seen);
    }

    public function test_conversations_of_other_people_stay(): void
    {
        $theirRows = $this->conversation($this->other, $this->theirs);
        $jans = $this->conversation($this->owner, $this->jan);

        $removed = $this->erase();

        $this->assertSame(0, $removed['messages']);
        $this->assertStored(...$theirRows, ...$jans);
    }

    public function test_the_preview_counts_what_the_erasure_removes(): void
    {
        $this->conversation($this->owner, $this->owners);
        $request = ErasureRequest::create([
            'user_id' => $this->owner->id,
            'email' => self::EMAIL,
            'source' => ErasureRequest::SOURCE_MANUAL,
            'status' => ErasureRequest::STATUS_OPEN,
            'requested_at' => now(),
        ]);

        $counted = app(ErasureRequestService::class)->preview($request)['counts'];

        $this->assertSame(2, $counted['messages']);
        $this->assertSame($counted, $this->erase());
    }
}

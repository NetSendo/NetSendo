<?php

namespace App\Services\Mail;

use App\Events\CrmContactReplied;
use App\Models\CrmContact;
use App\Models\DirectThreadMessage;
use App\Models\Mailbox;
use App\Models\Subscriber;
use App\Services\Mail\DirectMail\InboundThreadMatcher;
use Illuminate\Support\Facades\Log;

/**
 * Records replies read from a mailbox's reply inbox as CRM contact replies.
 */
class ReplyProcessingService
{
    public function __construct(private readonly InboundThreadMatcher $threads)
    {
    }

    /**
     * The mailbox owner's subscriber who sent this email as a reply, or null when
     * it is not one. Needs only the email's headers.
     */
    public function findReplyingSubscriber(Mailbox $mailbox, InboundEmail $email): ?Subscriber
    {
        if ($email->fromEmail === '' || !$email->isReply() || $email->isAutomatic()) {
            return null;
        }

        // A message the mailbox account sent itself
        if (in_array($email->fromEmail, $this->ownAddresses($mailbox), true)) {
            return null;
        }

        return Subscriber::where('user_id', $mailbox->user_id)
            ->where('email', $email->fromEmail)
            ->first();
    }

    /**
     * Record the email as a reply from the subscriber's CRM contact, adding the
     * subscriber to the CRM first when needed.
     *
     * @return CrmContact|null the contact, or null when the email is not recorded
     */
    public function process(Mailbox $mailbox, InboundEmail $email): ?CrmContact
    {
        $subscriber = $this->findReplyingSubscriber($mailbox, $email);
        if (!$subscriber) {
            return null;
        }

        $contact = CrmContact::withTrashed()->where('subscriber_id', $subscriber->id)->first();

        // Removed from the CRM on purpose: a reply does not bring the contact back
        if ($contact?->trashed()) {
            Log::debug("Reply mailbox {$mailbox->id}: reply from a deleted CRM contact skipped", [
                'contact_id' => $contact->id,
            ]);
            return null;
        }

        $messageId = $email->messageId();

        // Already recorded, e.g. read again after the folder was recreated or from a second mailbox
        if ($contact && $contact->activities()
            ->where('type', 'email_reply')
            ->where('metadata->message_id', $messageId)
            ->exists()) {
            return null;
        }

        $contact ??= CrmContact::createFromSubscriber($subscriber, ['source' => 'email_reply']);
        $threadMessage = $this->storeInThread($mailbox, $email, $subscriber, $contact);
        $excerpt = $email->excerpt();

        event(new CrmContactReplied(
            contact: $contact,
            subscriber: $subscriber,
            channel: 'email',
            messageId: $messageId,
            subject: $email->subject !== '' ? $email->subject : null,
            excerpt: $excerpt !== '' ? $excerpt : null,
            directThreadMessageId: $threadMessage?->id,
        ));

        Log::info("Reply mailbox {$mailbox->id}: reply recorded", [
            'contact_id' => $contact->id,
            'subscriber_id' => $subscriber->id,
        ]);

        return $contact;
    }

    /**
     * Keep the whole reply in the one-to-one thread it answers. Automatic
     * replies never get here: findReplyingSubscriber() turns them away.
     *
     * @return DirectThreadMessage|null null when the email answers no thread
     */
    private function storeInThread(
        Mailbox $mailbox,
        InboundEmail $email,
        Subscriber $subscriber,
        CrmContact $contact,
    ): ?DirectThreadMessage {
        $thread = $this->threads->match($subscriber, $email);

        if (!$thread) {
            return null;
        }

        $inReplyTo = $email->referencedIds('in-reply-to')[0] ?? null;
        $fullText = $email->fullText();
        $body = $email->replyText();
        // Nothing above the quote: the answer is below it, and no other copy is kept
        $body = $body !== '' ? $body : $fullText;

        // Cut to the column sizes: the sender's mail client chooses these
        $threadMessage = $thread->messages()->firstOrCreate(
            [
                'direction' => DirectThreadMessage::DIRECTION_INBOUND,
                'rfc_message_id' => mb_substr($email->messageId(), 0, 255),
            ],
            [
                'status' => DirectThreadMessage::STATUS_RECEIVED,
                'mailbox_id' => $mailbox->id,
                'in_reply_to' => $inReplyTo === null ? null : mb_substr($inReplyTo, 0, 255),
                'subject' => mb_substr($email->subject, 0, 255),
                'body' => $body,
                'body_full' => $this->saysNoMoreThan($fullText, $body) ? null : $fullText,
            ],
        );

        $thread->update([
            'last_inbound_at' => now(),
            'crm_contact_id' => $thread->crm_contact_id ?? $contact->id,
        ]);

        return $threadMessage;
    }

    /**
     * Whether the text holds nothing beyond the body. Spacing does not count:
     * the body has its lines trimmed, so the length cap may also fall elsewhere.
     */
    private function saysNoMoreThan(string $fullText, string $body): bool
    {
        $words = fn (string $text): string => preg_replace('/\s+/', '', $text);

        return str_starts_with($words($body), $words($fullText));
    }

    /**
     * @return list<string>
     */
    private function ownAddresses(Mailbox $mailbox): array
    {
        return array_values(array_map('strtolower', array_filter([
            $mailbox->from_email,
            $mailbox->reply_to,
            $mailbox->getDecryptedReplyCredentials()['username'] ?? null,
        ])));
    }
}

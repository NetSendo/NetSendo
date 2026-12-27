<?php

namespace App\Services\Mail\DirectMail;

use App\Jobs\SendEmailJob;
use App\Models\CrmContact;
use App\Models\DirectThread;
use App\Models\DirectThreadMessage;
use App\Models\Mailbox;
use App\Models\Message;
use App\Models\MessageQueueEntry;
use App\Models\Subscriber;
use App\Services\Mail\InboundEmail;
use App\Services\Mail\MailProviderService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * One-to-one mail in a thread, sent on the individual message path: a Message
 * with one queue entry, delivered by SendEmailJob.
 */
final class DirectMailService
{
    private const MAX_REFERENCES = 20;

    public function __construct(
        private readonly RecipientPolicy $policy,
        private readonly MailProviderService $providers,
    ) {
    }

    /**
     * Queue a mail to one person and dispatch it at once.
     *
     * @throws DirectMailRefused
     */
    public function send(
        Subscriber $recipient,
        string $subject,
        string $bodyText,
        ?DirectThread $thread = null,
        ?Mailbox $mailbox = null,
        ?int $sentById = null,
        ?CrmContact $contact = null,
        bool $warningsConfirmed = false,
        string $mode = RecipientPolicy::MODE_MANUAL,
    ): DirectThreadMessage {
        if ($contact && ((int) $contact->user_id !== (int) $recipient->user_id
            || (int) $contact->subscriber_id !== (int) $recipient->id)
        ) {
            throw new \InvalidArgumentException("CRM contact {$contact->id} is not the recipient {$recipient->id}");
        }

        $check = $this->policy->check($recipient, $mode);

        if ($check->blocked) {
            throw new DirectMailRefused(DirectMailRefused::RECIPIENT_BLOCKED, $check);
        }

        if ($check->warnings !== [] && !$warningsConfirmed) {
            throw new DirectMailRefused(DirectMailRefused::WARNINGS_NOT_CONFIRMED, $check);
        }

        if ($thread && ((int) $thread->user_id !== (int) $recipient->user_id
            || (int) $thread->subscriber_id !== (int) $recipient->id)
        ) {
            throw new DirectMailRefused(DirectMailRefused::THREAD_MISMATCH);
        }

        $mailbox = $this->sendingMailbox($recipient, $thread, $mailbox);
        $subject = mb_substr($thread ? 'Re: ' . $thread->subject : $subject, 0, 255);
        $rfcMessageId = Str::uuid() . '@' . $this->asciiDomain($mailbox->from_email);
        [$headers, $inReplyTo] = $this->threadingHeaders($thread, $rfcMessageId);

        [$threadMessage, $message, $entry] = DB::transaction(function () use (
            $recipient, $subject, $bodyText, $thread, $mailbox, $sentById, $contact, $mode, $rfcMessageId, $headers, $inReplyTo
        ) {
            $thread ??= DirectThread::create([
                'user_id' => $recipient->user_id,
                'subscriber_id' => $recipient->id,
                'crm_contact_id' => $contact?->id,
                'subject' => DirectThread::baseSubject($subject),
            ]);

            if ($contact && !$thread->crm_contact_id) {
                $thread->update(['crm_contact_id' => $contact->id]);
            }

            $message = Message::create([
                'user_id' => $recipient->user_id,
                'type' => 'broadcast',
                'is_individual' => true,
                'channel' => 'email',
                'mailbox_id' => $mailbox->id,
                'subject' => $subject,
                'content' => nl2br(e($bodyText)),
                'plain_text' => $bodyText,
                'tracking_enabled' => false,
                'custom_headers' => $headers,
                'status' => 'scheduled',
                'scheduled_at' => now(),
                'planned_recipients_count' => 1,
            ]);

            // 'queued', not 'planned': the CRON releases planned entries and drops
            // every recipient who is not active, whom a human may still write to
            $entry = $message->queueEntries()->create([
                'subscriber_id' => $recipient->id,
                'status' => MessageQueueEntry::STATUS_QUEUED,
                'planned_at' => now(),
                'queued_at' => now(),
            ]);

            $threadMessage = $thread->messages()->create([
                'direction' => DirectThreadMessage::DIRECTION_OUTBOUND,
                'send_mode' => $mode,
                'status' => DirectThreadMessage::STATUS_QUEUED,
                'mailbox_id' => $mailbox->id,
                'message_id' => $message->id,
                'created_by_id' => $sentById,
                'rfc_message_id' => $rfcMessageId,
                'in_reply_to' => $inReplyTo,
                'subject' => $subject,
            ]);

            return [$threadMessage, $message, $entry];
        });

        SendEmailJob::dispatch($message, $recipient, null, $entry->id);

        return $threadMessage;
    }

    /**
     * Ask again at the moment of delivery: a block may have appeared since the
     * mail was queued. Warnings were confirmed then and do not stop it.
     *
     * @return string|null null to send, else the code of the block
     */
    public function beforeDelivery(Message $message, Subscriber $recipient): ?string
    {
        $threadMessage = $message->directThreadMessage()->first();

        if (!$threadMessage) {
            return null;
        }

        $check = $this->policy->check($recipient, $threadMessage->send_mode);

        if (!$check->blocked) {
            return null;
        }

        $threadMessage->update([
            'status' => DirectThreadMessage::STATUS_BLOCKED,
            'error' => $check->reason,
        ]);

        return $check->reason;
    }

    public function recordSent(Message $message): void
    {
        $threadMessage = $message->directThreadMessage()->first();

        if (!$threadMessage) {
            return;
        }

        $threadMessage->update([
            'status' => DirectThreadMessage::STATUS_SENT,
            'error' => null,
            'sent_at' => now(),
        ]);

        $thread = $threadMessage->thread;
        $thread->update(['last_outbound_at' => now()]);

        // The history line is secondary: the mail has left whether it is written or not
        try {
            $thread->contact?->logActivity(
                'email',
                __('crm.activities.log.email_sent', ['subject' => $threadMessage->subject], $message->user?->locale),
                [
                    'direct_thread_id' => $thread->id,
                    'direct_thread_message_id' => $threadMessage->id,
                    'message_id' => $message->id,
                    'mailbox_id' => $threadMessage->mailbox_id,
                    'subject' => $threadMessage->subject,
                ],
                $threadMessage->created_by_id,
            );
        } catch (\Throwable $e) {
            Log::error('DirectMailService: CRM activity not written for a sent mail', [
                'direct_thread_message_id' => $threadMessage->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * A mail that already left stays sent, whatever is reported afterwards.
     */
    public function recordFailed(Message $message, string $error): void
    {
        $message->directThreadMessage()
            ->where('status', '!=', DirectThreadMessage::STATUS_SENT)
            ->first()
            ?->update([
                'status' => DirectThreadMessage::STATUS_FAILED,
                'error' => mb_substr($error, 0, 500),
            ]);
    }

    /**
     * Whether this message already left: a delayed job and its re-dispatched
     * copy must not both deliver it.
     */
    public function alreadySent(Message $message): bool
    {
        return $message->directThreadMessage()
            ->where('status', DirectThreadMessage::STATUS_SENT)
            ->exists();
    }

    /**
     * Dispatch again the thread mails whose job was lost: still queued past the
     * age at which the CRON recovers campaign entries.
     *
     * @return int mails re-dispatched
     */
    public function redispatchStuck(): int
    {
        $minutes = (int) config('netsendo.email.stuck_queued_minutes', 30);

        if ($minutes <= 0) {
            return 0;
        }

        $cutoff = now()->subMinutes($minutes);

        $entries = MessageQueueEntry::where('status', MessageQueueEntry::STATUS_QUEUED)
            ->whereNull('sent_at')
            ->where(function ($query) use ($cutoff) {
                $query->where('queued_at', '<', $cutoff)
                    ->orWhere(function ($query) use ($cutoff) {
                        $query->whereNull('queued_at')->where('updated_at', '<', $cutoff);
                    });
            })
            ->whereHas('message.directThreadMessage', function ($query) {
                $query->where('direction', DirectThreadMessage::DIRECTION_OUTBOUND)
                    ->where('status', DirectThreadMessage::STATUS_QUEUED);
            })
            ->with('message')
            ->get();

        $count = 0;

        foreach ($entries as $entry) {
            // Deleted people too: beforeDelivery() is what turns them away
            $recipient = Subscriber::withTrashed()->find($entry->subscriber_id);

            if (!$recipient) {
                continue;
            }

            $entry->update(['queued_at' => now()]);
            SendEmailJob::dispatch($entry->message, $recipient, null, $entry->id);
            $count++;
        }

        if ($count > 0) {
            Log::warning('DirectMailService: Re-dispatched stuck queued mails', [
                'count' => $count,
                'stuck_longer_than_minutes' => $minutes,
            ]);
        }

        return $count;
    }

    /**
     * The person's conversations, the one with the newest mail first, each
     * with its mails in the order they happened.
     *
     * @return list<array{id: int, subject: string, last_message_at: string, messages: list<array<string, mixed>>}>
     */
    public function threadsFor(Subscriber $subscriber, int $limit = 30): array
    {
        // The latest of the three dates, in SQL both databases understand
        $lastMessageAt = 'CASE WHEN COALESCE(last_inbound_at, created_at) > COALESCE(last_outbound_at, created_at)'
            . ' THEN COALESCE(last_inbound_at, created_at) ELSE COALESCE(last_outbound_at, created_at) END';

        return DirectThread::where('user_id', $subscriber->user_id)
            ->where('subscriber_id', $subscriber->id)
            ->with(['messages.message', 'messages.mailbox', 'messages.author'])
            ->orderByRaw("{$lastMessageAt} DESC")
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->map(fn (DirectThread $thread) => [
                'id' => $thread->id,
                'subject' => $thread->subject,
                'last_message_at' => collect([$thread->last_outbound_at, $thread->last_inbound_at, $thread->created_at])
                    ->filter()
                    ->max()
                    ->toIso8601String(),
                'messages' => $thread->messages
                    ->sortBy(fn (DirectThreadMessage $mail) => [($mail->sent_at ?? $mail->created_at)->getTimestamp(), $mail->id])
                    ->map(fn (DirectThreadMessage $mail) => $this->presentThreadMessage($mail))
                    ->values()
                    ->all(),
            ])
            ->all();
    }

    private function presentThreadMessage(DirectThreadMessage $mail): array
    {
        $outbound = $mail->direction === DirectThreadMessage::DIRECTION_OUTBOUND;

        return [
            'id' => $mail->id,
            'direction' => $mail->direction,
            'subject' => $mail->subject,
            'body' => $outbound ? $mail->message?->plain_text : $mail->body,
            'status' => $mail->status,
            'error' => $mail->error,
            'at' => ($mail->sent_at ?? $mail->created_at)->toIso8601String(),
            'mailbox' => $mail->mailbox?->only(['id', 'name', 'from_email']),
            'author' => $outbound ? $mail->author?->name : null,
            // The whole reply, when the body is only a part of it
            'has_full_body' => $mail->body_full !== null,
            'body_full' => $mail->body_full,
        ];
    }

    /**
     * The mailbox asked for, or else the one the customer last wrote to, or
     * else the account's best individual mailbox.
     *
     * @throws DirectMailRefused
     */
    private function sendingMailbox(Subscriber $recipient, ?DirectThread $thread, ?Mailbox $requested): Mailbox
    {
        $usable = fn (?Mailbox $mailbox) => $mailbox
            && (int) $mailbox->user_id === (int) $recipient->user_id
            && $mailbox->is_active
            && $mailbox->canSendIndividual();

        if ($requested) {
            return $usable($requested)
                ? $requested
                : throw new DirectMailRefused(DirectMailRefused::MAILBOX_NOT_ALLOWED);
        }

        $writtenTo = $thread?->messages()
            ->where('direction', DirectThreadMessage::DIRECTION_INBOUND)
            ->latest()
            ->latest('id')
            ->first()
            ?->mailbox;

        if ($usable($writtenTo)) {
            return $writtenTo;
        }

        return $this->providers->getBestIndividualMailbox((int) $recipient->user_id)
            ?? throw new DirectMailRefused(DirectMailRefused::NO_MAILBOX);
    }

    /**
     * The domain as it travels in a header: an IDN one in punycode, or the
     * other side's In-Reply-To would not match what we stored.
     */
    private function asciiDomain(string $email): string
    {
        $domain = Str::afterLast($email, '@');

        $ascii = function_exists('idn_to_ascii')
            ? idn_to_ascii($domain, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46)
            : false;

        return $ascii ?: $domain;
    }

    /**
     * @return array{0: array<string, string>, 1: ?string} the headers and the id answered to
     */
    private function threadingHeaders(?DirectThread $thread, string $rfcMessageId): array
    {
        $headers = ['Message-ID' => "<{$rfcMessageId}>"];

        $previous = $thread
            ? $thread->messages()->whereNotNull('rfc_message_id')
                // Never delivered: the other side cannot know these
                ->whereNotIn('status', [DirectThreadMessage::STATUS_FAILED, DirectThreadMessage::STATUS_BLOCKED])
                ->oldest()->oldest('id')
                ->pluck('rfc_message_id')
                // Made up by InboundEmail::messageId(): the other side never saw it
                ->reject(fn (string $id) => str_starts_with($id, InboundEmail::STAND_IN_ID_PREFIX))
            : collect();

        if ($previous->isEmpty()) {
            return [$headers, null];
        }

        $headers['In-Reply-To'] = '<' . $previous->last() . '>';
        $headers['References'] = $previous->take(-self::MAX_REFERENCES)
            ->map(fn (string $id) => "<{$id}>")
            ->implode(' ');

        return [$headers, $previous->last()];
    }
}

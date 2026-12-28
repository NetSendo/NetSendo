<?php

namespace App\Services\Mail\DirectMail;

use App\Models\DirectThread;
use App\Models\DirectThreadMessage;
use App\Models\Subscriber;
use App\Services\Mail\InboundEmail;
use Illuminate\Database\Eloquent\Builder;

/**
 * Finds the one-to-one thread an incoming email answers.
 */
final class InboundThreadMatcher
{
    /**
     * The sender's thread this email belongs to: the one holding a mail of ours
     * it points at, or else, since some providers rewrite the Message-ID, the
     * one written to most recently within netsendo.direct_mail.reply_match_days.
     */
    public function match(Subscriber $sender, InboundEmail $email): ?DirectThread
    {
        return $this->byMessageId($sender, $email) ?? $this->byRecentMail($sender);
    }

    private function byMessageId(Subscriber $sender, InboundEmail $email): ?DirectThread
    {
        $ids = [...$email->referencedIds('in-reply-to'), ...$email->referencedIds('references')];

        if ($ids === []) {
            return null;
        }

        return $this->threadsOf($sender)
            ->whereHas('messages', fn (Builder $query) => $query
                ->where('direction', DirectThreadMessage::DIRECTION_OUTBOUND)
                ->whereIn('rfc_message_id', $ids))
            ->latest('id')
            ->first();
    }

    private function byRecentMail(Subscriber $sender): ?DirectThread
    {
        $days = (int) config('netsendo.direct_mail.reply_match_days', 30);

        if ($days <= 0) {
            return null;
        }

        return $this->threadsOf($sender)
            ->where('last_outbound_at', '>=', now()->subDays($days))
            ->orderByDesc('last_outbound_at')
            ->orderByDesc('id')
            ->first();
    }

    private function threadsOf(Subscriber $sender): Builder
    {
        return DirectThread::where('user_id', $sender->user_id)
            ->where('subscriber_id', $sender->id);
    }
}

<?php

namespace App\Listeners;

use App\Events\SubscriberSignedUp;
use App\Models\Message;
use App\Models\MessageFieldFilter;
use App\Models\MessageQueueEntry;
use App\Services\Segmentation\SubscriberFieldFilterService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Log;
use Carbon\Carbon;

/**
 * Creates queue entries for autoresponder messages when a subscriber joins a list.
 *
 * This listener ensures that new subscribers are added to the queue for any active
 * autoresponder messages on the list they joined. It checks if the subscriber's
 * expected send date (subscribed_at + day offset) is in the future to avoid
 * adding subscribers whose send time has already passed.
 */
class CreateAutoresponderQueueEntries implements ShouldQueue
{
    /**
     * Handle the event.
     */
    public function handle(SubscriberSignedUp $event): void
    {
        $subscriber = $event->subscriber;
        $list = $event->list;

        if (!$subscriber || !$list) {
            return;
        }

        Log::info('CreateAutoresponderQueueEntries: Processing new subscriber', [
            'subscriber_id' => $subscriber->id,
            'list_id' => $list->id,
            'source' => $event->source,
        ]);

        // Find active autoresponder messages for this list
        $autoresponders = Message::where('type', 'autoresponder')
            ->where('is_active', true)
            ->where('status', 'scheduled')
            ->whereHas('contactLists', function ($query) use ($list) {
                $query->where('contact_lists.id', $list->id);
            })
            ->with(['excludedLists', 'fieldFilters.customField'])
            ->get();

        if ($autoresponders->isEmpty()) {
            Log::info('CreateAutoresponderQueueEntries: No active autoresponders for list', [
                'list_id' => $list->id,
            ]);
            return;
        }

        // Get subscriber's subscribed_at from the pivot
        $pivot = $subscriber->contactLists()
            ->where('contact_lists.id', $list->id)
            ->first()
            ?->pivot;

        $signedUpAt = $event->occurredAt ?? now();

        $subscribedAt = $pivot?->subscribed_at
            ? Carbon::parse($pivot->subscribed_at)
            : $signedUpAt;

        // Anchor for the sequence timeline. Normally the pivot subscribed_at
        // (reset by the signup path), but when the list keeps the original date
        // (resubscription_behavior = keep_date) the pivot date is stale — using
        // it would put every day-offset in the past and dump the whole sequence
        // at once. In that case anchor to the actual (re-)signup moment.
        $anchor = $subscribedAt->gte($signedUpAt->copy()->subHours(6))
            ? $subscribedAt
            : $signedUpAt;

        $created = 0;

        $filterService = app(SubscriberFieldFilterService::class);

        foreach ($autoresponders as $message) {
            // An e-mail needs an address. A contact of an SMS list may have
            // none and still be put on an e-mail list (bulk actions, the API
            // and automations attach by id): no e-mail is planned for it.
            if ($message->channel !== 'sms' && blank($subscriber->email)) {
                Log::info('CreateAutoresponderQueueEntries: Subscriber has no e-mail address', [
                    'subscriber_id' => $subscriber->id,
                    'message_id' => $message->id,
                ]);
                continue;
            }

            // Include-side custom-field conditions: the message only goes to
            // subscribers whose fields match (e.g. city = Oświęcim).
            $includeFilters = $message->getIncludeFieldFilters();
            if ($includeFilters->isNotEmpty() && !$filterService->matchesSubscriber(
                $subscriber->id,
                $includeFilters,
                $message->include_field_filter_match ?? MessageFieldFilter::MATCH_ALL
            )) {
                Log::info('CreateAutoresponderQueueEntries: Subscriber does not match field filters', [
                    'subscriber_id' => $subscriber->id,
                    'message_id' => $message->id,
                ]);
                continue;
            }

            // A saved segment narrows who the message goes to.
            if ($message->segment && !app(\App\Services\Segmentation\SegmentQueryService::class)
                ->matchesSubscriber($message->segment, $subscriber->id)) {
                Log::info('CreateAutoresponderQueueEntries: Subscriber not in the message segment', [
                    'subscriber_id' => $subscriber->id,
                    'message_id' => $message->id,
                    'segment_id' => $message->segment_id,
                ]);
                continue;
            }

            // Check if subscriber is excluded from this message. Exclude-side
            // field filters narrow the exclusion: with them set, only the people
            // on the excluded lists who ALSO match get dropped. Filters without
            // any excluded list apply to the audience itself.
            $excludedListIds = $message->excludedLists->pluck('id')->toArray();
            $excludeFilters = $message->getExcludeFieldFilters();

            if (!empty($excludedListIds) || $excludeFilters->isNotEmpty()) {
                $isExcluded = empty($excludedListIds) || $subscriber->contactLists()
                    ->whereIn('contact_lists.id', $excludedListIds)
                    ->exists();

                if ($isExcluded && $excludeFilters->isNotEmpty()) {
                    $isExcluded = $filterService->matchesSubscriber(
                        $subscriber->id,
                        $excludeFilters,
                        $message->exclude_field_filter_match ?? MessageFieldFilter::MATCH_ALL
                    );
                }

                if ($isExcluded) {
                    Log::info('CreateAutoresponderQueueEntries: Subscriber excluded', [
                        'subscriber_id' => $subscriber->id,
                        'message_id' => $message->id,
                    ]);
                    continue;
                }
            }

            // Expected send datetime (UTC). A message can target several lists
            // and the subscriber may already sit on another of them — the
            // sequence is then counted from that OLDEST membership, so joining
            // a second list never restarts a sequence already received.
            // Stored on the entry so CRON does not have to re-derive it from the
            // pivot (whose date may later change or be intentionally stale).
            $messageAnchor = $message->resolveAnchorMembershipFor($subscriber->id)?->anchor_at;

            $expectedSendDateTime = $message->calculateExpectedSendAt(
                $messageAnchor && $messageAnchor->lt($anchor) ? $messageAnchor : $anchor,
                $subscriber
            );

            // Always add to queue regardless of whether time has passed
            // The cron job will catch up on missed operations (e.g., after container restart)
            // This ensures subscribers are never skipped due to timing issues

            // Check if queue entry already exists
            $existingEntry = $message->queueEntries()
                ->where('subscriber_id', $subscriber->id)
                ->first();

            if ($existingEntry) {
                // Check list's reset_autoresponders_on_resubscription setting
                // Default is true (reset autoresponders on resubscription)
                $shouldReset = $list->reset_autoresponders_on_resubscription ?? true;

                if (!$shouldReset) {
                    // List setting says to keep existing entries
                    Log::info('CreateAutoresponderQueueEntries: Entry exists, skipping (reset disabled)', [
                        'subscriber_id' => $subscriber->id,
                        'message_id' => $message->id,
                        'status' => $existingEntry->status,
                    ]);
                    continue;
                }

                // Reset is enabled - restart this entry for a fresh cycle
                // (unique index on message_id+subscriber_id forbids a second row)
                $oldStatus = $existingEntry->status;
                $existingEntry->update([
                    'status' => MessageQueueEntry::STATUS_PLANNED,
                    'planned_at' => now(),
                    'scheduled_for' => $expectedSendDateTime,
                    'queued_at' => null,
                    'sent_at' => null,
                    'error_message' => null,
                ]);
                Log::info('CreateAutoresponderQueueEntries: Reset existing entry for resubscription', [
                    'subscriber_id' => $subscriber->id,
                    'message_id' => $message->id,
                    'old_status' => $oldStatus,
                    'scheduled_for' => $expectedSendDateTime->format('Y-m-d H:i'),
                ]);
                $created++;
                continue;
            }

            // Create queue entry
            try {
                $message->queueEntries()->create([
                    'subscriber_id' => $subscriber->id,
                    'status' => MessageQueueEntry::STATUS_PLANNED,
                    'planned_at' => now(),
                    'scheduled_for' => $expectedSendDateTime,
                ]);
            } catch (\Illuminate\Database\UniqueConstraintViolationException) {
                // Backfilled concurrently by the CRON sync (issue #30) — without
                // this the queued job failed and was retried for nothing
                Log::info('CreateAutoresponderQueueEntries: Entry created concurrently, skipping', [
                    'subscriber_id' => $subscriber->id,
                    'message_id' => $message->id,
                ]);
                continue;
            }

            Log::info('CreateAutoresponderQueueEntries: Queue entry created', [
                'subscriber_id' => $subscriber->id,
                'message_id' => $message->id,
                'expected_send_datetime' => $expectedSendDateTime->format('Y-m-d H:i'),
            ]);

            $created++;
        }

        Log::info('CreateAutoresponderQueueEntries: Complete', [
            'subscriber_id' => $subscriber->id,
            'list_id' => $list->id,
            'created' => $created,
        ]);
    }

    /**
     * Determine number of seconds before retrying a failed job.
     */
    public function backoff(): array
    {
        return [1, 5, 10];
    }

    /**
     * Handle a job failure.
     */
    public function failed(SubscriberSignedUp $event, \Throwable $exception): void
    {
        Log::error('CreateAutoresponderQueueEntries failed permanently', [
            'subscriber_id' => $event->subscriber?->id,
            'list_id' => $event->list?->id,
            'error' => $exception->getMessage(),
        ]);
    }
}

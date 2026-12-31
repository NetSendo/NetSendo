<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use App\Traits\LogsActivity;
use App\Models\CrmContact;
use App\Services\Segmentation\SubscriberFieldFilterService;

class Message extends Model
{
    use HasFactory, SoftDeletes, LogsActivity;

    /**
     * Attributes to include in activity log
     */
    protected $activityLogAttributes = ['subject', 'status', 'channel'];

    protected $fillable = [
        'user_id',
        'campaign_plan_id',
        'channel', // email, sms
        'mailbox_id',
        'sms_provider_id',
        'template_id',
        'webinar_id',
        'webinar_auto_register',
        'type', // broadcast, autoresponder
        'is_individual', // one recipient through POST /api/v1/email/send or /sms/send; Mailbox::canSendMessage() reads it for e-mail
        'day', // day offset
        'subject',
        'preheader',
        'custom_headers',
        'content',
        'plain_text', // text/plain part; empty = generated from the HTML
        'tracking_enabled', // click/open tracking; null = the mailbox decides
        'status',
        'timezone',
        'send_at',
        'scheduled_at', // For CRON processing
        'time_of_day',
        'send_in_subscriber_timezone',
        // A/B Testing
        'ab_enabled',
        'ab_variant_subject',
        'ab_variant_content',
        'ab_split_percentage',
        // Triggers
        'trigger_type',
        'trigger_config',
        // Custom-field audience filters (rows live in message_field_filters)
        'include_field_filter_match',
        'segment_id',
        'exclude_field_filter_match',
        // Queue status
        'is_active',
        'sent_count',
        'planned_recipients_count',
        'recipients_calculated_at',
        'recipients_snapshot',
    ];

    protected $casts = [
        'send_at' => 'datetime',
        'scheduled_at' => 'datetime',
        'ab_enabled' => 'boolean',
        'ab_split_percentage' => 'integer',
        'trigger_config' => 'array',
        'custom_headers' => 'array',
        'tracking_enabled' => 'boolean',
        'is_active' => 'boolean',
        'send_in_subscriber_timezone' => 'boolean',
        'sent_count' => 'integer',
        'planned_recipients_count' => 'integer',
        'recipients_calculated_at' => 'datetime',
        'recipients_snapshot' => 'boolean',
        'webinar_auto_register' => 'boolean',
        'is_individual' => 'boolean',
    ];

    public function scopeEmail($query)
    {
        return $query->where('channel', 'email');
    }

    public function scopeSms($query)
    {
        return $query->where('channel', 'sms');
    }

    public function scopeForCampaignPlan($query, $planId)
    {
        return $query->where('campaign_plan_id', $planId);
    }

    public function campaignPlan()
    {
        return $this->belongsTo(CampaignPlan::class);
    }

    /**
     * Check if this message is a queue/autoresponder type.
     */
    public function isQueueType(): bool
    {
        return $this->type === 'autoresponder';
    }

    /**
     * Scope for active queue messages.
     */
    public function scopeActiveQueue($query)
    {
        return $query->where('type', 'autoresponder')
            ->where('is_active', true);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function mailbox()
    {
        return $this->belongsTo(Mailbox::class);
    }

    public function smsProvider()
    {
        return $this->belongsTo(SmsProvider::class);
    }

    public function template()
    {
        return $this->belongsTo(Template::class);
    }

    public function webinar()
    {
        return $this->belongsTo(Webinar::class);
    }

    /**
     * The one-to-one thread entry this message carries, if any.
     */
    public function directThreadMessage(): HasOne
    {
        return $this->hasOne(DirectThreadMessage::class);
    }

    /**
     * Messages that are not part of a one-to-one thread.
     */
    public function scopeWithoutDirectMail($query)
    {
        return $query->whereDoesntHave('directThreadMessage');
    }

    /**
     * Messages that are not one-to-one mails. A duplicate keeps the is_individual mark and can
     * go to whole lists, so a message with lists or CRM contacts of its own counts.
     */
    public function scopeCampaigns($query)
    {
        return $query->where(fn ($any) => $any->where('is_individual', false)
            ->orWhereHas('contactLists', fn ($lists) => $lists->withTrashed())
            ->orWhereHas('crmContacts', fn ($contacts) => $contacts->withTrashed()));
    }

    /**
     * Get the tags associated with this message (for campaign tracking).
     */
    public function tags()
    {
        return $this->morphToMany(Tag::class, 'taggable');
    }

    public function contactLists()
    {
        return $this->belongsToMany(ContactList::class, 'contact_list_message');
    }

    /**
     * Lists excluded from receiving this message.
     */
    public function excludedLists()
    {
        return $this->belongsToMany(ContactList::class, 'excluded_contact_list_message');
    }

    /**
     * Custom-field conditions narrowing the audience (mode = include) and the
     * exclusions (mode = exclude).
     */
    /**
     * Saved segment narrowing the list audience (null: the lists as they are).
     */
    public function segment()
    {
        return $this->belongsTo(Segment::class);
    }

    public function fieldFilters()
    {
        return $this->hasMany(MessageFieldFilter::class)->orderBy('sort_order');
    }

    /**
     * Include-side conditions: only subscribers matching these are recipients.
     */
    public function getIncludeFieldFilters(): \Illuminate\Support\Collection
    {
        $this->loadMissing('fieldFilters.customField');

        return $this->fieldFilters->where('mode', MessageFieldFilter::MODE_INCLUDE)->values();
    }

    /**
     * Exclude-side conditions: they narrow *who gets dropped*, not who is kept.
     */
    public function getExcludeFieldFilters(): \Illuminate\Support\Collection
    {
        $this->loadMissing('fieldFilters.customField');

        return $this->fieldFilters->where('mode', MessageFieldFilter::MODE_EXCLUDE)->values();
    }

    /**
     * The list audience of this message: the shared definition (active
     * memberships, globally active subscribers, the include-side conditions
     * and the segment), minus the exclusions, limited to the contacts this
     * channel can address — an e-mail needs an address.
     *
     * Excluded lists alone drop everybody on them. Combined with exclude-side
     * field filters they drop only the people on those lists who also match the
     * filters ("everyone from list X, but only the ones from Kraków"). Filters
     * with no excluded list at all are applied to the audience itself, so they
     * still never reach beyond this message's own lists.
     *
     * A person is excluded by e-mail address; a contact without one (SMS
     * lists) is excluded as that contact.
     */
    protected function listAudienceQuery(array $includedListIds, array $excludedListIds): Builder
    {
        $filters = app(SubscriberFieldFilterService::class);
        $excludeFilters = $this->getExcludeFieldFilters();
        $excludeMatch = $this->exclude_field_filter_match ?? MessageFieldFilter::MATCH_ALL;

        return $filters
            ->audienceQuery(
                $includedListIds,
                $filters->excludedEmails($includedListIds, $excludedListIds, $excludeFilters, $excludeMatch),
                $this->getIncludeFieldFilters(),
                $this->include_field_filter_match ?? MessageFieldFilter::MATCH_ALL,
                $this->segment,
                $filters->excludedContactIds($includedListIds, $excludedListIds, $excludeFilters, $excludeMatch)
            )
            ->addressableBy($this->channel);
    }

    /**
     * CRM contacts selected to receive this message.
     */
    public function crmContacts()
    {
        return $this->belongsToMany(CrmContact::class, 'message_crm_contact');
    }

    /**
     * CRM contacts excluded from receiving this message.
     */
    public function excludedCrmContacts()
    {
        return $this->belongsToMany(CrmContact::class, 'excluded_crm_contact_message');
    }

    /**
     * Get all queue entries for tracking per-subscriber sending status.
     */
    public function queueEntries()
    {
        return $this->hasMany(MessageQueueEntry::class);
    }

    /**
     * Get all attachments for this message.
     */
    public function attachments()
    {
        return $this->hasMany(MessageAttachment::class);
    }

    /**
     * Get all tracked links configuration for this message.
     */
    public function trackedLinks()
    {
        return $this->hasMany(MessageTrackedLink::class);
    }

    /**
     * Get the A/B test for this message.
     */
    public function abTest()
    {
        return $this->hasOne(AbTest::class);
    }

    /**
     * Get all translations for this message.
     */
    public function translations()
    {
        return $this->hasMany(MessageTranslation::class);
    }

    /**
     * Get translation for a specific language.
     * Returns null if no translation exists for the given language.
     */
    public function getTranslationForLanguage(?string $language): ?MessageTranslation
    {
        if (!$language) {
            return null;
        }

        return $this->translations()->where('language', $language)->first();
    }

    /**
     * Resolve the signup moment a sequence should be counted from: the OLDEST
     * active membership among this message's lists.
     *
     * A message can target several lists and a subscriber can sit on more than
     * one of them. They must receive it once, counted from when they first
     * joined any of those lists — otherwise being added to a second list would
     * restart a sequence they already went through.
     *
     * Legacy rows (imported or migrated from older versions) can carry an empty
     * pivot subscribed_at. Those used to be dropped silently — never scheduled,
     * never reported as missed, yet still counted as recipients — so the pivot's
     * created_at is used as a fallback.
     *
     * @param \Illuminate\Support\Collection $lists lists with a loaded pivot
     */
    protected function resolveSignupAnchor($lists): ?\Carbon\Carbon
    {
        return collect($lists)
            ->filter(fn ($list) => ($list->pivot->status ?? null) === 'active')
            ->map(fn ($list) => $list->pivot->subscribed_at ?: $list->pivot->created_at)
            ->filter()
            ->map(fn ($date) => \Carbon\Carbon::parse($date))
            ->sort()
            ->values()
            ->first();
    }

    /**
     * Resolve the anchor membership for a single subscriber straight from the
     * pivot table: the oldest active membership among this message's lists.
     *
     * Returns the pivot row (contact_list_id + date) so callers can both time
     * the send and apply that list's own sending schedule and rate limit.
     */
    public function resolveAnchorMembershipFor(int $subscriberId): ?object
    {
        $listIds = $this->contactLists->pluck('id')->toArray();

        if (empty($listIds)) {
            return null;
        }

        $row = DB::table('contact_list_subscriber')
            ->where('subscriber_id', $subscriberId)
            ->whereIn('contact_list_id', $listIds)
            ->where('status', 'active')
            ->orderByRaw('COALESCE(subscribed_at, created_at) ASC')
            ->first();

        if (!$row) {
            return null;
        }

        $date = $row->subscribed_at ?: $row->created_at;

        return (object) [
            'contact_list_id' => $row->contact_list_id,
            'anchor_at' => $date ? \Carbon\Carbon::parse($date) : null,
        ];
    }

    /**
     * Calculate the expected send datetime (UTC) for this autoresponder message,
     * anchored at the given base time (usually the subscription/re-signup moment).
     *
     * Applies the day offset and, when time_of_day is set, the configured hour —
     * interpreted in the message's effective timezone, or in the subscriber's timezone
     * when send_in_subscriber_timezone is enabled. Single source of truth shared by
     * the signup listener and CRON.
     */
    public function calculateExpectedSendAt(\Carbon\Carbon $base, ?Subscriber $subscriber = null): \Carbon\Carbon
    {
        $expected = $base->copy()->addDays($this->day ?? 0);

        if ($this->time_of_day) {
            $timeParts = explode(':', $this->time_of_day);
            $hour = (int) ($timeParts[0] ?? 0);
            $minute = (int) ($timeParts[1] ?? 0);

            // "Pick a time" is in the message's timezone (Message > List > Group > User Account),
            // or in the subscriber's own when "Send in subscriber's timezone" is ticked
            $targetTimezone = $this->effective_timezone;
            if ($this->send_in_subscriber_timezone && $subscriber) {
                $targetTimezone = $subscriber->getEffectiveTimezone($targetTimezone);
            }

            $expected = $expected->copy()
                ->startOfDay()
                ->shiftTimezone($targetTimezone)
                ->setTime($hour, $minute, 0)
                ->setTimezone('UTC');
        }

        return $expected;
    }

    /**
     * Get aggregated queue statistics.
     *
     * @return array{planned: int, queued: int, sent: int, failed: int, skipped: int, total: int}
     */
    public function getQueueStats(): array
    {
        $messageId = $this->id;
        $stats = $this->queueEntries()
            ->join('subscribers', 'message_queue_entries.subscriber_id', '=', 'subscribers.id')
            ->whereIn('message_queue_entries.id', function ($query) use ($messageId) {
                $query->select('id')
                    ->fromRaw("(
                        SELECT mq.id, s.email,
                               ROW_NUMBER() OVER (
                                   PARTITION BY s.email
                                   ORDER BY
                                       CASE mq.status
                                           WHEN 'sent' THEN 1
                                           WHEN 'failed' THEN 2
                                           WHEN 'queued' THEN 3
                                           WHEN 'planned' THEN 4
                                           WHEN 'skipped' THEN 5
                                           ELSE 6
                                       END,
                                       mq.id DESC
                               ) as rn
                        FROM message_queue_entries mq
                        JOIN subscribers s ON mq.subscriber_id = s.id
                        WHERE mq.message_id = {$messageId}
                          AND NOT (mq.status = 'skipped' AND mq.error_message LIKE '%removed from list%')
                    ) as ranked")
                    ->where('rn', 1);
            })
            // Exclude skipped entries for removed subscribers from stats
            ->where(function ($q) {
                $q->where('message_queue_entries.status', '!=', 'skipped')
                  ->orWhereNull('message_queue_entries.error_message')
                  ->orWhere('message_queue_entries.error_message', 'NOT LIKE', '%removed from list%');
            })
            ->selectRaw('message_queue_entries.status, COUNT(*) as count')
            ->groupBy('message_queue_entries.status')
            ->pluck('count', 'status')
            ->toArray();

        return [
            'planned' => $stats[MessageQueueEntry::STATUS_PLANNED] ?? 0,
            'queued' => $stats[MessageQueueEntry::STATUS_QUEUED] ?? 0,
            'sent' => $stats[MessageQueueEntry::STATUS_SENT] ?? 0,
            'failed' => $stats[MessageQueueEntry::STATUS_FAILED] ?? 0,
            'skipped' => $stats[MessageQueueEntry::STATUS_SKIPPED] ?? 0,
            'total' => array_sum($stats),
        ];
    }

    /**
     * Get detailed queue schedule statistics for autoresponder messages.
     * Shows breakdown by scheduled send date and missed recipients.
     *
     * Logic:
     * - expectedSendDateTime is calculated as: subscribed_at + day offset
     * - If time_of_day is set, the time portion is set to that hour
     * - If time_of_day is not set, the time from subscribed_at is used
     * - A subscriber is "missed" if their expectedSendDateTime < NOW
     * - Schedule categories (today, tomorrow, etc.) show future sends only
     *
     * @return array
     */
    public function getQueueScheduleStats(?int $missedLimit = 100): array
    {
        if (!$this->isQueueType()) {
            return [];
        }

        $now = now();
        $today = $now->copy()->startOfDay();
        $tomorrow = $today->copy()->addDay();
        $dayAfterTomorrow = $today->copy()->addDays(2);
        $weekFromNow = $today->copy()->addDays(7);

        // Get all active subscribers from assigned lists with their subscribed_at dates
        $includedListIds = $this->contactLists->pluck('id')->toArray();
        $excludedListIds = $this->excludedLists->pluck('id')->toArray();

        if (empty($includedListIds)) {
            return [
                'sent' => 0,
                'pending' => 0,
                'today' => 0,
                'tomorrow' => 0,
                'day_after_tomorrow' => 0,
                'days_3_7' => 0,
                'over_7_days' => 0,
                'missed' => 0,
                'missed_subscribers' => [],
                'total_scheduled' => 0,
            ];
        }

        // Same audience as getUniqueRecipients() — one query builds both — so
        // the schedule never promises sends the queue will not make.
        // Get subscribers with their subscribed_at from pivot
        $subscribers = $this->listAudienceQuery($includedListIds, $excludedListIds)
            ->with(['contactLists' => function ($query) use ($includedListIds) {
                $query->whereIn('contact_lists.id', $includedListIds)
                    ->where('contact_list_subscriber.status', 'active');
            }])
            ->get()
            // One person once: by e-mail, or the contact itself when it has none
            ->unique(fn (Subscriber $subscriber) => $subscriber->audienceKey());

        // People who have already been sent the message, by the same key
        $sentEmails = $this->queueEntries()
            ->join('subscribers', 'message_queue_entries.subscriber_id', '=', 'subscribers.id')
            ->where('message_queue_entries.status', MessageQueueEntry::STATUS_SENT)
            ->get(['subscribers.id', 'subscribers.email'])
            ->map(fn ($row) => Subscriber::audienceKeyOf($row->email, $row->id))
            ->unique()
            ->values()
            ->toArray();

        // Emails that have queue entries waiting to be processed (PLANNED or QUEUED)
        // These are NOT missed - they are waiting for CRON to process them.
        // Keep their stored scheduled_for so they can be bucketed by send date.
        // An inactive subscriber's entry waits too (see skipDroppedRecipients),
        // but they are no recipient until reactivated, so it is not counted.
        $pendingByEmail = $this->queueEntries()
            ->join('subscribers', 'message_queue_entries.subscriber_id', '=', 'subscribers.id')
            ->where('subscribers.is_active_global', true)
            ->whereIn('message_queue_entries.status', [
                MessageQueueEntry::STATUS_PLANNED,
                MessageQueueEntry::STATUS_QUEUED
            ])
            ->get(['subscribers.id', 'subscribers.email', 'message_queue_entries.scheduled_for'])
            ->mapWithKeys(fn ($row) => [Subscriber::audienceKeyOf($row->email, $row->id) => $row->scheduled_for])
            ->toArray();

        $stats = [
            'sent' => count($sentEmails),
            'pending' => count($pendingByEmail), // Entries already queued, waiting for CRON
            'today' => 0,
            'tomorrow' => 0,
            'day_after_tomorrow' => 0,
            'days_3_7' => 0,
            'over_7_days' => 0,
            'missed' => 0,
            'missed_subscribers' => [],
        ];

        foreach ($subscribers as $subscriber) {
            // Skip if already sent (check by email for deduplication)
            $person = $subscriber->audienceKey();
            if (in_array($person, $sentEmails, true)) {
                continue;
            }

            $isPending = array_key_exists($person, $pendingByEmail);

            // Anchor date = latest active signup among this message's lists.
            // Must match the anchor used when scheduling entries (see
            // syncPlannedRecipients), otherwise a subscriber on two lists could
            // be reported as "missed" here while actually being scheduled — the
            // arbitrary first() used before produced exactly that mismatch.
            $subscribedAt = $this->resolveSignupAnchor($subscriber->contactLists);

            if (!$subscribedAt && !$isPending) {
                continue;
            }

            // Expected send datetime: for pending entries prefer the schedule
            // stored on the queue entry; otherwise derive from subscribed_at
            $expectedSendDateTime = null;
            if ($isPending && $pendingByEmail[$person]) {
                $expectedSendDateTime = \Carbon\Carbon::parse($pendingByEmail[$person]);
            } elseif ($subscribedAt) {
                $expectedSendDateTime = $this->calculateExpectedSendAt($subscribedAt, $subscriber);
            }

            if (!$expectedSendDateTime) {
                // Pending entry without a stored schedule and no pivot date —
                // it will be sent on the next CRON run
                $stats['today']++;
                continue;
            }

            // Get just the date portion for category comparison
            $expectedSendDate = $expectedSendDateTime->copy()->startOfDay();

            // Check if this subscriber was "missed" (expected send datetime is in the past).
            // Pending entries are never "missed" — CRON will pick them up; a past
            // schedule simply means they are due now, so count them as "today".
            if ($expectedSendDateTime->lt($now)) {
                if ($isPending) {
                    $stats['today']++;
                    continue;
                }
                $stats['missed']++;
                // Store missed subscribers for display / send-to-missed
                if ($missedLimit === null || count($stats['missed_subscribers']) < $missedLimit) {
                    $stats['missed_subscribers'][] = [
                        'id' => $subscriber->id,
                        'email' => $subscriber->email,
                        'name' => trim(($subscriber->first_name ?? '') . ' ' . ($subscriber->last_name ?? '')),
                        'subscribed_at' => $subscribedAt?->format('Y-m-d H:i'),
                        'would_send_at' => $expectedSendDateTime->format('Y-m-d H:i'),
                    ];
                }
            } elseif ($expectedSendDate->isSameDay($today)) {
                // Will be sent later today
                $stats['today']++;
            } elseif ($expectedSendDate->isSameDay($tomorrow)) {
                $stats['tomorrow']++;
            } elseif ($expectedSendDate->isSameDay($dayAfterTomorrow)) {
                $stats['day_after_tomorrow']++;
            } elseif ($expectedSendDate->lte($weekFromNow)) {
                $stats['days_3_7']++;
            } else {
                $stats['over_7_days']++;
            }
        }

        $stats['total_scheduled'] = $stats['today'] + $stats['tomorrow'] + $stats['day_after_tomorrow'] + $stats['days_3_7'] + $stats['over_7_days'];

        return $stats;
    }

    /**
     * Synchronize planned recipients with current active subscribers.
     * This adds new subscribers and marks unsubscribed ones as skipped.
     * A broadcast marked recipients_snapshot is never given new recipients.
     *
     * For autoresponders: Does NOT add all subscribers automatically.
     * Queue entries are created when subscribers join (SubscriberController)
     * or manually via "Send to missed" button. This prevents adding
     * subscribers whose send time has already passed.
     *
     * @return array{added: int, skipped: int}
     */
    public function syncPlannedRecipients(): array
    {
        // For broadcasts, if sending has already started (sent_count > 0),
        // we lock the recipient list (Snapshot behavior).
        // New subscribers joining after this point should NOT receive this message.
        if ($this->type === 'broadcast' && $this->sent_count > 0) {
            return ['added' => 0, 'skipped' => 0];
        }

        $result = ['added' => 0, 'skipped' => 0];

        // A broadcast with no contact list and no CRM contact attached has no
        // audience to sync against — its recipients are exactly its queue
        // entries. That is how the API addresses mail: POST /api/v1/email/send
        // always, /email/batch when it targets subscriber_ids or tag_ids only.
        // getUniqueRecipients() is empty for such a message, so the steps below
        // marked every entry "skipped" (and zeroed the planned count) in the
        // very CRON run that was about to dispatch it; the broadcast was then
        // auto-completed as sent with nothing delivered. Leave the entries
        // alone. Soft-deleted lists and contacts still define the audience, so
        // their broadcasts keep dropping pending recipients as before.
        if ($this->type === 'broadcast'
            && !$this->contactLists()->withTrashed()->exists()
            && !$this->crmContacts()->withTrashed()->exists()
        ) {
            return $result;
        }

        // Get current active subscribers
        $currentRecipients = $this->getUniqueRecipients();
        $currentSubscriberIds = $currentRecipients->pluck('id')->toArray();

        // Get existing queue entries
        $existingEntryIds = $this->queueEntries()
            ->pluck('subscriber_id')
            ->toArray();

        // For autoresponders: entries are created when a subscriber joins the
        // list (SubscriberSignedUp listener). The CRON backfill below is the
        // safety net for everyone the listener could not cover — subscribers
        // who were on the list before the message existed / was activated, or
        // whose signup path failed to fire the event. Only recipients whose
        // expected send time is still in the FUTURE are backfilled; past ones
        // stay "missed" and require the explicit "Send to missed" action.
        if ($this->isQueueType()) {
            // Only mark removed/unsubscribed subscribers as skipped
            $result['skipped'] = $this->skipDroppedRecipients(
                array_diff($existingEntryIds, $currentSubscriberIds)
            );

            // Backfill: schedule recipients that have NO queue entry yet and
            // whose send time has not passed. Without this, a subscriber only
            // "projected" for tomorrow would silently become "missed" when the
            // time arrived, because nothing ever created their entry.
            $missingSubscriberIds = array_diff($currentSubscriberIds, $existingEntryIds);
            if (!empty($missingSubscriberIds)) {
                $listIds = $this->contactLists->pluck('id')->toArray();

                // Bulk-load active pivot rows for the missing subscribers
                // Legacy rows may have an empty subscribed_at — fall back to the
                // pivot's created_at so those subscribers are scheduled instead
                // of being silently skipped (old lists / imported data).
                $pivotRows = DB::table('contact_list_subscriber')
                    ->whereIn('subscriber_id', $missingSubscriberIds)
                    ->whereIn('contact_list_id', $listIds)
                    ->where('status', 'active')
                    ->get()
                    ->groupBy('subscriber_id');

                $recipientsById = $currentRecipients->keyBy('id');
                $now = now('UTC');

                // Grace window for just-passed send times. A day-0 message is
                // due the second somebody signs up, so by the time cron runs it
                // is always slightly overdue — without a grace period such a
                // recipient could never be backfilled and went straight to
                // "missed" whenever the signup listener had not created their
                // entry. Older due dates still stay missed, so activating a
                // sequence on an existing list never blasts it.
                $backfillFloor = $now->copy()->subMinutes(
                    max((int) config('netsendo.email.autoresponder_backfill_grace_minutes', 60), 0)
                );

                foreach ($missingSubscriberIds as $subscriberId) {
                    $rows = $pivotRows->get($subscriberId);
                    if (!$rows || $rows->isEmpty()) {
                        continue;
                    }

                    // Oldest signup among the message's lists is the anchor, so a
                    // subscriber added to a second list does not restart a
                    // sequence they already received
                    $anchor = $rows
                        ->map(fn ($row) => $row->subscribed_at ?: $row->created_at)
                        ->filter()
                        ->map(fn ($date) => \Carbon\Carbon::parse($date))
                        ->sort()
                        ->first();

                    if (!$anchor) {
                        continue; // No usable date at all — nothing to anchor on
                    }

                    $expectedSendAt = $this->calculateExpectedSendAt(
                        $anchor,
                        $recipientsById->get($subscriberId)
                    );

                    if ($expectedSendAt->lt($backfillFloor)) {
                        continue; // Long past due — stays "missed" (manual action)
                    }

                    try {
                        $this->queueEntries()->create([
                            'subscriber_id' => $subscriberId,
                            'status' => MessageQueueEntry::STATUS_PLANNED,
                            'planned_at' => now(),
                            'scheduled_for' => $expectedSendAt,
                        ]);
                        $result['added']++;
                    } catch (\Illuminate\Database\UniqueConstraintViolationException) {
                        // Entry created concurrently (signup listener) — fine
                        continue;
                    }
                }
            }

            // Refresh the stored recipients count for autoresponders too, so list
            // views show a stable number instead of null. Throttled to avoid a DB
            // write on every CRON run ($currentRecipients is already computed).
            if (!$this->recipients_calculated_at || $this->recipients_calculated_at->lt(now()->subMinutes(10))) {
                $this->update([
                    'planned_recipients_count' => count($currentSubscriberIds),
                    'recipients_calculated_at' => now(),
                ]);
            }

            return $result;
        }

        // For broadcasts: add all new subscribers as planned — unless the
        // message is a snapshot. Its recipients were resolved once, by a
        // selection its lists alone do not describe (an API batch narrowing a
        // list by tag or subscriber), so planning everyone on those lists here
        // would reach people nobody selected. It still loses recipients who leave
        // its audience (unsubscribed, moved onto an excluded list) below.
        // The same message can be synced by two processes at once — saving it
        // in the editor sets it due and syncs, while the per-minute CRON picks
        // it up and syncs too. Both read the same $existingEntryIds, so a plain
        // create() per row lost that race on the (message_id, subscriber_id)
        // unique index and the save crashed with SQL 1062 (issue #30).
        // insertOrIgnore makes the step idempotent and counts only real inserts.
        $newSubscriberIds = $this->recipients_snapshot
            ? []
            : array_values(array_diff($currentSubscriberIds, $existingEntryIds));
        $plannedAt = now();
        foreach (array_chunk($newSubscriberIds, 1000) as $chunk) {
            $result['added'] += MessageQueueEntry::insertOrIgnore(array_map(fn ($subscriberId) => [
                'message_id' => $this->id,
                'subscriber_id' => $subscriberId,
                'status' => MessageQueueEntry::STATUS_PLANNED,
                'planned_at' => $plannedAt,
                'created_at' => $plannedAt,
                'updated_at' => $plannedAt,
            ], $chunk));
        }

        // Mark removed/unsubscribed subscribers as skipped (only if still pending)
        $result['skipped'] = $this->skipDroppedRecipients(
            array_diff($existingEntryIds, $currentSubscriberIds)
        );

        // Update message stats — a snapshot reaches only the recipients it
        // planned that are still in its audience, not the audience itself
        $this->update([
            'planned_recipients_count' => $this->recipients_snapshot
                ? count(array_intersect($existingEntryIds, $currentSubscriberIds))
                : count($currentSubscriberIds),
            'recipients_calculated_at' => now(),
        ]);

        return $result;
    }

    /**
     * Mark the pending entries of subscribers who left the audience as skipped.
     *
     * A subscriber who is only marked inactive left the audience too, but their
     * entry stays planned: the CRON send gate skips it once it is due (reason
     * CronScheduleService::SKIP_REASON_INACTIVE), so a contact reactivated
     * before then still gets it — the next step of an autoresponder, say. The
     * reason written here would also count them as unsubscribes in Brain's
     * PerformanceTracker.
     *
     * @return int entries skipped
     */
    protected function skipDroppedRecipients(array $subscriberIds): int
    {
        if (empty($subscriberIds)) {
            return 0;
        }

        $pending = fn () => $this->queueEntries()
            ->whereIn('subscriber_id', $subscriberIds)
            ->whereIn('status', [MessageQueueEntry::STATUS_PLANNED, MessageQueueEntry::STATUS_QUEUED]);

        // An e-mail planned for a contact that has no address (any more): they
        // did not unsubscribe, and the reason says so
        $withoutAddress = $this->channel === 'sms' ? 0 : $pending()
            ->whereIn('subscriber_id', DB::table('subscribers')->select('id')->whereNull('email'))
            ->update([
                'status' => MessageQueueEntry::STATUS_SKIPPED,
                'error_message' => Subscriber::NO_EMAIL_REASON,
            ]);

        return $withoutAddress + $pending()
            ->whereNotIn('subscriber_id', DB::table('subscribers')
                ->select('id')
                ->where('is_active_global', false)
                ->whereNull('deleted_at'))
            ->update([
                'status' => MessageQueueEntry::STATUS_SKIPPED,
                'error_message' => 'Subscriber removed from list or unsubscribed',
            ]);
    }

    /**
     * Get unique active subscribers for this message with exclusions applied.
     * Ensures each email is only included once (deduplication).
     * Includes both list-based subscribers and individually selected CRM contacts.
     *
     * @return \Illuminate\Support\Collection
     */
    public function getUniqueRecipients()
    {
        $includedListIds = $this->contactLists->pluck('id')->toArray();
        $excludedListIds = $this->excludedLists->pluck('id')->toArray();

        // Get subscriber IDs from selected CRM contacts
        $crmContactSubscriberIds = $this->crmContacts
            ->pluck('subscriber_id')
            ->filter()
            ->toArray();

        // Get subscriber IDs to exclude from CRM contact exclusions
        $excludedCrmSubscriberIds = $this->excludedCrmContacts
            ->pluck('subscriber_id')
            ->filter()
            ->toArray();

        // If no lists selected and no CRM contacts, return empty
        if (empty($includedListIds) && empty($crmContactSubscriberIds)) {
            return collect();
        }

        // Base query for list-based subscribers: the shared audience definition
        // (active memberships, globally active subscribers, exclusions and the
        // custom-field conditions). Exclusions and field conditions apply to
        // the list-based recipients only — CRM contacts are picked one by one,
        // so an explicit pick stays a pick, and a CRM-only message never pays
        // for the exclusion lookup.
        $listSubscribers = collect();
        if (!empty($includedListIds)) {
            $listSubscribers = $this->listAudienceQuery($includedListIds, $excludedListIds)
                ->when(!empty($excludedCrmSubscriberIds), function ($query) use ($excludedCrmSubscriberIds) {
                    // Exclude CRM contacts from list recipients
                    $query->whereNotIn('id', $excludedCrmSubscriberIds);
                })
                ->when($this->trigger_type === 'recent_subscribers' && !empty($this->trigger_config['recent_days']), function ($query) {
                    // Filter to only include subscribers who joined within the recent X days
                    $days = (int) $this->trigger_config['recent_days'];
                    $query->whereHas('contactLists', function ($q) use ($days) {
                        $q->where('contact_list_subscriber.subscribed_at', '>=', now()->subDays($days));
                    });
                })
                ->when($this->trigger_type === 'opened_message' && !empty($this->trigger_config['message_id']), function ($query) {
                    // Include only subscribers who opened the specified message
                    $messageId = (int) $this->trigger_config['message_id'];
                    $openedSubscriberIds = EmailOpen::where('message_id', $messageId)
                        ->pluck('subscriber_id')
                        ->unique()
                        ->toArray();
                    $query->whereIn('id', $openedSubscriberIds);
                })
                ->when($this->trigger_type === 'not_opened_message' && !empty($this->trigger_config['message_id']), function ($query) {
                    // Exclude subscribers who opened the specified message
                    $messageId = (int) $this->trigger_config['message_id'];
                    $openedSubscriberIds = EmailOpen::where('message_id', $messageId)
                        ->pluck('subscriber_id')
                        ->unique()
                        ->toArray();
                    $query->whereNotIn('id', $openedSubscriberIds);
                })
                ->get();
        }

        // Get individually selected CRM contact subscribers (not excluded).
        // A pick does not override a global deactivation, just as it does not
        // override a bounce.
        $crmSubscribers = collect();
        if (!empty($crmContactSubscriberIds)) {
            $includableCrmIds = array_diff($crmContactSubscriberIds, $excludedCrmSubscriberIds);
            if (!empty($includableCrmIds)) {
                $crmSubscribers = Subscriber::active()
                    ->addressableBy($this->channel)
                    ->whereIn('id', $includableCrmIds)
                    ->get();
            }
        }

        // Merge both collections and keep each person once: by e-mail, or the
        // contact itself when it has none (contacts of an SMS list)
        return $listSubscribers->merge($crmSubscribers)
            ->unique(fn (Subscriber $subscriber) => $subscriber->audienceKey());
    }

    // TODO: Implement tracking models when stats feature is ready
    // public function opens()
    // {
    //     return $this->hasMany(MessageOpen::class);
    // }

    // public function clicks()
    // {
    //     return $this->hasMany(MessageClick::class);
    // }

    /**
     * Get the effective mailbox for the message using hierarchical resolution.
     * Priority: Message -> List -> User Default
     */
    public function getEffectiveMailbox(): ?Mailbox
    {
        // 1. Explicit mailbox for this message
        if ($this->mailbox_id) {
            return $this->mailbox;
        }

        // 2. Default mailbox from the first contact list
        $list = $this->contactLists->first();
        if ($list && $list->default_mailbox_id) {
            return Mailbox::find($list->default_mailbox_id);
        }

        // 3. User's global default mailbox
        return Mailbox::getDefaultFor($this->user_id);
    }

    /**
     * Get the effective SMS provider for the message using hierarchical resolution.
     * Priority: Message -> List -> User Default
     */
    public function getEffectiveSmsProvider(): ?SmsProvider
    {
        // 1. Explicit SMS provider for this message
        if ($this->sms_provider_id) {
            return $this->smsProvider;
        }

        // 2. Default SMS provider from the first contact list
        $list = $this->contactLists->first();
        if ($list && $list->default_sms_provider_id) {
            return SmsProvider::find($list->default_sms_provider_id);
        }

        // 3. User's global default SMS provider
        return SmsProvider::getDefaultFor($this->user_id);
    }

    /**
     * Get the effective timezone for the message.
     * Hierarchy: Message -> List (first) -> Group -> User -> Account Default (UTC)
     */
    public function getEffectiveTimezoneAttribute()
    {
        return self::resolveTimezone($this->timezone, $this->contactLists, $this->user);
    }

    /**
     * The timezone a message's times are in: Message > List > Group > User Account
     * (the order the message form's Timezone field describes), then the app timezone.
     *
     * Several lists: the one with the lowest ID decides, so the panel (before the
     * message is saved) and the CRON (after) pick the same one.
     */
    public static function resolveTimezone(?string $messageTimezone, iterable $lists, ?User $user): string
    {
        if ($messageTimezone) {
            return $messageTimezone;
        }

        $list = collect($lists)->sortBy('id')->first();
        if ($list) {
            if ($list->timezone) {
                return $list->timezone;
            }
            if ($list->group && $list->group->timezone) {
                return $list->group->timezone;
            }
        }

        if ($user && $user->timezone) {
            return $user->timezone;
        }

        return config('app.timezone') ?: 'UTC';
    }
}


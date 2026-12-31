<?php

namespace App\Services;

use App\Services\Brain\Attachments\AttachmentStore;
use App\Services\Erasure\PhoneMatcher;
use App\Services\Erasure\AddressMatcher;
use App\Models\AbTest;
use App\Models\ContactList;
use App\Models\ContactListCronSetting;
use App\Models\CronJobLog;
use App\Models\CronSetting;
use App\Models\Message;
use App\Models\MessageQueueEntry;
use App\Models\Subscriber;
use App\Jobs\SendEmailJob;
use App\Jobs\SendSmsJob;
use App\Services\Mail\DirectMail\DirectMailService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

class CronScheduleService
{
    /**
     * Skip reason for a subscriber whose global `is_active_global` flag is off.
     */
    public const SKIP_REASON_INACTIVE = 'Subscriber is marked inactive';

    /**
     * Pobierz wszystkie ustawienia globalne
     */
    public function getGlobalSettings(): array
    {
        return [
            'volume_per_minute' => (int) CronSetting::getValue('volume_per_minute', 100),
            'daily_maintenance_hour' => (int) CronSetting::getValue('daily_maintenance_hour', 4),
            'last_run' => CronSetting::getValue('last_run'),
            'last_daily_run' => CronSetting::getValue('last_daily_run'),
            'schedule' => CronSetting::getGlobalSchedule(),
        ];
    }

    /**
     * Zapisz ustawienia globalne
     */
    public function saveGlobalSettings(array $settings): void
    {
        if (isset($settings['volume_per_minute'])) {
            CronSetting::setValue('volume_per_minute', $settings['volume_per_minute'], 'Maksymalna liczba wiadomości na minutę');
        }

        if (isset($settings['daily_maintenance_hour'])) {
            CronSetting::setValue('daily_maintenance_hour', $settings['daily_maintenance_hour'], 'Godzina operacji dziennych');
        }

        if (isset($settings['schedule'])) {
            CronSetting::setGlobalSchedule($settings['schedule']);
        }
    }

    /**
     * Pobierz ustawienia dla listy
     */
    public function getListSettings(int $contactListId): array
    {
        $settings = ContactListCronSetting::getOrCreateForList($contactListId);

        return [
            'use_defaults' => $settings->use_defaults,
            'volume_per_minute' => $settings->volume_per_minute,
            'schedule' => $settings->schedule ?? CronSetting::getDefaultSchedule(),
            'effective_schedule' => $settings->getEffectiveSchedule(),
            'effective_volume' => $settings->getEffectiveVolumePerMinute(),
        ];
    }

    /**
     * Zapisz ustawienia dla listy
     */
    public function saveListSettings(int $contactListId, array $settings): ContactListCronSetting
    {
        $cronSettings = ContactListCronSetting::getOrCreateForList($contactListId);

        $cronSettings->update([
            'use_defaults' => $settings['use_defaults'] ?? true,
            'volume_per_minute' => $settings['use_defaults'] ? null : ($settings['volume_per_minute'] ?? null),
            'schedule' => $settings['use_defaults'] ? null : ($settings['schedule'] ?? null),
        ]);

        return $cronSettings->fresh();
    }

    /**
     * Sprawdź czy wysyłka jest dozwolona dla listy w danym momencie
     */
    public function isDispatchAllowed(int $contactListId, ?\DateTimeInterface $dateTime = null): bool
    {
        $settings = ContactListCronSetting::getOrCreateForList($contactListId);
        return $settings->isDispatchAllowedNow($dateTime);
    }

    /**
     * Sprawdź czy wysyłka jest dozwolona globalnie
     */
    public function isGlobalDispatchAllowed(?\DateTimeInterface $dateTime = null): bool
    {
        $dateTime = $dateTime ?? now();
        $schedule = CronSetting::getGlobalSchedule();
        $dayName = strtolower($dateTime->format('l'));

        if (!isset($schedule[$dayName])) {
            return true;
        }

        $daySchedule = $schedule[$dayName];

        if (!($daySchedule['enabled'] ?? true)) {
            return false;
        }

        $minuteOfDay = ((int) $dateTime->format('G') * 60) + (int) $dateTime->format('i');
        $start = $daySchedule['start'] ?? 0;
        $end = $daySchedule['end'] ?? 1440;

        if ($start === $end) {
            return false;
        }

        return $minuteOfDay >= $start && $minuteOfDay <= $end;
    }

    /**
     * Pobierz listy dla których wysyłka jest aktualnie dozwolona
     */
    public function getListsAllowedForDispatch(): array
    {
        $allowedListIds = [];

        // Pobierz wszystkie listy z ustawieniami
        $lists = ContactList::with('cronSettings')->get();

        foreach ($lists as $list) {
            $settings = $list->cronSettings ?? ContactListCronSetting::getOrCreateForList($list->id);

            if ($settings->isDispatchAllowedNow()) {
                $allowedListIds[] = [
                    'id' => $list->id,
                    'name' => $list->name,
                    'volume_per_minute' => $settings->getEffectiveVolumePerMinute(),
                ];
            }
        }

        return $allowedListIds;
    }

    /**
     * Przetworz kolejkę wiadomości zgodnie z harmonogramami
     */
    public function processQueue(): array
    {
        $log = CronJobLog::startJob('email_queue_processor');
        Log::info('CronScheduleService: Starting processQueue');

        $stats = [
            'dispatched' => 0,
            'skipped' => 0,
            'errors' => 0,
            'synced' => 0,
        ];

        try {
            $globalVolume = (int) CronSetting::getValue('volume_per_minute', 100);
            $listVolumes = []; // Tracker zużycia limitu per lista
            $staggerSlots = []; // Licznik pozycji do rozłożenia wysyłki w czasie (issue #21)

            // 1. Pobierz aktywne wiadomości i zsynchronizuj odbiorców
            // Optymalizacja: pobieramy tylko schedulowane wiadomości, które "powinny" być już wysłane
            $activeMessages = Message::where('status', 'scheduled')
                ->where('channel', 'email') // Filter only email messages
                ->where(function($query) {
                    $query->where('type', 'broadcast')
                        ->orWhere(function($q) {
                            $q->where('type', 'autoresponder')
                                ->where('is_active', true);
                        });
                })
                ->where(function($q) {
                    $q->whereNull('scheduled_at')
                        ->orWhere('scheduled_at', '<=', now());
                })
                ->with('contactLists')
                ->get();

            Log::info('CronScheduleService: Found active messages', ['count' => $activeMessages->count()]);

            foreach ($activeMessages as $message) {
                // Sync only if recipients synchronization is needed or it's a new message
                // TODO: Consider adding a flag or check to avoid syncing every minute for static lists
                // For now, we keep it to ensure new subscribers are picked up
                $syncResult = $message->syncPlannedRecipients();
                Log::info('CronScheduleService: Message sync result', [
                    'message_id' => $message->id,
                    'type' => $message->type,
                    'day' => $message->day,
                    'results' => $syncResult
                ]);
                $stats['synced'] += $syncResult['added'];

                // FIX #13: Auto-complete broadcasts targeting empty lists.
                // If a broadcast has passed its scheduled time and has zero queue entries
                // (target list was empty), mark it as 'sent' immediately to prevent
                // "zombie" scheduled state that could trigger for future subscribers.
                if ($message->type === 'broadcast') {
                    $totalEntries = $message->queueEntries()->count();
                    $pendingEntries = $message->queueEntries()
                        ->whereIn('status', [
                            MessageQueueEntry::STATUS_PLANNED,
                            MessageQueueEntry::STATUS_QUEUED,
                        ])
                        ->count();

                    if ($pendingEntries === 0 && $message->status === 'scheduled') {
                        // Either the list was empty (totalEntries == 0) or all entries
                        // have been processed (sent/failed/skipped). Mark as complete.
                        $message->update(['status' => 'sent']);
                        Log::info('CronScheduleService: Broadcast auto-completed', [
                            'message_id' => $message->id,
                            'total_entries' => $totalEntries,
                            'reason' => $totalEntries === 0
                                ? 'Empty recipient list — no subscribers to send to'
                                : 'All queue entries processed',
                        ]);
                    }
                }
            }

            // 1b. Odzyskaj wpisy "zawieszone" w statusie queued
            $stats['recovered'] = $this->recoverStuckQueuedEntries('email')
                + app(DirectMailService::class)->redispatchStuck();

            // 2. Przetwórz kolejkę używając chunków, aby ominąć zablokowane listy
            // (Zapobiega "Head-of-Line Blocking")

            $lastId = 0;
            $batchSize = 200; // Mniejszy batch dla bezpieczeństwa pamięci
            $maxInspected = 2000; // Zabezpieczenie przed timeoutem (sprawdzamy max X wpisów w jednym przebiegu)
            $totalInspected = 0;

            while ($stats['dispatched'] < $globalVolume && $totalInspected < $maxInspected) {
                $entries = MessageQueueEntry::where('status', MessageQueueEntry::STATUS_PLANNED)
                    ->where('id', '>', $lastId)
                    ->whereHas('message', function($query) {
                        $query->where('status', 'scheduled')
                            ->where('channel', 'email') // Filter only email messages
                            ->where(function($q) {
                                $q->where('type', 'broadcast')
                                    ->orWhere(function($sub) {
                                        $sub->where('type', 'autoresponder')
                                            ->where('is_active', true);
                                    });
                            })
                            ->where(function($q) {
                                $q->whereNull('scheduled_at')
                                    ->orWhere('scheduled_at', '<=', now())
                                    // Allow timezone-aware messages through — per-subscriber gating happens in the loop
                                    ->orWhere('send_in_subscriber_timezone', true);
                            });
                    })
                    ->with(['message.contactLists.defaultMailbox', 'message.mailbox', 'subscriber'])
                    ->orderBy('id', 'asc') // Sortowanie po ID dla kursora
                    ->limit($batchSize)
                    ->get();

                if ($entries->isEmpty()) {
                    break;
                }

                foreach ($entries as $entry) {
                    $lastId = $entry->id;
                    $totalInspected++;

                    // Sprawdź limit globalny ponownie
                    if ($stats['dispatched'] >= $globalVolume) {
                        break 2;
                    }

                    $message = $entry->message;
                    $subscriber = $entry->subscriber;

                    // Sprawdź czy subskrybent jest nadal aktywny
                    if (!$subscriber || $subscriber->status !== 'active') {
                        $entry->markAsSkipped('Subscriber is no longer active');
                        $stats['skipped']++;
                        continue;
                    }

                    // A contact of an SMS list may have no e-mail address (the
                    // SMS gate below checks the phone number the same way)
                    if (blank($subscriber->email)) {
                        $entry->markAsSkipped(Subscriber::NO_EMAIL_REASON);
                        $stats['skipped']++;
                        continue;
                    }

                    // Członkostwo rozliczeniowe: najstarsza aktywna lista tego
                    // subskrybenta spośród list wiadomości (patrz Message)
                    $anchorMembership = $message->type === 'autoresponder'
                        ? $message->resolveAnchorMembershipFor($subscriber->id)
                        : null;

                    // Dla autoresponderów: sprawdź czy nadszedł termin wysyłki
                    if ($message->type === 'autoresponder' && $message->day !== null) {
                        // Preferred: explicit schedule stored on the entry (anchored
                        // at signup/resubscription by CreateAutoresponderQueueEntries)
                        $expectedSendDateTime = $entry->scheduled_for;

                        // Legacy entries (created before scheduled_for existed):
                        // derive from the anchor membership
                        if (!$expectedSendDateTime && $anchorMembership?->anchor_at) {
                            $expectedSendDateTime = $message->calculateExpectedSendAt(
                                $anchorMembership->anchor_at,
                                $subscriber
                            );
                        }

                        // If the expected send datetime is in the future, skip for now
                        if ($expectedSendDateTime && $expectedSendDateTime->gt(now('UTC'))) {
                            Log::info('CronScheduleService: Skipping future autoresponder', [
                                'entry_id' => $entry->id,
                                'subscriber_id' => $subscriber->id,
                                'expected_datetime' => $expectedSendDateTime->format('Y-m-d H:i'),
                                'now' => now('UTC')->format('Y-m-d H:i'),
                                'subscriber_timezone' => $message->send_in_subscriber_timezone
                                    ? $subscriber->getEffectiveTimezone($message->effective_timezone)
                                    : null,
                            ]);
                            continue; // Will be processed at the appropriate time
                        }
                    }

                    // For broadcasts with send_in_subscriber_timezone:
                    // gate each subscriber individually based on their timezone
                    if ($message->type === 'broadcast'
                        && $message->send_in_subscriber_timezone
                        && $message->send_at
                    ) {
                        // Get the intended local time from the message's own timezone
                        $intendedLocalTime = $message->send_at->copy()
                            ->setTimezone($message->effective_timezone);

                        // Determine subscriber's timezone (fallback to message's effective timezone)
                        $subscriberTz = $subscriber->getEffectiveTimezone($message->effective_timezone);

                        // Re-interpret the same local time in the subscriber's timezone and convert to UTC
                        $subscriberSendAtUtc = $intendedLocalTime->copy()
                            ->shiftTimezone($subscriberTz)
                            ->setTimezone('UTC');

                        if ($subscriberSendAtUtc->gt(now('UTC'))) {
                            Log::debug('CronScheduleService: Skipping broadcast - not yet time in subscriber timezone', [
                                'entry_id' => $entry->id,
                                'subscriber_id' => $subscriber->id,
                                'subscriber_tz' => $subscriberTz,
                                'subscriber_send_at_utc' => $subscriberSendAtUtc->format('Y-m-d H:i'),
                            ]);
                            continue;
                        }
                    }

                    // "Inactive" (set by an admin, the API or an import) lowers
                    // only this flag. Checked once the entry is due, so a contact
                    // reactivated before then still gets the rest of a sequence.
                    // The reason must not contain "unsubscri": Brain's
                    // PerformanceTracker counts those as unsubscribes.
                    if (!$subscriber->is_active_global) {
                        $entry->markAsSkipped(self::SKIP_REASON_INACTIVE);
                        $stats['skipped']++;
                        continue;
                    }

                    // Lista, według której rozliczamy tego odbiorcę: najstarsze
                    // aktywne członkostwo spośród list wiadomości. Wcześniej brana
                    // była zawsze PIERWSZA lista wiadomości — przy wielu listach
                    // harmonogram i limit obcej listy blokowały wysyłkę do
                    // subskrybentów z pozostałych list (cicho, bez śladu w bazie).
                    $listId = $anchorMembership?->contact_list_id
                        ?? $message->contactLists->first()?->id;

                    // Effective per-minute rate used to stagger this send (issue #21).
                    // Defaults to the global limit; overridden by the list limit below.
                    $dispatchRate = $globalVolume;

                    if ($listId) {
                        // Sprawdź harmonogram listy
                        if (!$this->isDispatchAllowed($listId)) {
                            // Tutaj tylko inkrementujemy skipped w statystykach, ale NIE zmieniamy statusu w bazie na SKIPPED
                            // Dzięki temu wpis zostanie przetworzony, gdy harmonogram na to zezwoli.
                            // W tej pętli po prostu go pomijamy i idziemy do następnego.
                            $stats['skipped']++;
                            Log::debug('CronScheduleService: Skipped - list schedule not allowed', [
                                'entry_id' => $entry->id,
                                'list_id' => $listId,
                                'message_id' => $message->id,
                                'subscriber_id' => $subscriber->id,
                            ]);
                            continue;
                        }

                        // Sprawdź limit listy
                        $settings = ContactListCronSetting::getOrCreateForList($listId);
                        $listVolume = $settings->getEffectiveVolumePerMinute();
                        $dispatchRate = $listVolume; // Stagger według limitu listy (issue #21)
                        $listVolumes[$listId] = ($listVolumes[$listId] ?? 0);

                        if ($listVolumes[$listId] >= $listVolume) {
                            $stats['skipped']++;
                            Log::debug('CronScheduleService: Skipped - list volume limit reached', [
                                'entry_id' => $entry->id,
                                'list_id' => $listId,
                                'message_id' => $message->id,
                                'current_volume' => $listVolumes[$listId],
                                'limit' => $listVolume,
                            ]);
                            continue;
                        }

                        $listVolumes[$listId]++;
                    }

                    // A/B Test handling - check sample_percentage limit
                    $abTest = $message->abTest;
                    // A/B tests are GOLD: without it a draft test is cancelled and the
                    // message goes out as written
                    if ($abTest && app(AbTestService::class)->cancelDraftWithoutLicence($abTest)) {
                        $abTest = null;
                    }
                    if ($abTest && in_array($abTest->status, [AbTest::STATUS_DRAFT, AbTest::STATUS_RUNNING])) {
                        // Calculate sample size
                        $totalRecipients = $message->planned_recipients_count ?: $message->getUniqueRecipients()->count();
                        $sampleSize = (int) ceil($totalRecipients * ($abTest->sample_percentage / 100));

                        // Count how many already sent in test
                        $sentInTest = MessageQueueEntry::where('message_id', $message->id)
                            ->whereNotNull('ab_test_variant_id')
                            ->whereIn('status', [MessageQueueEntry::STATUS_QUEUED, MessageQueueEntry::STATUS_SENT])
                            ->count();

                        // If sample limit reached, skip this entry for now
                        if ($sentInTest >= $sampleSize) {
                            Log::debug('A/B Test sample limit reached', [
                                'message_id' => $message->id,
                                'test_id' => $abTest->id,
                                'sample_size' => $sampleSize,
                                'sent' => $sentInTest,
                            ]);
                            continue;
                        }

                        // Assign variant if not already assigned
                        if (!$entry->ab_test_variant_id) {
                            $abTestService = app(AbTestService::class);
                            $variant = $abTestService->assignVariant($abTest, $subscriber);
                            $entry->update(['ab_test_variant_id' => $variant->id]);
                            Log::debug('A/B Test variant assigned', [
                                'entry_id' => $entry->id,
                                'variant_id' => $variant->id,
                                'variant_letter' => $variant->variant_letter,
                            ]);
                        }

                        // Start test if still in draft
                        if ($abTest->status === AbTest::STATUS_DRAFT) {
                            $abTest->update([
                                'status' => AbTest::STATUS_RUNNING,
                                'test_started_at' => now(),
                            ]);
                            Log::info('A/B Test started', ['test_id' => $abTest->id]);
                        }
                    }

                    // Oznacz jako w kolejce i wyślij
                    try {
                        $entry->markAsQueued();

                        // Staggered dispatch (issue #21): spread this run's sends across
                        // the sending window so the worker doesn't open a burst of
                        // simultaneous SMTP connections at the top of the minute, which
                        // rate-limited providers reject with "421 Too many connections".
                        // Delay = slot * (window / rate), capped at the window length.
                        $dispatchDelay = 0;
                        if (config('netsendo.email.stagger_sends', true)) {
                            $staggerKey = $listId ?? '_global';
                            $slot = $staggerSlots[$staggerKey] ?? 0;
                            $staggerSlots[$staggerKey] = $slot + 1;
                            $window = (int) config('netsendo.email.stagger_window_seconds', 55);
                            $dispatchDelay = (int) min(
                                $window,
                                round($slot * ($window / max($dispatchRate, 1)))
                            );
                        }

                        // Dispatch job dla konkretnego subskrybenta
                        // Pass entry ID so the job can update status upon completion
                        SendEmailJob::dispatch($message, $subscriber, null, $entry->id)
                            ->delay(now()->addSeconds($dispatchDelay));
                        Log::info('CronScheduleService: Job dispatched', [
                            'entry_id' => $entry->id,
                            'subscriber_id' => $subscriber->id,
                            'delay_seconds' => $dispatchDelay,
                        ]);

                        // Note: markAsSent() is now called by SendEmailJob after successful delivery
                        // This ensures accurate status tracking

                        $stats['dispatched']++;
                        $log->incrementSent();

                        // Note: sent_count increment is now done by SendEmailJob

                        // Dla broadcast: sprawdzanie statusu zostaje, ale używamy 'queued' zamiast 'sent'
                        // Broadcast zostanie oznaczony jako 'sent' gdy wszystkie wpisy będą 'sent' (sprawdzane w SendEmailJob)
                    } catch (\Exception $e) {
                        $entry->markAsFailed($e->getMessage());
                        $stats['errors']++;
                        $log->incrementFailed();
                        $error = AddressMatcher::withoutAddress($e, (string) $subscriber->email);
                        $log->appendError("Entry {$entry->id} (Message {$message->id}, Subscriber {$subscriber->id}): " . $error);
                        Log::error("CRON dispatch error: " . $error, [
                            'entry_id' => $entry->id,
                            'message_id' => $message->id,
                            'subscriber_id' => $subscriber->id,
                        ]);
                    }
                }
            }

            // Zapisz timestamp ostatniego uruchomienia
            CronSetting::setValue('last_run', now()->toIso8601String());

            $log->completeSuccess($stats['dispatched'], $stats['errors']);
        } catch (\Exception $e) {
            $log->completeFailed($e->getMessage(), $stats['dispatched'], $stats['errors']);
            Log::error("CRON queue processor failed: " . $e->getMessage());
            throw $e;
        }

        return $stats;
    }

    /**
     * Odzyskaj wpisy zawieszone w statusie "queued".
     *
     * Wpis dostaje status queued w momencie zlecenia joba wysyłkowego — tylko
     * ten job potrafi przestawić go na sent/failed. Jeśli job nigdy się nie
     * wykona (worker nie działa, kontener zrestartowany z oczekującymi jobami,
     * job usunięty), wpis zostawał w queued na zawsze, bo pętla CRON-a pobiera
     * wyłącznie wpisy planned. Takie wpisy wracają do planned i zostaną
     * wysłane w kolejnym przebiegu.
     *
     * @param string $channel email|sms
     * @return int liczba odzyskanych wpisów
     */
    protected function recoverStuckQueuedEntries(string $channel): int
    {
        $minutes = (int) config('netsendo.email.stuck_queued_minutes', 30);

        if ($minutes <= 0) {
            return 0; // Recovery wyłączone
        }

        $cutoff = now()->subMinutes($minutes);

        $recovered = MessageQueueEntry::where('status', MessageQueueEntry::STATUS_QUEUED)
            ->whereNull('sent_at')
            ->where(function ($q) use ($cutoff) {
                // Starsze niż próg; wpisy bez queued_at (dane sprzed tej zmiany)
                // rozpoznajemy po dacie aktualizacji
                $q->where('queued_at', '<', $cutoff)
                    ->orWhere(function ($sub) use ($cutoff) {
                        $sub->whereNull('queued_at')->where('updated_at', '<', $cutoff);
                    });
            })
            ->whereHas('message', function ($query) use ($channel) {
                $query->where('channel', $channel)
                    ->where('status', 'scheduled')
                    // One-to-one mails never enter the release loop, which drops
                    // recipients a human may write to: DirectMailService re-sends them
                    ->whereDoesntHave('directThreadMessage');
            })
            ->update([
                'status' => MessageQueueEntry::STATUS_PLANNED,
                'queued_at' => null,
            ]);

        if ($recovered > 0) {
            Log::warning('CronScheduleService: Recovered stuck queued entries', [
                'channel' => $channel,
                'count' => $recovered,
                'stuck_longer_than_minutes' => $minutes,
            ]);
        }

        return $recovered;
    }

    /**
     * Przetwórz kolejkę wiadomości SMS zgodnie z harmonogramami
     */
    public function processSmsQueue(): array
    {
        $log = CronJobLog::startJob('sms_queue_processor');

        $stats = [
            'dispatched' => 0,
            'skipped' => 0,
            'errors' => 0,
            'synced' => 0,
        ];

        try {
            $globalVolume = (int) CronSetting::getValue('volume_per_minute', 100);
            $listVolumes = [];

            // 1. Pobierz aktywne wiadomości SMS i zsynchronizuj odbiorców
            $activeMessages = Message::where('status', 'scheduled')
                ->where('channel', 'sms')
                ->where(function($query) {
                    $query->where('type', 'broadcast')
                        ->orWhere(function($q) {
                            $q->where('type', 'autoresponder')
                                ->where('is_active', true);
                        });
                })
                ->where(function($q) {
                    $q->whereNull('scheduled_at')
                        ->orWhere('scheduled_at', '<=', now());
                })
                ->with('contactLists')
                ->get();

            foreach ($activeMessages as $message) {
                $syncResult = $message->syncPlannedRecipients();
                $stats['synced'] += $syncResult['added'];

                // FIX #13: Auto-complete SMS broadcasts targeting empty lists.
                if ($message->type === 'broadcast') {
                    $totalEntries = $message->queueEntries()->count();
                    $pendingEntries = $message->queueEntries()
                        ->whereIn('status', [
                            MessageQueueEntry::STATUS_PLANNED,
                            MessageQueueEntry::STATUS_QUEUED,
                        ])
                        ->count();

                    if ($pendingEntries === 0 && $message->status === 'scheduled') {
                        $message->update(['status' => 'sent']);
                        Log::info('CronScheduleService: SMS Broadcast auto-completed', [
                            'message_id' => $message->id,
                            'total_entries' => $totalEntries,
                            'reason' => $totalEntries === 0
                                ? 'Empty recipient list — no subscribers to send to'
                                : 'All queue entries processed',
                        ]);
                    }
                }
            }

            // 1b. Odzyskaj wpisy "zawieszone" w statusie queued
            $stats['recovered'] = $this->recoverStuckQueuedEntries('sms');

            // 2. Przetwórz kolejkę SMS używając chunków
            $lastId = 0;
            $batchSize = 200;
            $maxInspected = 2000;
            $totalInspected = 0;

            while ($stats['dispatched'] < $globalVolume && $totalInspected < $maxInspected) {
                $entries = MessageQueueEntry::where('status', MessageQueueEntry::STATUS_PLANNED)
                    ->where('id', '>', $lastId)
                    ->whereHas('message', function($query) {
                        $query->where('status', 'scheduled')
                            ->where('channel', 'sms')
                            ->where(function($q) {
                                $q->where('type', 'broadcast')
                                    ->orWhere(function($sub) {
                                        $sub->where('type', 'autoresponder')
                                            ->where('is_active', true);
                                    });
                            })
                            ->where(function($q) {
                                $q->whereNull('scheduled_at')
                                    ->orWhere('scheduled_at', '<=', now());
                            });
                    })
                    ->with(['message.contactLists', 'subscriber'])
                    ->orderBy('id', 'asc')
                    ->limit($batchSize)
                    ->get();

                if ($entries->isEmpty()) {
                    break;
                }

                foreach ($entries as $entry) {
                    $lastId = $entry->id;
                    $totalInspected++;

                    if ($stats['dispatched'] >= $globalVolume) {
                        break 2;
                    }

                    $message = $entry->message;
                    $subscriber = $entry->subscriber;

                    // Sprawdź czy subskrybent ma numer telefonu i jest aktywny
                    if (!$subscriber || $subscriber->status !== 'active' || empty($subscriber->phone)) {
                        $entry->markAsSkipped('Subscriber inactive or has no phone number');
                        $stats['skipped']++;
                        continue;
                    }

                    // Członkostwo rozliczeniowe: najstarsza aktywna lista tego
                    // subskrybenta spośród list wiadomości
                    $anchorMembership = $message->type === 'autoresponder'
                        ? $message->resolveAnchorMembershipFor($subscriber->id)
                        : null;

                    // Dla autoresponderów SMS: sprawdź czy nadszedł termin wysyłki
                    if ($message->type === 'autoresponder' && $message->day !== null) {
                        // Preferred: explicit schedule stored on the entry
                        $expectedSendDateTime = $entry->scheduled_for;

                        // Legacy entries: derive from the anchor membership
                        if (!$expectedSendDateTime && $anchorMembership?->anchor_at) {
                            $expectedSendDateTime = $message->calculateExpectedSendAt(
                                $anchorMembership->anchor_at,
                                $subscriber
                            );
                        }

                        // If the expected send datetime is in the future, skip for now
                        if ($expectedSendDateTime && $expectedSendDateTime->gt(now('UTC'))) {
                            continue; // Will be processed at the appropriate time
                        }
                    }

                    // Inactive: skipped once due, as for email above
                    if (!$subscriber->is_active_global) {
                        $entry->markAsSkipped(self::SKIP_REASON_INACTIVE);
                        $stats['skipped']++;
                        continue;
                    }

                    // Harmonogram/limit z listy subskrybenta, nie z pierwszej listy
                    $listId = $anchorMembership?->contact_list_id
                        ?? $message->contactLists->first()?->id;

                    if ($listId) {
                        if (!$this->isDispatchAllowed($listId)) {
                            $stats['skipped']++;
                            continue;
                        }

                        $settings = ContactListCronSetting::getOrCreateForList($listId);
                        $listVolume = $settings->getEffectiveVolumePerMinute();
                        $listVolumes[$listId] = ($listVolumes[$listId] ?? 0);

                        if ($listVolumes[$listId] >= $listVolume) {
                            $stats['skipped']++;
                            continue;
                        }

                        $listVolumes[$listId]++;
                    }

                    try {
                        $entry->markAsQueued();

                        SendSmsJob::dispatch($message, $subscriber, null, $entry->id);

                        $stats['dispatched']++;
                        $log->incrementSent();
                    } catch (\Exception $e) {
                        $entry->markAsFailed($e->getMessage());
                        $stats['errors']++;
                        $log->incrementFailed();
                        $error = PhoneMatcher::hide($e, (string) $subscriber->phone);
                        $log->appendError("SMS Entry {$entry->id} (Message {$message->id}, Subscriber {$subscriber->id}): " . $error);
                        Log::error("CRON SMS dispatch error: " . $error, [
                            'entry_id' => $entry->id,
                            'message_id' => $message->id,
                            'subscriber_id' => $subscriber->id,
                        ]);
                    }
                }
            }

            CronSetting::setValue('last_sms_run', now()->toIso8601String());

            $log->completeSuccess($stats['dispatched'], $stats['errors']);
        } catch (\Exception $e) {
            $log->completeFailed($e->getMessage(), $stats['dispatched'], $stats['errors']);
            Log::error("CRON SMS queue processor failed: " . $e->getMessage());
            throw $e;
        }

        return $stats;
    }

    /**
     * Usuń niepotwierdzone subskrypcje z list które mają włączoną tę opcję
     */
    public function deleteUnconfirmedSubscribers(): array
    {
        $stats = [
            'lists_processed' => 0,
            'subscribers_deleted' => 0,
        ];

        // Pobierz wszystkie listy z włączonym delete_unconfirmed
        $lists = ContactList::all();

        foreach ($lists as $list) {
            $settings = $list->settings ?? [];
            $deleteUnconfirmed = $settings['subscription']['delete_unconfirmed'] ?? false;

            if (!$deleteUnconfirmed) {
                continue;
            }

            // Domyślnie 7 dni jeśli nie ustawiono
            $afterDays = $settings['subscription']['delete_unconfirmed_after_days'] ?? 7;
            $cutoffDate = now()->subDays($afterDays);

            // Znajdź ID niepotwierdzonych subskrybentów starszych niż X dni
            // (double opt-in zapisuje status 'pending'; 'unconfirmed' zostaje
            // dla zgodności wstecznej ze starszymi danymi)
            $subscriberIds = $list->subscribers()
                ->wherePivotIn('status', ['pending', 'unconfirmed'])
                ->wherePivot('subscribed_at', '<', $cutoffDate)
                ->pluck('subscriber_id')
                ->toArray();

            if (count($subscriberIds) > 0) {
                // Usuń relacje z tabeli pivot
                $deleted = $list->subscribers()->detach($subscriberIds);

                Log::info("Deleted {$deleted} unconfirmed subscribers from list {$list->id} ({$list->name})");
                $stats['subscribers_deleted'] += $deleted;
            }

            $stats['lists_processed']++;
        }

        return $stats;
    }

    /**
     * Uruchom operacje dzienne
     */
    public function runDailyMaintenance(): array
    {
        $log = CronJobLog::startJob('daily_maintenance');
        $results = [];

        try {
            // 1. Wyczyść stare logi CRON
            $deletedLogs = CronJobLog::cleanupOld(30);
            $results['deleted_cron_logs'] = $deletedLogs;

            // 2. Usuń niepotwierdzone subskrypcje
            $unconfirmedResults = $this->deleteUnconfirmedSubscribers();
            $results['deleted_unconfirmed_subscribers'] = $unconfirmedResults['subscribers_deleted'];
            $results['lists_checked_for_unconfirmed'] = $unconfirmedResults['lists_processed'];

            // 3. Old export and import files
            $files = app(TemporaryFiles::class);
            $files->removeOldExports();
            $files->removeAbandonedUploads();

            // 4. Files of the Brain chat that nothing needs any more
            $this->removeOldBrainAttachments();

            // 5. Tu można dodać inne operacje dzienne:
            // - Przetwarzanie odbitych wiadomości
            // - Archiwizacja starej kolejki

            // Zapisz timestamp
            CronSetting::setValue('last_daily_run', now()->toIso8601String());

            $log->completeSuccess();
            Log::info("Daily maintenance completed", $results);
        } catch (\Exception $e) {
            $log->completeFailed($e->getMessage());
            Log::error("Daily maintenance failed: " . $e->getMessage());
            throw $e;
        }

        return $results;
    }

    /** A failure here must not stop the rest of the daily maintenance */
    private function removeOldBrainAttachments(): void
    {
        try {
            $attachments = app(AttachmentStore::class);
            $attachments->removeUnsent();
            $attachments->removeOrphans();
        } catch (\Throwable $e) {
            Log::warning('Old files of the Brain chat could not be removed', ['exception' => $e::class]);
        }
    }

    /**
     * Pobierz statystyki CRON
     */
    public function getStats(): array
    {
        $globalSettings = $this->getGlobalSettings();
        $last24h = CronJobLog::getLast24HoursStats();
        $recentLogs = CronJobLog::getRecent(10);

        return [
            'global_settings' => $globalSettings,
            'stats_24h' => $last24h,
            'recent_logs' => $recentLogs,
            'lists_allowed_now' => $this->getListsAllowedForDispatch(),
            'is_global_dispatch_allowed' => $this->isGlobalDispatchAllowed(),
        ];
    }
}

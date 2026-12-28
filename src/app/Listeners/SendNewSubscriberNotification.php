<?php

namespace App\Listeners;

use App\Services\Erasure\AddressMatcher;
use App\Events\SubscriberSignedUp;
use App\Mail\NewSubscriberNotificationMail;
use App\Models\SystemEmail;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class SendNewSubscriberNotification implements ShouldQueue
{
    use InteractsWithQueue;

    /**
     * The queue name, on the default connection (QUEUE_CONNECTION). The worker
     * must listen to it: `queue:work --queue=default,notifications`.
     */
    public string $queue = 'notifications';

    public function __construct(
        protected \App\Services\SystemEmailService $systemEmailService
    ) {}

    /**
     * Handle the event.
     */
    public function handle(SubscriberSignedUp $event): void
    {
        try {
            // Bulk operations (imports, bulk add/copy/move) never notify per
            // contact — a migration of 15 000 rows used to send 15 000 emails.
            if (!$event->notifyAdmin) {
                return;
            }

            // Account-wide switch (Settings → Defaults → Subscription)
            if (!SystemEmail::newSubscriberNotificationsEnabled($event->list)) {
                return;
            }

            // Get notification email address with fallback logic
            $notificationEmail = SystemEmail::getNotificationEmail($event->list);

            if (!$notificationEmail) {
                Log::debug('No notification email configured for list or user, skipping notification.', [
                    'list_id' => $event->list->id,
                ]);
                return;
            }

            // Send using SystemEmailService which handles provider selection correctly
            $this->systemEmailService->send(
                'new_subscriber_notification',
                $event->subscriber,
                $event->list,
                [], // No extra data
                $notificationEmail // Override recipient
            );

            Log::info('New subscriber notification sent.', [
                'subscriber_id' => $event->subscriber->id,
                'list_id' => $event->list->id,
                'notification_email' => $notificationEmail,
            ]);

        } catch (\Exception $e) {
            Log::error('Failed to send new subscriber notification: ' . AddressMatcher::withoutAddress($e, (string) $event->subscriber->email), [
                'subscriber_id' => $event->subscriber->id ?? null,
                'list_id' => $event->list->id ?? null,
            ]);
        }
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
        Log::error('SendNewSubscriberNotification failed permanently', [
            'subscriber_id' => $event->subscriber->id ?? null,
            'list_id' => $event->list->id ?? null,
            'error' => AddressMatcher::withoutAddress($exception, (string) $event->subscriber?->email),
        ]);
    }
}

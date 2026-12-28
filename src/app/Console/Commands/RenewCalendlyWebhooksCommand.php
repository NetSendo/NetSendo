<?php

namespace App\Console\Commands;

use App\Models\CalendlyIntegration;
use App\Services\CalendlyService;
use App\Services\NotificationService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Calendly's deliveries are taken only when they are signed with the connection's key. Connections
 * made before the key was kept get a new subscription with one here, so they keep working after an
 * update. Costs nothing once every connection has its key.
 *
 * A renewal that fails is tried again after an hour, then once a day. When it fails the second
 * time, the user is told: they can renew the connection, or connect the account again, in
 * Settings → Calendly.
 */
class RenewCalendlyWebhooksCommand extends Command
{
    protected $signature = 'calendly:renew-webhooks';

    protected $description = 'Give Calendly connections without a signing key a new webhook subscription with one';

    public function handle(CalendlyService $calendly, NotificationService $notifications): int
    {
        $counts = ['renewed' => 0, 'failed' => 0];

        $connections = CalendlyIntegration::whereNotNull('access_token')
            ->with('user')
            ->get()
            ->reject(fn (CalendlyIntegration $connection) => $connection->isWebhookReady()
                || Cache::has($this->waitKey($connection)));

        foreach ($connections as $connection) {
            try {
                $this->refuseIfUsedElsewhere($calendly->getWebhookSubscription($connection));
                $calendly->renewWebhookSubscription($connection);

                Cache::forget($this->attemptsKey($connection));
                $counts['renewed']++;
            } catch (\Throwable $e) {
                Log::warning('Calendly webhook not renewed', [
                    'integration_id' => $connection->id,
                    'error' => $e->getMessage(),
                ]);

                $this->failed($connection, $notifications);
                $counts['failed']++;
            }
        }

        $this->info("Calendly webhooks renewed: {$counts['renewed']}, failed: {$counts['failed']}.");

        return self::SUCCESS;
    }

    /**
     * A subscription that works for another address may belong to the server this database was
     * copied from. Replacing it here would take the bookings from there, so that is left to the
     * user. The scheduler knows this server's address only from APP_URL.
     */
    private function refuseIfUsedElsewhere(?array $subscription): void
    {
        if (($subscription['state'] ?? null) !== 'active') {
            return;
        }

        $host = (string) parse_url((string) ($subscription['callback_url'] ?? ''), PHP_URL_HOST);
        $here = (string) parse_url(route('api.webhooks.calendly'), PHP_URL_HOST);

        if (strcasecmp($host, $here) !== 0) {
            throw new \RuntimeException("The subscription delivers to {$host}, this server is {$here}");
        }
    }

    private function failed(CalendlyIntegration $connection, NotificationService $notifications): void
    {
        $attempts = (int) Cache::get($this->attemptsKey($connection)) + 1;

        Cache::put($this->attemptsKey($connection), $attempts, now()->addDays(30));
        Cache::put($this->waitKey($connection), true, $attempts === 1 ? now()->addHour() : now()->addDay());

        if ($attempts !== 2) {
            return;
        }

        $locale = $connection->user->locale ?: config('app.locale');

        $notifications->warning(
            $connection->user_id,
            __('notifications.calendly_renewal_failed', [], $locale),
            __('notifications.calendly_renewal_failed_message', [
                'account' => $connection->calendly_user_name ?: $connection->calendly_user_email ?: 'Calendly',
            ], $locale),
            route('settings.calendly.index', [], false)
        );
    }

    private function attemptsKey(CalendlyIntegration $connection): string
    {
        return "calendly_renewal_attempts:{$connection->id}";
    }

    private function waitKey(CalendlyIntegration $connection): string
    {
        return "calendly_renewal_wait:{$connection->id}";
    }
}

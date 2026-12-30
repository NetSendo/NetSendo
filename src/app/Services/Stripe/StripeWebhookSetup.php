<?php

namespace App\Services\Stripe;

use App\Models\StripeConnection;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\InvalidRequestException;
use Stripe\Exception\PermissionException;
use Stripe\StripeClient;
use Stripe\Util\ApiVersion;
use Stripe\WebhookEndpoint;

/**
 * Sets up at Stripe where the events of a connection are sent: makes the delivery,
 * keeps the secret Stripe tells only then, and removes it again. When NetSendo may
 * not or cannot do that, the answer says why the owner has to do it by hand.
 */
class StripeWebhookSetup
{
    public const READY = 'ready';
    public const MANUAL = 'manual';

    public const REASON_OAUTH = 'oauth';
    public const REASON_ADDRESS = 'address';
    public const REASON_EXISTING = 'existing_endpoint';
    public const REASON_PERMISSION = 'permission';
    public const REASON_LIMIT = 'limit';
    public const REASON_ERROR = 'error';

    /** What tells a delivery NetSendo made from one made by hand. */
    private const DESCRIPTION = 'NetSendo';

    private const LOCK_SECONDS = 60;
    private const LOCK_WAIT_SECONDS = 10;

    public function __construct(private StripeConnections $connections)
    {
    }

    /**
     * Makes sure Stripe sends the events of the connection here. Never throws.
     *
     * @return array{state: string, reason: ?string}
     */
    public function ensure(StripeConnection $connection): array
    {
        // Stripe does not let an application set up deliveries on a connected account
        if ($connection->mode === StripeConnection::MODE_OAUTH) {
            return $this->manual(self::REASON_OAUTH);
        }

        if (!str_starts_with($connection->webhookUrl(), 'https://')) {
            return $this->manual(self::REASON_ADDRESS);
        }

        try {
            // Two runs at once would make two deliveries and keep the secret of one
            return Cache::lock("stripe:setup:{$connection->id}", self::LOCK_SECONDS)->block(
                self::LOCK_WAIT_SECONDS,
                fn () => $this->setUp($connection->refresh())
            );
        } catch (\Throwable $e) {
            $this->warn('Stripe did not set up the event delivery', $connection, $e);

            return $this->manual($this->reason($e));
        }
    }

    /**
     * Removes the delivery NetSendo made. A failure is only logged, and the
     * connection keeps the id of what is still there.
     */
    public function remove(StripeConnection $connection): void
    {
        $id = $connection->webhook_endpoint_id;

        if (!$id || $connection->mode === StripeConnection::MODE_OAUTH) {
            return;
        }

        try {
            if ($this->delete($this->connections->client($connection), $connection, $id)) {
                $connection->update(['webhook_endpoint_id' => null, 'webhook_api_version' => null]);
            }
        } catch (StripeConnectionUnusable $e) {
            $this->warn('Stripe event delivery was not removed', $connection, $e);
        }
    }

    private function setUp(StripeConnection $connection): array
    {
        $client = $this->connections->client($connection);
        $id = $connection->webhook_endpoint_id;

        if (!$id) {
            return $this->adoptOrCreate($client, $connection);
        }

        // Without its secret the events of a delivery cannot be verified
        if ($this->secretOf($connection) !== null && $connection->webhook_api_version === ApiVersion::CURRENT) {
            try {
                $this->complete($client, $client->webhookEndpoints->retrieve($id), $connection->webhookUrl());

                return $this->ready();
            } catch (InvalidRequestException $e) {
                if ($e->getHttpStatus() !== 404) {
                    throw $e;
                }

                // Removed at Stripe
                return $this->create($client, $connection);
            }
        }

        $answer = $this->create($client, $connection);
        $this->delete($client, $connection, $id);

        return $answer;
    }

    /**
     * NetSendo knows of no delivery of its own, but Stripe may have some at the
     * address already. One made by hand is the owner's to manage, and decides.
     * One NetSendo made without keeping its id is one whose secret it never got,
     * or one the owner has typed another secret over, so it is made anew.
     */
    private function adoptOrCreate(StripeClient $client, StripeConnection $connection): array
    {
        $url = $connection->webhookUrl();
        $there = collect($client->webhookEndpoints->all(['limit' => 100])->data)
            ->filter(fn (WebhookEndpoint $endpoint) => $endpoint->url === $url);
        $byHand = $there->first(fn (WebhookEndpoint $endpoint) => ($endpoint->description ?? null) !== self::DESCRIPTION);

        if ($byHand) {
            if ($this->secretOf($connection) === null) {
                return $this->manual(self::REASON_EXISTING);
            }

            $this->complete($client, $byHand, $url);

            return $this->ready();
        }

        $answer = $this->create($client, $connection);

        foreach ($there as $endpoint) {
            $this->delete($client, $connection, $endpoint->id);
        }

        return $answer;
    }

    private function create(StripeClient $client, StripeConnection $connection): array
    {
        $endpoint = $client->webhookEndpoints->create([
            'url' => $connection->webhookUrl(),
            'enabled_events' => StripeEventTypes::HANDLED,
            'api_version' => ApiVersion::CURRENT,
            'description' => self::DESCRIPTION,
        ]);

        // The old address may have been verified with this secret for want of its own
        if ($connection->answers_legacy_url && !$connection->webhook_endpoint_id
            && !$connection->getRawOriginal('legacy_webhook_secret')) {
            $connection->legacy_webhook_secret = $this->secretOf($connection);
        }

        $connection->fill([
            'webhook_endpoint_id' => $endpoint->id,
            'webhook_secret' => $endpoint->secret,
            'webhook_api_version' => ApiVersion::CURRENT,
        ])->save();

        return $this->ready();
    }

    /** Adds what an existing delivery lacks to bring the events here. */
    private function complete(StripeClient $client, WebhookEndpoint $endpoint, string $url): void
    {
        $events = $endpoint->enabled_events ?? [];
        $missing = in_array('*', $events, true) ? [] : array_diff(StripeEventTypes::HANDLED, $events);
        $changes = [];

        if ($missing) {
            $changes['enabled_events'] = array_values([...$events, ...$missing]);
        }
        if ($endpoint->url !== $url) {
            $changes['url'] = $url;
        }
        if (($endpoint->status ?? null) === 'disabled') {
            $changes['disabled'] = false;
        }

        if ($changes) {
            $client->webhookEndpoints->update($endpoint->id, $changes);
        }
    }

    /** Whether the delivery is gone. A failure is only logged. */
    private function delete(StripeClient $client, StripeConnection $connection, string $id): bool
    {
        try {
            $client->webhookEndpoints->delete($id);
        } catch (ApiErrorException $e) {
            if ($e->getHttpStatus() !== 404) {
                $this->warn('Stripe event delivery was not removed', $connection, $e);

                return false;
            }
        }

        return true;
    }

    private function secretOf(StripeConnection $connection): ?string
    {
        try {
            return $connection->webhook_secret ?: null;
        } catch (DecryptException) {
            return null;
        }
    }

    private function reason(\Throwable $e): string
    {
        return match (true) {
            $e instanceof PermissionException => self::REASON_PERMISSION,
            !$e instanceof InvalidRequestException => self::REASON_ERROR,
            $e->getStripeParam() === 'url' || $e->getStripeCode() === 'url_invalid' => self::REASON_ADDRESS,
            // Stripe gives the limit of deliveries no code of its own
            (bool) preg_match('/maximum of .*webhook endpoints/i', $e->getMessage()) => self::REASON_LIMIT,
            default => self::REASON_ERROR,
        };
    }

    /** Stripe's own words may repeat a part of the key, so they are not logged. */
    private function warn(string $message, StripeConnection $connection, \Throwable $e): void
    {
        Log::warning($message, [
            'connection_id' => $connection->id,
            'exception' => $e::class,
            'status' => $e instanceof ApiErrorException ? $e->getHttpStatus() : null,
        ]);
    }

    private function ready(): array
    {
        return ['state' => self::READY, 'reason' => null];
    }

    private function manual(string $reason): array
    {
        return ['state' => self::MANUAL, 'reason' => $reason];
    }
}

<?php

namespace App\Services\Stripe;

use App\Models\Setting;
use App\Models\StripeConnection;
use App\Models\User;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Crypt;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\PermissionException;
use Stripe\HttpClient\CurlClient;
use Stripe\StripeClient;
use Stripe\Util\ApiVersion;

/**
 * Finds Stripe connections and builds the client each of them talks to Stripe with.
 */
class StripeConnections
{
    public const PLATFORM_KEY_SETTING = 'stripe_platform_secret_key';
    public const CLIENT_ID_SETTING = 'stripe_client_id';

    private const CONNECT_TIMEOUT_SECONDS = 5;
    private const REQUEST_TIMEOUT_SECONDS = 10;

    /**
     * The active connections of the user's account, oldest first.
     *
     * @return Collection<int, StripeConnection>
     */
    public function forAccount(User $user): Collection
    {
        return StripeConnection::active()->forAccount($user)->orderBy('created_at')->orderBy('id')->get();
    }

    /** A connection of the user's account, active or not. */
    public function findForAccount(User $user, int $id): ?StripeConnection
    {
        return StripeConnection::forAccount($user)->find($id);
    }

    /**
     * The connection to take a new payment with: the named one, or without a
     * name the only one the account has.
     */
    public function usableBy(User $user, ?int $id): ?StripeConnection
    {
        $connections = $this->forAccount($user);

        if ($id !== null) {
            return $connections->find($id);
        }

        return $connections->count() === 1 ? $connections->first() : null;
    }

    public function byWebhookKey(string $key): ?StripeConnection
    {
        return StripeConnection::where('webhook_key', $key)->first();
    }

    /** The active connection that events sent to the old webhook address belong to. */
    public function legacy(): ?StripeConnection
    {
        return StripeConnection::active()->where('answers_legacy_url', true)->orderBy('id')->first();
    }

    /**
     * The connection the NetSendo account already has for a Stripe account in one
     * mode: the active one, or else the one it disconnected last.
     */
    public function ofStripeAccount(User $user, string $accountId, bool $livemode): ?StripeConnection
    {
        return StripeConnection::forAccount($user)
            ->where('stripe_account_id', $accountId)
            ->where('livemode', $livemode)
            ->orderByRaw('disconnected_at is not null')
            ->orderByDesc('disconnected_at')
            ->first();
    }

    /**
     * Whether an active connection uses this very key. The database keeps one Stripe
     * account from coming twice, but only when the key can name its account.
     */
    public function isKeyInUse(string $key, ?StripeConnection $except = null): bool
    {
        return StripeConnection::active()
            ->whereNotNull('secret_key')
            ->when($except, fn ($query) => $query->whereKeyNot($except->id))
            ->get()
            ->contains(function (StripeConnection $connection) use ($key) {
                try {
                    return $connection->secret_key === $key;
                } catch (DecryptException) {
                    return false;
                }
            });
    }

    /**
     * Asks Stripe whose key the client uses; null when the key works but may not tell.
     *
     * @throws \Stripe\Exception\ApiErrorException
     */
    public function accountId(StripeClient $client): ?string
    {
        try {
            return $client->accounts->retrieve()->id;
        } catch (PermissionException) {
            $client->balance->retrieve();

            return null;
        }
    }

    /**
     * What a restricted key may not read although booking payments needs it. A
     * standard key reads everything, so Stripe is not asked about it.
     *
     * @return list<string> "invoice_payments", "customers"
     */
    public function unreadableBy(string $key): array
    {
        if (!str_starts_with($key, 'rk_')) {
            return [];
        }

        $client = $this->clientWithKey($key);
        $questions = [
            'invoice_payments' => fn () => $client->invoicePayments->all(['limit' => 1]),
            'customers' => fn () => $client->customers->all(['limit' => 1]),
        ];
        $unreadable = [];

        foreach ($questions as $what => $ask) {
            try {
                $ask();
            } catch (PermissionException) {
                $unreadable[] = $what;
            } catch (ApiErrorException) {
                // Says nothing about the permission, so it does not stand in the way
            }
        }

        return $unreadable;
    }

    /** A client for a key that does not belong to a stored connection. */
    public function clientWithKey(string $key): StripeClient
    {
        return $this->buildClient(['api_key' => $key]);
    }

    /**
     * @throws StripeConnectionUnusable
     */
    public function client(StripeConnection $connection): StripeClient
    {
        if (!$connection->isActive()) {
            throw new StripeConnectionUnusable("Stripe connection {$connection->id} is disconnected.");
        }

        $config = [];
        $platformKey = $connection->mode === StripeConnection::MODE_OAUTH && $connection->stripe_account_id
            ? $this->platformSecret()
            : null;

        if ($platformKey) {
            $config['api_key'] = $platformKey;
            $config['stripe_account'] = $connection->stripe_account_id;
        } else {
            try {
                $config['api_key'] = $connection->secret_key;
            } catch (DecryptException $e) {
                throw new StripeConnectionUnusable("The key of Stripe connection {$connection->id} cannot be read.", 0, $e);
            }
        }

        if (empty($config['api_key'])) {
            throw new StripeConnectionUnusable("Stripe connection {$connection->id} has no key.");
        }

        return $this->buildClient($config);
    }

    /**
     * Stripe is asked while the connection is locked for 30 seconds, by a payment up
     * to two times. The library has one HTTP client for all, and waits 80 seconds by itself.
     */
    private function buildClient(array $config): StripeClient
    {
        CurlClient::instance()
            ->setConnectTimeout(self::CONNECT_TIMEOUT_SECONDS)
            ->setTimeout(self::REQUEST_TIMEOUT_SECONDS);

        return new StripeClient($config + ['stripe_version' => ApiVersion::CURRENT]);
    }

    /**
     * Whether another NetSendo account is signed in to Stripe through the platform,
     * so that a change of its settings would reach that account's payments.
     */
    public function platformServesOthers(User $user): bool
    {
        return StripeConnection::active()
            ->where('mode', StripeConnection::MODE_OAUTH)
            ->where('user_id', '!=', $user->getAdminUserId())
            ->exists();
    }

    /** The client id of the platform that "Sign in with Stripe" runs on. */
    public function platformClientId(): ?string
    {
        return config('services.stripe.client_id')
            ?: Setting::where('key', self::CLIENT_ID_SETTING)->value('value');
    }

    /** The key of the platform that "Sign in with Stripe" runs on. */
    public function platformSecret(): ?string
    {
        if ($secret = config('services.stripe.secret')) {
            return $secret;
        }

        $encrypted = Setting::where('key', self::PLATFORM_KEY_SETTING)->value('value');

        if (!$encrypted) {
            return null;
        }

        try {
            return Crypt::decryptString($encrypted);
        } catch (DecryptException) {
            return null;
        }
    }
}

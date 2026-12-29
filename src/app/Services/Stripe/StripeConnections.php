<?php

namespace App\Services\Stripe;

use App\Models\Setting;
use App\Models\StripeConnection;
use App\Models\User;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Crypt;
use Stripe\StripeClient;
use Stripe\Util\ApiVersion;

/**
 * Finds Stripe connections and builds the client each of them talks to Stripe with.
 */
class StripeConnections
{
    private const PLATFORM_KEY_SETTING = 'stripe_platform_secret_key';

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
     * @throws StripeConnectionUnusable
     */
    public function client(StripeConnection $connection): StripeClient
    {
        if (!$connection->isActive()) {
            throw new StripeConnectionUnusable("Stripe connection {$connection->id} is disconnected.");
        }

        $config = ['stripe_version' => ApiVersion::CURRENT];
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

        return new StripeClient($config);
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

<?php

namespace App\Http\Controllers;

use App\Jobs\ImportStripeHistory;
use App\Models\StripeConnection;
use App\Services\Stripe\StripeConnections;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Stripe\Exception\ApiErrorException;

/**
 * "Sign in with Stripe": connects an account through the platform's OAuth
 * application instead of a key typed in.
 */
class StripeOAuthController extends Controller
{
    private const SESSION_KEY = 'stripe_sign_in';

    public function redirectToStripe(Request $request, StripeConnections $connections): RedirectResponse
    {
        $this->authorize('create', StripeConnection::class);

        $name = $request->validate(['name' => ['required', 'string', 'max:80']])['name'];

        if ($missing = $this->missing($connections)) {
            return $this->back('error', $missing);
        }

        $state = Str::random(40);
        $request->session()->put(self::SESSION_KEY, ['state' => $state, 'name' => $name]);

        return redirect()->away('https://connect.stripe.com/oauth/authorize?' . http_build_query([
            'response_type' => 'code',
            'client_id' => $connections->platformClientId(),
            'scope' => 'read_write',
            'redirect_uri' => route('settings.stripe.oauth.callback'),
            'state' => $state,
        ]));
    }

    public function callback(Request $request, StripeConnections $connections): RedirectResponse
    {
        $this->authorize('create', StripeConnection::class);

        $signIn = $request->session()->pull(self::SESSION_KEY);

        if (!$signIn || !hash_equals($signIn['state'], $request->string('state')->toString())) {
            return $this->back('error', 'stripe.oauth_state_invalid');
        }

        $code = $request->string('code')->toString();

        // Refused at Stripe
        if ($code === '') {
            return $this->back('error', 'stripe.oauth_error');
        }

        if ($missing = $this->missing($connections)) {
            return $this->back('error', $missing);
        }

        try {
            $access = $connections->clientWithKey($connections->platformSecret())->oauth->token([
                'grant_type' => 'authorization_code',
                'code' => $code,
            ]);
        } catch (ApiErrorException $e) {
            Log::warning('Stripe did not exchange the sign-in code', [
                'exception' => $e::class,
                'status' => $e->getHttpStatus(),
            ]);

            return $this->back('error', 'stripe.oauth_error');
        }

        $owner = $request->user();
        $connections->learnAccounts($access->livemode);
        $known = $connections->ofStripeAccount($owner, $access->stripe_user_id, $access->livemode);

        // Signing in again renews a connection made by signing in; one with a key keeps it
        if ($known?->isActive() && $known->mode === StripeConnection::MODE_API_KEY) {
            return $this->back('error', 'stripe.connection_duplicate_named', ['name' => $known->name]);
        }

        $connection = $known ?? new StripeConnection(['user_id' => $owner->id]);
        if (!$connection->isActive()) {
            // Nobody reported what was paid and refunded while it was disconnected
            $connection->forgetHistory();
        }
        $connection->fill([
            'name' => $signIn['name'],
            'mode' => StripeConnection::MODE_OAUTH,
            'stripe_account_id' => $access->stripe_user_id,
            'livemode' => $access->livemode,
            'publishable_key' => $access->stripe_publishable_key ?? null,
            'secret_key' => $access->access_token,
            'refresh_token' => $access->refresh_token ?? null,
            'disconnected_at' => null,
        ]);

        try {
            $connection->save();
        } catch (UniqueConstraintViolationException) {
            // Connected by another NetSendo account of this installation
            return $this->back('error', 'stripe.connection_duplicate');
        }

        ImportStripeHistory::dispatch($connection->id);

        return $this->back('success', 'stripe.oauth_connected');
    }

    /** What signing in lacks, as a message key. */
    private function missing(StripeConnections $connections): ?string
    {
        return match (true) {
            !$connections->platformClientId() => 'stripe.oauth_client_id_missing',
            !$connections->platformSecret() => 'stripe.oauth_platform_key_missing',
            default => null,
        };
    }

    /** @param array<string, string> $values for the placeholders of the message */
    private function back(string $outcome, string $message, array $values = []): RedirectResponse
    {
        return redirect()->route('settings.stripe.index')->with($outcome, __($message, $values));
    }
}

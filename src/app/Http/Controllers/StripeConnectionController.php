<?php

namespace App\Http\Controllers;

use App\Jobs\ImportStripeHistory;
use App\Jobs\ReconcileStripeConnection;
use App\Models\StripeConnection;
use App\Models\StripeEvent;
use App\Models\User;
use App\Services\Stripe\StripeAccountConnectedTwice;
use App\Services\Stripe\StripeConnections;
use App\Services\Stripe\StripeConnectionUnusable;
use App\Services\Stripe\StripeWebhookSetup;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\AuthenticationException;
use Stripe\Exception\PermissionException;

/**
 * Connects Stripe accounts with their keys, and changes, checks, hands over and
 * disconnects them. Shows their journals.
 */
class StripeConnectionController extends Controller
{
    private const EVENTS_PER_PAGE = 50;

    /**
     * Connects a Stripe account. One this NetSendo account disconnected before
     * comes back as the same connection, because its payments belong to it.
     */
    public function store(
        Request $request,
        StripeConnections $connections,
        StripeWebhookSetup $setup
    ): RedirectResponse {
        $this->authorize('create', StripeConnection::class);

        $validated = $request->validate(
            ['secret_key' => ['required', ...$this->keyRules('(sk|rk)_')]] + $this->commonRules(),
            $this->messages(),
        );
        $key = $validated['secret_key'];
        $livemode = $this->isLive($key);
        $accountId = $this->accountOf($key, $connections);
        $known = null;
        if ($accountId) {
            $connections->learnAccounts($livemode);
            $known = $connections->ofStripeAccount($request->user(), $accountId, $livemode);
        }

        if ($known?->isActive()) {
            throw ValidationException::withMessages(['secret_key' => __(
                $known->mode === StripeConnection::MODE_OAUTH
                    ? 'stripe.connection_duplicate_signed_in'
                    : 'stripe.connection_duplicate_named',
                ['name' => $known->name]
            )]);
        }
        if ($connections->isKeyInUse($key)) {
            throw $this->duplicate();
        }

        $this->requireReadable($key, $connections);

        $connection = $known ?? new StripeConnection(['user_id' => $request->user()->id]);
        // Nobody reported what was paid and refunded while it was disconnected
        $connection->forgetHistory();
        $connection->fill([
            'name' => $validated['name'],
            'mode' => StripeConnection::MODE_API_KEY,
            'stripe_account_id' => $accountId,
            'livemode' => $livemode,
            'publishable_key' => $validated['publishable_key'] ?? null,
            'secret_key' => $key,
            'webhook_secret' => $validated['webhook_secret'] ?? null,
            'disconnected_at' => null,
        ]);

        // A connection that comes back with a typed secret forgets the delivery it
        // had. If NetSendo's delivery is still at Stripe, the setup below replaces
        // it, and the secret of the new one takes the place of the typed one.
        if ($known && !empty($validated['webhook_secret'])) {
            $this->leaveDeliveryToOwner($connection);
        }

        $this->save($connection);
        $events = $setup->ensure($connection);
        ImportStripeHistory::dispatch($connection->id);

        return redirect()->route('settings.stripe.index')
            ->with('success', __('stripe.connection_added') . ' ' . $this->eventsMessage($events));
    }

    /**
     * Sets up at Stripe where the events of the connection are sent.
     */
    public function eventsSetup(StripeConnection $connection, StripeWebhookSetup $setup): RedirectResponse
    {
        $this->authorize('update', $connection);
        $this->requireActive($connection);

        $events = $setup->ensure($connection);

        return redirect()->route('settings.stripe.index')->with(
            $events['state'] === StripeWebhookSetup::READY ? 'success' : 'error',
            $this->eventsMessage($events)
        );
    }

    /**
     * Reads the payments from before the connection, from the start or from where
     * an import stopped. One that is finished does not run again.
     */
    public function history(StripeConnection $connection): RedirectResponse
    {
        $this->authorize('update', $connection);
        $this->requireActive($connection);

        if ($connection->history_state === StripeConnection::HISTORY_DONE) {
            return $this->done('stripe.history_done');
        }

        ImportStripeHistory::dispatch($connection->id);

        return $this->done('stripe.history_started');
    }

    /**
     * The journal of the connection: what came from Stripe and what became of it,
     * the newest first.
     */
    public function events(Request $request, StripeConnection $connection): JsonResponse
    {
        $this->authorize('view', $connection);

        $filter = $request->validate([
            'state' => ['nullable', Rule::in([
                StripeEvent::STATE_RECEIVED,
                StripeEvent::STATE_ACCEPTED,
                StripeEvent::STATE_SKIPPED,
                StripeEvent::STATE_ERROR,
            ])],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $events = StripeEvent::where('stripe_connection_id', $connection->id)
            ->when($filter['state'] ?? null, fn ($query, string $state) => $query->where('state', $state))
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->paginate(self::EVENTS_PER_PAGE);

        // What has no words is shown as it is stored
        $types = trans('stripe.event_types');
        $reasons = trans('stripe.event_reasons');

        return response()->json([
            'events' => $events->getCollection()->map(fn (StripeEvent $event) => [
                'id' => $event->id,
                'type' => $event->type,
                'type_label' => $types[$event->type] ?? $event->type,
                'state' => $event->state,
                'reason' => $event->reason,
                'reason_label' => $event->reason === null ? null : $reasons[$event->reason] ?? $event->reason,
                'object_id' => $event->object_id,
                'object_url' => $connection->objectUrl($event->object_id),
                'occurred_at' => $event->occurred_at->toISOString(),
                'attempts' => $event->attempts,
            ]),
            'pagination' => [
                'current_page' => $events->currentPage(),
                'last_page' => $events->lastPage(),
                'total' => $events->total(),
            ],
        ]);
    }

    /**
     * Compares the last days of the connection with Stripe now.
     */
    public function reconcile(StripeConnection $connection): RedirectResponse
    {
        $this->authorize('update', $connection);
        $this->requireActive($connection);

        ReconcileStripeConnection::dispatch($connection->id);

        return $this->done('stripe.check_started');
    }

    /**
     * Changes the name and the keys. A secret that is left empty stays as it is.
     */
    public function update(Request $request, StripeConnection $connection, StripeConnections $connections): RedirectResponse
    {
        $this->authorize('update', $connection);
        $this->requireActive($connection);

        $rules = $this->commonRules() + ['secret_key' => ['nullable', ...$this->keyRules('(sk|rk)_')]];

        // Stripe gave these when the owner signed in; signing in again renews them
        if ($connection->mode === StripeConnection::MODE_OAUTH) {
            $rules['secret_key'] = $rules['publishable_key'] = ['prohibited'];
        }

        $validated = $request->validate($rules, $this->messages());
        $connection->name = $validated['name'];

        if (array_key_exists('publishable_key', $validated)) {
            $connection->publishable_key = $validated['publishable_key'];
        }
        if (!empty($validated['webhook_secret'])) {
            $connection->webhook_secret = $validated['webhook_secret'];
            $this->leaveDeliveryToOwner($connection);
        }
        if (!empty($validated['secret_key'])) {
            $this->replaceKey($connection, $validated['secret_key'], $connections);
        }

        $this->save($connection);

        return $this->done('stripe.connection_updated');
    }

    /**
     * Hands the connection over to another main account of this installation. What
     * was sold so far stays with the account it was recorded for.
     */
    public function owner(Request $request, StripeConnection $connection): RedirectResponse
    {
        $this->authorize('handOver', $connection);
        $this->requireActive($connection);

        $email = $request->validate(['email' => ['required', 'string', 'email', 'max:255']])['email'];
        $owner = User::where('email', $email)->whereNull('admin_user_id')->first();

        if (!$owner || $owner->id === $connection->user_id) {
            throw ValidationException::withMessages([
                'email' => __($owner ? 'stripe.owner_same' : 'stripe.owner_not_found'),
            ]);
        }

        $connection->update(['user_id' => $owner->id]);

        return $this->done('stripe.connection_handed_over');
    }

    /**
     * Asks Stripe whether the stored key works.
     */
    public function test(StripeConnection $connection, StripeConnections $connections): JsonResponse
    {
        $this->authorize('test', $connection);
        $this->requireActive($connection);

        try {
            $accountId = $connections->accountId($connections->client($connection));
        } catch (ApiErrorException|StripeConnectionUnusable $e) {
            // There is no key to type in for a connection made by signing in
            $signInAgain = $connection->mode === StripeConnection::MODE_OAUTH
                && ($e instanceof StripeConnectionUnusable || $e instanceof AuthenticationException || $e instanceof PermissionException);

            return response()->json([
                'success' => false,
                'message' => $signInAgain ? __('stripe.sign_in_again') : $this->describe($e),
            ], 422);
        }

        $unreadable = $connection->mode === StripeConnection::MODE_API_KEY
            ? $connections->unreadableBy($connection->secret_key)
            : [];

        if ($unreadable) {
            return response()->json(['success' => false, 'message' => $this->cannotRead($unreadable)], 422);
        }

        if ($accountId && !$connection->stripe_account_id) {
            try {
                $connections->keepAccount($connection, $accountId);
            } catch (StripeAccountConnectedTwice) {
                return response()->json(['success' => false, 'message' => __('stripe.connection_twice')], 422);
            }
        }

        return response()->json(['success' => true, 'message' => __('stripe.connection_success')]);
    }

    /**
     * Disconnects the account: the secrets go, products and payments stay.
     */
    public function destroy(
        StripeConnection $connection,
        StripeConnections $connections,
        StripeWebhookSetup $setup
    ): RedirectResponse {
        $this->authorize('delete', $connection);
        $this->requireActive($connection);

        // While the key is still there. The account is what the connection is recognised by
        // when it is connected again
        try {
            $connections->learnAccount($connection);
        } catch (StripeAccountConnectedTwice) {
            // Disconnecting one of the two is what helps
        }
        $setup->remove($connection);

        $connection->update([
            'secret_key' => null,
            'refresh_token' => null,
            'webhook_secret' => null,
            'legacy_webhook_secret' => null,
            'disconnected_at' => now(),
        ]);

        if ($connection->mode === StripeConnection::MODE_OAUTH) {
            $this->withdrawConsent($connection, $connections);
        }

        return $this->done('stripe.connection_disconnected');
    }

    /**
     * The new key has to open the account and the mode the payments of this
     * connection are from.
     */
    private function replaceKey(StripeConnection $connection, string $key, StripeConnections $connections): void
    {
        $livemode = $this->isLive($key);
        $modeIsKnown = $connection->stripe_account_id || $connection->getRawOriginal('secret_key') !== null;

        if ($modeIsKnown && $connection->livemode !== $livemode) {
            throw ValidationException::withMessages(['secret_key' => __('stripe.key_other_mode')]);
        }

        $accountId = $this->accountOf($key, $connections);

        if ($connection->stripe_account_id && $accountId !== $connection->stripe_account_id) {
            throw ValidationException::withMessages([
                // A restricted key may be unable to say whose it is
                'secret_key' => __($accountId ? 'stripe.key_other_account' : 'stripe.key_account_unreadable'),
            ]);
        }

        if ($connections->isKeyInUse($key, $connection)) {
            throw $this->duplicate();
        }

        $this->requireReadable($key, $connections);

        $connection->fill([
            'secret_key' => $key,
            'livemode' => $livemode,
            'stripe_account_id' => $connection->stripe_account_id ?? $accountId,
        ]);
    }

    /** The Stripe account a key that was typed in opens, or null when the key may not tell. */
    private function accountOf(string $key, StripeConnections $connections): ?string
    {
        try {
            return $connections->accountId($connections->clientWithKey($key));
        } catch (ApiErrorException $e) {
            throw ValidationException::withMessages(['secret_key' => $this->describe($e)]);
        }
    }

    /** Who types a secret manages the delivery: NetSendo's knowledge of its own no longer holds. */
    private function leaveDeliveryToOwner(StripeConnection $connection): void
    {
        $connection->fill(['webhook_endpoint_id' => null, 'webhook_api_version' => null]);
    }

    private function requireReadable(string $key, StripeConnections $connections): void
    {
        if ($unreadable = $connections->unreadableBy($key)) {
            throw ValidationException::withMessages(['secret_key' => $this->cannotRead($unreadable)]);
        }
    }

    /** @param list<string> $unreadable */
    private function cannotRead(array $unreadable): string
    {
        return __('stripe.key_cannot_read', [
            'what' => implode(', ', array_map(fn (string $what) => __("stripe.read_{$what}"), $unreadable)),
        ]);
    }

    /** @param array{state: string, reason: ?string} $events */
    private function eventsMessage(array $events): string
    {
        return __($events['state'] === StripeWebhookSetup::READY
            ? 'stripe.events_ready'
            : "stripe.events_manual_{$events['reason']}");
    }

    private function save(StripeConnection $connection): void
    {
        try {
            $connection->save();
        } catch (UniqueConstraintViolationException) {
            throw $this->duplicate();
        }
    }

    private function withdrawConsent(StripeConnection $connection, StripeConnections $connections): void
    {
        $platformKey = $connections->platformSecret();
        $clientId = $connections->platformClientId();

        if (!$platformKey || !$clientId || !$connection->stripe_account_id) {
            return;
        }

        try {
            $connections->clientWithKey($platformKey)->oauth->deauthorize([
                'stripe_user_id' => $connection->stripe_account_id,
                'client_id' => $clientId,
            ]);
        } catch (ApiErrorException $e) {
            Log::warning('Stripe did not withdraw the consent of a disconnected account', [
                'connection_id' => $connection->id,
                'exception' => $e::class,
                'status' => $e->getHttpStatus(),
            ]);
        }
    }

    private function isLive(string $key): bool
    {
        return str_contains($key, '_live_');
    }

    private function requireActive(StripeConnection $connection): void
    {
        abort_unless($connection->isActive(), 404);
    }

    private function commonRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:80'],
            'publishable_key' => ['nullable', ...$this->keyRules('pk_')],
            'webhook_secret' => ['nullable', ...$this->keyRules('whsec_')],
        ];
    }

    private function keyRules(string $prefix): array
    {
        return ['string', 'max:255', "regex:/^{$prefix}[\\x21-\\x7E]+$/D"];
    }

    private function messages(): array
    {
        return [
            'secret_key.regex' => __('stripe.key_format', ['prefix' => 'sk_ / rk_']),
            'publishable_key.regex' => __('stripe.key_format', ['prefix' => 'pk_']),
            'webhook_secret.regex' => __('stripe.key_format', ['prefix' => 'whsec_']),
        ];
    }

    private function duplicate(): ValidationException
    {
        return ValidationException::withMessages(['secret_key' => __('stripe.connection_duplicate')]);
    }

    /** Stripe's own words may repeat a part of the key, so they are not passed on. */
    private function describe(ApiErrorException|StripeConnectionUnusable $e): string
    {
        return __(match (true) {
            $e instanceof StripeConnectionUnusable => 'stripe.api_key_missing',
            $e instanceof AuthenticationException => 'stripe.invalid_api_key',
            $e instanceof PermissionException => 'stripe.key_permissions',
            default => 'stripe.connection_error',
        });
    }

    private function done(string $message): RedirectResponse
    {
        return redirect()->route('settings.stripe.index')->with('success', __($message));
    }
}

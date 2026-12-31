<?php

namespace App\Http\Controllers;

use App\Models\Setting;
use App\Models\StripeConnection;
use App\Models\User;
use App\Services\Stripe\StripeConnections;
use App\Services\Stripe\StripeEventTypes;
use App\Services\Stripe\StripeWebhookSetup;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Stripe\Util\ApiVersion;

/**
 * The Stripe settings page: the connected accounts, and the platform that
 * "Sign in with Stripe" runs on.
 */
class StripeSettingsController extends Controller
{
    public function index(Request $request, StripeConnections $connections): Response
    {
        $this->authorize('viewAny', StripeConnection::class);

        $user = $request->user();
        $canCreate = $user->can('create', StripeConnection::class);
        $usedByOthers = $canCreate && $connections->platformServesOthers($user);

        return Inertia::render('Settings/StripeSettings/Index', [
            'connections' => $connections->forAccount($user)
                ->load('owner:id,name')
                ->loadCount('products')
                ->map(fn (StripeConnection $connection) => $this->present($connection, $user))
                ->values(),
            'platform' => [
                'client_id' => $connections->platformClientId(),
                'has_platform_secret' => $connections->platformSecret() !== null,
                'redirect_uri' => route('settings.stripe.oauth.callback'),
                'can_manage' => $canCreate && !$usedByOthers,
                'used_by_others' => $usedByOthers,
            ],
            'can_create' => $canCreate,
            // What a delivery set up by hand has to send
            'webhook_events' => StripeEventTypes::HANDLED,
        ]);
    }

    /**
     * Saves the platform's client id and secret key. An empty secret key keeps the stored one.
     * The whole installation shares them, so they stay as they are while another account needs them.
     */
    public function updatePlatform(Request $request, StripeConnections $connections): RedirectResponse
    {
        $this->authorize('create', StripeConnection::class);

        if ($connections->platformServesOthers($request->user())) {
            throw ValidationException::withMessages(['client_id' => __('stripe.platform_in_use')]);
        }

        $validated = $request->validate([
            'client_id' => ['nullable', 'string', 'max:255', 'regex:/^ca_[\x21-\x7E]+$/D'],
            'platform_secret_key' => ['nullable', 'string', 'max:255', 'regex:/^sk_[\x21-\x7E]+$/D'],
        ], [
            'client_id.regex' => __('stripe.key_format', ['prefix' => 'ca_']),
            'platform_secret_key.regex' => __('stripe.key_format', ['prefix' => 'sk_']),
        ]);

        if (array_key_exists('client_id', $validated)) {
            $this->saveSetting(StripeConnections::CLIENT_ID_SETTING, $validated['client_id']);
        }

        if (!empty($validated['platform_secret_key'])) {
            $this->saveSetting(StripeConnections::PLATFORM_KEY_SETTING, Crypt::encryptString($validated['platform_secret_key']));
        }

        return redirect()->route('settings.stripe.index')->with('success', __('stripe.settings_saved'));
    }

    /**
     * What the page may know of a connection. The secrets are only said to be there;
     * they are not decrypted, so an unreadable one does not break the page.
     */
    private function present(StripeConnection $connection, User $user): array
    {
        return [
            'id' => $connection->id,
            'name' => $connection->name,
            'mode' => $connection->mode,
            'livemode' => $connection->livemode,
            'stripe_account_id' => $connection->stripe_account_id,
            'publishable_key' => $connection->publishable_key,
            'has_secret_key' => $connection->getRawOriginal('secret_key') !== null,
            'has_webhook_secret' => $connection->getRawOriginal('webhook_secret') !== null,
            'webhook_url' => $connection->webhookUrl(),
            'answers_legacy_url' => $connection->answers_legacy_url,
            'legacy_webhook_url' => $connection->answers_legacy_url ? route('webhooks.stripe') : null,
            'products_count' => $connection->products_count,
            'created_at' => $connection->created_at->toISOString(),
            // Tells the page that a key was replaced, which nothing else here shows
            'updated_at' => $connection->updated_at->toISOString(),
            'owner_name' => $connection->owner->name,
            'can_manage' => $user->can('update', $connection),
            'last_event_at' => $connection->last_event_at?->toISOString(),
            'events_setup' => $this->eventsSetup($connection),
            // An earlier version's delivery, to the old address, may still be at Stripe
            'has_legacy_delivery' => $connection->getRawOriginal('legacy_webhook_secret') !== null,
            'history' => [
                'state' => $connection->history_state,
                'from' => $connection->history_from?->toISOString(),
                'done_at' => $connection->history_done_at?->toISOString(),
                'error' => $connection->history_error,
                'error_label' => $this->errorLabel($connection->history_error),
            ],
            'reconciliation' => $this->reconciliation($connection),
        ];
    }

    /**
     * "ready": NetSendo made the delivery and holds its secret. "manual": the secret was
     * typed in. Without a secret nothing can be received, whatever else is stored.
     *
     * @return array{state: string, api_version_current: bool}
     */
    private function eventsSetup(StripeConnection $connection): array
    {
        $hasSecret = $connection->getRawOriginal('webhook_secret') !== null;

        return [
            'state' => match (true) {
                !$hasSecret => 'missing',
                $connection->webhook_endpoint_id !== null => StripeWebhookSetup::READY,
                default => StripeWebhookSetup::MANUAL,
            },
            'api_version_current' => $connection->webhook_api_version === ApiVersion::CURRENT,
        ];
    }

    /**
     * The last check with Stripe. "at" is the last one that finished; when a later
     * one did not, only its error is told, never sums or an agreement.
     */
    private function reconciliation(StripeConnection $connection): array
    {
        $result = $connection->reconcile_result ?? [];
        $failed = isset($result['error']);

        return [
            'at' => $connection->reconciled_at?->toISOString(),
            // A run that was killed says no period
            'from' => $result['from'] ?? null,
            'to' => $result['to'] ?? null,
            'added' => $failed ? null : $result['added'] ?? null,
            'differences' => $failed ? null : $result['differences'] ?? null,
            'currencies' => $failed ? [] : $result['currencies'] ?? [],
            'error' => $result['error'] ?? null,
            'error_label' => $this->errorLabel($result['error'] ?? null),
            'failed_at' => $result['failed_at'] ?? null,
        ];
    }

    /** What a failed run stored, in words; null when there are none for it. */
    private function errorLabel(?string $error): ?string
    {
        return $error === null ? null : trans('stripe.event_reasons')[$error] ?? null;
    }

    private function saveSetting(string $key, ?string $value): void
    {
        if ($value === null || $value === '') {
            Setting::where('key', $key)->delete();

            return;
        }

        Setting::updateOrCreate(['key' => $key], ['value' => $value]);
    }
}

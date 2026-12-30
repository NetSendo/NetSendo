<?php

namespace App\Http\Controllers;

use App\Models\Setting;
use App\Models\StripeConnection;
use App\Models\User;
use App\Services\Stripe\StripeConnections;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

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
        ];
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

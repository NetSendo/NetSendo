<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * One Stripe account connected to a NetSendo account: its keys, its webhook
 * address and the state of what was read from it.
 */
class StripeConnection extends Model
{
    public const MODE_API_KEY = 'api_key';
    public const MODE_OAUTH = 'oauth';

    public const HISTORY_RUNNING = 'running';
    public const HISTORY_DONE = 'done';
    public const HISTORY_FAILED = 'failed';

    private const DASHBOARD_URL = 'https://dashboard.stripe.com/';

    /** The dashboard page of each kind of object, by the prefix of its ID. */
    private const DASHBOARD_PAGES = [
        'ch_' => 'payments',
        'py_' => 'payments',
        'pi_' => 'payments',
        'in_' => 'invoices',
        'sub_' => 'subscriptions',
        'dp_' => 'disputes',
        'du_' => 'disputes',
        'cus_' => 'customers',
    ];

    // The column defaults are not read back after create().
    protected $attributes = [
        'mode' => self::MODE_API_KEY,
        'livemode' => true,
        'answers_legacy_url' => false,
    ];

    protected $fillable = [
        'user_id',
        'name',
        'mode',
        'stripe_account_id',
        'livemode',
        'publishable_key',
        'secret_key',
        'refresh_token',
        'webhook_secret',
        'legacy_webhook_secret',
        'webhook_key',
        'webhook_endpoint_id',
        'webhook_api_version',
        'answers_legacy_url',
        'last_event_at',
        'history_state',
        'history_from',
        'history_done_at',
        'history_cursor',
        'history_error',
        'reconciled_at',
        'reconcile_result',
        'disconnected_at',
    ];

    protected $casts = [
        'livemode' => 'boolean',
        'secret_key' => 'encrypted',
        'refresh_token' => 'encrypted',
        'webhook_secret' => 'encrypted',
        'legacy_webhook_secret' => 'encrypted',
        'answers_legacy_url' => 'boolean',
        'last_event_at' => 'datetime',
        'history_from' => 'datetime',
        'history_done_at' => 'datetime',
        'reconciled_at' => 'datetime',
        'reconcile_result' => 'array',
        'disconnected_at' => 'datetime',
    ];

    protected $hidden = [
        'secret_key',
        'refresh_token',
        'webhook_secret',
        'legacy_webhook_secret',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $connection) {
            $connection->webhook_key ??= Str::random(40);
        });

        // Unique in the database: one Stripe account in one mode cannot be
        // connected twice, and a disconnected row does not stand in the way.
        static::saving(function (self $connection) {
            $connection->account_key = $connection->isActive() && $connection->stripe_account_id
                ? $connection->accountKeyOf($connection->stripe_account_id)
                : null;
        });
    }

    /** What the database keeps from coming twice: a Stripe account in the mode of the connection. */
    public function accountKeyOf(string $stripeAccountId): string
    {
        return $stripeAccountId . ($this->livemode ? ':live' : ':test');
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function products(): HasMany
    {
        return $this->hasMany(StripeProduct::class);
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(StripeTransaction::class);
    }

    public function scopeActive($query)
    {
        return $query->whereNull('disconnected_at');
    }

    /** The connections of the account the user belongs to. */
    public function scopeForAccount($query, User $user)
    {
        return $query->where('user_id', $user->getAdminUserId());
    }

    // Compares what is stored, without decrypting it: a secret that can no longer
    // be read can still be replaced.
    public function originalIsEquivalent($key)
    {
        if (!$this->isEncryptedCastable($key)) {
            return parent::originalIsEquivalent($key);
        }

        return array_key_exists($key, $this->original) && $this->attributes[$key] === $this->original[$key];
    }

    /** Connections whose import may still change: a finished one stays as it is. */
    public function scopeHistoryUnfinished($query)
    {
        return $query->where(fn ($q) => $q
            ->whereNull('history_state')
            ->orWhere('history_state', '!=', self::HISTORY_DONE));
    }

    /** Have the import read everything again. The caller saves. */
    public function forgetHistory(): void
    {
        $this->fill([
            'history_state' => null,
            'history_from' => null,
            'history_done_at' => null,
            'history_cursor' => null,
            'history_error' => null,
        ]);
    }

    public function isActive(): bool
    {
        return $this->disconnected_at === null;
    }

    public function webhookUrl(): string
    {
        return route('webhooks.stripe.connection', $this->webhook_key);
    }

    public function dashboardUrl(string $path): string
    {
        return self::DASHBOARD_URL . ($this->livemode ? '' : 'test/') . $path;
    }

    /** The dashboard page of a Stripe object, told by its ID; null for one of an unknown kind. */
    public function objectUrl(?string $id): ?string
    {
        // Stripe documents no page of its own for a checkout session
        if (str_starts_with((string) $id, 'cs_')) {
            return $this->dashboardUrl('search?query=' . rawurlencode($id));
        }

        foreach (self::DASHBOARD_PAGES as $prefix => $page) {
            if (str_starts_with((string) $id, $prefix)) {
                return $this->dashboardUrl("{$page}/{$id}");
            }
        }

        return null;
    }
}

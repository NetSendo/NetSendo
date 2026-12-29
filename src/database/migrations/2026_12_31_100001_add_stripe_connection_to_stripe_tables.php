<?php

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Products and payments name their Stripe connection, and the Stripe settings
 * of the installation become the first one.
 *
 * Encrypted values are moved as they are: Crypt::encryptString() writes what
 * the "encrypted" cast reads.
 */
return new class extends Migration
{
    private const TABLES = ['stripe_products', 'stripe_transactions'];

    private const OLD_KEYS = [
        'stripe_publishable_key',
        'stripe_secret_key',
        'stripe_webhook_secret',
        'stripe_connection_mode',
        'stripe_oauth_access_token',
        'stripe_oauth_refresh_token',
        'stripe_oauth_stripe_user_id',
        'stripe_oauth_publishable_key',
    ];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            $this->addColumn($table);
        }

        DB::transaction(fn () => $this->moveSettings());
    }

    public function down(): void
    {
        DB::transaction(fn () => $this->restoreSettings());

        foreach (self::TABLES as $table) {
            $this->dropColumn($table);
        }
    }

    // Every step is checked first: MySQL applies the column, the index and the
    // key on their own, so an interrupted run has to be able to start over.
    private function addColumn(string $table): void
    {
        if (!Schema::hasColumn($table, 'stripe_connection_id')) {
            // SQLite gets a key on an existing table only by rebuilding it, and
            // dropping the old copy clears the columns that point at it. A key
            // declared together with the new column needs no rebuild.
            if (Schema::getConnection()->getDriverName() === 'sqlite') {
                $prefixed = Schema::getConnection()->getTablePrefix();
                DB::statement("alter table \"{$prefixed}{$table}\" add column \"stripe_connection_id\" integer"
                    . " references \"{$prefixed}stripe_connections\"(\"id\") on delete set null");
            } else {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->foreignId('stripe_connection_id')->nullable());
            }
        }

        if (!Schema::hasIndex($table, ['stripe_connection_id'])) {
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->index('stripe_connection_id'));
        }

        if (!$this->hasKey($table)) {
            Schema::table($table, function (Blueprint $blueprint) {
                $blueprint->foreign('stripe_connection_id')->references('id')->on('stripe_connections')->nullOnDelete();
            });
        }
    }

    private function dropColumn(string $table): void
    {
        if (!Schema::hasColumn($table, 'stripe_connection_id')) {
            return;
        }

        $sqlite = Schema::getConnection()->getDriverName() === 'sqlite';

        // On SQLite the key goes with the column; dropping it alone would rebuild the table
        if (!$sqlite && $this->hasKey($table)) {
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropForeign(['stripe_connection_id']));
        }
        if (Schema::hasIndex($table, ['stripe_connection_id'])) {
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropIndex(['stripe_connection_id']));
        }

        Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropColumn('stripe_connection_id'));
    }

    private function hasKey(string $table): bool
    {
        return collect(Schema::getForeignKeys($table))->contains('columns', ['stripe_connection_id']);
    }

    private function moveSettings(): void
    {
        $settings = DB::table('settings')
            ->whereIn('key', [...self::OLD_KEYS, 'stripe_client_id'])
            ->pluck('value', 'key');

        $hasSecretKey = !empty($settings['stripe_secret_key']);

        // A webhook secret alone verifies events, so the old address has to keep working
        if (!$hasSecretKey && empty($settings['stripe_webhook_secret'])) {
            return;
        }

        // Nobody was recorded as the one who connected Stripe
        $ownerId = DB::table('users')->whereNull('admin_user_id')->orderBy('id')->value('id');

        if ($ownerId === null) {
            return;
        }

        $secretKey = $this->readable($settings, 'stripe_secret_key');
        $plainSecretKey = $secretKey === null ? null : Crypt::decryptString($secretKey);
        $oauth = $hasSecretKey && $this->signedIn($settings, $plainSecretKey);
        $webhookSecret = $this->readable($settings, 'stripe_webhook_secret');

        // Still there when only this migration was rolled back
        $existing = DB::table('stripe_connections')
            ->where('answers_legacy_url', true)
            ->whereNull('disconnected_at')
            ->orderBy('id')
            ->first();

        $accountId = $oauth ? ($settings['stripe_oauth_stripe_user_id'] ?? null) : null;
        $keyWebhookSecret = $webhookSecret;

        if ($existing) {
            // The settings do not name the account of a key, so it stays with the same key
            if (!$oauth && $existing->mode === 'api_key' && $plainSecretKey !== null
                && $this->decrypted($existing->secret_key) === $plainSecretKey) {
                $accountId = $existing->stripe_account_id;
            }
            // The keyed address may have got a secret of its own, which the settings never held
            if ($this->decrypted($existing->webhook_secret) !== $this->decrypted($existing->legacy_webhook_secret)) {
                $keyWebhookSecret = $existing->webhook_secret;
            }
        }

        $livemode = !str_contains((string) $plainSecretKey, '_test_');

        $values = [
            'mode' => $oauth ? 'oauth' : 'api_key',
            'stripe_account_id' => $accountId,
            'livemode' => $livemode,
            'publishable_key' => $settings['stripe_publishable_key'] ?? null,
            'secret_key' => $secretKey,
            'refresh_token' => $oauth ? $this->readable($settings, 'stripe_oauth_refresh_token') : null,
            'webhook_secret' => $keyWebhookSecret,
            'legacy_webhook_secret' => $webhookSecret,
            'account_key' => $accountId ? $accountId . ($livemode ? ':live' : ':test') : null,
            'updated_at' => now(),
        ];

        if ($existing) {
            $connectionId = $existing->id;
            DB::table('stripe_connections')->where('id', $connectionId)->update($values);
        } else {
            $connectionId = DB::table('stripe_connections')->insertGetId($values + [
                'user_id' => $ownerId,
                'name' => 'Stripe',
                'webhook_key' => Str::random(40),
                'answers_legacy_url' => true,
                'created_at' => now(),
            ]);
        }

        foreach (self::TABLES as $table) {
            DB::table($table)->whereNull('stripe_connection_id')->update(['stripe_connection_id' => $connectionId]);
        }

        // Sign in with Stripe exchanges its code with the platform's key, which
        // so far was the one in the settings
        $clientId = config('services.stripe.client_id') ?: ($settings['stripe_client_id'] ?? null);

        if (!$oauth && $secretKey !== null && $clientId
            && !DB::table('settings')->where('key', 'stripe_platform_secret_key')->exists()) {
            $this->saveSetting('stripe_platform_secret_key', $secretKey);
        }

        DB::table('settings')->whereIn('key', self::OLD_KEYS)->delete();
    }

    private function restoreSettings(): void
    {
        if (!Schema::hasTable('stripe_connections')) {
            return;
        }

        $connection = DB::table('stripe_connections')
            ->where('answers_legacy_url', true)
            ->whereNull('disconnected_at')
            ->first();

        if (!$connection) {
            return;
        }

        $oauth = $connection->mode === 'oauth';

        $values = [
            'stripe_publishable_key' => $connection->publishable_key,
            'stripe_secret_key' => $connection->secret_key,
            'stripe_webhook_secret' => $connection->legacy_webhook_secret ?? $connection->webhook_secret,
            'stripe_connection_mode' => $oauth ? 'oauth' : null,
            'stripe_oauth_access_token' => $oauth ? $connection->secret_key : null,
            'stripe_oauth_refresh_token' => $oauth ? $connection->refresh_token : null,
            'stripe_oauth_stripe_user_id' => $oauth ? $connection->stripe_account_id : null,
            'stripe_oauth_publishable_key' => $oauth ? $connection->publishable_key : null,
        ];

        foreach (array_filter($values) as $key => $value) {
            $this->saveSetting($key, $value);
        }

        // Only the copy up() made; a platform key entered on its own stays
        if ($connection->secret_key !== null) {
            DB::table('settings')
                ->where('key', 'stripe_platform_secret_key')
                ->where('value', $connection->secret_key)
                ->delete();
        }
    }

    /**
     * A sign-in mode stays behind when a key is typed in afterwards. The secret
     * key is what was used, so another access token no longer describes it.
     */
    private function signedIn(Collection $settings, ?string $plainSecretKey): bool
    {
        if (($settings['stripe_connection_mode'] ?? null) !== 'oauth') {
            return false;
        }

        $token = $this->readable($settings, 'stripe_oauth_access_token');

        return $token === null || $plainSecretKey === null || Crypt::decryptString($token) === $plainSecretKey;
    }

    /** The encrypted value of a setting, or null when this installation cannot decrypt it. */
    private function readable(Collection $settings, string $key): ?string
    {
        $encrypted = $settings[$key] ?? null;

        if (empty($encrypted)) {
            return null;
        }

        if ($this->decrypted($encrypted) === null) {
            Log::warning('A Stripe setting could not be decrypted and was left out of the connection.', ['setting' => $key]);

            return null;
        }

        return $encrypted;
    }

    private function decrypted(?string $encrypted): ?string
    {
        if (empty($encrypted)) {
            return null;
        }

        try {
            return Crypt::decryptString($encrypted);
        } catch (DecryptException) {
            return null;
        }
    }

    private function saveSetting(string $key, string $value): void
    {
        DB::table('settings')->updateOrInsert(
            ['key' => $key],
            ['value' => $value, 'created_at' => now(), 'updated_at' => now()]
        );
    }
};

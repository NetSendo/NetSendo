<?php

namespace Tests\Feature\Stripe;

use App\Models\Setting;
use App\Models\StripeConnection;
use App\Models\User;
use App\Models\Webinar;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Stripe keys of an installation used to live in the settings; they become its
 * first Stripe connection, with every product and payment.
 */
class StripeConnectionMigrationTest extends TestCase
{
    use RefreshDatabase;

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

    private const ENCRYPTED_KEYS = [
        'stripe_secret_key',
        'stripe_webhook_secret',
        'stripe_oauth_access_token',
        'stripe_oauth_refresh_token',
        'stripe_platform_secret_key',
    ];

    private Migration $table;

    private Migration $data;

    protected function setUp(): void
    {
        parent::setUp();

        $this->table = require database_path('migrations/2026_12_31_100000_create_stripe_connections_table.php');
        $this->data = require database_path('migrations/2026_12_31_100001_add_stripe_connection_to_stripe_tables.php');
    }

    public function test_old_settings_become_the_first_connection(): void
    {
        $this->rollBack();
        $member = User::factory()->create();
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $member->forceFill(['admin_user_id' => $owner->id])->save();
        $this->settings([
            'stripe_publishable_key' => 'pk_test_1',
            'stripe_secret_key' => 'sk_test_1',
            'stripe_webhook_secret' => 'whsec_test',
        ]);
        [$productId, $transactionId] = $this->sale($other);
        $webinarProductId = $this->webinarProduct($other, $productId);

        $this->migrate();

        $connection = StripeConnection::sole();
        $this->assertSame($owner->id, $connection->user_id);
        $this->assertSame('Stripe', $connection->name);
        $this->assertSame('api_key', $connection->mode);
        $this->assertFalse($connection->livemode);
        $this->assertTrue($connection->answers_legacy_url);
        $this->assertNull($connection->stripe_account_id);
        $this->assertNull($connection->account_key);
        $this->assertNull($connection->disconnected_at);
        $this->assertNotNull($connection->created_at);
        $this->assertSame('pk_test_1', $connection->publishable_key);
        $this->assertSame('sk_test_1', $connection->secret_key);
        $this->assertSame('whsec_test', $connection->webhook_secret);
        $this->assertSame('whsec_test', $connection->legacy_webhook_secret);
        $this->assertSame(40, strlen($connection->webhook_key));
        $this->assertSame([$connection->id], DB::table('stripe_products')->pluck('stripe_connection_id')->all());
        $this->assertSame([$connection->id], DB::table('stripe_transactions')->pluck('stripe_connection_id')->all());
        $this->assertSame(0, Setting::whereIn('key', self::OLD_KEYS)->count());
        $this->assertNull(Setting::where('key', 'stripe_platform_secret_key')->first());
        // Adding the columns must not cut the links that already exist
        $this->assertEquals($productId, DB::table('stripe_transactions')->where('id', $transactionId)->value('stripe_product_id'));
        $this->assertEquals($productId, DB::table('webinar_products')->where('id', $webinarProductId)->value('stripe_product_id'));
    }

    public function test_oauth_settings_keep_the_account_and_the_mode(): void
    {
        $this->rollBack();
        User::factory()->create();
        $this->settings([
            'stripe_connection_mode' => 'oauth',
            'stripe_oauth_stripe_user_id' => 'acct_1',
            'stripe_oauth_refresh_token' => 'rt_1',
            'stripe_oauth_access_token' => 'sk_live_1',
            'stripe_secret_key' => 'sk_live_1',
            'stripe_client_id' => 'ca_1',
        ]);

        $this->migrate();

        $connection = StripeConnection::sole();
        $this->assertSame('oauth', $connection->mode);
        $this->assertSame('acct_1', $connection->stripe_account_id);
        $this->assertSame('acct_1:live', $connection->account_key);
        $this->assertTrue($connection->livemode);
        $this->assertSame('rt_1', $connection->refresh_token);
        $this->assertSame('sk_live_1', $connection->secret_key);
        // An access token of a connected account is not the key of the platform
        $this->assertNull(Setting::where('key', 'stripe_platform_secret_key')->first());
    }

    public function test_installation_without_stripe_gets_no_connection(): void
    {
        $this->rollBack();
        $owner = User::factory()->create();
        $this->sale($owner);

        $this->migrate();

        $this->assertSame(0, StripeConnection::count());
        $this->assertSame([null], DB::table('stripe_products')->pluck('stripe_connection_id')->all());
        $this->assertSame([null], DB::table('stripe_transactions')->pluck('stripe_connection_id')->all());
    }

    public function test_key_that_cannot_be_read_still_gives_a_connection(): void
    {
        $this->rollBack();
        $owner = User::factory()->create();
        Setting::create(['key' => 'stripe_secret_key', 'value' => 'not encrypted']);
        $this->sale($owner);

        $this->migrate();

        $connection = StripeConnection::sole();
        $this->assertNull($connection->secret_key);
        $this->assertSame([$connection->id], DB::table('stripe_products')->pluck('stripe_connection_id')->all());
    }

    public function test_platform_key_is_kept_for_sign_in_with_stripe(): void
    {
        $this->rollBack();
        User::factory()->create();
        $this->settings(['stripe_secret_key' => 'sk_test_1', 'stripe_client_id' => 'ca_1']);
        $encrypted = Setting::where('key', 'stripe_secret_key')->value('value');

        $this->migrate();

        $this->assertSame($encrypted, Setting::where('key', 'stripe_platform_secret_key')->value('value'));
        $this->assertSame('ca_1', Setting::where('key', 'stripe_client_id')->value('value'));
    }

    public function test_rolling_back_restores_the_settings(): void
    {
        $this->rollBack();
        $owner = User::factory()->create();
        $this->settings([
            'stripe_publishable_key' => 'pk_test_1',
            'stripe_secret_key' => 'sk_test_1',
            'stripe_webhook_secret' => 'whsec_test',
            'stripe_connection_mode' => 'oauth',
            'stripe_oauth_access_token' => 'sk_test_1',
            'stripe_oauth_refresh_token' => 'rt_1',
            'stripe_oauth_stripe_user_id' => 'acct_1',
            'stripe_oauth_publishable_key' => 'pk_test_1',
        ]);
        $before = $this->readSettings();
        [$productId, $transactionId] = $this->sale($owner);
        $this->migrate();

        $this->rollBack();

        $this->assertEquals($before, $this->readSettings());
        $this->assertFalse(Schema::hasTable('stripe_connections'));
        $this->assertFalse(Schema::hasColumn('stripe_products', 'stripe_connection_id'));
        $this->assertFalse(Schema::hasColumn('stripe_transactions', 'stripe_connection_id'));
        $this->assertEquals($productId, DB::table('stripe_transactions')->where('id', $transactionId)->value('stripe_product_id'));

        // With a plain key none of the sign-in settings come into being
        Setting::query()->delete();
        $this->settings(['stripe_secret_key' => 'sk_test_1', 'stripe_client_id' => 'ca_1']);
        $before = $this->readSettings();
        $this->migrate();
        $this->rollBack();
        $this->assertEquals($before, $this->readSettings());
    }

    public function test_interrupted_run_can_be_repeated(): void
    {
        $this->rollBack();
        $owner = User::factory()->create();
        $this->settings(['stripe_secret_key' => 'sk_test_1']);
        $this->sale($owner);

        $this->migrate();
        $shape = $this->shape();
        $this->migrate();

        $this->assertSame(1, StripeConnection::count());
        $this->assertEquals($shape, $this->shape());

        $this->rollBack();
        $this->rollBack();
        $this->migrate();
        $this->assertEquals($shape, $this->shape());
    }

    /** MySQL adds the indexes and keys of a new table one by one. */
    public function test_table_without_its_indexes_is_completed(): void
    {
        $complete = $this->shape();
        $this->rollBack();
        Schema::create('stripe_connections', function ($table) {
            $table->id();
            $table->foreignId('user_id');
            $table->string('webhook_key', 40);
            $table->string('account_key', 80)->nullable();
        });

        $this->table->up();

        $this->assertEquals($complete['stripe_connections']['indexes'], $this->shape(['stripe_connections'])['stripe_connections']['indexes']);
        $this->assertEquals($complete['stripe_connections']['foreign_keys'], $this->shape(['stripe_connections'])['stripe_connections']['foreign_keys']);
    }

    private function migrate(): void
    {
        $this->table->up();
        $this->data->up();
    }

    private function rollBack(): void
    {
        $this->data->down();
        $this->table->down();
    }

    private function shape(array $tables = ['stripe_connections', 'stripe_products', 'stripe_transactions']): array
    {
        return collect($tables)->mapWithKeys(fn (string $table) => [$table => [
            'columns' => collect(Schema::getColumns($table))->pluck('name')->sort()->values()->all(),
            'indexes' => collect(Schema::getIndexes($table))->sortBy('name')->values()->all(),
            'foreign_keys' => collect(Schema::getForeignKeys($table))
                ->map(fn (array $key) => [$key['columns'], $key['foreign_table'], $key['on_delete']])
                ->sort()->values()->all(),
        ]])->all();
    }

    private function settings(array $values): void
    {
        foreach ($values as $key => $value) {
            Setting::create([
                'key' => $key,
                'value' => in_array($key, self::ENCRYPTED_KEYS, true) ? Crypt::encryptString($value) : $value,
            ]);
        }
    }

    /** @return array<string, string> every setting, readable */
    private function readSettings(): array
    {
        return Setting::pluck('value', 'key')
            ->map(fn (string $value, string $key) => in_array($key, self::ENCRYPTED_KEYS, true)
                ? Crypt::decryptString($value)
                : $value)
            ->all();
    }

    /** @return array{int, int} a product and a payment for it, as stored before connections */
    private function sale(User $owner): array
    {
        $productId = DB::table('stripe_products')->insertGetId([
            'user_id' => $owner->id,
            'name' => 'Course',
            'price' => 1000,
        ]);

        return [$productId, DB::table('stripe_transactions')->insertGetId([
            'user_id' => $owner->id,
            'stripe_product_id' => $productId,
            'amount' => 1000,
        ])];
    }

    private function webinarProduct(User $owner, int $productId): int
    {
        $webinarId = Webinar::create(['user_id' => $owner->id, 'name' => 'Demo', 'slug' => 'demo', 'type' => 'auto'])->id;

        return DB::table('webinar_products')->insertGetId([
            'webinar_id' => $webinarId,
            'name' => 'Offer',
            'price' => 10,
            'stripe_product_id' => $productId,
        ]);
    }
}

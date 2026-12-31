<?php

namespace Tests\Feature\Stripe;

use App\Models\Setting;
use App\Models\StripeConnection;
use App\Models\StripeProduct;
use App\Models\StripeTransaction;
use App\Models\User;
use App\Services\Stripe\StripeConnections;
use App\Services\Stripe\StripeConnectionUnusable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Stripe\Util\ApiVersion;
use Tests\TestCase;

class StripeConnectionShapeTest extends TestCase
{
    use RefreshDatabase;

    private const SECRETS = ['secret_key', 'refresh_token', 'webhook_secret', 'legacy_webhook_secret'];

    public function test_secrets_are_encrypted_at_rest_and_hidden(): void
    {
        $connection = $this->connection(User::factory()->create(), array_fill_keys(self::SECRETS, 'sk_test_1'));

        $raw = DB::table('stripe_connections')->where('id', $connection->id)->first();
        foreach (self::SECRETS as $secret) {
            $this->assertNotSame('sk_test_1', $raw->{$secret}, $secret);
            $this->assertSame('sk_test_1', $connection->fresh()->{$secret}, $secret);
            $this->assertArrayNotHasKey($secret, $connection->fresh()->toArray());
        }
    }

    public function test_same_stripe_account_and_mode_cannot_be_active_twice(): void
    {
        $owner = User::factory()->create();
        $first = $this->connection($owner, ['stripe_account_id' => 'acct_1']);

        try {
            $this->connection($owner, ['stripe_account_id' => 'acct_1']);
            $this->fail('A second active connection of one Stripe account was stored.');
        } catch (UniqueConstraintViolationException) {
        }

        $this->connection($owner, ['stripe_account_id' => 'acct_1', 'livemode' => false]);

        $first->update(['disconnected_at' => now()]);
        $this->assertNull($first->fresh()->account_key);
        $this->assertSame('acct_1:live', $this->connection($owner, ['stripe_account_id' => 'acct_1'])->account_key);

        $this->connection($owner);
        $this->connection($owner);
        $this->assertSame(5, StripeConnection::count());
    }

    public function test_account_scope_covers_the_owner_and_the_team(): void
    {
        $owner = User::factory()->create();
        $member = User::factory()->create(['admin_user_id' => $owner->id]);
        $otherOwner = User::factory()->create();
        $first = $this->connection($owner);
        $second = $this->connection($owner);
        $this->connection($owner, ['disconnected_at' => now()]);
        StripeConnection::whereKey($second->id)->update(['created_at' => now()->subDay()]);

        $connections = app(StripeConnections::class);

        $this->assertSame([$second->id, $first->id], $connections->forAccount($member)->modelKeys());
        $this->assertCount(0, $connections->forAccount($otherOwner));
        $this->assertTrue($connections->findForAccount($member, $first->id)->is($first));
        $this->assertNull($connections->findForAccount($otherOwner, $first->id));
        $this->assertTrue($first->owner->is($owner));
    }

    public function test_usable_by_picks_the_only_connection(): void
    {
        $owner = User::factory()->create();
        $member = User::factory()->create(['admin_user_id' => $owner->id]);
        $connections = app(StripeConnections::class);
        $this->assertNull($connections->usableBy($owner, null));

        $only = $this->connection($owner);
        $foreign = $this->connection(User::factory()->create());
        $disconnected = $this->connection($owner, ['disconnected_at' => now()]);

        $this->assertTrue($connections->usableBy($member, null)->is($only));
        $this->assertTrue($connections->usableBy($member, $only->id)->is($only));
        $this->assertNull($connections->usableBy($owner, $foreign->id));
        $this->assertNull($connections->usableBy($owner, $disconnected->id));

        $second = $this->connection($owner);
        $this->assertNull($connections->usableBy($owner, null));
        $this->assertTrue($connections->usableBy($owner, $second->id)->is($second));
    }

    public function test_connections_are_found_by_webhook_key_and_old_url(): void
    {
        $owner = User::factory()->create();
        $connections = app(StripeConnections::class);
        $plain = $this->connection($owner);
        $this->assertNull($connections->legacy());

        $old = $this->connection($owner, ['answers_legacy_url' => true]);

        $this->assertSame(40, strlen($plain->webhook_key));
        $this->assertNotSame($plain->webhook_key, $old->webhook_key);
        $this->assertTrue($connections->byWebhookKey($plain->webhook_key)->is($plain));
        $this->assertNull($connections->byWebhookKey('unknown'));
        $this->assertTrue($connections->legacy()->is($old));

        $old->update(['disconnected_at' => now()]);
        $this->assertNull($connections->legacy());
    }

    public function test_client_uses_the_key_of_the_connection(): void
    {
        config(['services.stripe.secret' => null]);
        $owner = User::factory()->create();
        $connections = app(StripeConnections::class);
        $byKey = $this->connection($owner, ['secret_key' => 'sk_test_own', 'stripe_account_id' => 'acct_1']);
        $byOAuth = $this->connection($owner, [
            'mode' => StripeConnection::MODE_OAUTH,
            'secret_key' => 'sk_test_token',
            'stripe_account_id' => 'acct_2',
        ]);

        $client = $connections->client($byOAuth);
        $this->assertNull($connections->platformSecret());
        $this->assertSame('sk_test_token', $client->getApiKey());
        $this->assertNull($client->getStripeAccount());
        $this->assertSame(ApiVersion::CURRENT, $client->getStripeVersion());

        Setting::create(['key' => 'stripe_platform_secret_key', 'value' => Crypt::encryptString('sk_test_platform')]);
        $client = $connections->client($byOAuth);
        $this->assertSame('sk_test_platform', $client->getApiKey());
        $this->assertSame('acct_2', $client->getStripeAccount());
        $this->assertSame('sk_test_own', $connections->client($byKey)->getApiKey());
        $this->assertNull($connections->client($byKey)->getStripeAccount());

        config(['services.stripe.secret' => 'sk_test_env']);
        $this->assertSame('sk_test_env', $connections->platformSecret());
    }

    public function test_client_of_a_disconnected_connection_is_refused(): void
    {
        $connection = $this->connection(User::factory()->create(), [
            'secret_key' => 'sk_test_1',
            'disconnected_at' => now(),
        ]);

        $this->expectException(StripeConnectionUnusable::class);
        app(StripeConnections::class)->client($connection);
    }

    public function test_client_without_a_readable_key_is_refused(): void
    {
        $owner = User::factory()->create();
        $unreadable = $this->connection($owner);
        DB::table('stripe_connections')->where('id', $unreadable->id)->update(['secret_key' => 'not encrypted']);

        foreach ([$this->connection($owner), $unreadable->fresh()] as $connection) {
            try {
                app(StripeConnections::class)->client($connection);
                $this->fail('A client was built without a key.');
            } catch (StripeConnectionUnusable) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_products_and_transactions_name_their_connection(): void
    {
        $owner = User::factory()->create();
        $connection = $this->connection($owner, ['livemode' => false]);
        $product = StripeProduct::create([
            'user_id' => $owner->id,
            'name' => 'Course',
            'price' => 1000,
            'stripe_connection_id' => $connection->id,
        ]);
        $transaction = StripeTransaction::create([
            'user_id' => $owner->id,
            'amount' => 1000,
            'stripe_connection_id' => $connection->id,
        ]);

        $this->assertTrue($product->fresh()->stripeConnection->is($connection));
        $this->assertTrue($transaction->fresh()->stripeConnection->is($connection));
        $this->assertSame([$product->id], $connection->products()->pluck('id')->all());
        $this->assertSame([$transaction->id], $connection->transactions()->pluck('id')->all());
        $this->assertSame('https://dashboard.stripe.com/test/payments/pi_1', $connection->dashboardUrl('payments/pi_1'));
        $connection->livemode = true;
        $this->assertSame('https://dashboard.stripe.com/payments/pi_1', $connection->dashboardUrl('payments/pi_1'));

        $connection->delete();
        $this->assertNull($product->fresh()->stripe_connection_id);
        $this->assertNull($transaction->fresh()->stripe_connection_id);
    }

    private function connection(User $owner, array $attributes = []): StripeConnection
    {
        return StripeConnection::create(['user_id' => $owner->id, 'name' => 'Stripe', ...$attributes]);
    }
}

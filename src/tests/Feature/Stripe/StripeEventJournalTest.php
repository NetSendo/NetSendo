<?php

namespace Tests\Feature\Stripe;

use App\Jobs\DispatchWebhookJob;
use App\Models\RevenueEvent;
use App\Models\SalesFunnel;
use App\Models\StripeConnection;
use App\Models\StripeEvent;
use App\Models\StripeProduct;
use App\Models\StripeTransaction;
use App\Models\User;
use App\Models\Webhook;
use App\Services\AffiliateConversionService;
use App\Services\Sales\SalesLedger;
use App\Services\SalesFunnelService;
use App\Services\Stripe\StripeEventJournal;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Mockery\MockInterface;
use RuntimeException;
use Tests\Feature\Stripe\Concerns\TalksToStripe;
use Tests\TestCase;

/**
 * Every event Stripe sends to a connection is listed once, with what became of it.
 */
class StripeEventJournalTest extends TestCase
{
    use RefreshDatabase;
    use TalksToStripe;

    private StripeConnection $connection;

    private StripeProduct $product;

    private MockInterface $affiliates;

    private MockInterface $funnels;

    protected function setUp(): void
    {
        parent::setUp();

        $owner = User::factory()->create();
        $this->connection = $this->stripeConnection(['user_id' => $owner->id]);
        $this->product = StripeProduct::create([
            'user_id' => $owner->id,
            'stripe_connection_id' => $this->connection->id,
            'name' => 'Course',
            'price' => 49700,
            'currency' => 'PLN',
            'sales_funnel_id' => SalesFunnel::create(['user_id' => $owner->id, 'name' => 'Course funnel'])->id,
        ]);

        Queue::fake([DispatchWebhookJob::class]);
        Webhook::create([
            'user_id' => $owner->id,
            'name' => 'Shop',
            'url' => 'https://example.com/hook',
            'events' => ['stripe.purchase_completed'],
            'is_active' => true,
        ]);
        $this->affiliates = $this->spy(AffiliateConversionService::class);
        $this->funnels = $this->spy(SalesFunnelService::class);
    }

    public function test_event_delivered_twice_is_handled_once(): void
    {
        $event = $this->checkout();

        $this->deliver($event, $this->connection)->assertOk();
        $this->deliver($event, $this->connection)->assertOk();

        $entry = StripeEvent::sole();
        $this->assertSame($this->connection->id, $entry->stripe_connection_id);
        $this->assertSame('evt_1', $entry->event_id);
        $this->assertSame('checkout.session.completed', $entry->type);
        $this->assertSame('cs_1', $entry->object_id);
        $this->assertSame($event['created'], $entry->occurred_at->getTimestamp());
        $this->assertSame(StripeEvent::STATE_ACCEPTED, $entry->state);
        $this->assertNull($entry->reason);
        $this->assertSame(1, $entry->attempts);
        $this->assertNotNull($entry->processed_at);

        $this->assertSame(1, StripeTransaction::count());
        Queue::assertPushedTimes(DispatchWebhookJob::class, 1);
        $this->funnels->shouldHaveReceived('processPurchase')->once();
        $this->affiliates->shouldHaveReceived('processStripeCheckoutSession')->once();
    }

    public function test_failed_handling_is_kept_as_an_error_and_can_be_repeated(): void
    {
        $ledger = $this->mock(SalesLedger::class);
        $ledger->shouldReceive('lockAccount');
        $ledger->shouldReceive('syncTransaction')->andThrow(new RuntimeException('anna@example.com'));

        $this->deliver($this->checkout(), $this->connection)->assertStatus(500);

        $entry = StripeEvent::sole();
        $this->assertSame(StripeEvent::STATE_ERROR, $entry->state);
        $this->assertSame('RuntimeException', $entry->reason);
        $this->assertSame('cs_1', $entry->object_id);
        $this->assertSame(1, $entry->attempts);
        $this->assertNull($entry->processed_at);

        $this->app->forgetInstance(SalesLedger::class);
        $this->deliver($this->checkout(), $this->connection)->assertOk();

        $entry = StripeEvent::sole();
        $this->assertSame(StripeEvent::STATE_ACCEPTED, $entry->state);
        $this->assertNull($entry->reason);
        $this->assertSame(2, $entry->attempts);
        $this->assertSame(1, RevenueEvent::count());
    }

    public function test_event_type_nobody_handles_is_listed_as_skipped(): void
    {
        $this->deliver($this->event('evt_2', 'customer.created', ['id' => 'cus_1']), $this->connection)->assertOk();

        $entry = StripeEvent::sole();
        $this->assertSame(StripeEvent::STATE_SKIPPED, $entry->state);
        $this->assertSame(StripeEvent::REASON_NOT_HANDLED, $entry->reason);
        $this->assertSame('cus_1', $entry->object_id);
    }

    public function test_unpaid_session_is_listed_as_not_paid(): void
    {
        $this->deliver($this->checkout(['payment_status' => 'unpaid']), $this->connection)->assertOk();

        $this->assertSame(StripeEvent::REASON_NOT_PAID, StripeEvent::sole()->reason);
    }

    public function test_each_connection_lists_an_event_of_its_own(): void
    {
        $other = $this->stripeConnection();
        $event = $this->checkout();

        // The product is not sold by the other connection, which must not take the event away
        $this->deliver($event, $other)->assertOk();
        $this->deliver($event, $this->connection)->assertOk();

        $this->assertSame(
            [$other->id => StripeEvent::STATE_SKIPPED, $this->connection->id => StripeEvent::STATE_ACCEPTED],
            StripeEvent::orderBy('id')->pluck('state', 'stripe_connection_id')->all()
        );
        $this->assertSame(1, StripeTransaction::count());
    }

    public function test_journal_keeps_no_address(): void
    {
        $this->deliver($this->checkout(), $this->connection)->assertOk();

        $row = (array) StripeEvent::query()->toBase()->sole();
        $this->assertStringNotContainsString('anna@example.com', json_encode($row));
        $this->assertStringNotContainsString('Anna', json_encode($row));
    }

    public function test_busy_connection_asks_stripe_to_come_back(): void
    {
        $this->app->instance(StripeEventJournal::class, new StripeEventJournal(waitSeconds: 1));
        $held = Cache::lock("stripe:connection:{$this->connection->id}", 30);
        $this->assertTrue($held->get());

        $this->deliver($this->checkout(), $this->connection)->assertStatus(503);

        $this->assertSame(0, StripeEvent::count());
        $this->assertSame(0, StripeTransaction::count());

        $held->release();
        $this->deliver($this->checkout(), $this->connection)->assertOk();
        $this->assertSame(1, StripeTransaction::count());
    }

    public function test_real_length_session_id_fits_the_journal(): void
    {
        // Live and test sessions have 66 characters. Only MySQL refuses what does not fit.
        $sessionId = 'cs_test_' . str_repeat('a', 58);

        $this->deliver($this->checkout(['id' => $sessionId]), $this->connection)->assertOk();

        $entry = StripeEvent::sole();
        $this->assertSame(StripeEvent::STATE_ACCEPTED, $entry->state);
        $this->assertSame($sessionId, $entry->object_id);
    }

    public function test_long_event_type_is_cut_to_the_column(): void
    {
        $type = str_repeat('a', 100);

        $this->deliver($this->event('evt_long', $type, ['id' => 'cus_1']), $this->connection)->assertOk();

        $this->assertSame(substr($type, 0, 80), StripeEvent::sole()->type);
    }

    public function test_outcome_that_cannot_be_written_is_kept_as_an_error(): void
    {
        $failed = false;
        StripeEvent::updating(function (StripeEvent $entry) use (&$failed) {
            if (!$failed && $entry->state === StripeEvent::STATE_ACCEPTED) {
                $failed = true;
                throw new RuntimeException('not written');
            }
        });

        $this->deliver($this->checkout(), $this->connection)->assertStatus(500);

        $entry = StripeEvent::sole();
        $this->assertSame(StripeEvent::STATE_ERROR, $entry->state);
        $this->assertSame('RuntimeException', $entry->reason);
        $this->assertNull($entry->processed_at);

        $this->deliver($this->checkout(), $this->connection)->assertOk();

        $this->assertSame(StripeEvent::STATE_ACCEPTED, StripeEvent::sole()->state);
        $this->funnels->shouldHaveReceived('processPurchase')->once();
    }

    public function test_event_on_the_old_and_the_own_address_is_handled_once(): void
    {
        $this->connection->update(['answers_legacy_url' => true, 'legacy_webhook_secret' => 'whsec_old']);
        $event = $this->checkout();

        $this->deliver($event, secret: 'whsec_old')->assertOk();
        $this->deliver($event, $this->connection)->assertOk();

        $this->assertSame(1, StripeEvent::sole()->attempts);
        $this->assertSame(1, StripeTransaction::count());
        Queue::assertPushedTimes(DispatchWebhookJob::class, 1);
        $this->funnels->shouldHaveReceived('processPurchase')->once();
        $this->affiliates->shouldHaveReceived('processStripeCheckoutSession')->once();
    }

    public function test_events_older_than_90_days_are_pruned(): void
    {
        foreach (['evt_old' => 91, 'evt_recent' => 89] as $id => $days) {
            StripeEvent::create([
                'stripe_connection_id' => $this->connection->id,
                'event_id' => $id,
                'type' => 'charge.refunded',
                'occurred_at' => now()->subDays($days),
                'state' => StripeEvent::STATE_ACCEPTED,
            ]);
        }

        $this->artisan('stripe:prune')->assertSuccessful();

        $this->assertSame(['evt_recent'], StripeEvent::pluck('event_id')->all());
    }

    public function test_interrupted_migration_can_run_again(): void
    {
        $migration = require database_path('migrations/2026_12_31_100010_create_stripe_events_table.php');

        Schema::table('stripe_events', function (Blueprint $table) {
            $table->dropUnique(['stripe_connection_id', 'event_id']);
        });
        $migration->up();
        $migration->up();

        $this->assertTrue(Schema::hasIndex('stripe_events', ['stripe_connection_id', 'event_id'], 'unique'));
        $this->assertTrue(Schema::hasIndex('stripe_events', ['stripe_connection_id', 'occurred_at']));
    }

    private function checkout(array $session = []): array
    {
        static $created;
        $created ??= time() - 60;

        return $this->event('evt_1', 'checkout.session.completed', $session + [
            'id' => 'cs_1',
            'object' => 'checkout.session',
            'amount_total' => 49700,
            'currency' => 'pln',
            'customer_details' => ['email' => 'anna@example.com', 'name' => 'Anna Nowak'],
            'metadata' => ['netsendo_product_id' => (string) $this->product->id],
            'mode' => 'payment',
            'payment_intent' => 'pi_1',
            'payment_status' => 'paid',
        ], $created);
    }
}

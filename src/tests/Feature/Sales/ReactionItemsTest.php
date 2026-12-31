<?php

namespace Tests\Feature\Sales;

use App\Jobs\SweepErasedPerson;
use App\Models\SalesReactionItem;
use App\Models\StripeConnection;
use App\Models\Subscriber;
use App\Models\User;
use App\Services\ErasureRequestService;
use App\Services\Sales\ReactionFacts;
use App\Services\Sales\ReactionItems;
use Carbon\CarbonInterface;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * What did not get paid waits as an item for the owner to react to, once.
 */
class ReactionItemsTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(now()->startOfSecond());
        $this->owner = User::factory()->create();
    }

    public function test_same_key_opens_one_item(): void
    {
        $first = $this->items()->open($this->facts());
        $second = $this->items()->open($this->facts());

        $this->assertSame($first->id, $second->id);
        $item = SalesReactionItem::sole();
        $this->assertSame(SalesReactionItem::STATE_OPEN, $item->state);
        $this->assertSame(SalesReactionItem::KIND_PAYMENT_FAILED, $item->kind);
        $this->assertSame('stripe', $item->source);
        $this->assertSame('anna@example.com', $item->customer_email);
        $this->assertSame(5000, $item->amount);
        $this->assertSame('PLN', $item->currency);
    }

    public function test_open_item_takes_the_newer_amount_and_deadline(): void
    {
        $this->items()->open($this->facts(amount: 5000, dueAt: now()->addDay(), occurredAt: now()->subHour()));
        $this->items()->open($this->facts(amount: 4000, dueAt: now()->addDays(3)));
        // An older delivery arriving late changes nothing
        $this->items()->open($this->facts(amount: 9000, dueAt: now()->addDays(9), occurredAt: now()->subDay()));

        $item = SalesReactionItem::sole();
        $this->assertSame(4000, $item->amount);
        $this->assertEquals(now()->addDays(3), $item->due_at);
        $this->assertEquals(now(), $item->occurred_at);
    }

    public function test_resolved_item_is_not_reopened(): void
    {
        $this->items()->open($this->facts(occurredAt: now()->subHour()));

        $this->assertTrue($this->items()->resolve('stripe:pi_1:failed', 'paid'));
        $this->assertFalse($this->items()->resolve('stripe:pi_1:failed', 'other'));
        $this->items()->open($this->facts(amount: 9000));

        $item = SalesReactionItem::sole();
        $this->assertSame(SalesReactionItem::STATE_RESOLVED, $item->state);
        $this->assertSame('paid', $item->resolution);
        $this->assertEquals(now(), $item->resolved_at);
        $this->assertSame(5000, $item->amount);
    }

    public function test_matching_items_are_resolved_by_kind_address_and_amount(): void
    {
        $expired = fn (string $key, array $values = []) => $this->items()->open($this->facts(
            ...$values + ['key' => $key, 'kind' => SalesReactionItem::KIND_CHECKOUT_EXPIRED, 'connectionId' => null],
        ));
        $expired('a', ['email' => 'Anna@Example.com']);
        $expired('b', ['email' => 'jan@example.com']);
        $expired('c', ['amount' => 100]);
        $connection = DB::table('stripe_connections')->insertGetId(['user_id' => $this->owner->id, 'name' => 'S', 'webhook_key' => 'k']);
        $expired('d', ['connectionId' => $connection]);
        $expired('e', ['connectionId' => $connection, 'kind' => SalesReactionItem::KIND_PAYMENT_FAILED]);

        $resolved = $this->items()->resolveMatching(
            $connection, SalesReactionItem::KIND_CHECKOUT_EXPIRED, 'ANNA@example.com', 5000, 'paid', 'pln', now()
        );

        $this->assertSame(1, $resolved);
        $this->assertSame(['d'], SalesReactionItem::where('state', SalesReactionItem::STATE_RESOLVED)->pluck('external_key')->all());
    }

    public function test_matching_payment_closes_only_what_is_not_newer_than_it_in_its_currency(): void
    {
        $connection = DB::table('stripe_connections')->insertGetId(['user_id' => $this->owner->id, 'name' => 'S', 'webhook_key' => 'k']);
        $paidAt = now()->subDays(3);
        foreach ([
            'long_before' => $paidAt->copy()->subDays(20),
            'within_the_session' => $paidAt->copy()->addHours(24),
            'later' => $paidAt->copy()->addHours(24)->addSecond(),
        ] as $key => $occurredAt) {
            $this->items()->open($this->facts(key: $key, connectionId: $connection, occurredAt: $occurredAt));
        }
        $match = fn (string $currency) => $this->items()->resolveMatching(
            $connection, SalesReactionItem::KIND_PAYMENT_FAILED, 'anna@example.com', 5000, 'paid', $currency, $paidAt
        );

        $this->assertSame(0, $match('jpy'));
        $this->assertSame(2, $match('pln'));
        $this->assertSame(
            ['later'],
            SalesReactionItem::where('state', SalesReactionItem::STATE_OPEN)->pluck('external_key')->all()
        );
    }

    public function test_person_is_linked_within_the_account_only(): void
    {
        $member = User::factory()->create(['admin_user_id' => $this->owner->id]);
        $stranger = User::factory()->create();
        Subscriber::factory()->create(['user_id' => $stranger->id, 'email' => 'anna@example.com']);

        $this->items()->open($this->facts(key: 'a'));
        $own = Subscriber::factory()->create(['user_id' => $member->id, 'email' => 'anna@example.com']);
        $this->items()->open($this->facts(key: 'b'));

        $this->assertSame(
            ['a' => null, 'b' => $own->id],
            SalesReactionItem::orderBy('id')->pluck('subscriber_id', 'external_key')->all()
        );
        $this->assertSame(2, Subscriber::count());
    }

    public function test_long_values_fit_their_columns(): void
    {
        $key = 'stripe:cs_live_' . str_repeat('a', 58) . ':expired';

        $this->items()->open($this->facts(
            key: $key,
            email: str_repeat('a', 250) . '@example.com',
            name: str_repeat('ż', 300),
            product: str_repeat('p', 300),
            url: 'https://dashboard.stripe.com/' . str_repeat('u', 500),
        ));

        $item = SalesReactionItem::sole();
        $this->assertSame($key, $item->external_key);
        $this->assertNull($item->customer_email);
        $this->assertNull($item->provider_url);
        $this->assertSame(str_repeat('ż', 191), $item->customer_name);
        $this->assertSame(str_repeat('p', 191), $item->product_name);
    }

    public function test_items_of_an_erased_person_are_removed(): void
    {
        Storage::fake('local');
        $person = Subscriber::factory()->create(['user_id' => $this->owner->id, 'email' => 'old@example.com']);
        $this->items()->open($this->facts(key: 'linked_with_an_old_address', email: 'old@example.com'));
        $person->update(['email' => 'anna@example.com']);
        $this->items()->open($this->facts(key: 'linked'));
        $this->items()->open($this->facts(key: 'address_only', email: 'Anna@Example.com'));
        SalesReactionItem::where('external_key', 'address_only')->update(['subscriber_id' => null]);
        $this->items()->open($this->facts(key: 'other_person', email: 'jan@example.com'));
        $this->items()->open($this->facts(key: 'other_account', ownerId: User::factory()->create()->id));

        $service = app(ErasureRequestService::class);
        $request = $service->completeFromPanel($person, $this->owner);
        for ($run = 0; $run < 5 && !$request->refresh()->logs_cleaned_at; $run++) {
            SweepErasedPerson::dispatchSync($request->id, $request->sweep_run);
        }

        $this->assertNotNull($request->logs_cleaned_at);
        $this->assertSame(
            ['other_account', 'other_person'],
            SalesReactionItem::orderBy('external_key')->pluck('external_key')->all()
        );
    }

    public function test_only_an_item_closed_with_the_named_resolution_is_reopened(): void
    {
        $connection = StripeConnection::create(['user_id' => $this->owner->id, 'name' => 'Stripe']);
        foreach (['kept', 'paid', 'dismissed', 'other_connection'] as $key) {
            $this->items()->open($this->facts(key: $key, connectionId: $connection->id));
        }
        $this->items()->resolve('kept', 'kept');
        $this->items()->resolve('other_connection', 'kept');
        $this->items()->resolve('paid', 'paid');
        SalesReactionItem::where('external_key', 'dismissed')->update(['state' => SalesReactionItem::STATE_DISMISSED]);

        $this->assertFalse($this->items()->reopen('other_connection', 'kept', $connection->id + 1));
        $this->assertFalse($this->items()->reopen('paid', 'kept', $connection->id));
        $this->assertFalse($this->items()->reopen('dismissed', 'kept', $connection->id));
        $this->assertTrue($this->items()->reopen('kept', 'kept', $connection->id));

        $item = SalesReactionItem::where('external_key', 'kept')->sole();
        $this->assertSame(SalesReactionItem::STATE_OPEN, $item->state);
        $this->assertNull($item->resolution);
        $this->assertNull($item->resolved_at);
        $this->assertSame(1, SalesReactionItem::where('state', SalesReactionItem::STATE_OPEN)->count());
    }

    public function test_items_older_than_12_months_are_pruned(): void
    {
        $this->items()->open($this->facts(key: 'old', occurredAt: now()->subMonths(12)->subDay()));
        $this->items()->open($this->facts(key: 'kept', occurredAt: now()->subMonths(12)->addDay()));

        $this->artisan('stripe:prune')->assertSuccessful();

        $this->assertSame(['kept'], SalesReactionItem::pluck('external_key')->all());
    }

    public function test_interrupted_migration_can_run_again(): void
    {
        $migration = require database_path('migrations/2026_12_31_100030_create_sales_reaction_items_table.php');
        $complete = count(Schema::getIndexes('sales_reaction_items'));
        Schema::table('sales_reaction_items', fn (Blueprint $table) => $table->dropIndex(['customer_email']));

        $migration->up();
        $migration->up();

        $this->assertCount($complete, Schema::getIndexes('sales_reaction_items'));
        $this->assertTrue(Schema::hasIndex('sales_reaction_items', ['external_key'], 'unique'));
    }

    private function items(): ReactionItems
    {
        return app(ReactionItems::class);
    }

    private function facts(
        string $key = 'stripe:pi_1:failed',
        string $kind = SalesReactionItem::KIND_PAYMENT_FAILED,
        ?int $ownerId = null,
        ?int $connectionId = null,
        ?string $email = 'anna@example.com',
        ?string $name = 'Anna Nowak',
        ?string $product = 'Course',
        ?int $amount = 5000,
        ?CarbonInterface $dueAt = null,
        ?string $url = 'https://dashboard.stripe.com/payments/pi_1',
        ?CarbonInterface $occurredAt = null,
    ): ReactionFacts {
        return new ReactionFacts(
            ownerUserId: $ownerId ?? $this->owner->id,
            source: 'stripe',
            kind: $kind,
            externalKey: $key,
            connectionId: $connectionId,
            customerEmail: $email,
            customerName: $name,
            productName: $product,
            amountMinor: $amount,
            currency: 'PLN',
            dueAt: $dueAt,
            providerUrl: $url,
            occurredAt: $occurredAt ?? now(),
        );
    }
}

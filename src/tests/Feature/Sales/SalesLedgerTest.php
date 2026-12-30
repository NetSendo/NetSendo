<?php

namespace Tests\Feature\Sales;

use App\Models\EmailClick;
use App\Models\Funnel;
use App\Models\FunnelGoalConversion;
use App\Models\FunnelStep;
use App\Models\FunnelSubscriber;
use App\Models\Message;
use App\Models\PolarProduct;
use App\Models\PolarTransaction;
use App\Models\RevenueEvent;
use App\Models\StripeProduct;
use App\Models\StripeTransaction;
use App\Models\Subscriber;
use App\Models\TpayTransaction;
use App\Models\User;
use App\Services\Brain\RevenueEventService;
use App\Services\Sales\SalesLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class SalesLedgerTest extends TestCase
{
    use RefreshDatabase;

    // --- Gateway sales ---

    public function test_paid_transaction_becomes_one_sale_entry(): void
    {
        $transaction = $this->stripe(User::factory()->create());

        $created = $this->ledger()->syncTransaction($transaction);

        $this->assertCount(1, $created);
        $sale = RevenueEvent::sole();
        $this->assertTrue($sale->is($created[0]));
        $this->assertSame(RevenueEvent::KIND_SALE, $sale->kind);
        $this->assertSame(1000, $sale->amount);
        $this->assertSame('stripe', $sale->source);
        $this->assertSame((string) $transaction->id, $sale->source_id);
        $this->assertSame(RevenueEvent::PAYMENT_ONE_TIME, $sale->payment_kind);
        $this->assertSame(['gateway_status' => 'completed'], $sale->metadata);
        $this->assertSame(RevenueEvent::ATTRIBUTION_NONE, $sale->attribution_type);

        $this->assertSame([], $this->ledger()->syncTransaction($transaction));
        $this->assertSame(1, RevenueEvent::count());
    }

    public function test_booked_transaction_is_neither_inserted_nor_matched_again(): void
    {
        $transaction = $this->stripe(User::factory()->create(), ['customer_email' => 'anna@example.com']);
        $this->ledger()->syncTransaction($transaction);

        DB::enableQueryLog();
        $this->ledger()->syncTransaction($transaction);
        $queries = implode("\n", array_column(DB::getQueryLog(), 'query'));
        DB::disableQueryLog();

        $this->assertStringContainsString('revenue_events', $queries);
        $this->assertStringNotContainsString('insert', $queries);
        $this->assertStringNotContainsString('subscribers', $queries);
    }

    public function test_pending_and_zero_amount_create_nothing(): void
    {
        $owner = User::factory()->create();

        $this->assertSame([], $this->ledger()->syncTransaction($this->stripe($owner, ['status' => 'pending'])));
        $this->assertSame([], $this->ledger()->syncTransaction($this->stripe($owner, ['amount' => 0])));
        $this->assertSame(0, RevenueEvent::count());
    }

    public function test_sale_entry_describes_the_purchase(): void
    {
        $owner = User::factory()->create();
        $contact = $this->contact($owner, 'anna@example.com');
        $product = $this->stripeProduct($owner, 'Course');
        $transaction = $this->stripe($owner, [
            'stripe_product_id' => $product->id,
            'stripe_payment_intent_id' => 'pi_1',
            'customer_email' => 'Anna@Example.com',
            'customer_name' => 'Anna Nowak',
            'currency' => 'eur',
            'metadata' => ['mode' => 'subscription'],
        ]);
        $transaction->forceFill(['created_at' => '2026-12-01 10:00:00'])->save();

        [$sale] = $this->ledger()->syncTransaction($transaction);

        $sale->refresh();
        $this->assertSame($owner->id, $sale->user_id);
        $this->assertSame($contact->id, $sale->subscriber_id);
        $this->assertSame('anna@example.com', $sale->customer_email);
        $this->assertSame('Anna Nowak', $sale->customer_name);
        $this->assertSame('EUR', $sale->currency);
        $this->assertSame('Course', $sale->product_name);
        $this->assertSame(RevenueEvent::PAYMENT_SUBSCRIPTION_FIRST, $sale->payment_kind);
        $this->assertSame('https://dashboard.stripe.com/payments/pi_1', $sale->provider_url);
        $this->assertSame('2026-12-01 10:00:00', $sale->occurred_at->toDateTimeString());
    }

    public function test_contact_from_another_account_is_not_kept(): void
    {
        $foreign = $this->contact(User::factory()->create(), 'anna@example.com');
        $transaction = $this->stripe(User::factory()->create(), [
            'subscriber_id' => $foreign->id,
            'customer_email' => 'anna@example.com',
        ]);

        [$sale] = $this->ledger()->syncTransaction($transaction);

        $this->assertNull($sale->refresh()->subscriber_id);
    }

    public function test_long_names_are_cut_to_the_column(): void
    {
        $owner = User::factory()->create();
        $transaction = $this->stripe($owner, [
            'stripe_product_id' => $this->stripeProduct($owner, str_repeat('ż', 200))->id,
            'customer_name' => str_repeat('ł', 200),
        ]);

        [$sale] = $this->ledger()->syncTransaction($transaction);

        $sale->refresh();
        $this->assertSame(str_repeat('ż', 191), $sale->product_name);
        $this->assertSame(str_repeat('ł', 191), $sale->customer_name);
    }

    // --- Gateway refunds ---

    public function test_partial_refund_lowers_revenue_by_its_amount(): void
    {
        $transaction = $this->stripe(User::factory()->create());
        [$sale] = $this->ledger()->syncTransaction($transaction);

        $transaction->update(['amount_refunded' => 300]);
        $created = $this->ledger()->syncTransaction($transaction);

        $this->assertCount(1, $created);
        $refund = RevenueEvent::query()->refunds()->sole();
        $this->assertTrue($refund->is($created[0]));
        $this->assertSame(-300, $refund->amount);
        $this->assertSame('stripe', $refund->source);
        $this->assertSame("{$transaction->id}:refund:300", $refund->source_id);
        $this->assertSame($sale->id, $refund->refund_of_id);
        $this->assertSame(700, (int) RevenueEvent::money()->sum('amount'));

        $this->assertSame([], $this->ledger()->syncTransaction($transaction));
        $this->assertSame(2, RevenueEvent::count());
    }

    public function test_second_partial_refund_books_only_the_difference(): void
    {
        $transaction = $this->stripe(User::factory()->create(), ['amount_refunded' => 300]);
        $this->ledger()->syncTransaction($transaction);

        $transaction->update(['amount_refunded' => 500]);
        [$refund] = $this->ledger()->syncTransaction($transaction);

        $this->assertSame(-200, $refund->amount);
        $this->assertSame("{$transaction->id}:refund:500", $refund->source_id);
        $this->assertSame(-500, (int) RevenueEvent::query()->refunds()->sum('amount'));
    }

    public function test_refunds_never_exceed_the_sale(): void
    {
        $transaction = $this->stripe(User::factory()->create(), ['amount_refunded' => 300]);
        $this->ledger()->syncTransaction($transaction);

        $transaction->update(['amount_refunded' => 1500]);
        $this->ledger()->syncTransaction($transaction);

        $this->assertSame(-1000, (int) RevenueEvent::query()->refunds()->sum('amount'));
    }

    public function test_refund_copies_person_and_attribution(): void
    {
        $owner = User::factory()->create();
        $contact = $this->contact($owner, 'anna@example.com');
        $message = $this->click($owner, $contact);
        $transaction = $this->stripe($owner, [
            'stripe_product_id' => $this->stripeProduct($owner, 'Course')->id,
            'customer_email' => 'anna@example.com',
            'customer_name' => 'Anna Nowak',
            'currency' => 'EUR',
        ]);
        [$sale] = $this->ledger()->syncTransaction($transaction);

        $transaction->update(['amount_refunded' => 1000, 'status' => 'refunded']);
        [$refund] = $this->ledger()->syncTransaction($transaction);

        $sale->refresh();
        $refund->refresh();
        $this->assertSame($contact->id, $refund->subscriber_id);
        $this->assertSame($message->id, $refund->attributed_message_id);
        $this->assertSame(RevenueEvent::ATTRIBUTION_LAST_CLICK, $refund->attribution_type);
        $copied = [
            'user_id', 'subscriber_id', 'customer_email', 'customer_name', 'currency', 'product_name',
            'attribution_type', 'attributed_message_id', 'attributed_funnel_id', 'attributed_at',
        ];
        $this->assertEquals($sale->only($copied), $refund->only($copied));
        $this->assertSame('Anna Nowak', $refund->customer_name);
        $this->assertSame('Course', $refund->product_name);
    }

    public function test_refunded_before_first_sync_books_sale_and_refund(): void
    {
        $transaction = $this->stripe(User::factory()->create(), ['status' => 'refunded', 'amount_refunded' => 1000]);

        $created = $this->ledger()->syncTransaction($transaction);

        $this->assertSame([1000, -1000], array_map(fn (RevenueEvent $entry) => $entry->amount, $created));
        $this->assertSame(0, (int) RevenueEvent::money()->sum('amount'));
    }

    public function test_sale_booked_without_attribution_gets_it_before_the_refund(): void
    {
        $owner = User::factory()->create();
        $contact = $this->contact($owner, 'anna@example.com');
        $message = $this->click($owner, $contact);
        $transaction = $this->stripe($owner, ['amount_refunded' => 300]);
        $sale = RevenueEvent::create([
            'user_id' => $owner->id,
            'source' => RevenueEvent::SOURCE_STRIPE,
            'source_id' => (string) $transaction->id,
            'subscriber_id' => $contact->id,
            'amount' => 1000,
            'currency' => 'PLN',
            'occurred_at' => now(),
        ]);

        [$refund] = $this->ledger()->syncTransaction($transaction);

        $this->assertSame($message->id, $sale->refresh()->attributed_message_id);
        $this->assertSame($message->id, $refund->refresh()->attributed_message_id);
    }

    public function test_refund_time_comes_from_the_gateway_data(): void
    {
        $owner = User::factory()->create();
        $known = $this->stripe($owner, [
            'amount_refunded' => 300,
            'metadata' => ['refunded_at' => '2026-12-20T08:30:00.000000Z'],
        ]);
        $broken = $this->stripe($owner, [
            'amount_refunded' => 300,
            'metadata' => ['refunded_at' => 'not a date'],
        ]);
        $broken->forceFill(['updated_at' => '2026-12-21 09:00:00'])->saveQuietly();

        $this->assertSame('2026-12-20 08:30:00', $this->refundOf($known)->occurred_at->toDateTimeString());
        $this->assertSame('2026-12-21 09:00:00', $this->refundOf($broken)->occurred_at->toDateTimeString());
    }

    public function test_refund_whose_key_is_taken_is_skipped(): void
    {
        $owner = User::factory()->create();
        $transaction = $this->stripe($owner);
        $this->ledger()->syncTransaction($transaction);
        // Booked by someone else: not among the refunds of this sale, yet the key is gone
        RevenueEvent::create([
            'user_id' => $owner->id,
            'kind' => RevenueEvent::KIND_REFUND,
            'source' => RevenueEvent::SOURCE_STRIPE,
            'source_id' => "{$transaction->id}:refund:300",
            'amount' => -300,
            'currency' => 'PLN',
            'occurred_at' => now(),
        ]);

        $transaction->update(['amount_refunded' => 300]);

        $this->assertSame([], $this->ledger()->syncTransaction($transaction));
        $this->assertSame(2, RevenueEvent::count());
    }

    public function test_renewal_copies_the_credit_of_the_named_sale(): void
    {
        $owner = User::factory()->create();
        $contact = $this->contact($owner, 'anna@example.com');
        $message = $this->click($owner, $contact);
        $subscription = ['stripe_subscription_id' => 'sub_1', 'customer_email' => 'anna@example.com'];
        $first = $this->stripe($owner, $subscription + ['payment_kind' => 'subscription_first', 'paid_at' => now()]);
        $this->ledger()->syncTransaction($first);
        $renewal = ['payment_kind' => 'subscription_renewal', 'paid_at' => now()->addDays(30)] + $subscription;

        [$sale] = $this->ledger()->syncTransaction($this->stripe($owner, $renewal));

        // The click is outside the window of the renewal itself
        $credit = ['attribution_type', 'attributed_message_id', 'attributed_funnel_id', 'attributed_at'];
        $this->assertSame($message->id, $sale->refresh()->attributed_message_id);
        $this->assertEquals(RevenueEvent::where('source_id', $first->id)->sole()->only($credit), $sale->only($credit));

        // Without the sale it names, a renewal is credited like any other
        [$alone] = $this->ledger()->syncTransaction($this->stripe($owner, ['stripe_subscription_id' => 'sub_2'] + $renewal));
        $this->assertSame(RevenueEvent::ATTRIBUTION_NONE, $alone->refresh()->attribution_type);
    }

    public function test_order_that_replaces_a_renewal_keeps_the_credit_of_the_subscription(): void
    {
        [$owner, $message, $subscription] = $this->clickedSubscription();
        $this->ledger()->syncTransaction($this->stripe($owner, $subscription + ['payment_kind' => 'subscription_first', 'paid_at' => now()]));
        [$renewal] = $this->ledger()->syncTransaction($this->stripe($owner, $subscription + $this->renewal()));
        $this->assertSame($message->id, $renewal->refresh()->attributed_message_id);

        $order = $this->renewalOrder($owner);

        $this->assertNull($renewal->fresh());
        $this->assertCredited($message, $order);
    }

    public function test_order_paid_by_a_renewal_takes_the_credit_of_the_subscription(): void
    {
        [$owner, $message, $subscription] = $this->clickedSubscription();
        $this->ledger()->syncTransaction($this->stripe($owner, $subscription + ['payment_kind' => 'subscription_first', 'paid_at' => now()]));
        $order = $this->renewalOrder($owner);
        $refund = $this->ledger()->recordOrderRefund($owner, 'woocommerce', 'renewal', 300);
        $this->assertSame(RevenueEvent::ATTRIBUTION_NONE, $order->refresh()->attribution_type);

        $this->assertSame([], $this->ledger()->syncTransaction($this->stripe($owner, $subscription + $this->renewal())));

        $this->assertCredited($message, $order);
        $this->assertCredited($message, $refund);
    }

    public function test_renewal_is_credited_like_the_order_its_first_payment_is_counted_in(): void
    {
        [$owner, $message, $subscription] = $this->clickedSubscription();
        $order = $this->ledger()->recordOrder($owner, 'woocommerce', 'first', 1000, 'PLN', 'anna@example.com');
        $first = $this->stripe($owner, $subscription + ['payment_kind' => 'subscription_first', 'paid_at' => now()]);
        $this->assertSame([], $this->ledger()->syncTransaction($first));
        $this->assertSame($order->id, $first->counted_in_revenue_event_id);

        [$renewal] = $this->ledger()->syncTransaction($this->stripe($owner, $subscription + $this->renewal()));
        $this->assertCredited($message, $renewal);

        // And the order of that renewal takes it over in turn
        $this->assertCredited($message, $this->renewalOrder($owner));
    }

    #[DataProvider('bothOrders')]
    public function test_order_with_a_click_of_its_own_keeps_that_credit(bool $orderFirst): void
    {
        [$owner, , $subscription] = $this->clickedSubscription();
        $this->ledger()->syncTransaction($this->stripe($owner, $subscription + ['payment_kind' => 'subscription_first', 'paid_at' => now()]));
        $this->travel(29)->days();
        $later = $this->click($owner, Subscriber::sole());
        $this->travelBack();

        $renewal = $this->stripe($owner, $subscription + $this->renewal());
        $steps = [fn () => $this->renewalOrder($owner), fn () => $this->ledger()->syncTransaction($renewal)];
        foreach ($orderFirst ? $steps : array_reverse($steps) as $step) {
            $step();
        }

        $order = RevenueEvent::where('source', 'woocommerce')->sole();
        $this->assertSame($order->id, $renewal->refresh()->counted_in_revenue_event_id);
        $this->assertCredited($later, $order);
    }

    public static function bothOrders(): array
    {
        return ['order first' => [true], 'payment first' => [false]];
    }

    public function test_renewal_stored_before_the_first_payment_still_names_the_oldest_one(): void
    {
        $owner = User::factory()->create();
        $renewal = $this->stripe($owner, [
            'stripe_subscription_id' => 'sub_1', 'payment_kind' => 'subscription_renewal', 'paid_at' => now(),
        ]);
        $this->assertNull($renewal->ledgerFacts()->attributionFromSourceId);

        $first = $this->stripe($owner, [
            'stripe_subscription_id' => 'sub_1', 'payment_kind' => 'subscription_first', 'paid_at' => now()->subDays(30),
        ]);
        $this->assertSame((string) $first->id, $renewal->ledgerFacts()->attributionFromSourceId);
        $this->assertNull($first->ledgerFacts()->attributionFromSourceId);
    }

    public function test_entry_from_history_is_flagged(): void
    {
        $owner = User::factory()->create();

        [$past] = $this->ledger()->syncTransaction($this->stripe($owner, ['from_history' => true]));
        [$present] = $this->ledger()->syncTransaction($this->stripe($owner));

        $this->assertTrue($past->refresh()->from_history);
        $this->assertFalse($present->refresh()->from_history);
    }

    public function test_transaction_counted_elsewhere_books_nothing(): void
    {
        $owner = User::factory()->create();
        $order = $this->ledger()->recordOrder($owner, 'woocommerce', '1', 1000, 'PLN');
        $transaction = $this->stripe($owner, ['counted_in_revenue_event_id' => $order->id, 'amount_refunded' => 300]);

        $this->assertSame([], $this->ledger()->syncTransaction($transaction));
        $this->ledger()->correctSale($transaction);
        $this->assertTrue(RevenueEvent::sole()->is($order));
    }

    public function test_lost_dispute_takes_money_back_but_never_more_than_was_paid(): void
    {
        $transaction = $this->stripe(User::factory()->create(), ['amount_refunded' => 300, 'dispute_lost_amount' => 900]);

        $this->ledger()->syncTransaction($transaction);

        $this->assertSame([1000, -1000], RevenueEvent::orderBy('id')->pluck('amount')->all());
    }

    public function test_corrected_sale_moves_to_the_new_owner_with_its_refunds(): void
    {
        $before = User::factory()->create();
        $this->click($before, $this->contact($before, 'anna@example.com'));
        $after = User::factory()->create();
        $contact = $this->contact($after, 'anna@example.com');
        $message = $this->click($after, $contact);
        $transaction = $this->stripe($before, ['customer_email' => 'anna@example.com', 'amount_refunded' => 300]);
        $this->ledger()->syncTransaction($transaction);

        $transaction->update([
            'user_id' => $after->id,
            'stripe_product_id' => $this->stripeProduct($after, 'Course')->id,
            'payment_kind' => 'subscription_first',
        ]);
        $this->ledger()->correctSale($transaction->fresh());

        $this->assertSame([1000, -300], RevenueEvent::orderBy('id')->pluck('amount')->all());
        foreach (RevenueEvent::all() as $entry) {
            $this->assertSame($after->id, $entry->user_id);
            $this->assertSame($contact->id, $entry->subscriber_id);
            $this->assertSame($message->id, $entry->attributed_message_id);
            $this->assertSame('Course', $entry->product_name);
        }
        $this->assertSame('subscription_first', RevenueEvent::sales()->sole()->payment_kind);
    }

    public function test_corrected_sale_of_another_buyer_loses_the_old_contact(): void
    {
        $owner = User::factory()->create();
        $contact = $this->contact($owner, 'anna@example.com');
        $this->click($owner, $contact);
        $transaction = $this->stripe($owner, ['customer_email' => 'anna@example.com', 'amount_refunded' => 300]);
        $this->ledger()->syncTransaction($transaction);
        $this->assertSame($contact->id, RevenueEvent::sales()->sole()->subscriber_id);

        // The same buyer without a match keeps the contact
        $contact->update(['email' => 'new@example.com']);
        $this->ledger()->correctSale($transaction);
        $this->assertSame($contact->id, RevenueEvent::sales()->sole()->subscriber_id);

        $transaction->update(['customer_email' => 'jan@example.com', 'subscriber_id' => null]);
        $this->ledger()->correctSale($transaction);

        foreach (RevenueEvent::all() as $entry) {
            $this->assertSame('jan@example.com', $entry->customer_email);
            $this->assertNull($entry->subscriber_id);
            $this->assertNull($entry->attributed_message_id);
            $this->assertSame(RevenueEvent::ATTRIBUTION_NONE, $entry->attribution_type);
        }
    }

    public function test_correction_without_a_change_keeps_the_entry_and_its_credit(): void
    {
        $owner = User::factory()->create();
        $transaction = $this->stripe($owner, ['customer_email' => 'anna@example.com']);
        $this->ledger()->correctSale($transaction);
        $this->assertSame(0, RevenueEvent::count());

        [$sale] = $this->ledger()->syncTransaction($transaction);
        $sale->update(['attribution_type' => RevenueEvent::ATTRIBUTION_FUNNEL, 'attributed_funnel_id' => 7]);
        $before = $sale->fresh()->getAttributes();
        $this->ledger()->correctSale($transaction);

        $this->assertSame($before, $sale->fresh()->getAttributes());
    }

    // --- What each gateway reports ---

    public function test_stripe_link_follows_the_mode_of_the_account(): void
    {
        $owner = User::factory()->create();
        $link = fn (array $attributes) => $this->stripe($owner, $attributes)->ledgerFacts()->providerUrl;

        $this->assertSame(
            'https://dashboard.stripe.com/test/payments/pi_1',
            $link(['stripe_payment_intent_id' => 'pi_1', 'metadata' => ['livemode' => false]])
        );
        $this->assertSame(
            'https://dashboard.stripe.com/payments/pi_1',
            $link(['stripe_payment_intent_id' => 'pi_1', 'metadata' => ['livemode' => true]])
        );
        $this->assertNull($link(['metadata' => ['livemode' => false]]));
    }

    public function test_removed_product_leaves_no_name(): void
    {
        $owner = User::factory()->create();
        $product = $this->stripeProduct($owner, 'Course');
        $transaction = $this->stripe($owner, ['stripe_product_id' => $product->id]);
        $product->forceDelete(); // archived products keep their name

        $this->assertNull($transaction->ledgerFacts()->productName);
        $this->assertNull($this->stripe($owner)->ledgerFacts()->productName);
    }

    public function test_polar_kinds_of_payment(): void
    {
        $owner = User::factory()->create();
        $kind = fn (string $type) => $this->polar($owner, ['type' => $type])->ledgerFacts()->paymentKind;

        $this->assertSame(RevenueEvent::PAYMENT_ONE_TIME, $kind('one_time'));
        $this->assertSame(RevenueEvent::PAYMENT_SUBSCRIPTION_FIRST, $kind('subscription'));
        $this->assertSame(RevenueEvent::PAYMENT_SUBSCRIPTION_RENEWAL, $kind('renewal'));
    }

    public function test_polar_refund_amount(): void
    {
        $owner = User::factory()->create();
        $refunded = fn (array $attributes) => $this->polar($owner, $attributes)->ledgerFacts()->refundedMinor;

        $this->assertSame(0, $refunded([]));
        $this->assertSame(2000, $refunded(['metadata' => ['refunded_amount' => 2000]]));
        $this->assertSame(5000, $refunded(['status' => 'refunded']));
        $this->assertSame(2000, $refunded(['status' => 'refunded', 'metadata' => ['refunded_amount' => 2000]]));
        // Polar states the refunded tax separately, the amount paid includes it
        $this->assertSame(2460, $refunded(['metadata' => ['refunded_amount' => 2000, 'refunded_tax_amount' => 460]]));
        // The order as it was when paid: no refund yet
        $this->assertSame(0, $refunded(['metadata' => ['refunded_amount' => 0]]));
        $this->assertSame(5000, $refunded(['status' => 'refunded', 'metadata' => ['refunded_amount' => 0]]));
    }

    public function test_polar_sale_and_refund_are_booked(): void
    {
        $owner = User::factory()->create();
        $product = PolarProduct::create(['user_id' => $owner->id, 'name' => 'Club', 'price' => 5000, 'currency' => 'USD']);
        $transaction = $this->polar($owner, [
            'polar_product_id' => $product->id,
            'status' => 'refunded',
            'refunded_at' => '2026-12-22 07:00:00',
        ]);

        [$sale, $refund] = $this->ledger()->syncTransaction($transaction);

        $this->assertSame('polar', $sale->source);
        $this->assertSame(5000, $sale->amount);
        $this->assertSame('USD', $sale->currency);
        $this->assertSame('Club', $sale->product_name);
        $this->assertNull($sale->provider_url);
        $this->assertSame(-5000, $refund->amount);
        $this->assertSame('2026-12-22 07:00:00', $refund->occurred_at->toDateTimeString());
    }

    public function test_tpay_sale_is_dated_by_the_notification(): void
    {
        $owner = User::factory()->create();
        $notified = $this->tpay($owner, ['metadata' => ['notified_at' => '2026-12-20T08:30:00.000000Z']]);
        $silent = $this->tpay($owner);
        $silent->forceFill(['created_at' => '2026-12-19 12:00:00'])->save();

        [$sale] = $this->ledger()->syncTransaction($notified);
        $this->assertSame('tpay', $sale->source);
        $this->assertSame(RevenueEvent::PAYMENT_ONE_TIME, $sale->payment_kind);
        $this->assertNull($sale->provider_url);
        $this->assertSame('2026-12-20 08:30:00', $sale->occurred_at->toDateTimeString());
        $this->assertSame('2026-12-19 12:00:00', $silent->ledgerFacts()->paidAt->toDateTimeString());
    }

    public function test_tpay_chargeback_and_refund_take_the_whole_amount_back(): void
    {
        $owner = User::factory()->create();

        foreach (['chargeback', 'refunded'] as $status) {
            $transaction = $this->tpay($owner);
            $this->ledger()->syncTransaction($transaction);

            $transaction->update(['status' => $status]);

            $this->assertSame(-7000, $this->refundOf($transaction)->amount);
        }
    }

    // --- Orders from outside ---

    public function test_order_is_recorded_once(): void
    {
        $owner = User::factory()->create();
        $contact = $this->contact($owner, 'anna@example.com');
        $record = fn (int $amount) => $this->ledger()->recordOrder(
            $owner,
            'purchase_webhook',
            'A-17',
            $amount,
            'eur',
            'Anna@Example.com',
            $contact->id,
            [
                'product_name' => 'Course',
                'customer_name' => 'Anna Nowak',
                'provider_url' => 'https://shop.example.com/orders/17',
                'metadata' => ['quantity' => 2],
                'occurred_at' => now()->subDay()->startOfSecond(),
            ]
        );

        $first = $record(12900);
        $second = $record(500);

        $this->assertTrue($first->is($second));
        $order = RevenueEvent::sole();
        $this->assertSame(RevenueEvent::KIND_SALE, $order->kind);
        $this->assertSame("{$owner->id}:A-17", $order->source_id);
        $this->assertSame(12900, $order->amount);
        $this->assertSame('EUR', $order->currency);
        $this->assertSame('anna@example.com', $order->customer_email);
        $this->assertSame($contact->id, $order->subscriber_id);
        $this->assertSame('Course', $order->product_name);
        $this->assertSame('Anna Nowak', $order->customer_name);
        $this->assertSame('https://shop.example.com/orders/17', $order->provider_url);
        $this->assertSame(['quantity' => 2], $order->metadata);
        $this->assertTrue($order->occurred_at->isYesterday());
        $this->assertSame(RevenueEvent::ATTRIBUTION_NONE, $order->attribution_type);
    }

    public function test_order_without_an_amount_is_not_recorded(): void
    {
        $owner = User::factory()->create();

        $this->assertNull($this->ledger()->recordOrder($owner, 'purchase_webhook', 'A-1', 0, 'PLN'));
        $this->assertNull($this->ledger()->recordOrder($owner, 'purchase_webhook', 'A-1', -100, 'PLN'));
        $this->assertSame(0, RevenueEvent::count());
    }

    public function test_order_defaults(): void
    {
        $this->freezeSecond();

        $order = $this->ledger()->recordOrder(User::factory()->create(), 'purchase_webhook', 'A-1', 100, '');

        $order->refresh();
        $this->assertSame('PLN', $order->currency);
        $this->assertNull($order->customer_email);
        $this->assertNull($order->subscriber_id);
        $this->assertTrue($order->occurred_at->equalTo(now()));
    }

    public function test_order_with_a_foreign_contact_is_matched_by_address(): void
    {
        $owner = User::factory()->create();
        $foreign = $this->contact(User::factory()->create(), 'anna@example.com');
        $own = $this->contact($owner, 'anna@example.com');

        $order = $this->ledger()
            ->recordOrder($owner, 'purchase_webhook', 'A-1', 100, 'PLN', 'anna@example.com', $foreign->id);

        $this->assertSame($own->id, $order->refresh()->subscriber_id);
    }

    public function test_order_texts_fit_their_columns(): void
    {
        $owner = User::factory()->create();
        $link = fn (int $length) => str_pad('https://shop.example.com/', $length, 'x');

        $long = $this->ledger()->recordOrder($owner, 'purchase_webhook', 'A-1', 100, 'PLN', details: [
            'product_name' => str_repeat('ż', 192),
            'customer_name' => str_repeat('ł', 192),
            'provider_url' => $link(501),
        ]);
        $fitting = $this->ledger()
            ->recordOrder($owner, 'purchase_webhook', 'A-2', 100, 'PLN', details: ['provider_url' => $link(500)]);

        $long->refresh();
        $this->assertSame(str_repeat('ż', 191), $long->product_name);
        $this->assertSame(str_repeat('ł', 191), $long->customer_name);
        $this->assertNull($long->provider_url);
        $this->assertSame($link(500), $fitting->refresh()->provider_url);
    }

    public function test_order_refund_needs_a_known_order(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $this->ledger()->recordOrder($other, 'purchase_webhook', 'A-17', 100, 'PLN');
        $this->ledger()->recordOrder($owner, 'woocommerce', 'A-17', 100, 'PLN');

        $this->assertNull($this->ledger()->recordOrderRefund($owner, 'purchase_webhook', 'A-17', 100));
        $this->assertSame(0, RevenueEvent::query()->refunds()->count());
    }

    public function test_order_refund_is_capped_and_repeat_safe(): void
    {
        $owner = User::factory()->create();
        $order = $this->ledger()->recordOrder($owner, 'purchase_webhook', 'A-17', 10000, 'PLN');
        $refund = fn (int $amount, string $key) => $this->ledger()
            ->recordOrderRefund($owner, 'purchase_webhook', 'A-17', $amount, $key);

        $first = $refund(4000, 'r1');
        $this->assertSame(-4000, $first->amount);
        $this->assertSame($order->id, $first->refund_of_id);
        $this->assertSame("{$owner->id}:A-17:refund:r1", $first->source_id);

        $this->assertNull($refund(4000, 'r1'));
        $this->assertSame(-6000, $refund(9000, 'r2')->amount);
        $this->assertNull($refund(100, 'r3'));
        $this->assertSame(0, (int) RevenueEvent::money()->sum('amount'));
    }

    public function test_order_refund_without_a_key_is_known_by_its_amount(): void
    {
        $this->freezeSecond();
        $owner = User::factory()->create();
        $this->ledger()->recordOrder($owner, 'purchase_webhook', 'A-17', 10000, 'PLN');

        $refund = $this->ledger()->recordOrderRefund($owner, 'purchase_webhook', 'A-17', 4000);
        $this->assertSame("{$owner->id}:A-17:refund:4000", $refund->source_id);
        $this->assertTrue($refund->occurred_at->equalTo(now()));
        $this->assertNull($this->ledger()->recordOrderRefund($owner, 'purchase_webhook', 'A-17', 4000));

        $dated = $this->ledger()
            ->recordOrderRefund($owner, 'purchase_webhook', 'A-17', 500, at: now()->subDays(2));
        $this->assertTrue($dated->refresh()->occurred_at->equalTo(now()->subDays(2)));
    }

    public function test_order_refund_without_an_amount_is_not_recorded(): void
    {
        $owner = User::factory()->create();
        $this->ledger()->recordOrder($owner, 'purchase_webhook', 'A-17', 100, 'PLN');

        $this->assertNull($this->ledger()->recordOrderRefund($owner, 'purchase_webhook', 'A-17', 0));
        $this->assertNull($this->ledger()->recordOrderRefund($owner, 'purchase_webhook', 'A-17', -50));
        $this->assertSame(1, RevenueEvent::count());
    }

    public function test_order_booked_without_attribution_gets_it_before_the_refund(): void
    {
        $owner = User::factory()->create();
        $contact = $this->contact($owner, 'anna@example.com');
        $message = $this->click($owner, $contact);
        $order = $this->ledger()->recordOrder($owner, 'purchase_webhook', 'A-17', 100, 'PLN', 'anna@example.com');
        $unattributed = ['attribution_type' => null, 'attributed_message_id' => null, 'attributed_at' => null];
        $order->update($unattributed);

        $refund = $this->ledger()->recordOrderRefund($owner, 'purchase_webhook', 'A-17', 40);
        $this->assertSame($message->id, $refund->refresh()->attributed_message_id);
        $this->assertSame($message->id, $order->refresh()->attributed_message_id);

        $order->update($unattributed);
        $this->ledger()->recordOrder($owner, 'purchase_webhook', 'A-17', 100, 'PLN');
        $this->assertSame($message->id, $order->refresh()->attributed_message_id);
    }

    public function test_overlong_refund_key_is_hashed(): void
    {
        $owner = User::factory()->create();
        $number = str_repeat('9', 180);
        $this->ledger()->recordOrder($owner, 'purchase_webhook', $number, 10000, 'PLN');
        $refund = fn (string $key) => $this->ledger()
            ->recordOrderRefund($owner, 'purchase_webhook', $number, 1000, $key);
        $key = str_repeat('a', 20);

        $this->assertSame(
            'refund:' . sha1("{$owner->id}:{$number}:refund:{$key}"),
            $refund($key)->refresh()->source_id
        );
        $this->assertNull($refund($key));
        $this->assertNotNull($refund(str_repeat('b', 20)));
    }

    public function test_longest_plain_refund_key_is_kept(): void
    {
        $owner = User::factory()->create();
        $this->ledger()->recordOrder($owner, 'purchase_webhook', 'A-17', 10000, 'PLN');
        $prefix = "{$owner->id}:A-17:refund:";
        $key = str_repeat('ż', 191 - strlen($prefix));

        $refund = $this->ledger()->recordOrderRefund($owner, 'purchase_webhook', 'A-17', 1000, $key);

        $this->assertSame($prefix . $key, $refund->refresh()->source_id);
    }

    // --- Declared goal values ---

    public function test_goal_value_is_declared_not_money(): void
    {
        $owner = User::factory()->create();
        $contact = $this->contact($owner, 'Anna@Example.com');
        $conversion = $this->conversion($owner, 250, ['subscriber_id' => $contact->id, 'converted_at' => '2026-12-05 10:00:00']);

        $this->assertSame(['created' => 1, 'failed' => 0], $this->ledger()->syncDeclaredGoals());

        $entry = RevenueEvent::sole();
        $this->assertSame(RevenueEvent::KIND_DECLARED, $entry->kind);
        $this->assertSame(25000, $entry->amount);
        $this->assertSame(0, (int) RevenueEvent::money()->sum('amount'));
        $this->assertSame($owner->id, $entry->user_id);
        $this->assertSame('funnel_goal', $entry->source);
        $this->assertSame((string) $conversion->id, $entry->source_id);
        $this->assertSame($contact->id, $entry->subscriber_id);
        $this->assertSame('anna@example.com', $entry->customer_email);
        $this->assertSame('PLN', $entry->currency);
        $this->assertSame('2026-12-05 10:00:00', $entry->occurred_at->toDateTimeString());
        $this->assertSame($conversion->funnel_id, $entry->attributed_funnel_id);
        $this->assertSame(RevenueEvent::ATTRIBUTION_FUNNEL, $entry->attribution_type);
        $this->assertNotNull($entry->attributed_at);
        // Key order is up to the database
        $this->assertEquals(
            ['goal_type' => 'purchase', 'funnel_step_id' => $conversion->funnel_step_id],
            $entry->metadata
        );

        $this->assertSame(['created' => 0, 'failed' => 0], $this->ledger()->syncDeclaredGoals());
        $this->assertSame(1, RevenueEvent::count());
    }

    public function test_only_purchase_goals_with_a_value_are_declared(): void
    {
        $owner = User::factory()->create();
        $this->conversion($owner, 0);
        $this->conversion($owner, 100, ['goal_type' => 'signup']);

        $this->assertSame(['created' => 0, 'failed' => 0], $this->ledger()->syncDeclaredGoals());
        $this->assertSame(0, RevenueEvent::count());
    }

    public function test_goals_can_be_limited_to_a_time_and_a_user(): void
    {
        $owner = User::factory()->create();
        $old = $this->conversion($owner, 10);
        $old->forceFill(['created_at' => now()->subDays(10)])->save();
        $recent = $this->conversion($owner, 20);
        $others = $this->conversion(User::factory()->create(), 30);

        $this->assertSame(['created' => 1, 'failed' => 0], $this->ledger()->syncDeclaredGoals(now()->subDays(3), $owner->id));
        $this->assertSame([(string) $recent->id], RevenueEvent::pluck('source_id')->all());

        $this->assertSame(['created' => 1, 'failed' => 0], $this->ledger()->syncDeclaredGoals(now()->subDays(3)));
        $this->assertSame(1, RevenueEvent::where('source_id', (string) $others->id)->count());

        $this->assertSame(['created' => 1, 'failed' => 0], $this->ledger()->syncDeclaredGoals(null, $owner->id));
        $this->assertSame(3, RevenueEvent::count());
    }

    public function test_one_broken_goal_does_not_stop_the_rest(): void
    {
        Log::spy();
        $owner = User::factory()->create();
        $broken = $this->conversion($owner, 10);
        $healthy = $this->conversion($owner, 20);
        RevenueEvent::creating(function (RevenueEvent $entry) use ($broken) {
            if ($entry->source_id === (string) $broken->id) {
                throw new RuntimeException("Cannot save {$entry->customer_email}");
            }
        });

        $this->assertSame(['created' => 1, 'failed' => 1], $this->ledger()->syncDeclaredGoals());

        $this->assertSame([(string) $healthy->id], RevenueEvent::pluck('source_id')->all());
        Log::shouldHaveReceived('warning')->once()->withArgs(
            fn (string $message, array $context) => $context['conversion_id'] === $broken->id
                && $context['funnel_id'] === $broken->funnel_id
                && !str_contains($message . json_encode($context), '@')
        );
    }

    // --- Amounts ---

    public function test_to_minor_reads_decimal_strings(): void
    {
        $this->assertSame(9950, SalesLedger::toMinor('99,50'));
        $this->assertSame(9950, SalesLedger::toMinor('99.5'));
        $this->assertSame(0, SalesLedger::toMinor('abc'));
        $this->assertSame(-500, SalesLedger::toMinor(-5));

        $this->assertSame(1999, SalesLedger::toMinor(19.99));
        $this->assertSame(1999, SalesLedger::toMinor('19.99'));
        $this->assertSame(0, SalesLedger::toMinor(''));
        $this->assertSame(0, SalesLedger::toMinor('1,234.50'));
    }

    public function test_to_minor_gives_zero_for_amounts_no_integer_can_hold(): void
    {
        // A PHP warning would fail the test
        foreach ([INF, -INF, NAN, 1e300, -1e300, '1e999', '1e18', PHP_INT_MAX, PHP_INT_MIN] as $amount) {
            $this->assertSame(0, SalesLedger::toMinor($amount));
        }
    }

    // --- Times ---

    public function test_time_of_a_sale_with_an_offset_is_stored_in_the_application_time(): void
    {
        $paidAt = Carbon::parse('2026-12-20T08:30:00+01:00');

        $sale = $this->ledger()->recordOrder(
            User::factory()->create(), 'woocommerce', '1', 1000, 'PLN', details: ['occurred_at' => $paidAt]
        );

        $this->assertSame('2026-12-20 07:30:00', $sale->fresh()->occurred_at->toDateTimeString());
        $this->assertSame('2026-12-20T08:30:00+01:00', $paidAt->toIso8601String());
    }

    public function test_time_of_a_refund_with_an_offset_is_stored_in_the_application_time(): void
    {
        $owner = User::factory()->create();
        $this->ledger()->recordOrder($owner, 'woocommerce', '1', 1000, 'PLN');
        $refundedAt = Carbon::parse('2026-12-21T00:15:00+02:00');

        $refund = $this->ledger()->recordOrderRefund($owner, 'woocommerce', '1', 100, at: $refundedAt);

        $this->assertSame('2026-12-20 22:15:00', $refund->fresh()->occurred_at->toDateTimeString());
        $this->assertSame('2026-12-21T00:15:00+02:00', $refundedAt->toIso8601String());
    }

    // --- The older entry point ---

    public function test_webhook_revenue_goes_through_the_ledger(): void
    {
        $owner = User::factory()->create();
        $contact = $this->contact($owner, 'anna@example.com');
        $foreign = $this->contact(User::factory()->create(), 'anna@example.com');
        $metadata = ['product_id' => 7, 'product_name' => 'Course'];

        $entry = app(RevenueEventService::class)->recordWebhookRevenue(
            $owner, 'woocommerce', '4711', 199.99, 'eur', 'Anna@Example.com', $foreign->id, $metadata
        );

        $entry->refresh();
        $this->assertSame("{$owner->id}:4711", $entry->source_id);
        $this->assertSame(19999, $entry->amount);
        $this->assertSame('EUR', $entry->currency);
        $this->assertSame($contact->id, $entry->subscriber_id);
        $this->assertSame('Course', $entry->product_name);
        $this->assertEquals($metadata, $entry->metadata);

        $this->assertNull(app(RevenueEventService::class)->recordWebhookRevenue($owner, 'woocommerce', '1', 0, 'PLN'));
    }

    public function test_webhook_revenue_gives_null_when_the_ledger_fails(): void
    {
        $this->mock(SalesLedger::class)->shouldReceive('recordOrder')->andThrow(new RuntimeException('down'));

        $this->assertNull(app(RevenueEventService::class)
            ->recordWebhookRevenue(User::factory()->create(), 'woocommerce', '1', 10, 'PLN'));
    }

    public function test_brain_sync_writes_goals_as_declared(): void
    {
        $owner = User::factory()->create();
        $this->conversion($owner, 250);
        $this->conversion(User::factory()->create(), 100);

        $this->assertSame(1, app(RevenueEventService::class)->syncForUser($owner)['imported']);
        $this->assertSame(RevenueEvent::KIND_DECLARED, RevenueEvent::sole()->kind);
        $this->assertSame(0, app(RevenueEventService::class)->syncForUser($owner)['imported']);
    }

    // --- Helpers ---

    private function ledger(): SalesLedger
    {
        return app(SalesLedger::class);
    }

    private function contact(User $user, string $email): Subscriber
    {
        return Subscriber::factory()->create(['user_id' => $user->id, 'email' => $email]);
    }

    /** A click two days ago on a message of the given user. */
    private function click(User $sender, Subscriber $contact): Message
    {
        $message = Message::factory()->create(['user_id' => $sender->id]);
        EmailClick::create([
            'message_id' => $message->id,
            'subscriber_id' => $contact->id,
            'url' => 'https://example.com/offer',
            'clicked_at' => now()->subDays(2),
        ]);

        return $message;
    }

    private function stripeProduct(User $user, string $name): StripeProduct
    {
        return StripeProduct::create(['user_id' => $user->id, 'name' => $name, 'price' => 1000, 'currency' => 'PLN']);
    }

    /** @return array{User, Message, array<string, string>} the owner, the message that sold, and what its payments share */
    private function clickedSubscription(): array
    {
        $owner = User::factory()->create();
        $message = $this->click($owner, $this->contact($owner, 'anna@example.com'));

        return [$owner, $message, ['stripe_subscription_id' => 'sub_1', 'customer_email' => 'anna@example.com']];
    }

    private function renewal(): array
    {
        return ['payment_kind' => 'subscription_renewal', 'paid_at' => now()->addDays(30)];
    }

    /** The order the shop reports for the renewal, outside the window of the click that sold. */
    private function renewalOrder(User $owner): RevenueEvent
    {
        return $this->ledger()->recordOrder($owner, 'woocommerce', 'renewal', 1000, 'PLN', 'anna@example.com', details: [
            'occurred_at' => now()->addDays(30),
        ]);
    }

    private function assertCredited(Message $message, RevenueEvent $sale): void
    {
        $this->assertSame($message->id, $sale->refresh()->attributed_message_id);
        $this->assertSame(RevenueEvent::ATTRIBUTION_LAST_CLICK, $sale->attribution_type);
        $this->assertNotNull($sale->attributed_at);
    }

    private function stripe(User $user, array $attributes = []): StripeTransaction
    {
        return StripeTransaction::create($attributes + [
            'user_id' => $user->id,
            'amount' => 1000,
            'currency' => 'PLN',
            'status' => 'completed',
        ]);
    }

    private function polar(User $user, array $attributes = []): PolarTransaction
    {
        return PolarTransaction::create($attributes + [
            'user_id' => $user->id,
            'amount' => 5000,
            'currency' => 'USD',
            'status' => 'completed',
            'type' => 'one_time',
        ]);
    }

    private function tpay(User $user, array $attributes = []): TpayTransaction
    {
        return TpayTransaction::create($attributes + [
            'user_id' => $user->id,
            'customer_email' => 'buyer@example.com',
            'amount' => 7000,
            'currency' => 'PLN',
            'status' => 'completed',
        ]);
    }

    /** Syncs the transaction and gives its only refund. */
    private function refundOf(StripeTransaction|TpayTransaction $transaction): RevenueEvent
    {
        $this->ledger()->syncTransaction($transaction);

        return RevenueEvent::where('source', $transaction->ledgerSource())
            ->where('source_id', (string) $transaction->id)
            ->sole()
            ->refunds()
            ->sole();
    }

    private function conversion(User $user, float $value, array $attributes = []): FunnelGoalConversion
    {
        $funnel = Funnel::factory()->create(['user_id' => $user->id]);
        $step = FunnelStep::factory()->create(['funnel_id' => $funnel->id]);
        $subscriberId = $attributes['subscriber_id'] ?? Subscriber::factory()->create(['user_id' => $user->id])->id;
        $enrollment = FunnelSubscriber::create([
            'funnel_id' => $funnel->id,
            'subscriber_id' => $subscriberId,
            'current_step_id' => $step->id,
            'status' => FunnelSubscriber::STATUS_ACTIVE,
            'entered_at' => now(),
        ]);

        return FunnelGoalConversion::create($attributes + [
            'funnel_id' => $funnel->id,
            'funnel_step_id' => $step->id,
            'funnel_subscriber_id' => $enrollment->id,
            'subscriber_id' => $subscriberId,
            'goal_name' => 'Purchase',
            'goal_type' => 'purchase',
            'value' => $value,
            'converted_at' => now(),
        ]);
    }
}

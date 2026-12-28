<?php

namespace Tests\Feature\Sales;

use App\Models\PolarProduct;
use App\Models\PolarTransaction;
use App\Models\RevenueEvent;
use App\Models\Subscriber;
use App\Models\TpayTransaction;
use App\Models\User;
use App\Services\PolarService;
use App\Services\Sales\BuyerMatcher;
use App\Services\Sales\SalesLedger;
use App\Services\TpayService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Tests\TestCase;

/**
 * A gateway payment is in the sales ledger as soon as its notification is
 * processed, without waiting for the periodic sync.
 */
class GatewayImmediateBookingTest extends TestCase
{
    use RefreshDatabase;

    public function test_tpay_payment_is_booked_by_the_notification(): void
    {
        $transaction = $this->pending(User::factory()->create());

        $this->notify('TRUE');

        $sale = RevenueEvent::sole();
        $this->assertSame(RevenueEvent::KIND_SALE, $sale->kind);
        $this->assertSame('tpay', $sale->source);
        $this->assertSame((string) $transaction->id, $sale->source_id);
        $this->assertSame(9900, $sale->amount);
        $this->assertSame('PLN', $sale->currency);
    }

    public function test_tpay_chargeback_is_a_full_refund(): void
    {
        $this->pending(User::factory()->create());

        $this->notify('TRUE');
        $this->notify('CHARGEBACK');

        $refund = RevenueEvent::where('kind', RevenueEvent::KIND_REFUND)->sole();
        $this->assertSame(-9900, $refund->amount);
        $this->assertSame(2, RevenueEvent::count());
    }

    public function test_tpay_ledger_failure_keeps_the_payment(): void
    {
        $transaction = $this->pending(User::factory()->create());
        $this->mock(SalesLedger::class)
            ->shouldReceive('syncTransaction')->once()
            ->andThrow(new RuntimeException('values: buyer@example.com'));
        Log::spy();

        $result = $this->notify('TRUE');

        $this->assertTrue($result->is($transaction));
        $this->assertSame('completed', $transaction->refresh()->status);
        Log::shouldHaveReceived('warning')->once()->with(
            'Tpay notification: sale not recorded',
            ['transaction_id' => $transaction->id, 'exception' => RuntimeException::class]
        );
    }

    public function test_tpay_buyer_lookup_failure_keeps_the_payment(): void
    {
        $transaction = $this->pending(User::factory()->create());
        $this->partialMock(BuyerMatcher::class)
            ->shouldReceive('match')
            ->andThrow(new RuntimeException('values: buyer@example.com'));
        Log::spy();

        $result = $this->notify('TRUE');

        $this->assertTrue($result->is($transaction));
        $this->assertSame('completed', $transaction->refresh()->status);
        $this->assertNull($transaction->subscriber_id);
        Log::shouldHaveReceived('warning')->with(
            'Tpay notification: buyer not linked',
            ['transaction_id' => $transaction->id, 'exception' => RuntimeException::class]
        );
    }

    public function test_gateway_buyer_can_be_a_teammates_contact(): void
    {
        $owner = User::factory()->create();
        $member = User::factory()->create(['admin_user_id' => $owner->id]);
        $contact = Subscriber::factory()->create(['user_id' => $member->id, 'email' => 'buyer@example.com']);
        $transaction = $this->pending($owner);

        $this->notify('TRUE', ['tr_email' => 'Buyer@Example.com']);

        $this->assertSame($contact->id, $transaction->refresh()->subscriber_id);
        $this->assertSame($contact->id, RevenueEvent::sole()->subscriber_id);
    }

    public function test_gateway_buyer_is_never_another_accounts_contact(): void
    {
        Subscriber::factory()->create(['user_id' => User::factory()->create()->id, 'email' => 'buyer@example.com']);
        $transaction = $this->pending(User::factory()->create());

        $this->notify('TRUE', ['tr_email' => 'buyer@example.com']);

        $this->assertNull($transaction->refresh()->subscriber_id);
        $this->assertNull(RevenueEvent::sole()->subscriber_id);
    }

    public function test_polar_paid_order_is_booked_once(): void
    {
        $owner = $this->polarSeller();

        $this->polarPaid();
        $this->polarPaid();

        $transaction = PolarTransaction::sole();
        $sale = RevenueEvent::sole();
        $this->assertSame(RevenueEvent::KIND_SALE, $sale->kind);
        $this->assertSame('polar', $sale->source);
        $this->assertSame((string) $transaction->id, $sale->source_id);
        $this->assertSame($owner->id, $sale->user_id);
        $this->assertSame(12300, $sale->amount);
        $this->assertSame('EUR', $sale->currency);
        $this->assertSame('Club', $sale->product_name);
    }

    public function test_polar_full_refund_is_booked_once_and_gives_the_tax_back_too(): void
    {
        $this->polarSeller();

        $this->polarPaid();
        $this->polarRefunded(10000, 2300, 'refunded');
        $this->polarRefunded(10000, 2300, 'refunded');

        $refund = RevenueEvent::where('kind', RevenueEvent::KIND_REFUND)->sole();
        $this->assertSame(-12300, $refund->amount);
        $this->assertSame(2, RevenueEvent::count());
        $this->assertSame(0, (int) RevenueEvent::sum('amount'));
    }

    public function test_polar_partial_refunds_are_booked_one_by_one(): void
    {
        $this->polarSeller();

        $this->polarPaid();
        $this->polarRefunded(2000, 460, 'partially_refunded');
        $this->polarRefunded(2000, 460, 'partially_refunded');
        $this->polarRefunded(10000, 2300, 'refunded');

        $this->assertSame(
            [-2460, -9840],
            RevenueEvent::where('kind', RevenueEvent::KIND_REFUND)->orderBy('id')->pluck('amount')->all()
        );
    }

    public function test_polar_payment_that_cannot_be_booked_is_not_stored_so_the_retry_does_both(): void
    {
        $this->polarSeller();
        $this->ledgerFailsOnce();

        $this->assertFails(fn () => $this->polarPaid());
        $this->assertSame(0, PolarTransaction::count());

        $retried = $this->polarPaid();

        $this->assertTrue($retried->wasRecentlyCreated); // so it is announced as a new sale
        $this->assertSame(12300, RevenueEvent::sole()->amount);
    }

    public function test_polar_refund_that_cannot_be_booked_is_not_stored_so_the_retry_does_both(): void
    {
        $this->polarSeller();
        $this->polarPaid();
        $this->ledgerFailsOnce();

        $this->assertFails(fn () => $this->polarRefunded(10000, 2300, 'refunded'));
        $this->assertSame('completed', PolarTransaction::sole()->status);

        $this->assertNotNull($this->polarRefunded(10000, 2300, 'refunded'));
        $this->assertSame('refunded', PolarTransaction::sole()->status);
        $this->assertSame(-12300, RevenueEvent::where('kind', RevenueEvent::KIND_REFUND)->sole()->amount);
    }

    public function test_polar_buyer_can_be_a_teammates_contact_but_never_another_accounts(): void
    {
        $owner = $this->polarSeller();
        Subscriber::factory()->create(['user_id' => User::factory()->create()->id, 'email' => 'buyer@example.com']);

        $this->polarPaid(['id' => 'order_1']);
        $this->assertNull(PolarTransaction::sole()->subscriber_id);
        $this->assertNull(RevenueEvent::sole()->subscriber_id);

        $member = User::factory()->create(['admin_user_id' => $owner->id]);
        $contact = Subscriber::factory()->create(['user_id' => $member->id, 'email' => 'buyer@example.com']);

        $this->polarPaid(['id' => 'order_2']);
        $transaction = PolarTransaction::where('polar_order_id', 'order_2')->sole();
        $this->assertSame($contact->id, $transaction->subscriber_id);
        $this->assertSame($contact->id, RevenueEvent::where('source_id', (string) $transaction->id)->sole()->subscriber_id);
    }

    private function polarSeller(): User
    {
        $owner = User::factory()->create();
        PolarProduct::create([
            'user_id' => $owner->id,
            'polar_product_id' => 'prod_1',
            'name' => 'Club',
            'price' => 10000,
            'currency' => 'EUR',
        ]);

        return $owner;
    }

    private function polarPaid(array $order = []): ?PolarTransaction
    {
        return app(PolarService::class)->handleOrderPaid(['data' => $order + $this->polarOrder()]);
    }

    private function polarRefunded(int $net, int $tax, string $status): ?PolarTransaction
    {
        return app(PolarService::class)->handleOrderRefunded(['data' => [
            'status' => $status,
            'refunded_amount' => $net,
            'refunded_tax_amount' => $tax,
        ] + $this->polarOrder()]);
    }

    /** An order of 100.00 with 23% tax, as Polar sends it */
    private function polarOrder(): array
    {
        return [
            'id' => 'order_1',
            'status' => 'paid',
            'product_id' => 'prod_1',
            'net_amount' => 10000,
            'tax_amount' => 2300,
            'total_amount' => 12300,
            'refunded_amount' => 0,
            'refunded_tax_amount' => 0,
            'currency' => 'eur',
            'billing_reason' => 'purchase',
            'customer' => ['email' => 'Buyer@Example.com', 'name' => 'Buyer'],
        ];
    }

    private function ledgerFailsOnce(): void
    {
        $failed = false;
        RevenueEvent::creating(function () use (&$failed) {
            if (!$failed) {
                $failed = true;
                throw new RuntimeException('ledger unavailable');
            }
        });
    }

    private function assertFails(callable $delivery): void
    {
        try {
            $delivery();
        } catch (RuntimeException) {
            return;
        }

        $this->fail('The failure must reach the receiver, so that Polar sends the event again.');
    }

    private function pending(User $owner): TpayTransaction
    {
        return TpayTransaction::create([
            'user_id' => $owner->id,
            'customer_email' => 'buyer@example.com',
            'amount' => 9900,
            'currency' => 'PLN',
            'status' => 'pending',
            'tr_crc' => 'ns_crc_1',
        ]);
    }

    private function notify(string $status, array $fields = []): ?TpayTransaction
    {
        return app(TpayService::class)->handleTransactionNotification(
            ['tr_crc' => 'ns_crc_1', 'tr_status' => $status] + $fields
        );
    }
}

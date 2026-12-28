<?php

namespace Tests\Feature\Sales;

use App\Models\RevenueEvent;
use App\Models\Subscriber;
use App\Models\TpayTransaction;
use App\Models\User;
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

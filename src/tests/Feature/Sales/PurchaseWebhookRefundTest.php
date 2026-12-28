<?php

namespace Tests\Feature\Sales;

use App\Models\ApiKey;
use App\Models\RevenueEvent;
use App\Models\Subscriber;
use App\Models\User;
use App\Services\Automation\AutomationService;
use App\Services\Sales\SalesLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * POST /api/webhooks/purchase also takes refunds of the orders it reported.
 */
class PurchaseWebhookRefundTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Subscriber $buyer;
    private string $key;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->buyer = Subscriber::factory()->create(['user_id' => $this->user->id, 'email' => 'buyer@example.com']);
        $this->key = ApiKey::generate($this->user->id, 'Shop', ['subscribers:write'])['key'];
    }

    public function test_refund_lowers_the_order(): void
    {
        $this->purchase()->assertOk();

        $this->refund()->assertOk()->assertJson(['success' => true, 'refund_recorded' => true]);

        $sale = RevenueEvent::sales()->sole();
        $refund = RevenueEvent::query()->refunds()->sole();
        $this->assertSame(-2900, $refund->amount);
        $this->assertSame('EUR', $refund->currency);
        $this->assertSame($sale->id, $refund->refund_of_id);
        $this->assertSame($this->buyer->id, $refund->subscriber_id);
        $this->assertSame("{$this->user->id}:A-17:refund:r1", $refund->source_id);
    }

    public function test_repeated_refund_is_recorded_once(): void
    {
        $this->purchase()->assertOk();
        $this->refund()->assertOk();

        $this->refund()->assertOk()->assertJson(['success' => true, 'refund_recorded' => false]);

        $this->assertSame(1, RevenueEvent::query()->refunds()->count());
    }

    public function test_refund_of_an_unknown_order(): void
    {
        $this->purchase()->assertOk();

        $this->refund(['order_id' => 'X-1'])->assertOk()->assertJson(['refund_recorded' => false]);

        $this->assertSame(0, RevenueEvent::query()->refunds()->count());
    }

    public function test_refund_does_not_fire_the_purchase_automation(): void
    {
        $events = [];
        $this->mock(AutomationService::class, function ($service) use (&$events) {
            $service->shouldReceive('processEvent')->andReturnUsing(function (string $event) use (&$events) {
                $events[] = $event;
            });
        });

        $this->purchase()->assertOk();
        $this->refund()->assertOk()->assertJson(['refund_recorded' => true]);

        $this->assertSame(['purchase'], $events);
    }

    public function test_refund_works_after_the_contact_was_removed(): void
    {
        $this->purchase()->assertOk();
        $this->buyer->forceDelete();

        $this->refund()->assertOk()->assertJson(['refund_recorded' => true]);

        $this->assertSame(-2900, RevenueEvent::query()->refunds()->sole()->amount);
    }

    public function test_an_order_number_too_long_for_the_key_is_still_sold_and_refunded(): void
    {
        $orderId = str_repeat('9', 300);

        $this->purchase(['order_id' => $orderId])->assertOk();
        $this->refund(['order_id' => $orderId])->assertOk()->assertJson(['refund_recorded' => true]);

        $sale = RevenueEvent::sales()->sole();
        $this->assertSame("{$this->user->id}:" . sha1($orderId), $sale->source_id);
        $this->assertSame($sale->id, RevenueEvent::query()->refunds()->sole()->refund_of_id);
    }

    public function test_refund_in_another_currency_is_not_booked(): void
    {
        $this->purchase()->assertOk();
        Log::spy();

        $this->refund(['currency' => 'PLN'])->assertOk()->assertJson(['refund_recorded' => false]);

        $this->assertSame(0, RevenueEvent::query()->refunds()->count());
        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $message, array $context) => $context['entry_id'] === RevenueEvent::sole()->id
                && $context['sale_currency'] === 'EUR'
                && $context['refund_currency'] === 'PLN')
            ->once();
    }

    public function test_the_currency_of_a_refund_is_compared_ignoring_case(): void
    {
        $this->purchase()->assertOk();

        $this->refund(['currency' => 'eur'])->assertOk()->assertJson(['refund_recorded' => true]);
    }

    public function test_a_refund_needs_the_order_and_the_amount(): void
    {
        $this->webhook(['event' => 'refund', 'data' => ['refund_id' => str_repeat('r', 101)]])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['data.order_id', 'data.value', 'data.refund_id'], 'details')
            ->assertJsonMissingPath('details.subscriber_email');
    }

    public function test_a_purchase_still_needs_the_buyers_address(): void
    {
        $this->webhook(['event' => 'purchase', 'data' => ['order_id' => 'A-17', 'value' => 129]])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['subscriber_email'], 'details');
    }

    public function test_a_ledger_failure_asks_the_sender_to_repeat(): void
    {
        $this->mock(SalesLedger::class, fn ($ledger) => $ledger->shouldReceive('recordOrderRefund')
            ->andThrow(new \RuntimeException('secret detail buyer@example.com')));
        Log::spy();

        $response = $this->refund();

        $response->assertStatus(500)->assertJson(['success' => false, 'message' => 'The refund could not be recorded']);
        $this->assertStringNotContainsString('secret detail', $response->getContent());
        Log::shouldHaveReceived('error')
            ->withArgs(fn (string $message, array $context) => ! str_contains(json_encode($context), 'example.com'))
            ->once();
    }

    public function test_an_order_of_another_account_cannot_be_refunded(): void
    {
        $this->purchase()->assertOk();
        $stranger = User::factory()->create();
        $this->key = ApiKey::generate($stranger->id, 'Other shop', ['subscribers:write'])['key'];

        $this->refund()->assertOk()->assertJson(['refund_recorded' => false]);

        $this->assertSame(0, RevenueEvent::query()->refunds()->count());
    }

    private function purchase(array $data = []): TestResponse
    {
        return $this->webhook([
            'event' => 'purchase',
            'subscriber_email' => 'buyer@example.com',
            'data' => $data + ['order_id' => 'A-17', 'value' => 129, 'currency' => 'EUR'],
        ]);
    }

    private function refund(array $data = []): TestResponse
    {
        return $this->webhook([
            'event' => 'refund',
            'data' => $data + ['order_id' => 'A-17', 'value' => 29, 'refund_id' => 'r1'],
        ]);
    }

    private function webhook(array $payload): TestResponse
    {
        return $this->postJson('/api/webhooks/purchase', $payload, ['Authorization' => "Bearer {$this->key}"]);
    }
}

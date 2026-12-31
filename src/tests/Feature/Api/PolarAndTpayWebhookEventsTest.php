<?php

namespace Tests\Feature\Api;

use App\Jobs\DispatchWebhookJob;
use App\Models\ApiKey;
use App\Models\PolarProduct;
use App\Models\User;
use App\Models\Webhook;
use App\Services\WebhookDispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\PolarWebhooks;
use Tests\TestCase;

/**
 * Polar and Tpay purchases are sent as outgoing webhooks, but the event names
 * were missing from Webhook::EVENTS, so the API refused to subscribe to them.
 */
class PolarAndTpayWebhookEventsTest extends TestCase
{
    use PolarWebhooks;
    use RefreshDatabase;

    private const PRODUCT = 'b8d0f2a4-6c1e-4b3d-9f5a-7c9e1b3d5f06';

    private const EVENTS = [
        'polar.order_paid',
        'polar.order_refunded',
        'tpay.purchase_completed',
        'tpay.payment_chargeback',
    ];

    private User $user;

    private string $apiKey;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        $this->savePolarWebhookSecret();

        $this->user = User::factory()->create();
        $this->apiKey = ApiKey::generate(
            $this->user->id,
            'Test Key',
            ['webhooks:read', 'webhooks:write']
        )['key'];
    }

    private function registerWebhook(array $events): \Illuminate\Testing\TestResponse
    {
        return $this->withHeaders(['Authorization' => 'Bearer ' . $this->apiKey])
            ->postJson('/api/v1/webhooks', [
                'name' => 'n8n Workflow: Purchases',
                'url' => 'https://n8n.example.com/webhook/purchases',
                'events' => $events,
            ]);
    }

    public function test_polar_and_tpay_purchase_events_can_be_registered_as_webhook_events(): void
    {
        $this->registerWebhook(self::EVENTS)->assertStatus(201);

        $this->assertDatabaseCount('webhooks', 1);
        $this->assertSame(self::EVENTS, Webhook::sole()->events);
    }

    public function test_a_signed_polar_order_paid_delivery_queues_the_webhook_for_polar_order_paid(): void
    {
        PolarProduct::create([
            'user_id' => $this->user->id,
            'polar_product_id' => self::PRODUCT,
            'polar_price_id' => self::POLAR_PRICE,
            'name' => 'Course',
            'price' => 10000,
            'currency' => 'USD',
            'type' => 'one_time',
        ]);
        $this->registerWebhook(['polar.order_paid'])->assertStatus(201);
        $webhook = Webhook::sole();

        Queue::fake();

        $this->deliverPolar($this->polarEvent('order.paid', $this->polarOrder(self::PRODUCT)))
            ->assertOk();

        Queue::assertPushed(
            DispatchWebhookJob::class,
            fn (DispatchWebhookJob $job) => $job->webhookId === $webhook->id
                && $job->event === 'polar.order_paid'
        );
    }

    #[DataProvider('purchaseEvents')]
    public function test_a_purchase_event_is_queued_for_a_webhook_subscribed_to_it(string $event): void
    {
        $this->registerWebhook([$event])->assertStatus(201);
        $webhook = Webhook::sole();

        Queue::fake();

        app(WebhookDispatcher::class)->dispatch($this->user->id, $event, ['id' => 'test']);

        Queue::assertPushed(
            DispatchWebhookJob::class,
            fn (DispatchWebhookJob $job) => $job->webhookId === $webhook->id && $job->event === $event
        );
    }

    public static function purchaseEvents(): array
    {
        return [
            'polar.order_paid' => ['polar.order_paid'],
            'polar.order_refunded' => ['polar.order_refunded'],
            'tpay.purchase_completed' => ['tpay.purchase_completed'],
            'tpay.payment_chargeback' => ['tpay.payment_chargeback'],
        ];
    }
}

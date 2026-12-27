<?php

namespace App\Http\Controllers\Webhooks;

use App\Http\Controllers\Controller;
use App\Models\PolarTransaction;
use App\Services\PolarService;
use App\Services\WebhookDispatcher;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class PolarController extends Controller
{
    /** Longer than any single attempt can run; Polar gives up on an attempt after 10 seconds */
    private const IN_FLIGHT_SECONDS = 120;

    public function __construct(
        private PolarService $polarService,
        private WebhookDispatcher $webhookDispatcher
    ) {}

    /**
     * Handle incoming Polar webhook.
     *
     * Polar signs a delivery the Standard Webhooks way: the headers webhook-id (the same on
     * every retry and redelivery of an event), webhook-timestamp and webhook-signature.
     * See https://polar.sh/docs/integrate/webhooks/delivery
     */
    public function handle(Request $request): Response
    {
        $payload = $request->getContent();
        $webhookId = $request->header('webhook-id');
        $timestamp = $request->header('webhook-timestamp');
        $signature = $request->header('webhook-signature');

        if (!$webhookId || !$timestamp || !$signature) {
            Log::warning('Polar webhook: missing signature headers');
            return response('Missing signature', 403);
        }

        if (!$this->polarService->verifyWebhookSignature($payload, $webhookId, $timestamp, $signature)) {
            Log::warning('Polar webhook: invalid signature', ['webhook_id' => $webhookId]);
            return response('Invalid signature', 403);
        }

        $event = json_decode($payload, true);

        if (!is_array($event) || !is_string($event['type'] ?? null) || !is_array($event['data'] ?? null)) {
            Log::warning('Polar webhook: invalid payload', ['webhook_id' => $webhookId]);
            return response('Invalid payload', 400);
        }

        $eventType = $event['type'];

        Log::info('Polar webhook received', [
            'type' => $eventType,
            'webhook_id' => $webhookId,
        ]);

        // A retry can arrive while an earlier attempt of the same delivery is still running.
        // It is answered as failed, so Polar sends it again once this attempt is done.
        $inFlight = Cache::lock('polar-webhook:' . $webhookId, self::IN_FLIGHT_SECONDS);

        if (!$inFlight->get()) {
            Log::info('Polar webhook: delivery already in progress', ['webhook_id' => $webhookId]);
            return response('Delivery in progress', 409);
        }

        try {
            $this->processEvent($eventType, $event);
        } catch (\Throwable $e) {
            Log::error('Polar webhook: processing failed', [
                'type' => $eventType,
                'webhook_id' => $webhookId,
                'error' => $e->getMessage(),
            ]);

            // Anything but 2xx makes Polar deliver the event again (10 attempts in all), and
            // every handler is safe to repeat, so a payment is not lost to a passing failure.
            return response('Processing failed', 500);
        } finally {
            $inFlight->release();
        }

        return response('OK', 200);
    }

    /**
     * Process the Polar event.
     *
     * Only a paid order is a sale (Polar's guide to webhook events names order.paid as the
     * event to fulfil a purchase on), and it is also how the first payment of a subscription and every renewal arrive.
     * Checkout, subscription, customer and benefit events describe the same purchase from
     * other angles; recording them too is what used to count one sale several times.
     */
    private function processEvent(string $eventType, array $event): void
    {
        switch ($eventType) {
            case 'order.paid':
                $transaction = $this->polarService->handleOrderPaid($event);
                if ($transaction?->wasRecentlyCreated) {
                    $this->dispatchNetSendoWebhook('polar.order_paid', $transaction);
                }
                break;

            case 'order.refunded':
                $transaction = $this->polarService->handleOrderRefunded($event);
                if ($transaction) {
                    $this->dispatchNetSendoWebhook('polar.order_refunded', $transaction);
                }
                break;

            default:
                // Ids only: the payload carries the buyer's name, address and e-mail
                Log::info('Polar webhook: event not acted on', [
                    'type' => $eventType,
                    'id' => $event['data']['id'] ?? null,
                ]);
                break;
        }
    }

    /**
     * Dispatch event to NetSendo webhooks.
     */
    private function dispatchNetSendoWebhook(string $eventName, PolarTransaction $transaction): void
    {
        $this->webhookDispatcher->dispatch($transaction->user_id, $eventName, [
            'transaction_id' => $transaction->id,
            'product' => $transaction->product ? [
                'id' => $transaction->product->id,
                'name' => $transaction->product->name,
                'polar_product_id' => $transaction->product->polar_product_id,
            ] : null,
            'customer_email' => $transaction->customer_email,
            'customer_name' => $transaction->customer_name,
            'amount' => $transaction->amount,
            'formatted_amount' => $transaction->formatted_amount,
            'currency' => $transaction->currency,
            'status' => $transaction->status,
            'subscriber' => $transaction->subscriber ? [
                'id' => $transaction->subscriber->id,
                'email' => $transaction->subscriber->email,
                'first_name' => $transaction->subscriber->first_name,
                'last_name' => $transaction->subscriber->last_name,
            ] : null,
            'polar_checkout_id' => $transaction->polar_checkout_id,
            'polar_order_id' => $transaction->polar_order_id,
            'polar_subscription_id' => $transaction->polar_subscription_id,
            'created_at' => $transaction->created_at->toISOString(),
        ]);
    }
}

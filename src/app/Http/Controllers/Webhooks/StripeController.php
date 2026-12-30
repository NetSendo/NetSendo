<?php

namespace App\Http\Controllers\Webhooks;

use App\Http\Controllers\Controller;
use App\Models\StripeConnection;
use App\Models\StripeEvent;
use App\Models\StripeTransaction;
use App\Services\AffiliateConversionService;
use App\Services\SalesFunnelService;
use App\Services\Stripe\EventOutcome;
use App\Services\Stripe\StripeConnections;
use App\Services\Stripe\StripeEventJournal;
use App\Services\Stripe\StripeServices;
use App\Services\WebhookDispatcher;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

class StripeController extends Controller
{
    public function __construct(
        private WebhookDispatcher $webhookDispatcher,
        private SalesFunnelService $salesFunnelService,
        private AffiliateConversionService $affiliateConversionService
    ) {}

    /**
     * Handle incoming Stripe webhook sent to the old address, which belongs to
     * one connection.
     */
    public function handle(Request $request, StripeConnections $connections, StripeServices $services): Response
    {
        $connection = $connections->legacy();
        if (!$connection) {
            return response('Not found', 404);
        }

        return $this->receive(
            $request,
            $connection,
            $services,
            fn () => $connection->legacy_webhook_secret ?: $connection->webhook_secret
        );
    }

    /**
     * Handle incoming Stripe webhook sent to the address of a connection.
     */
    public function handleConnection(
        Request $request,
        StripeConnections $connections,
        StripeServices $services,
        string $webhookKey
    ): Response {
        $connection = $connections->byWebhookKey($webhookKey);
        if (!$connection?->isActive()) {
            return response('Not found', 404);
        }

        return $this->receive($request, $connection, $services, fn () => $connection->webhook_secret);
    }

    /**
     * Check the signature and handle the event for the connection.
     *
     * @param \Closure(): ?string $secret read only here, where an unreadable value is caught
     */
    private function receive(
        Request $request,
        StripeConnection $connection,
        StripeServices $services,
        \Closure $secret
    ): Response {
        $stripe = $services->for($connection);
        $payload = $request->getContent();
        $sigHeader = $request->header('Stripe-Signature');

        if (!$sigHeader) {
            Log::warning('Stripe webhook: missing signature header', [
                'connection_id' => $connection->id,
            ]);
            return response('Missing signature', 400);
        }

        try {
            $event = $stripe->verifyWebhookSignature($payload, $sigHeader, $secret());
        } catch (\Stripe\Exception\SignatureVerificationException $e) {
            Log::warning('Stripe webhook: invalid signature', [
                'connection_id' => $connection->id,
                'error' => $e->getMessage(),
            ]);
            return response('Invalid signature', 400);
        } catch (\Exception $e) {
            Log::error('Stripe webhook: verification failed', [
                'connection_id' => $connection->id,
                'error' => $e->getMessage(),
            ]);
            return response('Verification failed', 400);
        }

        Log::info('Stripe webhook received', [
            'connection_id' => $connection->id,
            'type' => $event->type,
            'id' => $event->id,
        ]);

        try {
            $this->noteEvent($connection);
            app(StripeEventJournal::class)->run(
                $connection,
                $event,
                fn () => $this->processEvent($connection, $event)
            );
        } catch (LockTimeoutException) {
            Log::warning('Stripe webhook: connection is busy', [
                'connection_id' => $connection->id,
                'type' => $event->type,
                'id' => $event->id,
            ]);

            // Stripe delivers the event again later
            return response('Busy', 503);
        } catch (\Throwable $e) {
            Log::error('Stripe webhook: processing failed', [
                'connection_id' => $connection->id,
                'type' => $event->type,
                'id' => $event->id,
                ...$this->describe($e),
            ]);

            // Not done: an error makes Stripe deliver the event again
            return response('Processing failed', 500);
        }

        return response('OK', 200);
    }

    /**
     * Keep when the connection last got an event, written at most once a minute.
     */
    private function noteEvent(StripeConnection $connection): void
    {
        if ($connection->last_event_at?->gt(now()->subMinute())) {
            return;
        }

        // Past the model: nothing else of the row changes, "updated_at" included
        StripeConnection::whereKey($connection->id)->toBase()->update(['last_event_at' => now()]);
    }

    /**
     * Process the Stripe event of a connection and say what became of it.
     */
    private function processEvent(StripeConnection $connection, \Stripe\Event $event): EventOutcome
    {
        $stripe = app(StripeServices::class)->for($connection);
        $object = $event->data->object;
        $objectId = $object->id ?? null;

        switch ($event->type) {
            case 'checkout.session.completed':
                $transaction = $stripe->handleCheckoutCompleted($event);
                if (!$transaction) {
                    return EventOutcome::skipped(
                        ($object->payment_status ?? null) === 'unpaid'
                            ? StripeEvent::REASON_NOT_PAID
                            : StripeEvent::REASON_NOT_HANDLED,
                        $objectId
                    );
                }
                if ($transaction->wasRecentlyCreated) {
                    $this->afterPurchase($transaction, $object);
                }
                return EventOutcome::accepted($objectId);

            case 'charge.refunded':
                $transaction = $stripe->handleChargeRefunded($event);
                if (!$transaction) {
                    return EventOutcome::skipped(StripeEvent::REASON_NOT_HANDLED, $objectId);
                }
                $this->afterRefund($transaction);
                return EventOutcome::accepted($objectId);

            case 'payment_intent.succeeded':
                // Handled by checkout.session.completed
                Log::info('Stripe payment_intent.succeeded (handled via checkout)', [
                    'connection_id' => $connection->id,
                    'payment_intent' => $objectId,
                ]);
                return EventOutcome::skipped(StripeEvent::REASON_NOT_HANDLED, $objectId);

            default:
                Log::info('Stripe webhook: unhandled event type', [
                    'connection_id' => $connection->id,
                    'type' => $event->type,
                ]);
                return EventOutcome::skipped(StripeEvent::REASON_NOT_HANDLED, $objectId);
        }
    }

    private function afterPurchase(StripeTransaction $transaction, object $session): void
    {
        $this->attempt('outgoing webhook', $transaction, fn () => $this->dispatchNetSendoWebhook(
            'stripe.purchase_completed',
            $transaction
        ));

        // Process sales funnel actions (subscribe to list, add tag)
        $this->attempt('sales funnel', $transaction, function () use ($transaction) {
            if ($funnel = $transaction->product?->salesFunnel) {
                $this->salesFunnelService->processPurchase(
                    $funnel,
                    $transaction->customer_email,
                    $transaction->customer_name
                );
            }
        });

        // Track affiliate conversion (purchase)
        $this->attempt('affiliate conversion', $transaction, function () use ($transaction, $session) {
            $this->affiliateConversionService->processStripeCheckoutSession($session, $transaction->user_id);
        });
    }

    private function afterRefund(StripeTransaction $transaction): void
    {
        $this->attempt('outgoing webhook', $transaction, fn () => $this->dispatchNetSendoWebhook(
            'stripe.payment_refunded',
            $transaction
        ));

        // The commission is taken back once, when the whole payment is returned
        if ($transaction->wasChanged('status') && $transaction->isRefunded()) {
            $this->attempt('affiliate refund', $transaction, function () use ($transaction) {
                $this->affiliateConversionService->recordRefund($transaction->stripe_session_id, $transaction->amount);
            });
        }
    }

    /**
     * Run what follows a stored payment. The payment is booked already, so an
     * error here is only logged and stops neither the other actions nor the answer.
     */
    private function attempt(string $action, StripeTransaction $transaction, \Closure $callback): void
    {
        try {
            $callback();
        } catch (\Throwable $e) {
            Log::warning('Stripe webhook: side action failed', [
                'connection_id' => $transaction->stripe_connection_id,
                'action' => $action,
                'transaction_id' => $transaction->id,
                ...$this->describe($e),
            ]);
        }
    }

    /**
     * An error for the log, without the message of a database error: it quotes
     * the values, the buyer's address among them.
     */
    private function describe(\Throwable $e): array
    {
        return [
            'exception' => $e::class,
            'code' => $e->getCode(),
            'error' => $e instanceof \PDOException ? null : $e->getMessage(),
        ];
    }

    /**
     * Dispatch event to NetSendo webhooks.
     */
    private function dispatchNetSendoWebhook(string $eventName, $transaction): void
    {
        $data = [
            'transaction_id' => $transaction->id,
            'product' => $transaction->product ? [
                'id' => $transaction->product->id,
                'name' => $transaction->product->name,
                'stripe_product_id' => $transaction->product->stripe_product_id,
            ] : null,
            'customer_email' => $transaction->customer_email,
            'customer_name' => $transaction->customer_name,
            'amount' => $transaction->amount,
            'amount_refunded' => $transaction->amount_refunded,
            'formatted_amount' => $transaction->formatted_amount,
            'currency' => $transaction->currency,
            'status' => $transaction->status,
            'subscriber' => $transaction->subscriber ? [
                'id' => $transaction->subscriber->id,
                'email' => $transaction->subscriber->email,
                'first_name' => $transaction->subscriber->first_name,
                'last_name' => $transaction->subscriber->last_name,
            ] : null,
            'stripe_session_id' => $transaction->stripe_session_id,
            'stripe_payment_intent_id' => $transaction->stripe_payment_intent_id,
            'created_at' => $transaction->created_at->toISOString(),
        ];

        $this->webhookDispatcher->dispatch($transaction->user_id, $eventName, $data);
    }
}

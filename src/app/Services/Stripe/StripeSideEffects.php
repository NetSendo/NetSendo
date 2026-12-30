<?php

namespace App\Services\Stripe;

use App\Models\StripeTransaction;
use App\Services\AffiliateConversionService;
use App\Services\SalesFunnelService;
use App\Services\WebhookDispatcher;
use Illuminate\Support\Facades\Log;
use Stripe\StripeObject;

/**
 * What follows a payment or a refund that is stored already: the outgoing
 * webhook, the sales funnel and the partner's commission.
 */
class StripeSideEffects
{
    public function __construct(
        private WebhookDispatcher $webhookDispatcher,
        private SalesFunnelService $salesFunnelService,
        private AffiliateConversionService $affiliateConversionService
    ) {}

    /**
     * The refund of a payment can be known before its purchase. When it was announced already,
     * the commission that is made only here is taken back here as well; when it still has to be,
     * that follows with the announcement.
     *
     * @param StripeObject $session the checkout session the payment was made in
     */
    public function afterPurchase(StripeTransaction $transaction, StripeObject $session): void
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

        if ($transaction->isRefunded() && !$transaction->hasRefundToAnnounce()) {
            $this->takeCommissionBack($transaction);
        }
    }

    /**
     * Only a payment for a product was announced, so only its refund is.
     *
     * @param bool|null $nowInFull whether this refund returned what was left of the payment;
     *                             null to see it from what the last save changed
     */
    public function afterRefund(StripeTransaction $transaction, ?bool $nowInFull = null): void
    {
        if ($transaction->stripe_product_id === null) {
            return;
        }

        $this->attempt('outgoing webhook', $transaction, fn () => $this->dispatchNetSendoWebhook(
            'stripe.payment_refunded',
            $transaction
        ));

        // The commission is taken back once, when the whole payment is returned
        $nowInFull ??= $transaction->wasChanged('status') && $transaction->isRefunded();
        if ($nowInFull) {
            $this->takeCommissionBack($transaction);
        }
    }

    /** A commission is found by the checkout session of its purchase. */
    private function takeCommissionBack(StripeTransaction $transaction): void
    {
        if ($transaction->stripe_session_id === null) {
            return;
        }

        $this->attempt('affiliate refund', $transaction, function () use ($transaction) {
            $this->affiliateConversionService->recordRefund($transaction->stripe_session_id, $transaction->amount);
        });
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

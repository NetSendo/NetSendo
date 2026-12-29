<?php

namespace App\Services;

use App\Models\StripeConnection;
use App\Models\StripeProduct;
use App\Models\StripeTransaction;
use App\Services\Sales\BuyerMatcher;
use App\Services\Sales\SalesLedger;
use App\Services\Stripe\StripeConnections;
use App\Services\Stripe\StripeConnectionUnusable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Stripe\Checkout\Session;
use Stripe\Exception\ApiConnectionException;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\RateLimitException;
use Stripe\Exception\SignatureVerificationException;
use Stripe\StripeClient;
use Stripe\StripeObject;
use Stripe\Webhook;

/**
 * What NetSendo does in one Stripe account. Built by StripeServices for a connection.
 */
class StripeService
{
    public function __construct(
        private StripeConnection $connection,
        private ?StripeClient $client = null
    ) {}

    /**
     * Built when Stripe is first asked: events of a connection without a usable
     * key are still received.
     *
     * @throws StripeConnectionUnusable
     */
    private function client(): StripeClient
    {
        return $this->client ??= app(StripeConnections::class)->client($this->connection);
    }

    /**
     * Create a product in Stripe and save it locally.
     */
    public function createProduct(int $userId, array $data): StripeProduct
    {
        try {
            // Create product in Stripe
            $stripeProduct = $this->client()->products->create([
                'name' => $data['name'],
                'description' => $data['description'] ?? null,
                'metadata' => [
                    'netsendo_user_id' => $userId,
                ],
            ]);

            // Create price in Stripe
            $priceData = [
                'product' => $stripeProduct->id,
                'unit_amount' => $data['price'],
                'currency' => strtolower($data['currency'] ?? 'pln'),
            ];

            if (($data['type'] ?? 'one_time') === 'subscription') {
                $priceData['recurring'] = [
                    'interval' => $data['interval'] ?? 'month',
                ];
            }

            $stripePrice = $this->client()->prices->create($priceData);

            // Create local product
            return StripeProduct::create([
                'user_id' => $userId,
                'stripe_connection_id' => $this->connection->id,
                'stripe_product_id' => $stripeProduct->id,
                'stripe_price_id' => $stripePrice->id,
                'name' => $data['name'],
                'description' => $data['description'] ?? null,
                'price' => $data['price'],
                'currency' => strtoupper($data['currency'] ?? 'PLN'),
                'type' => $data['type'] ?? 'one_time',
                'is_active' => true,
                'metadata' => $data['metadata'] ?? null,
            ]);

        } catch (ApiErrorException $e) {
            Log::error('Stripe product creation failed', [
                'error' => $e->getMessage(),
                'user_id' => $userId,
            ]);
            throw $e;
        }
    }

    /**
     * Update a product in Stripe and locally.
     */
    public function updateProduct(StripeProduct $product, array $data): StripeProduct
    {
        try {
            // Update product in Stripe
            if ($product->stripe_product_id) {
                $this->client()->products->update($product->stripe_product_id, [
                    'name' => $data['name'] ?? $product->name,
                    'description' => $data['description'] ?? $product->description,
                ]);
            }

            // If price changed, create a new price (Stripe prices are immutable)
            if (isset($data['price']) && $data['price'] !== $product->price) {
                $newPrice = $this->client()->prices->create([
                    'product' => $product->stripe_product_id,
                    'unit_amount' => $data['price'],
                    'currency' => strtolower($data['currency'] ?? $product->currency),
                ]);

                // Deactivate old price
                if ($product->stripe_price_id) {
                    $this->client()->prices->update($product->stripe_price_id, ['active' => false]);
                }

                $data['stripe_price_id'] = $newPrice->id;
            }

            // Update local product
            $product->update([
                'name' => $data['name'] ?? $product->name,
                'description' => $data['description'] ?? $product->description,
                'price' => $data['price'] ?? $product->price,
                'currency' => isset($data['currency']) ? strtoupper($data['currency']) : $product->currency,
                'is_active' => $data['is_active'] ?? $product->is_active,
                'stripe_price_id' => $data['stripe_price_id'] ?? $product->stripe_price_id,
                'metadata' => $data['metadata'] ?? $product->metadata,
            ]);

            return $product->fresh();

        } catch (ApiErrorException $e) {
            Log::error('Stripe product update failed', [
                'error' => $e->getMessage(),
                'product_id' => $product->id,
            ]);
            throw $e;
        }
    }

    /**
     * Archive a product (soft delete locally, archive in Stripe).
     */
    public function archiveProduct(StripeProduct $product): bool
    {
        try {
            // Archive in Stripe
            if ($product->stripe_product_id) {
                $this->client()->products->update($product->stripe_product_id, ['active' => false]);
            }

            // Soft delete locally
            $product->update(['is_active' => false]);
            $product->delete();

            return true;

        } catch (ApiErrorException $e) {
            Log::error('Stripe product archive failed', [
                'error' => $e->getMessage(),
                'product_id' => $product->id,
            ]);
            throw $e;
        }
    }

    /**
     * Create a checkout session for a product.
     */
    public function createCheckoutSession(StripeProduct $product, array $options = []): Session
    {
        $metadata = [
            'netsendo_product_id' => $product->id,
            'netsendo_user_id' => $product->user_id,
            'netsendo_connection_id' => $this->connection->id,
        ];
        $mode = $product->type === 'subscription' ? 'subscription' : 'payment';

        try {
            $sessionData = [
                'payment_method_types' => ['card'],
                'line_items' => [[
                    'price' => $product->stripe_price_id,
                    'quantity' => 1,
                ]],
                'mode' => $mode,
                'success_url' => $options['success_url'] ?? config('app.url') . '/checkout/success?session_id={CHECKOUT_SESSION_ID}',
                'cancel_url' => $options['cancel_url'] ?? config('app.url') . '/checkout/cancel',
                'metadata' => $metadata,
                // The charge or the invoices carry it too, so each names its product itself
                $mode === 'subscription' ? 'subscription_data' : 'payment_intent_data' => ['metadata' => $metadata],
            ];

            if (isset($options['customer_email'])) {
                $sessionData['customer_email'] = $options['customer_email'];
            }

            return $this->client()->checkout->sessions->create($sessionData);

        } catch (ApiErrorException $e) {
            Log::error('Stripe checkout session creation failed', [
                'error' => $e->getMessage(),
                'product_id' => $product->id,
            ]);
            throw $e;
        }
    }

    /**
     * Verify webhook signature, by default with the secret of the connection.
     *
     * @throws SignatureVerificationException
     */
    public function verifyWebhookSignature(string $payload, string $signature, ?string $secret = null): \Stripe\Event
    {
        $secret ??= $this->connection->webhook_secret;

        // A signature made with an empty secret proves nothing
        if (!$secret) {
            throw SignatureVerificationException::factory('No webhook secret is saved.', $payload, $signature);
        }

        return Webhook::constructEvent($payload, $signature, $secret);
    }

    /**
     * Handle checkout.session.completed event.
     *
     * Stripe may deliver one event several times, also at once: a session is
     * stored once, together with its sales ledger entry. An exception leaves
     * neither, so the event can be taken again.
     *
     * @return StripeTransaction|null wasRecentlyCreated is true on the first delivery only;
     *                                null when the session is not a paid order of a known product
     */
    public function handleCheckoutCompleted(\Stripe\Event $event): ?StripeTransaction
    {
        $session = $event->data->object;

        $productId = $session->metadata['netsendo_product_id'] ?? null;
        if (!$productId) {
            Log::warning('Stripe webhook missing metadata', [
                'session_id' => $session->id,
            ]);
            return null;
        }

        // The buyer paid for an archived product too
        $product = StripeProduct::withTrashed()->find($productId);
        if (!$product) {
            Log::warning('Stripe webhook product not found', [
                'session_id' => $session->id,
                'product_id' => $productId,
            ]);
            return null;
        }

        // A connection sells only its own products
        if ($product->stripe_connection_id !== $this->connection->id) {
            Log::warning('Stripe webhook product of another connection', [
                'session_id' => $session->id,
                'product_id' => $product->id,
                'connection_id' => $this->connection->id,
            ]);
            return null;
        }

        if (($session->payment_status ?? null) === 'unpaid') {
            Log::info('Stripe checkout session not paid', [
                'session_id' => $session->id,
            ]);
            return null;
        }

        $customerEmail = $session->customer_details->email ?? $session->customer_email ?? null;
        $values = [
            'user_id' => $product->user_id,
            'stripe_connection_id' => $this->connection->id,
            'stripe_product_id' => $product->id,
            'subscriber_id' => app(BuyerMatcher::class)->match($product->user_id, $customerEmail),
            'stripe_payment_intent_id' => $this->stripeId($session->payment_intent ?? null),
            'stripe_invoice_id' => $this->stripeId($session->invoice ?? null),
            'stripe_subscription_id' => $this->stripeId($session->subscription ?? null),
            'stripe_customer_id' => $this->stripeId($session->customer ?? null),
            'customer_email' => $customerEmail,
            // Cut to the column: MySQL would refuse a longer one with every delivery
            'customer_name' => mb_substr($session->customer_details->name ?? '', 0, 255) ?: null,
            'amount' => $session->amount_total ?? 0,
            'currency' => strtoupper($session->currency ?? 'PLN'),
            'status' => 'completed',
            'metadata' => [
                'payment_status' => $session->payment_status ?? null,
                'mode' => $session->mode ?? null,
                'livemode' => $session->livemode ?? null,
            ],
        ];

        $transaction = DB::transaction(function () use ($session, $values) {
            // Nothing may be read before the insert: on MySQL the transaction would then
            // not see a row that another delivery stores in the meantime
            $transaction = StripeTransaction::createOrFirst(['stripe_session_id' => $session->id], $values);
            app(SalesLedger::class)->syncTransaction($transaction);

            return $transaction;
        }, 3);

        if ($transaction->wasRecentlyCreated) {
            Log::info('Stripe transaction created', [
                'transaction_id' => $transaction->id,
                'product_id' => $product->id,
                'amount' => $transaction->amount,
            ]);
        }

        return $transaction;
    }

    /**
     * Handle charge.refunded event.
     *
     * Stripe gives the sum of all refunds of the charge so far.
     *
     * @return StripeTransaction|null null when the payment is not ours or the refunded sum did not grow
     */
    public function handleChargeRefunded(\Stripe\Event $event): ?StripeTransaction
    {
        $charge = $event->data->object;

        $found = $this->findTransactionOfCharge($charge);
        if (!$found) {
            Log::warning('Stripe refund: transaction not found', [
                'charge_id' => $charge->id,
                'payment_intent' => $this->stripeId($charge->payment_intent ?? null),
            ]);
            return null;
        }

        $transaction = DB::transaction(function () use ($found, $charge) {
            // Read again under lock: of two deliveries at once only one may see the sum grow
            $transaction = StripeTransaction::whereKey($found->id)->lockForUpdate()->firstOrFail();

            $refunded = min((int) ($charge->amount_refunded ?? 0), $transaction->amount);
            if ($refunded <= $transaction->amount_refunded) {
                return null;
            }

            $isFull = ($charge->refunded ?? null) === true || $refunded === $transaction->amount;

            $transaction->update([
                'status' => $isFull ? 'refunded' : $transaction->status,
                'amount_refunded' => $refunded,
                'stripe_charge_id' => $this->stripeId($charge),
                'stripe_payment_intent_id' => $transaction->stripe_payment_intent_id
                    ?? $this->stripeId($charge->payment_intent ?? null),
                'metadata' => array_merge($transaction->metadata ?? [], [
                    'refund_id' => $charge->refunds->data[0]->id ?? null,
                    'refunded_at' => now()->toISOString(),
                ]),
            ]);
            app(SalesLedger::class)->syncTransaction($transaction);

            return $transaction;
        }, 3);

        if ($transaction) {
            Log::info('Stripe transaction refunded', [
                'transaction_id' => $transaction->id,
                'amount_refunded' => $transaction->amount_refunded,
            ]);
        }

        return $transaction;
    }

    private function findTransactionOfCharge(StripeObject $charge): ?StripeTransaction
    {
        $paymentIntentId = $this->stripeId($charge->payment_intent ?? null);

        // The checkout session of a subscription names its invoice, not the payment
        return $this->findTransaction('stripe_payment_intent_id', $paymentIntentId)
            ?? $this->findTransaction('stripe_charge_id', $this->stripeId($charge))
            ?? $this->findTransaction('stripe_invoice_id', $this->stripeId($charge->invoice ?? null))
            ?? $this->findTransaction('stripe_invoice_id', $paymentIntentId ? $this->lookUpInvoiceId($paymentIntentId) : null);
    }

    /**
     * A missing ID finds nothing. As a condition it would find any payment without one.
     */
    private function findTransaction(string $column, ?string $stripeId): ?StripeTransaction
    {
        return $stripeId
            ? StripeTransaction::where('stripe_connection_id', $this->connection->id)
                ->where($column, $stripeId)->orderBy('id')->first()
            : null;
    }

    /**
     * Ask Stripe for the invoice of a payment. An error that may pass is thrown, so that the
     * event is delivered again. The others would come back with every delivery, also for
     * payments made outside NetSendo, so they count as "no invoice".
     */
    private function lookUpInvoiceId(string $paymentIntentId): ?string
    {
        try {
            return $this->invoiceIdOfPaymentIntent($paymentIntentId);
        } catch (StripeConnectionUnusable $e) {
            Log::warning('Stripe refund: no key to look up the invoice', [
                'payment_intent' => $paymentIntentId,
                'connection_id' => $this->connection->id,
            ]);
            return null;
        } catch (ApiErrorException $e) {
            if ($e instanceof ApiConnectionException || $e instanceof RateLimitException || $e->getHttpStatus() >= 500) {
                throw $e;
            }

            Log::warning('Stripe refund: invoice lookup refused', [
                'payment_intent' => $paymentIntentId,
                'exception' => $e::class,
                'http_status' => $e->getHttpStatus(),
            ]);
            return null;
        }
    }

    protected function invoiceIdOfPaymentIntent(string $paymentIntentId): ?string
    {
        $payments = $this->client()->invoicePayments->all([
            'payment' => ['type' => 'payment_intent', 'payment_intent' => $paymentIntentId],
            'limit' => 1,
        ]);

        return $this->stripeId($payments->data[0]->invoice ?? null);
    }

    /**
     * The ID of a Stripe object given as text or, when expanded, as the object itself.
     */
    private function stripeId(mixed $reference): ?string
    {
        return is_string($reference) ? $reference : ($reference->id ?? null);
    }

    /**
     * Get checkout URL for a product.
     */
    public function getCheckoutUrl(StripeProduct $product, array $options = []): string
    {
        $session = $this->createCheckoutSession($product, $options);
        return $session->url;
    }

    /**
     * Sync products from Stripe to local database.
     */
    public function syncProducts(int $userId): array
    {
        $synced = 0;
        $created = 0;
        $updated = 0;

        try {
            // Fetch all active products from Stripe
            $products = $this->client()->products->all(['active' => true, 'limit' => 100]);

            foreach ($products->data as $stripeProduct) {
                // Get the default/active price for this product
                $prices = $this->client()->prices->all([
                    'product' => $stripeProduct->id,
                    'active' => true,
                    'limit' => 1,
                ]);

                $stripePrice = $prices->data[0] ?? null;

                if (!$stripePrice) {
                    continue; // Skip products without active prices
                }

                // Determine type
                $type = $stripePrice->recurring ? 'subscription' : 'one_time';

                // Check if product already exists locally
                $existingProduct = StripeProduct::where('stripe_product_id', $stripeProduct->id)
                    ->where('user_id', $userId)
                    ->withTrashed()
                    ->first();

                $productData = [
                    'user_id' => $userId,
                    'stripe_connection_id' => $this->connection->id,
                    'stripe_product_id' => $stripeProduct->id,
                    'stripe_price_id' => $stripePrice->id,
                    'name' => $stripeProduct->name,
                    'description' => $stripeProduct->description,
                    'price' => $stripePrice->unit_amount,
                    'currency' => strtoupper($stripePrice->currency),
                    'type' => $type,
                    'is_active' => true,
                ];

                if ($existingProduct) {
                    $existingProduct->restore();
                    $existingProduct->update($productData);
                    $updated++;
                } else {
                    StripeProduct::create($productData);
                    $created++;
                }

                $synced++;
            }

            Log::info('Stripe products synced', [
                'user_id' => $userId,
                'synced' => $synced,
                'created' => $created,
                'updated' => $updated,
            ]);

        } catch (ApiErrorException $e) {
            Log::error('Stripe products sync failed', [
                'error' => $e->getMessage(),
                'user_id' => $userId,
            ]);
            throw $e;
        }

        return [
            'synced' => $synced,
            'created' => $created,
            'updated' => $updated,
        ];
    }
}

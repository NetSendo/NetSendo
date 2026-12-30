<?php

namespace App\Services;

use App\Models\StripeConnection;
use App\Models\StripeProduct;
use App\Services\Stripe\StripeConnections;
use App\Services\Stripe\StripeConnectionUnusable;
use Illuminate\Support\Facades\Log;
use Stripe\Checkout\Session;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\SignatureVerificationException;
use Stripe\StripeClient;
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

<?php

namespace App\Services;

use App\Http\Controllers\PolarSettingsController;
use App\Models\PolarProduct;
use App\Models\PolarTransaction;
use App\Services\Sales\BuyerMatcher;
use App\Services\Sales\SalesLedger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class PolarService
{
    /** How far a delivery's timestamp may be from this server's clock, as Polar's SDKs allow */
    private const WEBHOOK_TOLERANCE_SECONDS = 300;

    private ?string $accessToken = null;
    private ?string $webhookSecret = null;
    private string $environment = 'sandbox';
    private string $baseUrl;

    public function __construct()
    {
        $settings = PolarSettingsController::getPolarSettings();
        $this->accessToken = $settings['access_token'] ?? null;
        $this->webhookSecret = $settings['webhook_secret'] ?? null;
        $this->environment = $settings['environment'] ?? 'sandbox';

        $this->baseUrl = $this->environment === 'production'
            ? 'https://api.polar.sh'
            : 'https://sandbox-api.polar.sh';
    }

    /**
     * Check if Polar is configured.
     */
    public function isConfigured(): bool
    {
        return !empty($this->accessToken);
    }

    /**
     * Get the configured environment.
     */
    public function getEnvironment(): string
    {
        return $this->environment;
    }

    /**
     * Make an authenticated request to Polar API.
     */
    private function apiRequest(string $method, string $endpoint, array $data = []): array
    {
        $url = $this->baseUrl . $endpoint;

        $request = Http::withToken($this->accessToken)
            ->accept('application/json')
            ->contentType('application/json');

        if ($method === 'get') {
            $response = $request->get($url, $data);
        } else {
            $response = $request->$method($url, $data);
        }

        if (!$response->successful()) {
            $body = $response->json();
            $errorMessage = 'Polar API error';

            // Extract user-friendly error message from Polar response
            if (isset($body['detail'])) {
                if (is_array($body['detail'])) {
                    // Validation errors array
                    $messages = collect($body['detail'])->map(function ($err) {
                        $field = is_array($err['loc'] ?? null) ? implode('.', $err['loc']) : '';
                        return $field ? "{$field}: {$err['msg']}" : ($err['msg'] ?? '');
                    })->filter()->implode('; ');
                    $errorMessage = $messages ?: $errorMessage;
                } else {
                    $errorMessage = $body['detail'];
                }
            }

            Log::error('Polar API error', [
                'endpoint' => $endpoint,
                'method' => $method,
                'status' => $response->status(),
                'body' => $response->body(),
                'data_sent' => $data,
            ]);

            throw new \Exception($errorMessage);
        }

        return $response->json() ?? [];
    }

    /**
     * Create a product in Polar and save it locally.
     */
    public function createProduct(int $userId, array $data): PolarProduct
    {
        // Build price object (inline in product payload)
        $priceCreate = [
            'type' => 'fixed',
            'amount_type' => 'fixed',
            'price_amount' => (int) $data['price'],
            'price_currency' => strtolower($data['currency'] ?? 'usd'),
        ];

        // Build product payload with inline prices
        $productPayload = [
            'name' => $data['name'],
            'prices' => [$priceCreate],
        ];

        if (!empty($data['description'])) {
            $productPayload['description'] = $data['description'];
        }

        // Set recurring_interval on the PRODUCT level (Polar API requirement)
        if (($data['type'] ?? 'one_time') === 'recurring') {
            $productPayload['recurring_interval'] = $data['billing_interval'] ?? 'month';
        }

        // Create product in Polar (single API call with prices inline)
        $polarProduct = $this->apiRequest('post', '/v1/products', $productPayload);

        // Extract the price ID from the response
        $priceId = $polarProduct['prices'][0]['id'] ?? null;

        // Save locally
        return PolarProduct::create([
            'user_id' => $userId,
            'polar_product_id' => $polarProduct['id'],
            'polar_price_id' => $priceId,
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'price' => (int) $data['price'],
            'currency' => strtoupper($data['currency'] ?? 'USD'),
            'type' => $data['type'] ?? 'one_time',
            'billing_interval' => $data['billing_interval'] ?? null,
            'is_active' => true,
            'metadata' => [
                'polar_product' => $polarProduct,
            ],
        ]);
    }

    /**
     * Update a product in Polar and locally.
     */
    public function updateProduct(PolarProduct $product, array $data): PolarProduct
    {
        // Update in Polar if we have the product ID
        if ($product->polar_product_id) {
            $updatePayload = [];

            if (isset($data['name'])) {
                $updatePayload['name'] = $data['name'];
            }
            if (array_key_exists('description', $data)) {
                $updatePayload['description'] = $data['description'];
            }
            if (isset($data['is_active']) && !$data['is_active']) {
                $updatePayload['is_archived'] = true;
            }

            if (!empty($updatePayload)) {
                $polarProduct = $this->apiRequest('patch', '/v1/products/' . $product->polar_product_id, $updatePayload);

                // Update the price ID from response if available
                if (!empty($polarProduct['prices'][0]['id'])) {
                    $data['polar_price_id'] = $polarProduct['prices'][0]['id'];
                }
            }
        }

        // Update locally
        $updateData = [
            'name' => $data['name'] ?? $product->name,
            'description' => $data['description'] ?? $product->description,
            'is_active' => $data['is_active'] ?? $product->is_active,
        ];

        if (isset($data['polar_price_id'])) {
            $updateData['polar_price_id'] = $data['polar_price_id'];
        }

        $product->update($updateData);

        return $product->fresh();
    }

    /**
     * Archive a product (soft delete locally, archive in Polar).
     */
    public function archiveProduct(PolarProduct $product): bool
    {
        try {
            if ($product->polar_product_id) {
                $this->apiRequest('patch', '/v1/products/' . $product->polar_product_id, [
                    'is_archived' => true,
                ]);
            }

            $product->update(['is_active' => false]);
            $product->delete();

            return true;
        } catch (\Exception $e) {
            Log::error('Failed to archive Polar product', [
                'product_id' => $product->id,
                'error' => $e->getMessage(),
            ]);
            return false;
        }
    }

    /**
     * Create a checkout session for a product.
     */
    public function createCheckoutSession(PolarProduct $product, array $options = []): array
    {
        $checkoutPayload = [
            'product_price_id' => $product->polar_price_id,
            'success_url' => $options['success_url'] ?? url('/checkout/success'),
        ];

        if (!empty($options['customer_email'])) {
            $checkoutPayload['customer_email'] = $options['customer_email'];
        }

        if (!empty($options['customer_name'])) {
            $checkoutPayload['customer_name'] = $options['customer_name'];
        }

        if (!empty($options['metadata'])) {
            $checkoutPayload['metadata'] = $options['metadata'];
        }

        $checkout = $this->apiRequest('post', '/v1/checkouts/custom/', $checkoutPayload);

        Log::info('Polar checkout session created', [
            'product_id' => $product->id,
            'checkout_id' => $checkout['id'] ?? null,
        ]);

        return $checkout;
    }

    /**
     * Get checkout URL for a product.
     */
    public function getCheckoutUrl(PolarProduct $product, array $options = []): ?string
    {
        try {
            $checkout = $this->createCheckoutSession($product, $options);
            return $checkout['url'] ?? null;
        } catch (\Exception $e) {
            Log::error('Failed to get Polar checkout URL', [
                'product_id' => $product->id,
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }

    /**
     * Verify a delivery the way Polar signs it (Standard Webhooks): the webhook-signature
     * header is "v1," followed by the base64 HMAC-SHA256 of
     * "{webhook-id}.{webhook-timestamp}.{body}". It may carry several signatures separated
     * by spaces; one match is enough. A timestamp more than five minutes from this server's
     * clock is refused, so a captured delivery cannot be replayed later.
     */
    public function verifyWebhookSignature(string $payload, string $webhookId, string $timestamp, string $signatures): bool
    {
        if (empty($this->webhookSecret)) {
            Log::warning('Polar webhook secret not configured');
            return false;
        }

        if (abs(now()->getTimestamp() - (int) $timestamp) > self::WEBHOOK_TOLERANCE_SECONDS) {
            return false;
        }

        $signedContent = "{$webhookId}.{$timestamp}.{$payload}";
        $expected = array_map(
            fn (string $key) => base64_encode(hash_hmac('sha256', $signedContent, $key, true)),
            $this->webhookSigningKeys(),
        );

        foreach (preg_split('/\s+/', trim($signatures)) as $candidate) {
            [$version, $signature] = array_pad(explode(',', $candidate, 2), 2, '');

            if ($version !== 'v1') {
                continue;
            }

            foreach ($expected as $expectedSignature) {
                if (hash_equals($expectedSignature, $signature)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The key depends on when the endpoint's secret was generated: from 8 September 2026 it
     * is the base64-decoded part after "whsec_" (Standard Webhooks), before that the bytes of
     * the whole secret string (Polar's original scheme). The secret does not say which of the
     * two it is, so both are tried, as Polar's own SDKs do.
     *
     * @return list<string>
     */
    private function webhookSigningKeys(): array
    {
        $keys = [$this->webhookSecret];

        if (str_starts_with($this->webhookSecret, 'whsec_')) {
            $decoded = base64_decode(substr($this->webhookSecret, 6), true);

            if ($decoded !== false && $decoded !== '') {
                $keys[] = $decoded;
            }
        }

        return $keys;
    }

    /**
     * Handle order.paid event: the one event that records a sale.
     *
     * Polar sends it once the order is fully processed and paid (see the order.paid page of
     * its API reference), for a one-time purchase, for the first payment of a subscription and for every renewal
     * (`billing_reason` says which). Checkout and subscription events come along with it but
     * are not payments. An order that is already recorded is returned untouched, so a retry
     * or a redelivery changes nothing; `wasRecentlyCreated` tells a new sale from a repeat.
     * The payment and its ledger entry are stored together: when either fails, neither
     * stays, and Polar's retry records and announces the sale as a new one.
     */
    public function handleOrderPaid(array $eventData): ?PolarTransaction
    {
        $order = $eventData['data'] ?? [];

        if (empty($order['id'])) {
            Log::warning('Polar order skipped: no order id');

            return null;
        }

        $existingTransaction = $this->findTransactionOfOrder($order['id']);
        if ($existingTransaction) {
            return $existingTransaction;
        }

        // Find the product
        $product = $this->findProduct('polar_product_id', $order['product_id'] ?? null);
        if (!$product) {
            return $this->skipUnknownProduct('order.paid', [
                'order_id' => $order['id'],
                'product_id' => $order['product_id'] ?? null,
            ]);
        }

        $email = $order['customer']['email'] ?? null;
        $values = [
            'user_id' => $product->user_id,
            'polar_product_id' => $product->id,
            'polar_checkout_id' => $order['checkout_id'] ?? null,
            'polar_order_id' => $order['id'],
            'polar_subscription_id' => $order['subscription_id'] ?? null,
            'polar_customer_id' => $order['customer_id'] ?? null,
            'customer_email' => $email,
            'customer_name' => $order['customer']['name'] ?? null,
            // What the buyer paid: the order's total in cents, after discounts, with tax
            'amount' => $order['total_amount'] ?? 0,
            'currency' => strtoupper($order['currency'] ?? 'USD'),
            'status' => 'completed',
            'type' => match ($order['billing_reason'] ?? null) {
                'subscription_create' => 'subscription',
                'subscription_cycle', 'subscription_update', 'subscription_meter_cycle' => 'renewal',
                default => 'one_time',
            },
            'subscriber_id' => app(BuyerMatcher::class)->match($product->user_id, $email),
            'metadata' => $order,
        ];

        $transaction = DB::transaction(function () use ($values) {
            $transaction = PolarTransaction::create($values);
            app(SalesLedger::class)->syncTransaction($transaction);

            return $transaction;
        }, 3);

        Log::info('Polar order paid', [
            'transaction_id' => $transaction->id,
            'order_id' => $order['id'],
        ]);

        return $transaction;
    }

    /**
     * Handle order.refunded event, which Polar sends for a full and for a partial refund.
     *
     * The payload is the order itself, so the order is `id`. Only a full refund ends the
     * sale; a partial one keeps it, and the refunded sum stays with the order's data.
     * Returns the sale when the delivery said something new about it: a refund that is
     * already applied (a retry, a redelivery) returns null, so it is not announced twice.
     * The refund is stored together with its ledger entry, so a failed one is no repeat.
     */
    public function handleOrderRefunded(array $eventData): ?PolarTransaction
    {
        $order = $eventData['data'] ?? [];

        $transaction = DB::transaction(function () use ($order) {
            // Read here, not before: a repeated attempt must start from the stored row
            $transaction = $this->findTransactionOfOrder($order['id'] ?? null, forUpdate: true);

            // Every refund raises the order's refunded sum; the same sum again is a repeat
            if (!$transaction
                || ($transaction->metadata['refunded_amount'] ?? null) === ($order['refunded_amount'] ?? null)) {
                return null;
            }

            $changes = ['metadata' => $order];

            if (($order['status'] ?? null) === 'refunded') {
                $changes['status'] = 'refunded';
                $changes['refunded_at'] = now();
            }

            $transaction->update($changes);
            app(SalesLedger::class)->syncTransaction($transaction);

            return $transaction;
        }, 3);

        if (!$transaction) {
            return null;
        }

        Log::info('Polar order refunded', [
            'transaction_id' => $transaction->id,
            'order_id' => $order['id'],
            'order_status' => $order['status'] ?? null,
        ]);

        return $transaction;
    }

    /**
     * The sale recorded for a Polar order. No order id finds nothing: a plain
     * "where order id = null" would pick any sale that was stored without one.
     */
    private function findTransactionOfOrder(?string $polarOrderId, bool $forUpdate = false): ?PolarTransaction
    {
        if (empty($polarOrderId)) {
            return null;
        }

        return PolarTransaction::where('polar_order_id', $polarOrderId)
            ->when($forUpdate, fn ($query) => $query->lockForUpdate())
            ->first();
    }

    /**
     * The product a Polar event is about. An event that names none finds none: a plain
     * "where id = null" would pick a product whose Polar ids were never saved.
     */
    private function findProduct(string $column, ?string $polarId): ?PolarProduct
    {
        if (empty($polarId)) {
            return null;
        }

        return PolarProduct::where($column, $polarId)->first();
    }

    /**
     * Polar is connected once for the whole instance, so a payment for a product no account
     * here has belongs to nobody. It is not recorded; the log names the product (ids only,
     * never the buyer) so the owner can see what was left out.
     */
    private function skipUnknownProduct(string $event, array $ids): ?PolarTransaction
    {
        Log::warning('Polar payment skipped: unknown product', ['event' => $event] + $ids);

        return null;
    }

    /**
     * List products from Polar API.
     */
    public function listProducts(): array
    {
        return $this->apiRequest('get', '/v1/products');
    }

    /**
     * Get a single product from Polar API.
     */
    public function getProduct(string $polarProductId): array
    {
        return $this->apiRequest('get', '/v1/products/' . $polarProductId);
    }

    /**
     * Sync products from Polar API to local database.
     */
    public function syncProducts(int $userId): array
    {
        $response = $this->listProducts();
        $polarProducts = $response['items'] ?? $response['result'] ?? ($response['id'] ? [$response] : []);

        $synced = 0;
        $created = 0;
        $updated = 0;

        foreach ($polarProducts as $polarProduct) {
            if ($polarProduct['is_archived'] ?? false) {
                continue;
            }

            $existingProduct = PolarProduct::where('polar_product_id', $polarProduct['id'])
                ->where('user_id', $userId)
                ->withTrashed()
                ->first();

            $priceData = $polarProduct['prices'][0] ?? null;
            $priceId = $priceData['id'] ?? null;
            $priceAmount = $priceData['price_amount'] ?? 0;
            $priceCurrency = strtoupper($priceData['price_currency'] ?? 'USD');

            $isRecurring = $polarProduct['is_recurring'] ?? false;
            $type = $isRecurring ? 'recurring' : 'one_time';
            $billingInterval = $polarProduct['recurring_interval'] ?? null;

            $productData = [
                'user_id' => $userId,
                'polar_product_id' => $polarProduct['id'],
                'polar_price_id' => $priceId,
                'name' => $polarProduct['name'],
                'description' => $polarProduct['description'] ?? null,
                'price' => (int) $priceAmount,
                'currency' => $priceCurrency,
                'type' => $type,
                'billing_interval' => $billingInterval,
                'is_active' => true,
                'metadata' => ['polar_product' => $polarProduct],
            ];

            if ($existingProduct) {
                $existingProduct->restore();
                $existingProduct->update($productData);
                $updated++;
            } else {
                PolarProduct::create($productData);
                $created++;
            }

            $synced++;
        }

        Log::info('Polar products synced', [
            'user_id' => $userId,
            'synced' => $synced,
            'created' => $created,
            'updated' => $updated,
        ]);

        return [
            'synced' => $synced,
            'created' => $created,
            'updated' => $updated,
        ];
    }

    /**
     * Get organization info from Polar.
     */
    public function getOrganization(): array
    {
        return $this->apiRequest('get', '/v1/organizations');
    }

    /**
     * Test the API connection.
     */
    public function testConnection(): bool
    {
        try {
            $this->getOrganization();
            return true;
        } catch (\Exception $e) {
            Log::error('Polar connection test failed', ['error' => $e->getMessage()]);
            return false;
        }
    }
}

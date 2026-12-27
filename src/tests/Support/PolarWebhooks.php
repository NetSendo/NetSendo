<?php

namespace Tests\Support;

use App\Models\Setting;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/**
 * Polar deliveries for tests. The payloads carry the fields of Polar's webhook reference for
 * API version 2026-10 (https://polar.sh/docs/api-reference/2026-10/order_paid and its
 * neighbours, read on 2026-12-27), and they are sent the way Polar sends them: a raw JSON body
 * with the Standard Webhooks headers. The signature is computed here from the documented
 * formula, not with the code under test.
 */
trait PolarWebhooks
{
    public const POLAR_SECRET = 'whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw';

    public const POLAR_ORGANIZATION = '1dbfc517-0bbf-4301-9ba8-555ca42b9737';

    public const POLAR_ORDER = '6a0e7c2b-3f51-4d0e-9a57-0d2f6c1b7e01';

    public const POLAR_CHECKOUT = '0c9b1d7e-8a43-4f6b-b1d2-5e7a9c3f4b02';

    public const POLAR_CUSTOMER = '992fae2a-2a17-4b7a-8d9e-e287cf90131b';

    public const POLAR_SUBSCRIPTION = '4f1c8e6d-7b2a-4c59-8e3f-1a6d9b0c5e03';

    public const POLAR_PRICE = 'd3b5a7c9-1e2f-4a6b-8c0d-2f4e6a8b0c04';

    public const POLAR_BUYER = 'buyer@example.com';

    public const POLAR_BUYER_NAME = 'Anna Buyer';

    protected function savePolarWebhookSecret(): void
    {
        Setting::updateOrCreate(
            ['key' => 'polar_webhook_secret'],
            ['value' => Crypt::encryptString(self::POLAR_SECRET)],
        );
    }

    /**
     * Send an event (or a raw body) to the receiver, signed. A redelivery reuses the
     * webhook id; without one every delivery gets its own, as separate events do.
     */
    protected function deliverPolar(array|string $event, ?string $webhookId = null, ?int $sentAt = null): TestResponse
    {
        $body = is_string($event) ? $event : json_encode($event);

        return $this->postPolar($body, $this->polarHeaders($body, $webhookId ?? (string) Str::uuid(), $sentAt));
    }

    protected function postPolar(string $body, array $headers): TestResponse
    {
        return $this->call('POST', '/webhooks/polar', [], [], [], ['CONTENT_TYPE' => 'application/json'] + $headers, $body);
    }

    /** The headers of a delivery, signed with a secret generated on or after 8 September 2026. */
    protected function polarHeaders(string $body, string $webhookId, ?int $sentAt = null, string $secret = self::POLAR_SECRET): array
    {
        $sentAt ??= now()->getTimestamp();
        $key = base64_decode(substr($secret, strlen('whsec_')));

        return [
            'HTTP_WEBHOOK_ID' => $webhookId,
            'HTTP_WEBHOOK_TIMESTAMP' => (string) $sentAt,
            'HTTP_WEBHOOK_SIGNATURE' => 'v1,' . base64_encode(hash_hmac('sha256', "{$webhookId}.{$sentAt}.{$body}", $key, true)),
            'HTTP_WEBHOOK_API_VERSION' => '2026-10',
        ];
    }

    protected function polarEvent(string $type, array $data): array
    {
        return [
            'type' => $type,
            'timestamp' => '2026-12-27T10:00:00.000000Z',
            'api_version' => '2026-10',
            'data' => $data,
        ];
    }

    /** An Order: 100.00 before a 10.00 discount, 90.00 net, 20.70 tax, 110.70 paid. */
    protected function polarOrder(?string $productId, array $overrides = []): array
    {
        return array_replace([
            'id' => self::POLAR_ORDER,
            'created_at' => '2026-12-27T09:59:40.000000Z',
            'modified_at' => '2026-12-27T10:00:00.000000Z',
            'status' => 'paid',
            'paid' => true,
            'subtotal_amount' => 10000,
            'discount_amount' => 1000,
            'net_amount' => 9000,
            'tax_amount' => 2070,
            'total_amount' => 11070,
            'applied_balance_amount' => 0,
            'due_amount' => 0,
            'refunded_amount' => 0,
            'refunded_tax_amount' => 0,
            'currency' => 'usd',
            'billing_reason' => 'purchase',
            'billing_name' => self::POLAR_BUYER_NAME,
            'billing_address' => $this->polarAddress(),
            'invoice_number' => 'ACME-0001',
            'is_invoice_generated' => false,
            'receipt_number' => null,
            'seats' => null,
            'units' => null,
            'customer_id' => self::POLAR_CUSTOMER,
            'product_id' => $productId,
            'discount_id' => null,
            'subscription_id' => null,
            'checkout_id' => self::POLAR_CHECKOUT,
            'next_payment_attempt_at' => null,
            'metadata' => [],
            'custom_field_data' => [],
            'platform_fee_amount' => 483,
            'platform_fee_currency' => 'usd',
            'customer' => $this->polarCustomer(),
            'product' => $productId === null ? null : $this->polarProduct($productId),
            'discount' => null,
            'subscription' => null,
            'items' => [[
                'created_at' => '2026-12-27T09:59:40.000000Z',
                'modified_at' => null,
                'id' => 'a7c1e3f5-9b2d-4e6f-8a0c-3e5f7a9b1c05',
                'label' => 'Course',
                'amount' => 9000,
                'tax_amount' => 2070,
                'proration' => false,
                'product_price_id' => self::POLAR_PRICE,
                'start_timestamp' => null,
                'end_timestamp' => null,
            ]],
            'description' => 'Course',
            'refundable_amount' => 9000,
            'refundable_tax_amount' => 2070,
        ], $overrides);
    }

    /** A Checkout Session; `status` is open, confirmed, succeeded, expired or failed. */
    protected function polarCheckout(?string $productId, string $status, array $overrides = []): array
    {
        return array_replace([
            'id' => self::POLAR_CHECKOUT,
            'created_at' => '2026-12-27T09:58:00.000000Z',
            'modified_at' => '2026-12-27T09:59:40.000000Z',
            'custom_field_data' => [],
            'payment_processor' => 'stripe',
            'status' => $status,
            'client_secret' => 'polar_c_test',
            'url' => 'https://polar.sh/checkout/polar_c_test',
            'expires_at' => '2026-12-27T10:58:00.000000Z',
            'success_url' => 'https://netsendo.test/checkout/success',
            'return_url' => null,
            'embed_origin' => null,
            'amount' => 10000,
            'seats' => null,
            'units' => null,
            'min_units' => null,
            'max_units' => null,
            'discount_amount' => 1000,
            'net_amount' => 9000,
            'tax_amount' => 2070,
            'tax_behavior' => 'exclusive',
            'total_amount' => 11070,
            'currency' => 'usd',
            'allow_trial' => null,
            'active_trial_interval' => null,
            'active_trial_interval_count' => null,
            'trial_end' => null,
            'organization_id' => self::POLAR_ORGANIZATION,
            'product_id' => $productId,
            'product_price_id' => $productId === null ? null : self::POLAR_PRICE,
            'discount_id' => null,
            'allow_discount_codes' => true,
            'require_billing_address' => false,
            'is_discount_applicable' => true,
            'is_free_product_price' => false,
            'is_payment_required' => true,
            'is_payment_setup_required' => false,
            'is_payment_form_required' => true,
            'customer_id' => self::POLAR_CUSTOMER,
            'is_business_customer' => false,
            'customer_name' => self::POLAR_BUYER_NAME,
            'customer_email' => self::POLAR_BUYER,
            'customer_ip_address' => '203.0.113.7',
            'customer_billing_name' => self::POLAR_BUYER_NAME,
            'customer_billing_address' => $this->polarAddress(),
            'customer_tax_id' => null,
            'payment_method_type' => 'card',
            'payment_processor_metadata' => [],
            'billing_address_fields' => [
                'country' => 'required', 'state' => 'optional', 'city' => 'optional',
                'postal_code' => 'optional', 'line1' => 'optional', 'line2' => 'optional',
            ],
            'trial_interval' => null,
            'trial_interval_count' => null,
            'metadata' => [],
            'external_customer_id' => null,
            'products' => $productId === null ? [] : [$this->polarProduct($productId)],
            'product' => $productId === null ? null : $this->polarProduct($productId),
            'product_price' => null,
            'prices' => null,
            'discount' => null,
            'subscription_id' => null,
            'attached_custom_fields' => [],
            'customer_metadata' => [],
        ], $overrides);
    }

    /** A Subscription of 100.00 a month; `status` as Polar reports it (incomplete, active…). */
    protected function polarSubscriptionObject(string $productId, string $status, array $overrides = []): array
    {
        return array_replace([
            'created_at' => '2026-12-27T09:59:40.000000Z',
            'modified_at' => '2026-12-27T10:00:00.000000Z',
            'id' => self::POLAR_SUBSCRIPTION,
            'amount' => 10000,
            'currency' => 'usd',
            'recurring_interval' => 'month',
            'recurring_interval_count' => 1,
            'status' => $status,
            'current_period_start' => '2026-12-27T09:59:40.000000Z',
            'current_period_end' => '2027-01-27T09:59:40.000000Z',
            'current_meter_period_start' => null,
            'current_meter_period_end' => null,
            'trial_start' => null,
            'trial_end' => null,
            'cancel_at_period_end' => false,
            'canceled_at' => null,
            'started_at' => '2026-12-27T09:59:40.000000Z',
            'ends_at' => null,
            'ended_at' => null,
            'pause_at_period_end' => false,
            'paused_at' => null,
            'resumes_at' => null,
            'customer_id' => self::POLAR_CUSTOMER,
            'product_id' => $productId,
            'discount_id' => null,
            'checkout_id' => self::POLAR_CHECKOUT,
            'seats' => null,
            'units' => null,
            'customer_cancellation_reason' => null,
            'customer_cancellation_comment' => null,
            'metadata' => [],
            'custom_field_data' => [],
            'customer' => $this->polarCustomer(),
            'product' => $this->polarProduct($productId, recurring: true),
            'discount' => null,
            'prices' => [],
            'meters' => [],
            'pending_update' => null,
        ], $overrides);
    }

    protected function polarCustomer(): array
    {
        return [
            'id' => self::POLAR_CUSTOMER,
            'created_at' => '2026-12-27T09:59:40.000000Z',
            'modified_at' => null,
            'metadata' => [],
            'external_id' => null,
            'email' => self::POLAR_BUYER,
            'email_verified' => false,
            'type' => 'individual',
            'name' => self::POLAR_BUYER_NAME,
            'billing_name' => self::POLAR_BUYER_NAME,
            'billing_address' => $this->polarAddress(),
            'tax_id' => null,
            'locale' => 'pl',
            'organization_id' => self::POLAR_ORGANIZATION,
            'default_payment_method_id' => null,
            'deleted_at' => null,
            'first_user_event_at' => null,
            'avatar_url' => 'https://www.gravatar.com/avatar/xxx?d=404',
        ];
    }

    protected function polarProduct(string $productId, bool $recurring = false): array
    {
        return [
            'metadata' => [],
            'id' => $productId,
            'created_at' => '2026-11-01T00:00:00.000000Z',
            'modified_at' => null,
            'trial_interval' => null,
            'trial_interval_count' => null,
            'name' => 'Course',
            'description' => null,
            'visibility' => 'public',
            'recurring_interval' => $recurring ? 'month' : null,
            'recurring_interval_count' => $recurring ? 1 : null,
            'meter_interval' => null,
            'meter_interval_count' => null,
            'is_recurring' => $recurring,
            'is_archived' => false,
            'organization_id' => self::POLAR_ORGANIZATION,
        ];
    }

    protected function polarAddress(): array
    {
        return [
            'line1' => 'ul. Testowa 1',
            'line2' => null,
            'postal_code' => '00-001',
            'city' => 'Warszawa',
            'state' => null,
            'country' => 'PL',
        ];
    }
}

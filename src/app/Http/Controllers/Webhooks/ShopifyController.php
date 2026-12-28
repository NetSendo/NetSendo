<?php

namespace App\Http\Controllers\Webhooks;

use App\Services\Erasure\AddressMatcher;
use App\Http\Controllers\Controller;
use App\Models\ContactList;
use App\Models\RevenueEvent;
use App\Models\Subscriber;
use App\Models\SuppressionList;
use App\Models\User;
use App\Services\Sales\SalesLedger;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Support\Facades\Log;
use Throwable;

class ShopifyController extends Controller implements HasMiddleware
{
    /**
     * Authenticated like the REST API: a NetSendo API key as the bearer token
     * (ApiKeyAuth: key hash, expiry, last use). The webhook creates contacts and
     * adds them to a list, so the key needs subscribers:write, as
     * POST /api/v1/subscribers does.
     */
    public static function middleware(): array
    {
        return ['api.key:subscribers:write'];
    }

    /**
     * Handle Shopify webhook
     *
     * Shopify sends webhooks for various events. We support:
     * - orders/paid: When an order payment is completed (contact and sale)
     * - orders/create: When an order is created (contact only)
     * - refunds/create: When money of an order is given back (needs no list)
     * - customers/create: When a new customer is created
     *
     * Expected headers:
     * - Authorization: Bearer <NetSendo API key with subscribers:write>
     * - X-Shopify-Topic: The webhook topic (e.g., orders/paid)
     * - X-Shopify-Hmac-SHA256: HMAC signature for verification
     * - X-Shopify-Shop-Domain: The shop domain
     */
    public function handle(Request $request)
    {
        // Get topic from header
        $topic = $request->header('X-Shopify-Topic');

        if (!$topic) {
            return response()->json(['error' => 'Missing topic header'], 400);
        }

        // The API key was checked by the middleware; the key owner is the request user
        $userId = $request->user()->id;

        // Optional: Verify HMAC if webhook secret is configured
        $hmacHeader = $request->header('X-Shopify-Hmac-SHA256');
        if ($hmacHeader) {
            $webhookSecret = config('services.shopify.webhook_secret');
            if ($webhookSecret && !$this->verifyHmac($request->getContent(), $hmacHeader, $webhookSecret)) {
                Log::warning('Shopify webhook: Invalid HMAC signature', [
                    'ip' => $request->ip(),
                    'topic' => $topic,
                ]);
                return response()->json(['error' => 'Invalid signature'], 401);
            }
        }

        // ApiKeyAuth merges the key model into the input as `api_key`; it is not
        // part of the shop's payload and must not end up in the error log below
        $payload = $request->except('api_key');

        // The ledger comes first: a sale must not depend on the contact data being
        // complete, and after a ledger failure Shopify has to send the event again
        $saleRecorded = false;
        if (in_array($topic, ['orders/paid', 'refunds/create'], true)) {
            try {
                if ($topic === 'refunds/create') {
                    return response()->json([
                        'success' => true,
                        'topic' => $topic,
                        'refund_recorded' => $this->handleRefund($payload, $request->user()),
                    ]);
                }

                $saleRecorded = $this->recordSale($payload, $request->user());
            } catch (Throwable $e) {
                // Neither the message nor the payload: both can hold the buyer's address
                Log::error('Shopify webhook: ledger entry not recorded', [
                    'user_id' => $userId,
                    'topic' => $topic,
                    // Anything but a plain value could carry personal data
                    'shopify_id' => is_scalar($payload['id'] ?? null) ? $payload['id'] : null,
                    'exception' => $e::class,
                    'code' => $e->getCode(),
                ]);

                return response()->json([
                    'success' => false,
                    'error' => 'The event could not be recorded',
                ], 500);
            }
        }

        try {
            $result = match ($topic) {
                'orders/paid', 'orders/create' => $this->handleOrder($payload, $userId, $topic),
                'customers/create' => $this->handleCustomer($payload, $userId),
                default => ['message' => 'Topic not handled'],
            };

            return response()->json([
                'success' => true,
                'topic' => $topic,
                ...$result,
            ]);
        } catch (\Exception $e) {
            // A repeat could not mend it, and Shopify removes a webhook that keeps failing
            if ($saleRecorded && $e instanceof UnusableOrderContact) {
                Log::error('Shopify webhook error', [
                    'error' => $e->getMessage(),
                    'topic' => $topic,
                    'user_id' => $userId,
                    'order_id' => $payload['id'],
                ]);

                return response()->json([
                    'success' => true,
                    'topic' => $topic,
                    'sale_recorded' => true,
                    'contact_saved' => false,
                    'message' => $e->getMessage(),
                ]);
            }

            Log::error('Shopify webhook error', [
                'error' => AddressMatcher::withoutAddress($e, (string) ($payload['email'] ?? $payload['customer']['email'] ?? '')),
                'topic' => $topic,
                'user_id' => $userId,
                'shopify_id' => is_scalar($payload['id'] ?? null) ? $payload['id'] : null,
            ]);

            return response()->json([
                'success' => false,
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Verify Shopify HMAC signature
     */
    protected function verifyHmac(string $data, string $hmacHeader, string $secret): bool
    {
        $calculatedHmac = base64_encode(hash_hmac('sha256', $data, $secret, true));
        return hash_equals($calculatedHmac, $hmacHeader);
    }

    /**
     * Find or create the contact in the key owner's account and put them on
     * the list, as the WooCommerce webhook does. Contacts are account-scoped
     * and list membership lives in the contact_list_subscriber pivot;
     * addBuyerToList() also starts the list's autoresponders and automations.
     *
     * @return array{0: Subscriber, 1: bool} the subscriber and whether it is new
     */
    protected function saveSubscriber(int $userId, ContactList $list, string $email, ?string $firstName, ?string $lastName): array
    {
        $subscriber = Subscriber::withTrashed()
            ->where('email', $email)
            ->where('user_id', $userId)
            ->first();

        $isNew = false;

        if ($subscriber) {
            if ($subscriber->trashed()) {
                $subscriber->restoreWithoutOldMail();
            }

            $subscriber->update([
                'first_name' => $firstName ?: $subscriber->first_name,
                'last_name' => $lastName ?: $subscriber->last_name,
            ]);
        } else {
            $subscriber = Subscriber::create([
                'user_id' => $userId,
                'email' => $email,
                'first_name' => $firstName ?? '',
                'last_name' => $lastName ?? '',
                'is_active_global' => true,
                'source' => 'shopify',
                'subscribed_at' => now(),
            ]);
            $isNew = true;
        }

        $subscriber->addBuyerToList($list, 'shopify');

        return [$subscriber, $isNew];
    }

    /**
     * Book a paid order in the sales ledger. Test orders moved no money.
     *
     * @return bool whether the ledger holds the sale, from now or from before
     */
    protected function recordSale(array $data, User $owner): bool
    {
        $orderId = $data['id'] ?? null;
        $total = $data['total_price'] ?? null;

        if (!is_scalar($orderId) || !is_scalar($total) || ($data['test'] ?? false) === true) {
            return false;
        }

        // Repeats would not mend it, and the contact still has to be saved
        $currency = $data['currency'] ?? null;
        if ($currency !== null && !SalesLedger::isCurrencyCode($currency)) {
            Log::warning('Shopify webhook: order in an unusable currency not booked', [
                'user_id' => $owner->id,
                'order_id' => $orderId,
            ]);

            return false;
        }

        return app(SalesLedger::class)->recordOrder(
            $owner,
            RevenueEvent::SOURCE_SHOPIFY,
            (string) $orderId,
            SalesLedger::toMinor($total),
            (string) $currency,
            $data['email'] ?? $data['customer']['email'] ?? null,
        ) !== null;
    }

    /**
     * Book a refund (refunds/create): the money of its successful refund
     * transactions. A refund can also be of goods only, with no transaction.
     * A payload that cannot be read books nothing: repeats would not mend it.
     *
     * @return bool whether an entry was added
     */
    protected function handleRefund(array $data, User $owner): bool
    {
        $orderId = $data['order_id'] ?? null;
        $refundId = $data['id'] ?? null;
        $isId = fn (mixed $id) => is_int($id) || is_string($id);

        $transactions = collect($data['transactions'] ?? [])
            ->where('kind', 'refund')
            ->where('status', 'success');

        $readable = $isId($orderId)
            && ($refundId === null || $isId($refundId))
            && $transactions->every(fn ($transaction) => is_numeric($transaction['amount'] ?? null)
                && (($transaction['currency'] ?? null) === null || is_string($transaction['currency'])));
        // Several large amounts can add up to more than an integer holds
        $amount = $readable
            ? $transactions->sum(fn ($transaction) => SalesLedger::toMinor($transaction['amount']))
            : null;
        $ids = [
            'user_id' => $owner->id,
            'order_id' => $isId($orderId) ? $orderId : null,
            'refund_id' => $isId($refundId) ? $refundId : null,
        ];

        if (!is_int($amount)) {
            Log::warning('Shopify webhook: unreadable refund not booked', $ids);

            return false;
        }

        $currencies = $transactions->pluck('currency')->filter()->map(fn ($code) => strtoupper($code))->unique();
        if ($currencies->count() > 1) {
            Log::warning('Shopify webhook: refund in several currencies not booked', $ids);

            return false;
        }

        return app(SalesLedger::class)->recordOrderRefund(
            $owner,
            RevenueEvent::SOURCE_SHOPIFY,
            (string) $orderId,
            $amount,
            $refundId === null ? null : (string) $refundId,
            currency: $currencies->first(),
        ) !== null;
    }

    /**
     * Handle order events (orders/paid, orders/create)
     */
    protected function handleOrder(array $data, int $userId, string $topic): array
    {
        // Extract customer data from order
        $customer = $data['customer'] ?? [];
        $email = $data['email'] ?? $customer['email'] ?? null;

        if (!$email) {
            throw new UnusableOrderContact('No email found in order data');
        }

        // Get list_id from request meta or use default
        $listId = $data['netsendo_list_id'] ?? null;

        if (!$listId) {
            throw new UnusableOrderContact('No list_id provided. Include netsendo_list_id in webhook configuration.');
        }

        $list = ContactList::where('id', $listId)
            ->where('user_id', $userId)
            ->first();

        if (!$list) {
            throw new UnusableOrderContact('List not found or access denied');
        }

        // Extract name
        $firstName = $data['billing_address']['first_name']
            ?? $customer['first_name']
            ?? $data['shipping_address']['first_name']
            ?? '';
        $lastName = $data['billing_address']['last_name']
            ?? $customer['last_name']
            ?? $data['shipping_address']['last_name']
            ?? '';

        // Repeats would not mend a date that cannot be read
        $placedAt = $data['created_at'] ?? null;
        $placedAt = is_string($placedAt) && strtotime($placedAt) !== false ? $placedAt : null;
        SuppressionList::liftIfOlderThan($placedAt, $userId, $email, 'shopify');

        [$subscriber, $isNew] = $this->saveSubscriber($userId, $list, $email, $firstName, $lastName);

        // Store Shopify-specific data in custom fields
        $customFields = [];
        if (!empty($data['id'])) {
            $customFields['shopify_order_id'] = $data['id'];
        }
        if (!empty($data['order_number'])) {
            $customFields['shopify_order_number'] = $data['order_number'];
        }
        if (!empty($data['total_price'])) {
            $customFields['shopify_order_total'] = $data['total_price'];
        }
        if (!empty($data['currency'])) {
            $customFields['shopify_currency'] = $data['currency'];
        }
        if (!empty($customer['id'])) {
            $customFields['shopify_customer_id'] = $customer['id'];
        }

        // Save custom fields if model supports it
        if (!empty($customFields) && method_exists($subscriber, 'saveCustomFields')) {
            $subscriber->saveCustomFields($customFields);
        }

        Log::info('Shopify subscriber processed', [
            'topic' => $topic,
            'list_id' => $list->id,
            'subscriber_id' => $subscriber->id,
            'is_new' => $isNew,
            'order_id' => $data['id'] ?? null,
        ]);

        return [
            'subscriber_id' => $subscriber->id,
            'is_new' => $isNew,
        ];
    }

    /**
     * Handle customer create event
     */
    protected function handleCustomer(array $data, int $userId): array
    {
        $email = $data['email'] ?? null;

        if (!$email) {
            throw new \Exception('No email found in customer data');
        }

        $listId = $data['netsendo_list_id'] ?? null;

        if (!$listId) {
            throw new \Exception('No list_id provided. Include netsendo_list_id in webhook configuration.');
        }

        $list = ContactList::where('id', $listId)
            ->where('user_id', $userId)
            ->first();

        if (!$list) {
            throw new \Exception('List not found or access denied');
        }

        [$subscriber, $isNew] = $this->saveSubscriber(
            $userId,
            $list,
            $email,
            $data['first_name'] ?? '',
            $data['last_name'] ?? ''
        );

        // Store Shopify customer ID
        if (!empty($data['id']) && method_exists($subscriber, 'saveCustomFields')) {
            $subscriber->saveCustomFields([
                'shopify_customer_id' => $data['id'],
            ]);
        }

        Log::info('Shopify customer processed', [
            'list_id' => $list->id,
            'subscriber_id' => $subscriber->id,
            'is_new' => $isNew,
            'customer_id' => $data['id'] ?? null,
        ]);

        return [
            'subscriber_id' => $subscriber->id,
            'is_new' => $isNew,
        ];
    }
}

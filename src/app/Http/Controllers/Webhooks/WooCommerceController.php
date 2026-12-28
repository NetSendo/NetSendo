<?php

namespace App\Http\Controllers\Webhooks;

use App\Services\Erasure\AddressMatcher;
use App\Http\Controllers\Controller;
use App\Models\ContactList;
use App\Models\Funnel;
use App\Models\FunnelSubscriber;
use App\Models\RevenueEvent;
use App\Models\Subscriber;
use App\Models\SuppressionList;
use App\Models\WooCommerceSettings;
use App\Services\Sales\SalesLedger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

class WooCommerceController extends Controller implements HasMiddleware
{
    /** Source of a membership that an unpaid order began; paying ends it */
    private const SOURCE_UNPAID = 'woocommerce_unpaid';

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
     * Handle WooCommerce webhook
     *
     * Header: Authorization: Bearer <NetSendo API key with subscribers:write>
     *
     * Expected payload:
     * {
     *   "event": "order_completed" | "order_pending",
     *   "email": "customer@example.com",
     *   "first_name": "John",
     *   "last_name": "Doe",
     *   "list_id": 123,
     *   "order_id": 456,
     *   "product_id": 789,
     *   "product_name": "Product Name",
     *   "order_total": "99.00",
     *   "currency": "EUR" (optional, PLN without it),
     *   "order_date": "2026-12-28T10:15:00+01:00" (optional, UTC without an offset),
     *   "shop_url": "https://shop.example" (optional; for accounts with more than one shop),
     *   "unpaid_list_ids": [124] (optional, order_completed only),
     *   "redirect_url": "https://example.com/thank-you" (optional)
     * }
     *
     * The buyer joins the list unless they unsubscribed from it or bounced on it. An order takes
     * their address off the account's blocklist, except one placed before the block; without
     * order_date it counts as placed now.
     *
     * A buyer who has paid leaves the lists in unpaid_list_ids that an order_pending put them on,
     * and the funnels those lists started.
     *
     * A refund of a completed order:
     * {
     *   "event": "order_refunded",
     *   "order_id": 456,
     *   "refund_total": "10.00",
     *   "refund_id": 57 (optional; without it equal amounts count as one refund),
     *   "shop_url": "https://shop.example" (if the order came with one)
     * }
     */
    public function handle(Request $request)
    {
        // A refund is about an order, not a contact: none is looked up or changed
        if ($request->input('event') === 'order_refunded') {
            return $this->handleRefund($request);
        }

        // The API key was checked by the middleware; the key owner is the request user
        $validated = $request->validate([
            'event' => 'required|in:order_completed,order_pending',
            'email' => 'required|email',
            'first_name' => 'nullable|string|max:255',
            'last_name' => 'nullable|string|max:255',
            'list_id' => 'required|integer',
            'order_id' => 'nullable|integer',
            'product_id' => 'nullable|integer',
            'product_name' => 'nullable|string|max:255',
            'order_total' => 'nullable|string|max:50',
            'order_status' => 'nullable|string|max:50',
            'order_date' => 'nullable|string|date',
            'shop_url' => 'nullable|string|max:500',
            'unpaid_list_ids' => 'nullable|array',
            'unpaid_list_ids.*' => 'integer',
            // Not checked here: an order must not lose its contact over this field
            'currency' => 'nullable',
        ]);

        try {
            $result = $this->processWebhook($validated, $request->user()->id);

            return response()->json([
                'success' => true,
                'message' => 'Subscriber processed successfully',
                'subscriber_id' => $result['subscriber_id'] ?? null,
            ]);
        } catch (\Exception $e) {
            Log::error('WooCommerce webhook error', [
                'error' => AddressMatcher::withoutAddress($e, $validated['email']),
                'event' => $validated['event'],
                'user_id' => $request->user()->id,
                'order_id' => $validated['order_id'] ?? null,
            ]);

            return response()->json([
                'success' => false,
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * A paid order from a shop with the NetSendo for WooCommerce plugin up to 1.1.1. That one
     * reports orders to POST /api/v1/subscribers, with `list_id` where the endpoint asks for
     * `contact_list_id` and the order among the custom fields. Null for any other request.
     *
     * Its unpaid orders are not taken: it reports every order as unpaid, just before the payment.
     */
    public function handleOldPlugin(Request $request): ?JsonResponse
    {
        $order = $request->input('custom_fields');

        if ($request->has('contact_list_id')
            || !$request->filled('list_id')
            || !is_array($order)
            || ($order['source'] ?? null) !== 'woocommerce'
            || !isset($order['order_id'], $order['order_total'])
            || !is_scalar($order['order_total'])) {
            return null;
        }

        // WordPress introduces itself as "WordPress/6.8; https://shop.example"
        $shopUrl = preg_match('~^WordPress/[^;]*; (https?://\S+)$~', (string) $request->userAgent(), $match) ? $match[1] : null;
        $productName = $order['product_name'] ?? null;

        $request->replace([
            'event' => 'order_completed',
            'email' => $request->input('email'),
            'first_name' => $request->input('first_name'),
            'last_name' => $request->input('last_name'),
            'list_id' => $request->input('list_id'),
            'order_id' => $order['order_id'],
            'product_id' => $order['product_id'] ?? null,
            'product_name' => is_string($productName) ? mb_substr($productName, 0, 255) : null,
            'order_total' => (string) $order['order_total'],
            'currency' => $this->currencyOfShop($request->user()->id, $shopUrl),
            'shop_url' => $shopUrl,
        ]);

        return $this->handle($request);
    }

    /** The currency of a shop connected in the settings of the account, if this is one. */
    private function currencyOfShop(int $userId, ?string $shopUrl): ?string
    {
        return $shopUrl === null ? null : WooCommerceSettings::forUser($userId)
            ->first(fn (WooCommerceSettings $store) => $this->shopAddress($store->store_url) === $this->shopAddress($shopUrl))
            ?->store_info['currency'] ?? null;
    }

    /**
     * Book a refund of an order in the sales ledger.
     */
    protected function handleRefund(Request $request)
    {
        $validated = $request->validate([
            'order_id' => 'required|integer',
            'refund_total' => 'required|string|max:50',
            'shop_url' => 'nullable|string|max:500',
            // WooCommerce sends refund ids as numbers
            'refund_id' => ['nullable', function (string $attribute, mixed $value, \Closure $fail) {
                if (!(is_int($value) || is_string($value)) || mb_strlen((string) $value) > 100) {
                    $fail("The {$attribute} field must be a number or a text of at most 100 characters.");
                }
            }],
        ]);

        // WooCommerce's own order data states refund totals as negative numbers
        $refundMinor = abs(SalesLedger::toMinor($validated['refund_total']));
        if ($refundMinor === 0) {
            throw ValidationException::withMessages([
                'refund_total' => 'The refund_total field must be an amount other than zero.',
            ]);
        }

        try {
            $refund = app(SalesLedger::class)->recordOrderRefund(
                $request->user(),
                RevenueEvent::SOURCE_WOOCOMMERCE,
                $this->orderNumber($validated),
                $refundMinor,
                isset($validated['refund_id']) ? (string) $validated['refund_id'] : null,
            );
        } catch (Throwable $e) {
            // Not the message: a database error quotes the values, the address among them
            Log::error('WooCommerce webhook: refund not recorded', [
                'user_id' => $request->user()->id,
                'order_id' => $validated['order_id'],
                'exception' => $e::class,
                'code' => $e->getCode(),
            ]);

            return response()->json([
                'success' => false,
                'error' => 'The refund could not be recorded',
            ], 500);
        }

        return response()->json([
            'success' => true,
            'refund_recorded' => $refund !== null,
        ]);
    }

    /**
     * The order's number in the ledger. Every shop counts its orders from one, so two shops of
     * an account are told apart by their address.
     */
    private function orderNumber(array $data): string
    {
        if (empty($data['shop_url'])) {
            return (string) $data['order_id'];
        }

        return "{$this->shopAddress($data['shop_url'])}#{$data['order_id']}";
    }

    /** An address of a shop without what may differ between two ways of writing it. */
    private function shopAddress(string $url): string
    {
        return preg_replace('~^https?://(www\.)?~', '', strtolower(rtrim($url, '/')));
    }

    /**
     * Take a buyer who has paid off the lists of unpaid orders. Only an active membership that an
     * unpaid order began ends: who signed up to the list stays, who unsubscribed keeps the record.
     * Mail planned for the list is not sent to people no longer on it; a funnel does not look at
     * the list that started it, so it is ended here.
     */
    private function leaveUnpaidLists(Subscriber $subscriber, array $listIds): void
    {
        $lists = $subscriber->contactLists()
            ->where('contact_lists.user_id', $subscriber->user_id)
            ->whereKey($listIds)
            ->wherePivot('status', Subscriber::STATUS_ACTIVE)
            ->wherePivot('source', self::SOURCE_UNPAID)
            ->pluck('contact_lists.id');

        if ($lists->isEmpty()) {
            return;
        }

        $subscriber->contactLists()->detach($lists);

        FunnelSubscriber::where('subscriber_id', $subscriber->id)
            ->whereNotIn('status', [FunnelSubscriber::STATUS_COMPLETED, FunnelSubscriber::STATUS_EXITED])
            ->whereHas('funnel', fn ($funnel) => $funnel
                ->where('trigger_type', Funnel::TRIGGER_LIST_SIGNUP)
                ->whereIn('trigger_list_id', $lists))
            ->get()
            ->each->markExited('order_paid');
    }

    /**
     * Process the webhook and add subscriber to list
     */
    protected function processWebhook(array $data, int $userId): array
    {
        // Find the list
        $list = ContactList::where('id', $data['list_id'])
            ->where('user_id', $userId)
            ->first();

        if (!$list) {
            throw new \Exception('List not found or access denied');
        }

        // Find or create the subscriber for this account
        // (subscribers are account-scoped; list membership lives in the pivot)
        $subscriber = Subscriber::withTrashed()
            ->where('email', $data['email'])
            ->where('user_id', $userId)
            ->first();

        $isNew = false;

        if ($subscriber) {
            if ($subscriber->trashed()) {
                $subscriber->restoreWithoutOldMail();
            }

            // Update existing subscriber
            $subscriber->update([
                'first_name' => $data['first_name'] ?? $subscriber->first_name,
                'last_name' => $data['last_name'] ?? $subscriber->last_name,
            ]);
        } else {
            // Create new subscriber
            $subscriber = Subscriber::create([
                'user_id' => $userId,
                'email' => $data['email'],
                'first_name' => $data['first_name'] ?? '',
                'last_name' => $data['last_name'] ?? '',
                'is_active_global' => true,
                'source' => 'woocommerce',
                'subscribed_at' => now(),
            ]);
            $isNew = true;
        }

        SuppressionList::liftIfOlderThan($data['order_date'] ?? null, $userId, $data['email'], 'woocommerce');

        $paid = $data['event'] === 'order_completed';
        if ($paid) {
            $this->leaveUnpaidLists($subscriber, array_diff($data['unpaid_list_ids'] ?? [], [$list->id]));
        }

        // Put them on the target list and start autoresponder sequences
        $subscriber->addBuyerToList($list, $paid ? 'woocommerce' : self::SOURCE_UNPAID);

        // Store WooCommerce-specific data in custom fields if available
        $customFields = [];
        if (!empty($data['order_id'])) {
            $customFields['wc_order_id'] = $data['order_id'];
        }
        if (!empty($data['product_id'])) {
            $customFields['wc_product_id'] = $data['product_id'];
        }
        if (!empty($data['product_name'])) {
            $customFields['wc_product_name'] = $data['product_name'];
        }
        if (!empty($data['order_total'])) {
            $customFields['wc_order_total'] = $data['order_total'];
        }
        if (!empty($data['order_status'])) {
            $customFields['wc_order_status'] = $data['order_status'];
        }

        // Save custom fields if model supports it
        if (!empty($customFields) && method_exists($subscriber, 'saveCustomFields')) {
            $subscriber->saveCustomFields($customFields);
        }

        // Brain 2.0: record completed orders in the unified revenue ledger
        // (previously the order total only landed in subscriber custom fields)
        $currency = $data['currency'] ?? null;
        $isSale = $paid && !empty($data['order_id']) && !empty($data['order_total']);
        if ($isSale && $currency !== null && !SalesLedger::isCurrencyCode($currency)) {
            Log::warning('WooCommerce webhook: order in an unusable currency not booked', [
                'user_id' => $userId,
                'order_id' => $data['order_id'],
                'subscriber_id' => $subscriber->id,
            ]);
        } elseif ($isSale) {
            try {
                $user = \App\Models\User::find($userId);
                if ($user) {
                    app(\App\Services\Brain\RevenueEventService::class)->recordWebhookRevenue(
                        $user,
                        \App\Models\RevenueEvent::SOURCE_WOOCOMMERCE,
                        $this->orderNumber($data),
                        (float) str_replace(',', '.', $data['order_total']),
                        strtoupper($currency ?? 'PLN'),
                        $data['email'],
                        $subscriber->id,
                        ['product_id' => $data['product_id'] ?? null, 'product_name' => $data['product_name'] ?? null]
                    );
                }
            } catch (\Exception $e) {
                Log::warning('WooCommerce revenue event failed', ['error' => AddressMatcher::withoutAddress($e, $data['email'])]);
            }
        }

        Log::info('WooCommerce subscriber processed', [
            'event' => $data['event'],
            'list_id' => $list->id,
            'subscriber_id' => $subscriber->id,
            'is_new' => $isNew,
        ]);

        return [
            'subscriber_id' => $subscriber->id,
            'is_new' => $isNew,
        ];
    }
}

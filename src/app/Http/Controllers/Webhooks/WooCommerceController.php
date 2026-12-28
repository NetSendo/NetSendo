<?php

namespace App\Http\Controllers\Webhooks;

use App\Services\Erasure\AddressMatcher;
use App\Http\Controllers\Controller;
use App\Models\ContactList;
use App\Models\RevenueEvent;
use App\Models\Subscriber;
use App\Models\SuppressionList;
use App\Services\Sales\SalesLedger;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

class WooCommerceController extends Controller implements HasMiddleware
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
     *   "redirect_url": "https://example.com/thank-you" (optional)
     * }
     *
     * The buyer joins the list unless they unsubscribed from it or bounced on it. An order takes
     * their address off the account's blocklist, except one placed before the block; without
     * order_date it counts as placed now.
     *
     * A refund of a completed order:
     * {
     *   "event": "order_refunded",
     *   "order_id": 456,
     *   "refund_total": "10.00",
     *   "refund_id": 57 (optional; without it equal amounts count as one refund)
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
     * Book a refund of an order in the sales ledger.
     */
    protected function handleRefund(Request $request)
    {
        $validated = $request->validate([
            'order_id' => 'required|integer',
            'refund_total' => 'required|string|max:50',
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
                (string) $validated['order_id'],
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

        // Put them on the target list and start autoresponder sequences
        $subscriber->addBuyerToList($list, 'woocommerce');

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
        $isSale = $data['event'] === 'order_completed' && !empty($data['order_id']) && !empty($data['order_total']);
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
                        (string) $data['order_id'],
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

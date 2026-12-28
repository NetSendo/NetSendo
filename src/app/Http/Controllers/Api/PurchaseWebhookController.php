<?php

namespace App\Http\Controllers\Api;

use App\Services\Erasure\AddressMatcher;
use App\Http\Controllers\Controller;
use App\Models\RevenueEvent;
use App\Models\Subscriber;
use App\Models\User;
use App\Services\Automation\AutomationService;
use App\Services\Sales\SalesLedger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Throwable;

/**
 * Controller for handling purchase webhook events from external e-commerce platforms.
 * This enables AutoTag Pro to trigger automations based on actual purchases.
 */
class PurchaseWebhookController extends Controller
{
    protected AutomationService $automationService;

    public function __construct(AutomationService $automationService)
    {
        $this->automationService = $automationService;
    }

    /**
     * Handle an incoming purchase webhook.
     *
     * POST /api/v1/webhooks/purchase
     *
     * Expected payload:
     * {
     *     "event": "purchase",
     *     "subscriber_email": "client@example.com",
     *     "data": {
     *         "order_id": "12345",
     *         "value": 997.00,
     *         "product_id": "netsendo_pro",
     *         "product_category": "software",
     *         "quantity": 1,
     *         "currency": "PLN"
     *     }
     * }
     *
     * A refund of a reported order: see refund().
     */
    public function __invoke(Request $request)
    {
        $isRefund = $request->input('event') === 'refund';

        $validator = Validator::make($request->all(), [
            'event' => 'required|string|in:purchase,refund',
            // A refund is found by its order; the buyer may be gone by then
            'subscriber_email' => $isRefund ? 'nullable' : 'required|email',
            'data' => 'required|array',
            'data.order_id' => 'required|string',
            'data.value' => 'required|numeric|min:0',
            'data.product_id' => 'nullable|string',
            'data.product_category' => 'nullable|string',
            'data.quantity' => 'nullable|integer|min:1',
            'data.currency' => 'nullable|string|max:3',
            'data.refund_id' => $isRefund ? 'nullable|string|max:100' : 'nullable',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'error' => 'Validation failed',
                'details' => $validator->errors(),
            ], 422);
        }

        $data = $request->input('data');

        if ($isRefund) {
            return $this->refund($request->user(), $data);
        }

        $email = $request->input('subscriber_email');

        // Find the subscriber in the API key owner's account (the same address can be a
        // contact of several accounts; any of them was picked before)
        $subscriber = Subscriber::where('user_id', $request->user()->id)->where('email', $email)->first();

        if (!$subscriber) {
            Log::info('Purchase webhook: subscriber not found', [
                'user_id' => $request->user()->id,
                'order_id' => $data['order_id'],
            ]);

            return response()->json([
                'success' => false,
                'error' => 'Subscriber not found',
                'email' => $email,
            ], 404);
        }

        // Build context for automation
        $context = [
            'subscriber_id' => $subscriber->id,
            'subscriber' => $subscriber,
            'user_id' => $subscriber->user_id,
            'order_id' => $data['order_id'],
            'value' => (float) $data['value'],
            'product_id' => $data['product_id'] ?? null,
            'product_category' => $data['product_category'] ?? null,
            'quantity' => (int) ($data['quantity'] ?? 1),
            'currency' => $data['currency'] ?? 'PLN',
            'raw_data' => $data,
        ];

        try {
            // Trigger automation for purchase event
            $this->automationService->processEvent('purchase', $context);

            // Brain 2.0: persist the purchase in the unified revenue ledger
            // (previously the value was used to fire automations, then discarded)
            try {
                $user = \App\Models\User::find($subscriber->user_id);
                if ($user) {
                    app(\App\Services\Brain\RevenueEventService::class)->recordWebhookRevenue(
                        $user,
                        \App\Models\RevenueEvent::SOURCE_PURCHASE_WEBHOOK,
                        (string) $data['order_id'],
                        (float) $data['value'],
                        $data['currency'] ?? 'PLN',
                        $email,
                        $subscriber->id,
                        ['product_id' => $data['product_id'] ?? null, 'quantity' => (int) ($data['quantity'] ?? 1)]
                    );
                }
            } catch (\Exception $revenueEx) {
                Log::warning('Purchase webhook revenue event failed', ['error' => AddressMatcher::withoutAddress($revenueEx, $email)]);
            }

            Log::info("Purchase webhook processed for subscriber: {$subscriber->id}", [
                'order_id' => $data['order_id'],
                'value' => $data['value'],
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Purchase event processed',
                'subscriber_id' => $subscriber->id,
            ]);

        } catch (\Exception $e) {
            Log::error("Purchase webhook error: " . AddressMatcher::withoutAddress($e, $email), [
                'subscriber_id' => $subscriber->id,
                'order_id' => $data['order_id'],
            ]);

            return response()->json([
                'success' => false,
                'error' => 'Processing failed',
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Book a refund of an order reported earlier. No contact is looked up and
     * no automation runs.
     *
     * {
     *     "event": "refund",
     *     "data": {
     *         "order_id": "12345",
     *         "value": 100.00,
     *         "refund_id": "r1",
     *         "currency": "PLN"
     *     }
     * }
     *
     * refund_id and currency are optional. Without refund_id two refunds of
     * the same amount count as one.
     */
    private function refund(User $owner, array $data)
    {
        try {
            $refund = app(SalesLedger::class)->recordOrderRefund(
                $owner,
                RevenueEvent::SOURCE_PURCHASE_WEBHOOK,
                $data['order_id'],
                SalesLedger::toMinor($data['value']),
                $data['refund_id'] ?? null,
                currency: $data['currency'] ?? null,
            );
        } catch (Throwable $e) {
            // Not the message: a database error quotes the values, the address among them.
            // Nor the order_id: it is the sender's free text and can hold anything.
            Log::error('Purchase webhook: refund not recorded', [
                'user_id' => $owner->id,
                'exception' => $e::class,
                'code' => $e->getCode(),
            ]);

            return response()->json([
                'success' => false,
                'error' => 'Processing failed',
                'message' => 'The refund could not be recorded',
            ], 500);
        }

        return response()->json([
            'success' => true,
            'message' => 'Refund event processed',
            'refund_recorded' => $refund !== null,
        ]);
    }
}

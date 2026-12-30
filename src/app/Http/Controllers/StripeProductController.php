<?php

namespace App\Http\Controllers;

use App\Models\StripeConnection;
use App\Models\StripeProduct;
use App\Models\StripeTransaction;
use App\Services\Stripe\StripeConnections;
use App\Services\Stripe\StripeConnectionUnusable;
use App\Services\Stripe\StripeServices;
use App\Services\StripeService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class StripeProductController extends Controller
{
    /**
     * Display a listing of Stripe products.
     */
    public function index(StripeConnections $connections): Response
    {
        $products = StripeProduct::forUser(Auth::id())
            ->with('stripeConnection:id,name')
            ->withCount('transactions')
            ->orderBy('created_at', 'desc')
            ->get()
            ->map(function ($product) {
                return [
                    'id' => $product->id,
                    'name' => $product->name,
                    'description' => $product->description,
                    'price' => $product->price,
                    'formatted_price' => $product->formatted_price,
                    'currency' => $product->currency,
                    'type' => $product->type,
                    'is_active' => $product->is_active,
                    'stripe_product_id' => $product->stripe_product_id,
                    'stripe_price_id' => $product->stripe_price_id,
                    'sales_funnel_id' => $product->sales_funnel_id,
                    'connection_name' => $product->stripeConnection?->name,
                    'transactions_count' => $product->transactions_count,
                    'total_revenue' => $product->total_revenue,
                    'sales_count' => $product->sales_count,
                    'created_at' => $product->created_at->toISOString(),
                ];
            });

        return Inertia::render('Settings/StripeProducts/Index', [
            'products' => $products,
            'connections' => $connections->forAccount(Auth::user())
                ->map->only(['id', 'name', 'livemode'])
                ->values(),
        ]);
    }

    /**
     * Store a newly created Stripe product.
     */
    public function store(Request $request, StripeConnections $connections, StripeServices $services)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string|max:1000',
            'price' => 'required|integer|min:1', // in cents/grosze
            'currency' => 'required|string|size:3',
            'type' => 'required|in:one_time,subscription',
        ]);
        $connection = $this->chosenConnection($request, $connections);

        try {
            $services->for($connection)->createProduct(Auth::id(), $validated);

            return redirect()->route('settings.stripe-products.index')
                ->with('success', __('stripe.product_created'));

        } catch (\Exception $e) {
            return back()->withErrors(['error' => $this->describe($e)]);
        }
    }

    /**
     * Sync products from Stripe.
     */
    public function sync(Request $request, StripeConnections $connections, StripeServices $services)
    {
        $connection = $this->chosenConnection($request, $connections);

        try {
            $result = $services->for($connection)->syncProducts(Auth::id());

            $message = __('stripe.sync_success', [
                'synced' => $result['synced'],
                'created' => $result['created'],
                'updated' => $result['updated'],
            ]);

            return redirect()->route('settings.stripe-products.index')
                ->with('success', $message);

        } catch (\Exception $e) {
            return back()->withErrors(['error' => __('stripe.sync_failed') . ': ' . $this->describe($e)]);
        }
    }

    /**
     * Update the specified Stripe product.
     */
    public function update(Request $request, StripeProduct $product, StripeServices $services)
    {
        $this->authorize('update', $product);

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string|max:1000',
            'price' => 'required|integer|min:1',
            'currency' => 'required|string|size:3',
            'is_active' => 'boolean',
        ]);

        try {
            $this->serviceOf($product, $services)->updateProduct($product, $validated);

            return redirect()->route('settings.stripe-products.index')
                ->with('success', __('stripe.product_updated'));

        } catch (\Exception $e) {
            return back()->withErrors(['error' => $this->describe($e)]);
        }
    }

    /**
     * Remove the specified Stripe product.
     */
    public function destroy(StripeProduct $product, StripeServices $services)
    {
        $this->authorize('delete', $product);

        try {
            $this->serviceOf($product, $services)->archiveProduct($product);

            return redirect()->route('settings.stripe-products.index')
                ->with('success', __('stripe.product_deleted'));

        } catch (\Exception $e) {
            return back()->withErrors(['error' => $this->describe($e)]);
        }
    }

    /**
     * Get transactions for a specific product.
     */
    public function transactions(StripeProduct $product)
    {
        $this->authorize('view', $product);

        $transactions = $product->transactions()
            ->with('subscriber:id,email,first_name,last_name')
            ->orderBy('created_at', 'desc')
            ->paginate(20);

        return response()->json([
            'transactions' => $transactions->items(),
            'pagination' => [
                'current_page' => $transactions->currentPage(),
                'last_page' => $transactions->lastPage(),
                'total' => $transactions->total(),
            ],
        ]);
    }

    /**
     * Get checkout URL for a product.
     */
    public function checkoutUrl(StripeProduct $product, Request $request, StripeServices $services)
    {
        $this->authorize('view', $product);

        try {
            $options = [];
            if ($request->has('success_url')) {
                $options['success_url'] = $request->input('success_url');
            }
            if ($request->has('cancel_url')) {
                $options['cancel_url'] = $request->input('cancel_url');
            }

            $url = $this->serviceOf($product, $services)->getCheckoutUrl($product, $options);

            return response()->json(['url' => $url]);

        } catch (\Exception $e) {
            $status = $e instanceof StripeConnectionUnusable ? 422 : 500;

            return response()->json(['error' => $this->describe($e)], $status);
        }
    }

    /**
     * Get all payments for the user's products. The other payments of a
     * connected account are in the sales ledger only.
     */
    public function allTransactions(Request $request)
    {
        $transactions = StripeTransaction::forUser(Auth::id())
            ->whereNotNull('stripe_product_id')
            ->with(['product:id,name', 'subscriber:id,email,first_name,last_name'])
            ->orderBy('created_at', 'desc')
            ->paginate(20);

        return response()->json([
            'transactions' => $transactions->items(),
            'pagination' => [
                'current_page' => $transactions->currentPage(),
                'last_page' => $transactions->lastPage(),
                'total' => $transactions->total(),
            ],
        ]);
    }

    /**
     * The connection a new or synced product belongs to: the one named in the
     * request, or without a name the only one of the account.
     */
    private function chosenConnection(Request $request, StripeConnections $connections): StripeConnection
    {
        $id = $request->validate(['stripe_connection_id' => 'nullable|integer'])['stripe_connection_id'] ?? null;

        return $connections->usableBy(Auth::user(), $id === null ? null : (int) $id)
            ?? throw ValidationException::withMessages([
                'stripe_connection_id' => __('stripe.connection_missing'),
            ]);
    }

    /**
     * An existing product is handled on its own connection, whoever owns that.
     *
     * @throws StripeConnectionUnusable
     */
    private function serviceOf(StripeProduct $product, StripeServices $services): StripeService
    {
        $connection = $product->stripeConnection
            ?? throw new StripeConnectionUnusable("Stripe product {$product->id} has no connection.");

        return $services->for($connection);
    }

    private function describe(\Exception $e): string
    {
        return $e instanceof StripeConnectionUnusable ? __('stripe.connection_missing') : $e->getMessage();
    }
}

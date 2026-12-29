<?php

namespace App\Services\Brain\Operator\Internal;

use App\Models\PolarProduct;
use App\Models\StripeProduct;
use App\Models\TpayProduct;
use App\Models\User;

final class ListOffers extends ReadTool
{
    private const LIMIT = 100;

    private const MAX_DESCRIPTION = 300;

    /** The products by the name their payment provider has in the checkout address */
    private const PRODUCTS = ['stripe' => StripeProduct::class, 'polar' => PolarProduct::class, 'tpay' => TpayProduct::class];

    public function key(): string
    {
        return 'list_offers';
    }

    protected function description(): string
    {
        return 'Lists what the account has for sale: products with their price, currency and payment link, if there is one.';
    }

    protected function arguments(): array
    {
        return [];
    }

    public function run(User $owner, array $arguments): string
    {
        $offers = collect(self::PRODUCTS)->flatMap(fn (string $model, string $provider) => $model::forUser($owner->id)
            ->active()
            ->orderBy('name')
            ->orderBy('id')
            ->limit(self::LIMIT + 1)
            ->get()
            ->map(fn (StripeProduct|PolarProduct|TpayProduct $product) => $this->row([
                'provider' => $provider,
                'offer_id' => $product->id,
                'name' => $product->name,
                'description' => $this->cut($product->description, self::MAX_DESCRIPTION),
                'price' => number_format($product->price / 100, 2, '.', ''),
                'currency' => strtoupper($product->currency),
                'type' => $product->type,
                'billed_every' => $product->billing_interval,
                'payment_link' => $this->hasCheckout($product)
                    ? route('sales-funnel.checkout', ['type' => $provider, 'product' => $product->id])
                    : null,
            ]))->all());

        if ($offers->isEmpty()) {
            return self::NOTHING;
        }

        return $offers->take(self::LIMIT)
            ->when($offers->count() > self::LIMIT, fn ($lines) => $lines->push('There are more offers than shown here.'))
            ->implode("\n");
    }

    /** Stripe and Polar sell by the price they know; without it the checkout page is an error. */
    private function hasCheckout(StripeProduct|PolarProduct|TpayProduct $product): bool
    {
        return match (true) {
            $product instanceof StripeProduct => filled($product->stripe_price_id),
            $product instanceof PolarProduct => filled($product->polar_price_id),
            default => true,
        };
    }
}

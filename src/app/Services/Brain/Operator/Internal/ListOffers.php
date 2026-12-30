<?php

namespace App\Services\Brain\Operator\Internal;

use App\Models\PolarProduct;
use App\Models\StripeProduct;
use App\Models\TpayProduct;
use App\Models\User;
use App\Services\Brain\Projects\CurrentProject;
use App\Services\Brain\Projects\ProjectContext;
use App\Services\Brain\Projects\ProjectDirectory;
use App\Services\Brain\Projects\ProjectResources;
use Illuminate\Support\Collection;

final class ListOffers extends ReadTool
{
    private const LIMIT = 100;

    private const MAX_DESCRIPTION = 300;

    /** The products by the name their payment provider has in the checkout address */
    private const PRODUCTS = ['stripe' => StripeProduct::class, 'polar' => PolarProduct::class, 'tpay' => TpayProduct::class];

    public function __construct(private ProjectDirectory $projects, private ProjectResources $resources) {}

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
        $project = $this->projects->find($owner->id, CurrentProject::id());

        // Asked for by themselves, so that the limit cannot push one of them out
        if ($project) {
            $assigned = $this->resources->assigned($project);
            $offers = $this->offers($owner, $assigned, own: true)->concat($this->offers($owner, $assigned, own: false));
        } else {
            $offers = $this->offers($owner);
        }

        if ($offers->isEmpty()) {
            return self::NOTHING;
        }

        return $offers->take(self::LIMIT)
            ->when($offers->count() > self::LIMIT, fn ($lines) => $lines->push('There are more offers than shown here.'))
            ->implode("\n");
    }

    /**
     * The offers as the model reads them, each provider's by name.
     *
     * @param  ?array<string, int[]>  $assigned  what the project holds, by type; null without a project
     * @param  bool  $own  only the project's products, or only the others
     * @return Collection<int, string>
     */
    private function offers(User $owner, ?array $assigned = null, bool $own = true): Collection
    {
        return collect(self::PRODUCTS)->flatMap(function (string $model, string $provider) use ($owner, $assigned, $own) {
            $products = $model::forUser($owner->id)
                ->active()
                ->when($assigned !== null, fn ($query) => $query->whereIn('id', $assigned["{$provider}_product"], not: ! $own))
                ->orderBy('name')
                ->orderBy('id')
                ->limit(self::LIMIT + 1)
                ->get();
            $projects = $this->resources->projectsOf($owner->id, "{$provider}_product", $products->modelKeys());

            return $products->map(fn (StripeProduct|PolarProduct|TpayProduct $product) => $this->row([
                'provider' => $provider,
                'offer_id' => $product->id,
                'name' => $product->name,
                'project' => isset($projects[$product->id]) ? ProjectContext::printedName($projects[$product->id]) : null,
                'description' => $this->cut($product->description, self::MAX_DESCRIPTION),
                'price' => number_format($product->price / 100, 2, '.', ''),
                'currency' => strtoupper($product->currency),
                'type' => $product->type,
                'billed_every' => $product->billing_interval,
                'payment_link' => $this->hasCheckout($product)
                    ? route('sales-funnel.checkout', ['type' => $provider, 'product' => $product->id])
                    : null,
            ]))->all();
        });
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

<?php

namespace App\Services\Brain\Projects;

use App\Models\BrainProject;
use App\Models\Message;
use App\Models\PolarProduct;
use App\Models\PolarTransaction;
use App\Models\RevenueEvent;
use App\Models\StripeProduct;
use App\Models\StripeTransaction;
use App\Models\TpayProduct;
use App\Models\TpayTransaction;
use Illuminate\Database\ConcurrencyErrorDetector;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Which project a sale of the ledger belongs to: what was sold decides, then the campaign that sold it.
 *
 * The running task has no say. Bound as scoped, like the services it asks.
 */
final class SaleProject
{
    private const PRODUCT_TYPES = [
        StripeProduct::class => 'stripe_product',
        PolarProduct::class => 'polar_product',
        TpayProduct::class => 'tpay_product',
    ];

    private const TRANSACTIONS = [
        RevenueEvent::SOURCE_STRIPE => StripeTransaction::class,
        RevenueEvent::SOURCE_POLAR => PolarTransaction::class,
        RevenueEvent::SOURCE_TPAY => TpayTransaction::class,
    ];

    public function __construct(
        private readonly ProjectResources $resources,
        private readonly ProjectDirectory $directory,
    ) {}

    /**
     * settle() for the paths that book money: the project is a label, and failing to write it
     * must not stop them. The row keeps the project it had.
     */
    public static function settleQuietly(RevenueEvent $sale, ?Model $product = null): void
    {
        try {
            app(self::class)->settle($sale, $product);
        } catch (Throwable $e) {
            // A deadlock has already undone the caller's transaction: going on would write outside it
            if (DB::transactionLevel() > 0 && (new ConcurrencyErrorDetector)->causedByConcurrencyError($e)) {
                throw $e;
            }

            // Not the message: a database error quotes the values
            Log::warning('SaleProject: sale not settled', [
                'entry_id' => $sale->id,
                'exception' => $e::class,
                'code' => $e->getCode(),
            ]);
        }
    }

    /**
     * Work the project out and store it on the sale and on its refunds. A row that is not a sale
     * is left alone: a refund has the project of its sale. The product is looked up from the row
     * when the caller has none at hand.
     */
    public function settle(RevenueEvent $sale, ?Model $product = null): ?int
    {
        if ($sale->kind !== RevenueEvent::KIND_SALE) {
            return $sale->brain_project_id;
        }

        $hasProjects = $this->directory->hasAny((int) $sale->user_id);

        // An account without projects: nothing to decide and nothing to take back
        if (! $hasProjects && $sale->brain_project_id === null) {
            return null;
        }

        $projectId = $hasProjects ? $this->projectFor($sale, $product)?->id : null;

        $this->store($sale, $projectId);

        return $projectId;
    }

    private function projectFor(RevenueEvent $sale, ?Model $product): ?BrainProject
    {
        return $this->ofProduct((int) $sale->user_id, $product ?? $this->soldProduct($sale))
            ?? $this->ofCampaign($sale);
    }

    /** A shop order has no product here, and a gateway transaction may be gone by now. */
    private function soldProduct(RevenueEvent $sale): ?Model
    {
        $transaction = self::TRANSACTIONS[$sale->source] ?? null;

        return $transaction && ctype_digit($sale->source_id)
            ? $transaction::find((int) $sale->source_id)?->ledgerProduct()
            : null;
    }

    private function ofProduct(int $userId, ?Model $product): ?BrainProject
    {
        $type = $product ? self::PRODUCT_TYPES[$product::class] ?? null : null;

        return $type ? $this->resources->projectOf($userId, $type, (int) $product->getKey()) : null;
    }

    private function ofCampaign(RevenueEvent $sale): ?BrainProject
    {
        if ($sale->attributed_message_id === null) {
            return null;
        }

        // Deleting a campaign or a list must not change which business earned the money
        $listIds = Message::withTrashed()->find($sale->attributed_message_id)
            ?->contactLists()->withTrashed()->pluck('contact_lists.id')->all() ?? [];

        if (! $listIds) {
            return null;
        }

        $byList = collect($this->resources->projectsOf((int) $sale->user_id, 'list', $listIds));
        $projects = $this->distinct($byList);

        if ($projects->count() > 1 && $sale->subscriber_id) {
            // Any membership, also an ended one: history worked out later must give the same answer
            $projects = $this->distinct($byList->only(DB::table('contact_list_subscriber')
                ->where('subscriber_id', $sale->subscriber_id)
                ->whereIn('contact_list_id', $byList->keys())
                ->pluck('contact_list_id')
                ->all()));
        }

        return $projects->count() === 1 ? $projects->first() : null;
    }

    /**
     * @param  Collection<int, BrainProject>  $byList
     * @return Collection<int, BrainProject>
     */
    private function distinct(Collection $byList): Collection
    {
        return $byList->unique('id')->values();
    }

    /**
     * The sale first, like a late buyer: a refund being booked holds its lock, so it is there
     * for the second write. Two writes by index, so that no other row of the ledger is locked.
     */
    private function store(RevenueEvent $sale, ?int $projectId): void
    {
        foreach (['id', 'refund_of_id'] as $column) {
            RevenueEvent::where($column, $sale->id)
                // Only the rows that say something else, so that settling again touches nothing
                ->where(fn ($rows) => $projectId === null
                    ? $rows->whereNotNull('brain_project_id')
                    : $rows->whereNull('brain_project_id')->orWhere('brain_project_id', '!=', $projectId))
                ->update(['brain_project_id' => $projectId]);
        }

        $sale->brain_project_id = $projectId;
        $sale->syncOriginalAttribute('brain_project_id');
    }
}

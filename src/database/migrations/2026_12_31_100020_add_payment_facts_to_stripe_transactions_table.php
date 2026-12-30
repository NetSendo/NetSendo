<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * One transaction per Stripe charge, with what the sales ledger needs to know
 * about a payment that did not come through a NetSendo checkout.
 */
return new class extends Migration
{
    private const TABLE = 'stripe_transactions';

    private const ORDER_KEY = 'counted_in_revenue_event_id';

    private const PLAIN_CHARGE_INDEX = 'stripe_transactions_stripe_charge_id_index';

    // Every step is checked first: MySQL applies each column, index and key on
    // its own, so an interrupted run has to be able to start over.
    public function up(): void
    {
        $missing = fn (string $column) => !Schema::hasColumn(self::TABLE, $column);

        Schema::table(self::TABLE, function (Blueprint $table) use ($missing) {
            if ($missing('paid_at')) {
                $table->timestamp('paid_at')->nullable();
            }
            if ($missing('payment_kind')) {
                $table->string('payment_kind', 24)->nullable(); // RevenueEvent::PAYMENT_*
            }
            if ($missing('description')) {
                $table->string('description', 191)->nullable();
            }
            if ($missing('from_history')) {
                $table->boolean('from_history')->default(false);
            }
            if ($missing('dispute_lost_amount')) {
                $table->integer('dispute_lost_amount')->default(0); // same unit as amount
            }
        });
        $this->addOrderKey();

        // Every renewal looks for the first payment of its subscription
        if (!Schema::hasIndex(self::TABLE, ['stripe_subscription_id'])) {
            Schema::table(self::TABLE, fn (Blueprint $table) => $table->index('stripe_subscription_id'));
        }

        if (!Schema::hasColumn('revenue_events', 'from_history')) {
            Schema::table('revenue_events', function (Blueprint $table) {
                $table->boolean('from_history')->default(false);
            });
        }

        $this->describeStoredPayments();
        $this->releaseRepeatedCharges();

        // The unique index first: if it fails, the table still has the plain one
        if (!$this->hasUniqueChargeIndex()) {
            Schema::table(self::TABLE, fn (Blueprint $table) => $table->unique('stripe_charge_id'));
        }
        if (Schema::hasIndex(self::TABLE, self::PLAIN_CHARGE_INDEX)) {
            Schema::table(self::TABLE, fn (Blueprint $table) => $table->dropIndex(self::PLAIN_CHARGE_INDEX));
        }
    }

    public function down(): void
    {
        if (!Schema::hasIndex(self::TABLE, self::PLAIN_CHARGE_INDEX)) {
            Schema::table(self::TABLE, fn (Blueprint $table) => $table->index('stripe_charge_id'));
        }
        if ($this->hasUniqueChargeIndex()) {
            Schema::table(self::TABLE, fn (Blueprint $table) => $table->dropUnique(['stripe_charge_id']));
        }

        // On SQLite the key goes with the column; dropping it alone would rebuild the table
        if (!$this->onSqlite() && $this->hasOrderKey()) {
            Schema::table(self::TABLE, fn (Blueprint $table) => $table->dropForeign([self::ORDER_KEY]));
        }
        if (Schema::hasIndex(self::TABLE, [self::ORDER_KEY])) {
            Schema::table(self::TABLE, fn (Blueprint $table) => $table->dropIndex([self::ORDER_KEY]));
        }

        if (Schema::hasIndex(self::TABLE, ['stripe_subscription_id'])) {
            Schema::table(self::TABLE, fn (Blueprint $table) => $table->dropIndex(['stripe_subscription_id']));
        }

        $added = ['paid_at', 'payment_kind', 'description', 'from_history', 'dispute_lost_amount', self::ORDER_KEY];
        foreach (array_intersect($added, Schema::getColumnListing(self::TABLE)) as $column) {
            Schema::table(self::TABLE, fn (Blueprint $table) => $table->dropColumn($column));
        }
        if (Schema::hasColumn('revenue_events', 'from_history')) {
            Schema::table('revenue_events', fn (Blueprint $table) => $table->dropColumn('from_history'));
        }
    }

    private function addOrderKey(): void
    {
        if (!Schema::hasColumn(self::TABLE, self::ORDER_KEY)) {
            // SQLite gets a key on an existing table only by rebuilding it, unless
            // the key is declared together with the new column
            if ($this->onSqlite()) {
                $prefix = Schema::getConnection()->getTablePrefix();
                DB::statement('alter table "' . $prefix . self::TABLE . '" add column "' . self::ORDER_KEY . '" integer'
                    . " references \"{$prefix}revenue_events\"(\"id\") on delete set null");
            } else {
                Schema::table(self::TABLE, fn (Blueprint $table) => $table->foreignId(self::ORDER_KEY)->nullable());
            }
        }

        if (!Schema::hasIndex(self::TABLE, [self::ORDER_KEY])) {
            Schema::table(self::TABLE, fn (Blueprint $table) => $table->index(self::ORDER_KEY));
        }
        if (!$this->hasOrderKey()) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->foreign(self::ORDER_KEY)->references('id')->on('revenue_events')->nullOnDelete();
            });
        }
    }

    /**
     * A row without a payment kind was stored before this migration: it was
     * paid when it was stored, through a checkout session.
     */
    private function describeStoredPayments(): void
    {
        DB::table(self::TABLE)
            ->select('id', 'metadata')
            ->whereNull('payment_kind')
            ->chunkById(500, function (Collection $rows) {
                $kinds = $rows->groupBy(function (object $row) {
                    $metadata = json_decode((string) $row->metadata, true);

                    return is_array($metadata) && ($metadata['mode'] ?? null) === 'subscription'
                        ? 'subscription_first'
                        : 'one_time';
                });

                foreach ($kinds as $kind => $ofKind) {
                    DB::table(self::TABLE)->whereIn('id', $ofKind->pluck('id')->all())->update([
                        'paid_at' => DB::raw('created_at'),
                        'payment_kind' => $kind,
                    ]);
                }
            });
    }

    /** The first row keeps the charge; the others stay without it. */
    private function releaseRepeatedCharges(): void
    {
        $repeated = DB::table(self::TABLE)
            ->select('stripe_charge_id', DB::raw('MIN(id) as kept_id'))
            ->whereNotNull('stripe_charge_id')
            ->groupBy('stripe_charge_id')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        foreach ($repeated as $charge) {
            $others = DB::table(self::TABLE)
                ->where('stripe_charge_id', $charge->stripe_charge_id)
                ->where('id', '>', $charge->kept_id);

            Log::warning('Several Stripe transactions named one charge, the first one keeps it', [
                'kept_id' => $charge->kept_id,
                'other_ids' => (clone $others)->orderBy('id')->pluck('id')->all(),
            ]);

            $others->update(['stripe_charge_id' => null]);
        }
    }

    private function hasUniqueChargeIndex(): bool
    {
        return Schema::hasIndex(self::TABLE, ['stripe_charge_id'], 'unique');
    }

    private function hasOrderKey(): bool
    {
        return collect(Schema::getForeignKeys(self::TABLE))->contains('columns', [self::ORDER_KEY]);
    }

    private function onSqlite(): bool
    {
        return Schema::getConnection()->getDriverName() === 'sqlite';
    }
};

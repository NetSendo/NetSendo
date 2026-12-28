<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sales ledger: every entry gets a kind, so refunds can sit next to the sale
 * they reverse and amounts that were only declared can be told from money.
 */
return new class extends Migration
{
    // Every step is checked first: MySQL applies each column, key and index on
    // its own, so an interrupted run has to be able to start over.
    public function up(): void
    {
        $missing = fn (string $column) => !Schema::hasColumn('revenue_events', $column);

        Schema::table('revenue_events', function (Blueprint $table) use ($missing) {
            if ($missing('kind')) {
                $table->string('kind', 12)->default('sale'); // sale|refund|declared
            }
            if ($missing('refund_of_id')) {
                $table->foreignId('refund_of_id')->nullable();
            }
            if ($missing('product_name')) {
                $table->string('product_name', 191)->nullable();
            }
            if ($missing('customer_name')) {
                $table->string('customer_name', 191)->nullable();
            }
            if ($missing('payment_kind')) {
                $table->string('payment_kind', 24)->nullable(); // one_time|subscription_first|subscription_renewal
            }
            if ($missing('provider_url')) {
                $table->string('provider_url', 500)->nullable();
            }
            if ($missing('buyer_checked_at')) {
                $table->timestamp('buyer_checked_at')->nullable();
            }
        });

        if (!$this->hasRefundForeignKey()) {
            Schema::table('revenue_events', function (Blueprint $table) {
                $table->foreign('refund_of_id')->references('id')->on('revenue_events')->cascadeOnDelete();
            });
        }
        if (!Schema::hasIndex('revenue_events', ['user_id', 'kind', 'occurred_at'])) {
            Schema::table('revenue_events', function (Blueprint $table) {
                $table->index(['user_id', 'kind', 'occurred_at']);
            });
        }

        // A funnel goal carries a value someone typed in, not a payment.
        DB::table('revenue_events')->where('source', 'funnel_goal')->update(['kind' => 'declared']);
    }

    public function down(): void
    {
        Schema::table('revenue_events', function (Blueprint $table) {
            $table->dropForeign(['refund_of_id']);
            $table->dropIndex(['user_id', 'kind', 'occurred_at']);
            $table->dropColumn([
                'kind',
                'refund_of_id',
                'product_name',
                'customer_name',
                'payment_kind',
                'provider_url',
                'buyer_checked_at',
            ]);
        });
    }

    private function hasRefundForeignKey(): bool
    {
        return collect(Schema::getForeignKeys('revenue_events'))->contains('columns', ['refund_of_id']);
    }
};

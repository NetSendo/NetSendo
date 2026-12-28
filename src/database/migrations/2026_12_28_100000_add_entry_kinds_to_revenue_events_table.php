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
    public function up(): void
    {
        Schema::table('revenue_events', function (Blueprint $table) {
            $table->string('kind', 12)->default('sale'); // sale|refund|declared
            $table->foreignId('refund_of_id')->nullable()->constrained('revenue_events')->cascadeOnDelete();
            $table->string('product_name', 191)->nullable();
            $table->string('customer_name', 191)->nullable();
            $table->string('payment_kind', 24)->nullable(); // one_time|subscription_first|subscription_renewal
            $table->string('provider_url', 500)->nullable();
            $table->timestamp('buyer_checked_at')->nullable();

            $table->index(['user_id', 'kind', 'occurred_at']);
        });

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
};

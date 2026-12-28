<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Every step is checked first: MySQL applies each column and index on its
    // own, so an interrupted run has to be able to start over.
    public function up(): void
    {
        $missing = fn (string $column) => !Schema::hasColumn('stripe_transactions', $column);

        Schema::table('stripe_transactions', function (Blueprint $table) use ($missing) {
            if ($missing('amount_refunded')) {
                $table->integer('amount_refunded')->default(0); // same unit as amount
            }
            if ($missing('stripe_invoice_id')) {
                $table->string('stripe_invoice_id')->nullable();
            }
            if ($missing('stripe_subscription_id')) {
                $table->string('stripe_subscription_id')->nullable();
            }
            if ($missing('stripe_customer_id')) {
                $table->string('stripe_customer_id')->nullable();
            }
        });

        if (!Schema::hasIndex('stripe_transactions', ['stripe_invoice_id'])) {
            Schema::table('stripe_transactions', function (Blueprint $table) {
                $table->index('stripe_invoice_id');
            });
        }

        // Until now a partial refund was saved as "refunded" too and its sum was
        // not kept, so every refunded payment counts as returned in full.
        DB::table('stripe_transactions')->where('status', 'refunded')->update(['amount_refunded' => DB::raw('amount')]);
    }

    public function down(): void
    {
        Schema::table('stripe_transactions', function (Blueprint $table) {
            $table->dropIndex(['stripe_invoice_id']);
            $table->dropColumn([
                'amount_refunded',
                'stripe_invoice_id',
                'stripe_subscription_id',
                'stripe_customer_id',
            ]);
        });
    }
};

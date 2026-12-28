<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stripe_transactions', function (Blueprint $table) {
            $table->integer('amount_refunded')->default(0); // same unit as amount
            $table->string('stripe_invoice_id')->nullable()->index();
            $table->string('stripe_subscription_id')->nullable();
            $table->string('stripe_customer_id')->nullable();
        });

        // Until now "refunded" was only recorded for the whole amount.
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

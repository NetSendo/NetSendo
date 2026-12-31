<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A product brought in from Stripe is Stripe's own: pages sell it through Stripe's links,
 * so NetSendo changes and archives nothing of it there.
 *
 * Products brought in before this column existed are marked the next time they
 * are brought in: only Stripe knows where a product was made.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stripe_products', function (Blueprint $table) {
            $table->boolean('managed_in_stripe')->default(false)->after('is_active');
        });
    }

    public function down(): void
    {
        Schema::table('stripe_products', function (Blueprint $table) {
            $table->dropColumn('managed_in_stripe');
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The state of each subscription a Stripe connection reported, one row per
 * subscription.
 */
return new class extends Migration
{
    private const TABLE = 'stripe_subscriptions';

    private const FOREIGN_KEYS = [
        'user_id' => ['users', 'cascade'],
        'stripe_connection_id' => ['stripe_connections', 'cascade'],
        'subscriber_id' => ['subscribers', 'set null'],
        'stripe_product_id' => ['stripe_products', 'set null'],
    ];

    // Every step is checked first: MySQL applies the table, each index and each
    // key on their own, so an interrupted run has to be able to start over.
    public function up(): void
    {
        if (!Schema::hasTable(self::TABLE)) {
            Schema::create(self::TABLE, function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id');
                $table->foreignId('stripe_connection_id');
                // Identifiers made by Stripe
                $table->string('stripe_subscription_id', 255);
                $table->string('stripe_customer_id', 255)->nullable();
                $table->foreignId('subscriber_id')->nullable();
                $table->string('customer_email')->nullable();
                $table->string('customer_name', 191)->nullable();
                $table->foreignId('stripe_product_id')->nullable();
                $table->string('product_name', 191)->nullable();
                $table->string('status', 24);
                $table->integer('amount'); // per period, smallest unit of the currency
                $table->char('currency', 3);
                $table->string('interval', 8)->nullable();
                $table->unsignedSmallInteger('interval_count')->default(1);
                $table->timestamp('current_period_end')->nullable();
                $table->timestamp('cancel_at')->nullable(); // the announced end
                $table->timestamp('canceled_at')->nullable();
                $table->timestamp('ended_at')->nullable();
                $table->timestamp('started_at')->nullable();
                $table->boolean('cancel_at_period_end')->default(false);
                $table->string('cancellation_reason', 40)->nullable();
                $table->boolean('livemode');
                // When Stripe reported the state the row holds
                $table->timestamp('state_as_of')->useCurrent();
                $table->timestamps();
            });
        }

        if (!Schema::hasIndex(self::TABLE, ['stripe_subscription_id'], 'unique')) {
            Schema::table(self::TABLE, fn (Blueprint $table) => $table->unique('stripe_subscription_id'));
        }
        foreach ([['user_id', 'status'], ['subscriber_id'], ['stripe_connection_id'], ['stripe_product_id']] as $columns) {
            if (!Schema::hasIndex(self::TABLE, $columns)) {
                Schema::table(self::TABLE, fn (Blueprint $table) => $table->index($columns));
            }
        }

        $existing = collect(Schema::getForeignKeys(self::TABLE));
        foreach (self::FOREIGN_KEYS as $column => [$parent, $onDelete]) {
            if (!$existing->contains('columns', [$column])) {
                Schema::table(self::TABLE, function (Blueprint $table) use ($column, $parent, $onDelete) {
                    $table->foreign($column)->references('id')->on($parent)->onDelete($onDelete);
                });
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists(self::TABLE);
    }
};

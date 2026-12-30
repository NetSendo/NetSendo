<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What did not get paid, or was taken back, and waits for the owner to react:
 * one row per thing, whatever number of events reported it.
 */
return new class extends Migration
{
    private const TABLE = 'sales_reaction_items';

    private const FOREIGN_KEYS = [
        'user_id' => ['users', 'cascade'],
        'stripe_connection_id' => ['stripe_connections', 'set null'],
        'subscriber_id' => ['subscribers', 'set null'],
    ];

    // Every step is checked first: MySQL applies the table, each index and each
    // key on their own, so an interrupted run has to be able to start over.
    public function up(): void
    {
        if (!Schema::hasTable(self::TABLE)) {
            Schema::create(self::TABLE, function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id');
                $table->foreignId('stripe_connection_id')->nullable();
                $table->string('source', 20);
                $table->string('kind', 24);
                // Holds an identifier made by Stripe: a Checkout Session id alone is 66 characters
                $table->string('external_key', 255);
                $table->foreignId('subscriber_id')->nullable();
                $table->string('customer_email')->nullable();
                $table->string('customer_name', 191)->nullable();
                $table->string('product_name', 191)->nullable();
                $table->integer('amount')->nullable(); // smallest unit of the currency
                $table->char('currency', 3)->nullable();
                $table->timestamp('due_at')->nullable();
                $table->string('state', 12)->default('open');
                $table->string('resolution', 24)->nullable();
                $table->string('provider_url', 500)->nullable();
                $table->timestamp('occurred_at')->useCurrent();
                $table->timestamp('resolved_at')->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasIndex(self::TABLE, ['external_key'], 'unique')) {
            Schema::table(self::TABLE, fn (Blueprint $table) => $table->unique('external_key'));
        }
        foreach ([['user_id', 'state', 'occurred_at'], ['customer_email'], ['stripe_connection_id'], ['subscriber_id']] as $columns) {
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

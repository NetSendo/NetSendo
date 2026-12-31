<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per Stripe account connected to a NetSendo account.
 */
return new class extends Migration
{
    // Every step is checked first: MySQL applies the table, each index and the
    // key on their own, so an interrupted run has to be able to start over.
    public function up(): void
    {
        if (!Schema::hasTable('stripe_connections')) {
            Schema::create('stripe_connections', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id');
                $table->string('name', 80);
                $table->string('mode', 10)->default('api_key');
                $table->string('stripe_account_id', 64)->nullable();
                $table->boolean('livemode')->default(true);
                $table->string('publishable_key')->nullable();
                $table->text('secret_key')->nullable();
                $table->text('refresh_token')->nullable();
                $table->text('webhook_secret')->nullable();
                $table->text('legacy_webhook_secret')->nullable();
                $table->string('webhook_key', 40);
                $table->string('webhook_endpoint_id', 64)->nullable();
                $table->string('webhook_api_version', 32)->nullable();
                $table->boolean('answers_legacy_url')->default(false);
                $table->timestamp('last_event_at')->nullable();
                $table->string('history_state', 12)->nullable();
                $table->timestamp('history_from')->nullable();
                $table->timestamp('history_done_at')->nullable();
                $table->string('history_cursor', 64)->nullable();
                $table->string('history_error', 60)->nullable();
                $table->timestamp('reconciled_at')->nullable();
                $table->json('reconcile_result')->nullable();
                $table->timestamp('disconnected_at')->nullable();
                // Filled for an active connection of a known Stripe account only
                $table->string('account_key', 80)->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasIndex('stripe_connections', ['webhook_key'], 'unique')) {
            Schema::table('stripe_connections', fn (Blueprint $table) => $table->unique('webhook_key'));
        }
        if (!Schema::hasIndex('stripe_connections', ['account_key'], 'unique')) {
            Schema::table('stripe_connections', fn (Blueprint $table) => $table->unique('account_key'));
        }
        if (!Schema::hasIndex('stripe_connections', ['user_id'])) {
            Schema::table('stripe_connections', fn (Blueprint $table) => $table->index('user_id'));
        }
        if (!collect(Schema::getForeignKeys('stripe_connections'))->contains('columns', ['user_id'])) {
            Schema::table('stripe_connections', function (Blueprint $table) {
                $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('stripe_connections');
    }
};

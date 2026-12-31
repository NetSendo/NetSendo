<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The journal of Stripe events: one row per event of a connection. It keeps what
 * became of the event, never its content.
 */
return new class extends Migration
{
    // Every step is checked first: MySQL applies the table, each index and the
    // key on their own, so an interrupted run has to be able to start over.
    public function up(): void
    {
        if (!Schema::hasTable('stripe_events')) {
            Schema::create('stripe_events', function (Blueprint $table) {
                $table->id();
                $table->foreignId('stripe_connection_id');
                // Identifiers made by Stripe: a Checkout Session id alone is 66 characters
                $table->string('event_id', 255);
                $table->string('type', 80);
                $table->string('object_id', 255)->nullable();
                $table->timestamp('occurred_at')->useCurrent();
                $table->string('state', 10);
                $table->string('reason', 60)->nullable();
                $table->unsignedSmallInteger('attempts')->default(0);
                $table->timestamp('processed_at')->nullable();
                $table->timestamps();
            });
        }

        // Per connection: two connections can get the same event of one Stripe
        // account, and what one does with it must not hide it from the other
        if (!Schema::hasIndex('stripe_events', ['stripe_connection_id', 'event_id'], 'unique')) {
            Schema::table('stripe_events', fn (Blueprint $table) => $table->unique(['stripe_connection_id', 'event_id']));
        }
        if (!Schema::hasIndex('stripe_events', ['stripe_connection_id', 'occurred_at'])) {
            Schema::table('stripe_events', fn (Blueprint $table) => $table->index(['stripe_connection_id', 'occurred_at']));
        }
        if (!collect(Schema::getForeignKeys('stripe_events'))->contains('columns', ['stripe_connection_id'])) {
            Schema::table('stripe_events', function (Blueprint $table) {
                $table->foreign('stripe_connection_id')->references('id')->on('stripe_connections')->cascadeOnDelete();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('stripe_events');
    }
};

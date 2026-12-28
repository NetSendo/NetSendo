<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The register of erasure requests (GDPR, the right to be forgotten). A request belongs to the
 * account owner and keeps the address after the person's data is gone: it is the proof that the
 * request was handled.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('erasure_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('email');
            $table->string('source', 32);
            $table->string('status', 32);
            // dateTime, not timestamp: MariaDB may rewrite the first NOT NULL timestamp of a
            // row on every update, and the deadline is counted from this date
            $table->dateTime('requested_at');
            $table->timestamp('confirmation_sent_at')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('dismissed_at')->nullable();
            $table->foreignId('completed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('note')->nullable();
            $table->text('dismiss_reason')->nullable();
            $table->json('removed_counts')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status']);
            $table->index(['user_id', 'email']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('erasure_requests');
    }
};

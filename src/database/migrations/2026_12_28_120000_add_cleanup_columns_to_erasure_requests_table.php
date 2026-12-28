<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The clean-up that follows an erasure in the background: what is left to do and how it went.
 */
return new class extends Migration
{
    // Every column is checked first: MySQL adds each on its own, so an interrupted run
    // has to be able to start over.
    public function up(): void
    {
        $missing = fn (string $column) => ! Schema::hasColumn('erasure_requests', $column);

        Schema::table('erasure_requests', function (Blueprint $table) use ($missing) {
            if ($missing('cutoff_at')) {
                $table->timestamp('cutoff_at')->nullable();
            }
            if ($missing('logs_cleaned_at')) {
                $table->timestamp('logs_cleaned_at')->nullable();
            }
            if ($missing('sweep_state')) {
                // Encrypted. TEXT holds 64 KB on MySQL, too little for a person with many files
                $table->mediumText('sweep_state')->nullable();
            }
            if ($missing('sweep_run')) {
                // The number of the next run; a queued copy with an older one does nothing
                $table->unsignedInteger('sweep_run')->default(0);
            }
            if ($missing('brain_mentions')) {
                $table->unsignedInteger('brain_mentions')->nullable();
            }
            if ($missing('external_failed')) {
                $table->unsignedInteger('external_failed')->default(0);
            }
        });
    }

    public function down(): void
    {
        Schema::table('erasure_requests', function (Blueprint $table) {
            $table->dropColumn(['cutoff_at', 'logs_cleaned_at', 'sweep_state', 'sweep_run', 'brain_mentions', 'external_failed']);
        });
    }
};

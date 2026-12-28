<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The clean-up that follows an erasure in the background: what is left to do and how it went.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('erasure_requests', function (Blueprint $table) {
            $table->timestamp('cutoff_at')->nullable();
            $table->timestamp('logs_cleaned_at')->nullable();
            // Encrypted. TEXT holds 64 KB on MySQL, too little for a person with many files
            $table->mediumText('sweep_state')->nullable();
            $table->unsignedInteger('brain_mentions')->nullable();
            $table->unsignedInteger('external_failed')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('erasure_requests', function (Blueprint $table) {
            $table->dropColumn(['cutoff_at', 'logs_cleaned_at', 'sweep_state', 'brain_mentions', 'external_failed']);
        });
    }
};

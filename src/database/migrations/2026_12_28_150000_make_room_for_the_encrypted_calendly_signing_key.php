<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The signing key is stored encrypted, like the connection's other secrets, and an encrypted key
 * is longer than the 255 characters the column held.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('calendly_integrations', function (Blueprint $table) {
            $table->text('webhook_signing_key')->nullable()->change();
        });
    }

    public function down(): void
    {
        // An encrypted key does not fit back into 255 characters
    }
};

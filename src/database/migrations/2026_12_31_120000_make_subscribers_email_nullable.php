<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A contact of an SMS list is reached by phone and may have no e-mail address.
 * The column was created NOT NULL when every list was an e-mail list, so
 * saving a phone-only contact failed with "Column 'email' cannot be null".
 *
 * The unique index (user_id, email) stays: it does not compare rows whose
 * e-mail is NULL, so an account can hold any number of phone-only contacts.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscribers', function (Blueprint $table) {
            $table->string('email')->nullable()->change();
        });
    }

    public function down(): void
    {
        // Contacts without an e-mail cannot be squeezed back into a NOT NULL
        // column, and a rollback must never delete them
        if (DB::table('subscribers')->whereNull('email')->exists()) {
            return;
        }

        Schema::table('subscribers', function (Blueprint $table) {
            $table->string('email')->nullable(false)->change();
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A per-person "do not write" flag for one-to-one mail. It says nothing
     * about list subscriptions and campaigns do not read it.
     */
    public function up(): void
    {
        Schema::table('subscribers', function (Blueprint $table) {
            $table->timestamp('do_not_contact_at')->nullable();
            $table->string('do_not_contact_source', 20)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('subscribers', function (Blueprint $table) {
            $table->dropColumn(['do_not_contact_at', 'do_not_contact_source']);
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The sign-in and state of a connected ChatGPT plan; empty for providers with an API key
        Schema::table('ai_integrations', function (Blueprint $table) {
            $table->text('oauth_access_token')->nullable();
            $table->text('oauth_refresh_token')->nullable();
            $table->timestamp('oauth_expires_at')->nullable();
            $table->string('oauth_account_id')->nullable();
            $table->string('oauth_residency', 64)->nullable();
            $table->string('plan_type', 64)->nullable();
            $table->string('plan_status', 32)->nullable();
            // Why the plan rests when it is neither a used up limit nor a lost sign-in
            $table->string('plan_reason', 32)->nullable();
            $table->timestamp('plan_limited_until')->nullable();
            $table->foreignId('connected_by')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('ai_integrations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('connected_by');
            $table->dropColumn([
                'oauth_access_token',
                'oauth_refresh_token',
                'oauth_expires_at',
                'oauth_account_id',
                'oauth_residency',
                'plan_type',
                'plan_status',
                'plan_reason',
                'plan_limited_until',
            ]);
        });
    }
};

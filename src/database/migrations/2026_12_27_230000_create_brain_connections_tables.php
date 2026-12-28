<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('brain_connections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('url', 500);
            $table->string('auth', 16);
            $table->string('status', 24)->default('pending');
            $table->json('scopes')->nullable(); // what the owner ticked
            $table->json('granted_scopes')->nullable(); // what the server reported, null when it did not
            $table->text('access_token')->nullable();
            $table->text('refresh_token')->nullable();
            $table->text('oauth_client_secret')->nullable();
            $table->string('oauth_client_id', 255)->nullable();
            $table->string('oauth_client_source', 16)->nullable(); // manual or registered
            $table->timestamp('token_expires_at')->nullable();
            $table->json('auth_server')->nullable();
            $table->json('server_info')->nullable();
            $table->unsignedTinyInteger('consecutive_failures')->default(0);
            $table->string('last_error', 500)->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('tools_synced_at')->nullable();
            $table->timestamps();

            $table->index('user_id');
        });

        Schema::create('brain_connection_tools', function (Blueprint $table) {
            $table->id();
            $table->foreignId('brain_connection_id')->constrained()->cascadeOnDelete();
            $name = $table->string('name', 191);

            // Tool names are case-sensitive; the default collation of MySQL and MariaDB is not.
            if (in_array(Schema::getConnection()->getDriverName(), ['mysql', 'mariadb'], true)) {
                $name->collation('utf8mb4_bin');
            }

            $table->text('title')->nullable();
            $table->text('description')->nullable();
            $table->json('input_schema')->nullable();
            $table->json('annotations')->nullable();
            $table->char('definition_hash', 64);
            $table->json('previous_definition')->nullable();
            $table->string('level', 16)->default('off');
            $table->string('suggested_level', 16)->nullable();
            $table->json('send_profile')->nullable();
            $table->timestamp('changed_at')->nullable();
            $table->timestamp('missing_at')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();

            $table->unique(['brain_connection_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('brain_connection_tools');
        Schema::dropIfExists('brain_connections');
    }
};

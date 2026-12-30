<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Projects of Brain (the owner's separate businesses) and what belongs to each.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('brain_projects')) {
            Schema::create('brain_projects', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->string('name', 80);
                $table->json('aliases')->nullable();
                $table->text('description')->nullable();
                $table->text('rules')->nullable();
                $table->foreignId('default_mailbox_id')->nullable()->constrained('mailboxes')->nullOnDelete();
                $table->foreignId('brand_id')->nullable()->constrained('brands')->nullOnDelete();
                $table->boolean('autonomous')->default(false);
                $table->unsignedInteger('sort_order')->default(0);
                $table->timestamp('archived_at')->nullable();
                $table->timestamps();

                $table->unique(['user_id', 'name']);
            });
        }

        if (!Schema::hasTable('brain_project_resources')) {
            Schema::create('brain_project_resources', function (Blueprint $table) {
                $table->id();
                $table->foreignId('brain_project_id')->constrained('brain_projects')->cascadeOnDelete();
                $table->unsignedBigInteger('user_id');
                $table->string('resource_type', 20);
                $table->unsignedBigInteger('resource_id');
                $table->timestamps();

                // Named: the generated names are longer than MySQL allows
                $table->unique(['brain_project_id', 'resource_type', 'resource_id'], 'brain_project_resources_unique');
                $table->index(['user_id', 'resource_type', 'resource_id'], 'brain_project_resources_lookup');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('brain_project_resources');
        Schema::dropIfExists('brain_projects');
    }
};

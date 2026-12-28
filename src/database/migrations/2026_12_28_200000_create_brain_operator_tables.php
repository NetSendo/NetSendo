<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('brain_operator_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('mode', 16)->default('approval');
            $table->boolean('stopped')->default(false);
            $table->json('limits')->nullable(); // only what the owner changed
            $table->timestamp('auto_enabled_at')->nullable();
            $table->timestamps();
        });

        // The content columns are nullable because the content goes before the row
        Schema::create('brain_operator_tasks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ai_conversation_id')->nullable()->constrained('ai_conversations')->nullOnDelete();
            $table->string('source', 16)->default('chat');
            $table->string('mode', 16);
            $table->boolean('dry_run')->default(false);
            $table->string('status', 24)->index();
            $table->longText('system_prompt')->nullable(); // fixed at the start and replayed unchanged
            $table->longText('instruction')->nullable(); // encrypted
            $table->longText('transcript')->nullable(); // encrypted
            $table->json('tool_scope'); // the tool definitions shown to the model
            $table->unsignedInteger('rounds')->default(0);
            $table->unsignedInteger('calls_count')->default(0);
            $table->unsignedInteger('tokens_input')->default(0);
            $table->unsignedInteger('tokens_output')->default(0);
            $table->unsignedInteger('work_ms')->default(0);
            $table->string('model')->nullable();
            // One integration and model for the whole task. No key: the record outlives the integration
            $table->unsignedBigInteger('ai_integration_id')->nullable();
            $table->text('summary')->nullable();
            $table->string('stop_reason', 32)->nullable();
            $table->json('person_hashes')->nullable(); // of the addresses in the content
            $table->timestamp('content_pruned_at')->nullable();
            $table->timestamp('last_progress_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });

        Schema::create('brain_tool_calls', function (Blueprint $table) {
            $table->id();
            $table->foreignId('brain_operator_task_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('brain_connection_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('brain_connection_tool_id')->nullable()->constrained()->nullOnDelete();
            $table->string('tool_name', 191); // shown to people
            $table->string('model_name', 64); // used by the model
            $table->boolean('internal')->default(false);
            $table->string('level', 16);
            $table->string('provider_call_id', 191);
            $table->unsignedSmallInteger('round');
            $table->longText('arguments')->nullable(); // encrypted
            $table->longText('result')->nullable(); // encrypted
            $table->boolean('result_truncated')->default(false);
            $table->boolean('is_error')->default(false);
            $table->string('outcome', 16)->index();
            $table->string('refusal_reason', 64)->nullable();
            $table->text('note')->nullable();
            $table->boolean('outside_base')->default(false);
            $table->json('person_hashes')->nullable(); // of the addresses in the content
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamp('executed_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->timestamp('content_pruned_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'created_at']);
        });

        Schema::table('brain_connections', function (Blueprint $table) {
            $table->timestamp('paused_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('brain_connections', function (Blueprint $table) {
            $table->dropColumn('paused_at');
        });

        Schema::dropIfExists('brain_tool_calls');
        Schema::dropIfExists('brain_operator_tasks');
        Schema::dropIfExists('brain_operator_settings');
    }
};

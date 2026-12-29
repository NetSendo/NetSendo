<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The project a row of Brain was made for. Empty means no project.
 */
return new class extends Migration
{
    private const TABLES = [
        'knowledge_entries',
        'ai_conversations',
        'ai_action_plans',
        'ai_goals',
        'ai_pending_approvals',
        'ai_campaign_calendar',
        'ai_performance_snapshots',
        'brain_operator_tasks',
        'ai_brain_activity_logs',
        'ai_execution_logs',
    ];

    // Every step is checked first: MySQL applies each column, key and index on
    // its own, so an interrupted run has to be able to start over.
    public function up(): void
    {
        foreach (self::TABLES as $name) {
            if (!Schema::hasColumn($name, 'brain_project_id')) {
                Schema::table($name, fn (Blueprint $table) => $table->foreignId('brain_project_id')->nullable());
            }
            // Before the key, so that MySQL does not add an index of its own
            if (!Schema::hasIndex($name, ['brain_project_id'])) {
                Schema::table($name, fn (Blueprint $table) => $table->index('brain_project_id'));
            }
            if (!$this->hasForeignKey($name)) {
                Schema::table($name, fn (Blueprint $table) => $table->foreign('brain_project_id')
                    ->references('id')->on('brain_projects')->nullOnDelete());
            }
        }

        // 'auto': Brain recognises the project of the conversation itself
        if (!Schema::hasColumn('ai_conversations', 'project_choice')) {
            Schema::table('ai_conversations', fn (Blueprint $table) => $table->string('project_choice', 10)->default('auto'));
        }

        if (!Schema::hasColumn('ai_brain_settings', 'general_work_enabled')) {
            Schema::table('ai_brain_settings', fn (Blueprint $table) => $table->boolean('general_work_enabled')->default(true));
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $name) {
            if (Schema::hasColumn($name, 'brain_project_id')) {
                Schema::table($name, function (Blueprint $table) {
                    $table->dropForeign(['brain_project_id']);
                    $table->dropIndex(['brain_project_id']);
                    $table->dropColumn('brain_project_id');
                });
            }
        }

        if (Schema::hasColumn('ai_conversations', 'project_choice')) {
            Schema::table('ai_conversations', fn (Blueprint $table) => $table->dropColumn('project_choice'));
        }

        if (Schema::hasColumn('ai_brain_settings', 'general_work_enabled')) {
            Schema::table('ai_brain_settings', fn (Blueprint $table) => $table->dropColumn('general_work_enabled'));
        }
    }

    private function hasForeignKey(string $table): bool
    {
        return collect(Schema::getForeignKeys($table))->contains('columns', ['brain_project_id']);
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The project of Brain a sale belongs to. Empty means no project.
 */
return new class extends Migration
{
    // Every step is checked first: MySQL applies each column, key and index on
    // its own, so an interrupted run has to be able to start over.
    public function up(): void
    {
        if (!Schema::hasColumn('revenue_events', 'brain_project_id')) {
            Schema::table('revenue_events', fn (Blueprint $table) => $table->foreignId('brain_project_id')->nullable());
        }
        // Before the key, so that MySQL does not add an index of its own
        if (!Schema::hasIndex('revenue_events', ['brain_project_id'])) {
            Schema::table('revenue_events', fn (Blueprint $table) => $table->index('brain_project_id'));
        }
        if (!collect(Schema::getForeignKeys('revenue_events'))->contains('columns', ['brain_project_id'])) {
            Schema::table('revenue_events', fn (Blueprint $table) => $table->foreign('brain_project_id')
                ->references('id')->on('brain_projects')->nullOnDelete());
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('revenue_events', 'brain_project_id')) {
            Schema::table('revenue_events', function (Blueprint $table) {
                $table->dropForeign(['brain_project_id']);
                $table->dropIndex(['brain_project_id']);
                $table->dropColumn('brain_project_id');
            });
        }
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Erasing a person (the right to be forgotten) used to leave the history of their CRM contact
 * behind: the contact row went with the subscriber, but its activities hang on a morph relation
 * with no foreign key. This removes what earlier erasures left: every activity of a contact
 * whose row no longer exists. A contact that was only removed from the CRM still has its row
 * (soft delete) and keeps its history; activities of deals and companies are not touched.
 */
return new class extends Migration
{
    private const CONTACT = 'App\\Models\\CrmContact';

    public function up(): void
    {
        if (! Schema::hasTable('crm_activities') || ! Schema::hasTable('crm_contacts')) {
            return;
        }

        // In batches, so a large table is never locked for one long delete
        do {
            $ids = DB::table('crm_activities')
                ->where('subject_type', self::CONTACT)
                ->whereNotExists(function ($query) {
                    $query->select(DB::raw(1))
                        ->from('crm_contacts')
                        ->whereColumn('crm_contacts.id', 'crm_activities.subject_id');
                })
                ->limit(1000)
                ->pluck('id');

            if ($ids->isNotEmpty()) {
                DB::table('crm_activities')->whereIn('id', $ids)->delete();
            }
        } while ($ids->isNotEmpty());
    }

    public function down(): void
    {
        // The deleted rows belonged to erased people and are not brought back
    }
};

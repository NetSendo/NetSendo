<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * One transaction per checkout session: until now a repeated delivery of the
 * Stripe webhook stored the same payment again.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->removeRepeatedSessions();

        Schema::table('stripe_transactions', function (Blueprint $table) {
            // The unique index first: if it fails, the table still has the plain one
            $table->unique('stripe_session_id');
            $table->dropIndex(['stripe_session_id']);
        });
    }

    public function down(): void
    {
        Schema::table('stripe_transactions', function (Blueprint $table) {
            $table->index('stripe_session_id');
            $table->dropUnique(['stripe_session_id']);
        });
    }

    /**
     * The first row of a session stays, the others go together with their
     * sales ledger entries (refund entries follow by foreign key).
     */
    private function removeRepeatedSessions(): void
    {
        $repeated = DB::table('stripe_transactions')
            ->select('stripe_session_id', DB::raw('MIN(id) as kept_id'))
            ->whereNotNull('stripe_session_id')
            ->groupBy('stripe_session_id')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        foreach ($repeated as $session) {
            $ids = DB::table('stripe_transactions')
                ->where('stripe_session_id', $session->stripe_session_id)
                ->where('id', '>', $session->kept_id)
                ->orderBy('id')
                ->pluck('id')
                ->all();

            Log::warning('Removing repeated Stripe transactions of one checkout session', [
                'kept_id' => $session->kept_id,
                'removed_ids' => $ids,
            ]);

            DB::table('revenue_events')
                ->where('source', 'stripe')
                ->whereIn('source_id', array_map('strval', $ids))
                ->delete();
            DB::table('stripe_transactions')->whereIn('id', $ids)->delete();
        }
    }
};

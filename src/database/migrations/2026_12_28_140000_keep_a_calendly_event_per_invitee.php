<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per booking: a group event is one event with many invitees, and a meeting can have
 * hosts in two accounts. Until now there was one row per event, so the next booking of the
 * same event overwrote the one before.
 */
return new class extends Migration
{
    private const BOOKING = ['calendly_integration_id', 'calendly_event_uri', 'calendly_invitee_uri'];

    // Both steps are checked first: MySQL applies them one by one, so an interrupted run has
    // to be able to start over.
    public function up(): void
    {
        if (!Schema::hasIndex('calendly_events', self::BOOKING, 'unique')) {
            Schema::table('calendly_events', function (Blueprint $table) {
                $table->unique(self::BOOKING, 'calendly_events_booking_unique');
            });
        }

        if (Schema::hasIndex('calendly_events', ['calendly_event_uri'], 'unique')) {
            Schema::table('calendly_events', function (Blueprint $table) {
                $table->dropUnique(['calendly_event_uri']);
            });
        }
    }

    public function down(): void
    {
        // Not reversing: several bookings of one event would no longer fit the old index
    }
};

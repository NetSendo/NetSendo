<?php

namespace Tests\Feature;

use App\Models\CalendlyIntegration;
use App\Models\Subscriber;
use App\Models\Tag;
use App\Models\User;
use App\Services\CalendlyWebhookHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * The Calendly settings keep the ids of the tags a booking adds. They are stored as
 * the page sends them, so the booking itself must only use tags of the integration's
 * own account (as it already does for lists). Both accounts hold a tag of the same
 * name; the other account's is the older one.
 */
class CalendlyTagAccountIsolationTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_booking_adds_only_tags_of_the_integrations_own_account(): void
    {
        Event::fake();

        $other = User::factory()->create();
        $owner = User::factory()->create();

        $theirs = Tag::create(['user_id' => $other->id, 'name' => 'VIP']);
        $mine = Tag::create(['user_id' => $owner->id, 'name' => 'VIP']);

        $settings = CalendlyIntegration::getDefaultSettings();
        $settings['mailing_lists']['enabled'] = false;
        $settings['mailing_lists']['default_tag_ids'] = [$theirs->id, $mine->id];
        $settings['crm']['enabled'] = false;

        $integration = CalendlyIntegration::create([
            'user_id' => $owner->id,
            'client_id' => 'client-id-for-tests',
            'client_secret' => 'client-secret-for-tests',
            'access_token' => 'token',
            'refresh_token' => 'refresh',
            'is_active' => true,
            'calendly_user_email' => 'anna@example.test',
            'settings' => $settings,
        ]);

        app(CalendlyWebhookHandler::class)->handleInviteeCreated([
            'event' => 'invitee.created',
            'payload' => [
                'uri' => 'https://api.calendly.com/scheduled_events/E1/invitees/I1',
                'email' => 'jan@example.com',
                'name' => 'Jan Kowalski',
                'scheduled_event' => [
                    'uri' => 'https://api.calendly.com/scheduled_events/E1',
                    'name' => '',
                    'event_type' => 'https://api.calendly.com/event_types/T1',
                    'start_time' => now()->addDay()->toIso8601String(),
                    'end_time' => now()->addDay()->addHour()->toIso8601String(),
                ],
            ],
        ], $integration);

        $subscriber = Subscriber::sole();

        $this->assertSame($owner->id, $subscriber->user_id);
        $this->assertSame([$mine->id], $subscriber->tags()->pluck('tags.id')->all());
    }
}

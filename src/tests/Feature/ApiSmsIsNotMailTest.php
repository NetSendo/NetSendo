<?php

namespace Tests\Feature;

use App\Models\ApiKey;
use App\Models\ContactList;
use App\Models\CrmContact;
use App\Models\EmailOpen;
use App\Models\Message;
use App\Models\MessageQueueEntry;
use App\Models\SmsProvider;
use App\Models\Subscriber;
use App\Models\User;
use App\Services\Brain\GoalOutcomeService;
use App\Services\Lists\ListActivityService;
use App\Services\Messages\MessageEditorService;
use App\Services\Telemetry\TelemetryReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * A one-off SMS of the API keeps a queue entry to record who it went to. Its message has the
 * default channel "email", yet it is no mail and must not move any number about mail.
 */
class ApiSmsIsNotMailTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Subscriber $anna;

    private ContactList $list;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        $this->user = User::factory()->create();
        $this->anna = Subscriber::factory()->create(['user_id' => $this->user->id, 'phone' => '+48500100200']);
        $this->list = ContactList::factory()->create(['user_id' => $this->user->id]);
        $this->anna->contactLists()->attach($this->list->id, ['status' => 'active']);

        SmsProvider::create([
            'user_id' => $this->user->id,
            'name' => 'SMSAPI',
            'provider' => 'smsapi',
            'credentials' => Crypt::encryptString('{"token":"test"}'),
            'is_active' => true,
            'is_default' => true,
        ]);

        // One mail, delivered and opened
        $mail = Message::create(['user_id' => $this->user->id, 'type' => 'broadcast', 'subject' => 'News', 'status' => 'sent']);
        $mail->queueEntries()->create(['subscriber_id' => $this->anna->id, 'status' => 'sent', 'sent_at' => now()]);
        EmailOpen::create(['message_id' => $mail->id, 'subscriber_id' => $this->anna->id, 'opened_at' => now()]);
    }

    /** Enough to move telemetry from "1-10" to "11-100" */
    private function textElevenTimes(): void
    {
        $key = ApiKey::generate($this->user->id, 'SMS', ['sms:write'])['key'];

        foreach (range(1, 11) as $i) {
            $this->withHeaders(['Authorization' => 'Bearer '.$key])
                ->postJson('/api/v1/sms/send', ['subscriber_id' => $this->anna->id, 'message' => "Code {$i}"])
                ->assertStatus(202);
        }

        MessageQueueEntry::whereHas('message', fn ($messages) => $messages->where('type', 'sms'))
            ->update(['status' => 'sent', 'sent_at' => now()]);
    }

    /** @return array<string, mixed> */
    private function card(): array
    {
        $this->actingAs($this->user);

        return [
            'subscriber' => $this->withoutVite()->get(route('subscribers.show', $this->anna))
                ->viewData('page')['props']['statistics'],
            'list' => app(ListActivityService::class)->engagement($this->list)['delivery'],
            'feed' => app(ListActivityService::class)->feed($this->list)['event_counts'],
        ];
    }

    public function test_the_subscriber_card_and_the_list_numbers_stay(): void
    {
        $before = $this->card();

        $this->textElevenTimes();

        $this->assertSame($before, $this->card());
    }

    public function test_the_contacts_history_shows_it_as_an_sms(): void
    {
        $this->textElevenTimes();

        $history = $this->actingAs($this->user)->withoutVite()->get(route('subscribers.show', $this->anna))
            ->viewData('page')['props']['messageHistory'];

        $this->assertEqualsCanonicalizing(['email', ...array_fill(0, 11, 'sms')], array_column($history, 'type'));
    }

    public function test_the_open_rate_a_brain_goal_follows_stays(): void
    {
        $rate = fn () => app(GoalOutcomeService::class)->computeMetric($this->user, 'open_rate');
        $before = $rate();

        $this->textElevenTimes();

        $this->assertSame(100.0, $before);
        $this->assertSame($before, $rate());
    }

    public function test_telemetry_counts_the_same_mail(): void
    {
        $counts = fn () => app(TelemetryReport::class)->build('id')['usage'];
        $before = $counts();

        $this->textElevenTimes();

        $this->assertSame('1-10', $before['emails_sent_30d']);
        $this->assertSame($before['emails_sent_30d'], $counts()['emails_sent_30d']);
    }

    public function test_the_crm_card_counts_the_same_mail(): void
    {
        $contact = CrmContact::createFromSubscriber($this->anna);
        $received = fn () => $this->actingAs($this->user)->withoutVite()->get(route('crm.contacts.show', $contact))
            ->viewData('page')['props']['campaignEvents']['stats']['emails_received'];

        $this->textElevenTimes();

        $this->assertSame(1, $received());
    }

    public function test_a_failed_one_off_sms_is_not_planned_again_as_nothing_would_send_it(): void
    {
        $this->textElevenTimes();
        $message = Message::where('type', 'sms')->firstOrFail();
        $message->queueEntries()->update(['status' => 'failed']);

        $this->assertSame(0, app(MessageEditorService::class)->resendToFailed($message));
        $this->assertSame(['failed'], $message->queueEntries()->pluck('status')->all());
    }
}

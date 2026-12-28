<?php

namespace Tests\Feature;

use App\Models\AutoWebinarChatScript;
use App\Models\ContactList;
use App\Models\User;
use App\Models\Webinar;
use App\Models\WebinarChatMessage;
use App\Models\WebinarChatReaction;
use App\Models\WebinarSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\ActivatesGold;
use Tests\TestCase;

/**
 * A webinar takes the ids of the lists its registrants and viewers are added to, and its
 * chat takes the id of a session. The lists must be the host's own and the session one of
 * the webinar (for a chat import: one of the host's webinars). Both accounts hold the
 * same rows; the other account's are the older ones.
 */
class WebinarRuleAccountIsolationTest extends TestCase
{
    use ActivatesGold;
    use RefreshDatabase;

    private const LIST_FIELDS = ['target_list_id', 'clicked_list_id', 'attended_list_id'];

    private User $other;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->activateGold();

        $this->other = User::factory()->create();
        $this->owner = User::factory()->create();
    }

    private function listOf(User $user): ContactList
    {
        return ContactList::factory()->create(['user_id' => $user->id, 'name' => 'Webinar leads']);
    }

    private function webinar(User $user, array $attributes = []): Webinar
    {
        return Webinar::create($attributes + [
            'user_id' => $user->id,
            'name' => 'Launch',
            'slug' => 'launch-' . $user->id,
            'type' => Webinar::TYPE_LIVE,
            'status' => Webinar::STATUS_PUBLISHED,
            'timezone' => 'UTC',
        ]);
    }

    /** A session that started ten minutes ago, with one question from a viewer. */
    private function sessionWithQuestion(Webinar $webinar, string $question): WebinarSession
    {
        $session = WebinarSession::create([
            'webinar_id' => $webinar->id,
            'scheduled_at' => now()->subMinutes(10),
            'started_at' => now()->subMinutes(10),
            'status' => 'live',
        ]);

        WebinarChatMessage::create([
            'webinar_id' => $webinar->id,
            'webinar_session_id' => $session->id,
            'sender_type' => WebinarChatMessage::SENDER_ATTENDEE,
            'sender_name' => 'Anna K.',
            'message' => $question,
            'message_type' => WebinarChatMessage::TYPE_TEXT,
        ]);

        return $session;
    }

    public function test_a_webinar_cannot_be_created_with_another_accounts_lists(): void
    {
        $theirs = $this->listOf($this->other);
        $this->listOf($this->owner);

        foreach (self::LIST_FIELDS as $field) {
            $this->actingAs($this->owner)
                ->post(route('webinars.store'), ['name' => 'Launch', 'type' => 'live', $field => $theirs->id])
                ->assertSessionHasErrors($field);
        }

        $this->assertSame(0, Webinar::count());
    }

    public function test_a_webinar_is_created_with_the_hosts_own_lists(): void
    {
        $this->listOf($this->other);
        $mine = $this->listOf($this->owner);

        $this->actingAs($this->owner)
            ->post(route('webinars.store'), ['name' => 'Launch', 'type' => 'live'] + array_fill_keys(self::LIST_FIELDS, $mine->id))
            ->assertSessionHasNoErrors();

        $webinar = Webinar::sole();
        foreach (self::LIST_FIELDS as $field) {
            $this->assertSame($mine->id, $webinar->{$field});
        }
    }

    public function test_a_webinar_cannot_be_moved_to_another_accounts_lists(): void
    {
        $theirs = $this->listOf($this->other);
        $mine = $this->listOf($this->owner);
        $webinar = $this->webinar($this->owner, array_fill_keys(self::LIST_FIELDS, $mine->id));

        foreach (self::LIST_FIELDS as $field) {
            $this->actingAs($this->owner)
                ->put(route('webinars.update', $webinar), ['name' => 'Launch', $field => $theirs->id])
                ->assertSessionHasErrors($field);
        }

        $webinar->refresh();
        foreach (self::LIST_FIELDS as $field) {
            $this->assertSame($mine->id, $webinar->{$field});
        }
    }

    public function test_a_host_message_is_counted_only_on_a_session_of_the_webinar(): void
    {
        $theirSession = $this->sessionWithQuestion($this->webinar($this->other), 'Their question');
        $webinar = $this->webinar($this->owner);
        $mySession = $this->sessionWithQuestion($webinar, 'My question');

        $this->actingAs($this->owner)
            ->postJson(route('webinars.chat.send', $webinar), ['message' => 'Hello', 'session_id' => $theirSession->id])
            ->assertStatus(422)
            ->assertJsonValidationErrors('session_id');
        $this->assertSame(0, (int) $theirSession->refresh()->chat_messages_count);

        $this->actingAs($this->owner)
            ->postJson(route('webinars.chat.send', $webinar), ['message' => 'Hello', 'session_id' => $mySession->id])
            ->assertOk();
        $this->assertSame(1, (int) $mySession->refresh()->chat_messages_count);
    }

    public function test_a_reaction_is_stored_only_on_a_session_of_the_webinar(): void
    {
        $theirSession = $this->sessionWithQuestion($this->webinar($this->other), 'Their question');
        $webinar = $this->webinar($this->owner);
        $mySession = $this->sessionWithQuestion($webinar, 'My question');

        $this->actingAs($this->owner)
            ->postJson(route('webinars.reactions.add', $webinar), ['type' => 'heart', 'session_id' => $theirSession->id])
            ->assertStatus(422)
            ->assertJsonValidationErrors('session_id');
        $this->assertSame(0, WebinarChatReaction::count());

        $this->actingAs($this->owner)
            ->postJson(route('webinars.reactions.add', $webinar), ['type' => 'heart', 'session_id' => $mySession->id])
            ->assertOk();
        $this->assertSame($mySession->id, WebinarChatReaction::sole()->webinar_session_id);
    }

    public function test_chat_cannot_be_imported_from_another_accounts_session(): void
    {
        $theirSession = $this->sessionWithQuestion($this->webinar($this->other), 'Their question');
        $live = $this->webinar($this->owner);
        $mySession = $this->sessionWithQuestion($live, 'My question');
        $auto = $this->webinar($this->owner, ['slug' => 'evergreen', 'type' => Webinar::TYPE_AUTO]);

        $this->actingAs($this->owner)
            ->postJson(route('webinars.auto.import-chat', $auto), ['source_session_id' => $theirSession->id])
            ->assertStatus(422)
            ->assertJsonValidationErrors('source_session_id');
        $this->assertSame(0, AutoWebinarChatScript::count());

        // A session of another webinar of the same host is the usual source
        $this->actingAs($this->owner)
            ->postJson(route('webinars.auto.import-chat', $auto), ['source_session_id' => $mySession->id])
            ->assertOk()
            ->assertJsonPath('imported_count', 1);
        $this->assertSame(['My question'], AutoWebinarChatScript::pluck('message_text')->all());
    }
}

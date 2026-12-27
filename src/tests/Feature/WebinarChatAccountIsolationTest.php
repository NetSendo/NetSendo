<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Webinar;
use App\Models\WebinarChatMessage;
use App\Models\WebinarChatReaction;
use App\Models\WebinarProduct;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * The host panel names a chat message or a product in the address, next to the webinar.
 * Only the webinar was checked, so a host could reach any account's message or product
 * through a webinar of their own. Both accounts hold the same rows; the other account's
 * are the older ones.
 */
class WebinarChatAccountIsolationTest extends TestCase
{
    use RefreshDatabase;

    private User $other;

    private User $owner;

    private Webinar $theirWebinar;

    private Webinar $myWebinar;

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake();

        $this->other = User::factory()->create();
        $this->owner = User::factory()->create();

        $this->theirWebinar = $this->webinar($this->other);
        $this->myWebinar = $this->webinar($this->owner);
    }

    private function webinar(User $user): Webinar
    {
        return Webinar::create([
            'user_id' => $user->id,
            'name' => 'Launch',
            'slug' => 'launch-' . $user->id,
            'type' => Webinar::TYPE_LIVE,
            'status' => Webinar::STATUS_PUBLISHED,
            'timezone' => 'UTC',
        ]);
    }

    private function question(Webinar $webinar, array $attributes = []): WebinarChatMessage
    {
        return WebinarChatMessage::create($attributes + [
            'webinar_id' => $webinar->id,
            'sender_type' => WebinarChatMessage::SENDER_ATTENDEE,
            'sender_name' => 'Anna K.',
            'message' => 'Is there a recording?',
            'message_type' => WebinarChatMessage::TYPE_QUESTION,
            'is_visible' => true,
        ]);
    }

    private function product(Webinar $webinar): WebinarProduct
    {
        return WebinarProduct::create([
            'webinar_id' => $webinar->id,
            'name' => 'Course',
            'price' => 100,
            'currency' => 'PLN',
        ]);
    }

    public function test_a_host_cannot_moderate_a_message_of_another_accounts_webinar(): void
    {
        $theirPinned = $this->question($this->theirWebinar, ['is_pinned' => true]);
        $theirs = $this->question($this->theirWebinar, ['is_visible' => false]);
        $this->question($this->myWebinar);

        $before = $theirs->fresh()->getAttributes();

        foreach (['pin', 'unpin', 'highlight', 'approve'] as $action) {
            $this->actingAs($this->owner)
                ->postJson(route("webinars.chat.{$action}", [$this->myWebinar, $theirs]))
                ->assertNotFound();
        }

        $this->actingAs($this->owner)
            ->deleteJson(route('webinars.chat.delete', [$this->myWebinar, $theirs]))
            ->assertNotFound();

        $this->actingAs($this->owner)
            ->postJson(route('webinars.chat.unpin', [$this->myWebinar, $theirPinned]))
            ->assertNotFound();

        $this->assertSame($before, $theirs->fresh()->getAttributes());
        $this->assertTrue($theirPinned->fresh()->is_pinned);
    }

    public function test_a_host_cannot_answer_a_question_of_another_accounts_webinar(): void
    {
        $theirs = $this->question($this->theirWebinar);
        $this->question($this->myWebinar);

        $this->actingAs($this->owner)
            ->postJson(route('webinars.chat.answer', [$this->myWebinar, $theirs]), ['answer' => 'Yes'])
            ->assertNotFound();

        $this->assertFalse($theirs->fresh()->is_answered);
        $this->assertSame(2, WebinarChatMessage::count());
    }

    public function test_a_host_moderates_the_messages_of_their_own_webinar(): void
    {
        $this->question($this->theirWebinar);
        $mine = $this->question($this->myWebinar);

        $this->actingAs($this->owner)
            ->postJson(route('webinars.chat.pin', [$this->myWebinar, $mine]))
            ->assertOk();
        $this->actingAs($this->owner)
            ->postJson(route('webinars.chat.highlight', [$this->myWebinar, $mine]))
            ->assertOk();
        $this->actingAs($this->owner)
            ->postJson(route('webinars.chat.answer', [$this->myWebinar, $mine]), ['answer' => 'Yes'])
            ->assertOk();
        $this->actingAs($this->owner)
            ->postJson(route('webinars.chat.like', [$this->myWebinar, $mine]))
            ->assertOk()
            ->assertJson(['likes_count' => 1]);

        $mine->refresh();
        $this->assertTrue($mine->is_pinned);
        $this->assertTrue($mine->is_highlighted);
        $this->assertTrue($mine->is_answered);
    }

    public function test_likes_reactions_and_viewer_counts_need_the_hosts_own_webinar(): void
    {
        $theirs = $this->question($this->theirWebinar);
        $mine = $this->question($this->myWebinar);

        // Another account's webinar
        $this->actingAs($this->owner)
            ->postJson(route('webinars.chat.like', [$this->theirWebinar, $theirs]))
            ->assertForbidden();
        $this->actingAs($this->owner)
            ->postJson(route('webinars.reactions.add', $this->theirWebinar), ['type' => 'heart'])
            ->assertForbidden();
        $this->actingAs($this->owner)
            ->getJson(route('webinars.reactions.stats', $this->theirWebinar))
            ->assertForbidden();
        $this->actingAs($this->owner)
            ->getJson(route('webinars.host.viewers', $this->theirWebinar))
            ->assertForbidden();

        // Another account's message through the host's own webinar
        $this->actingAs($this->owner)
            ->postJson(route('webinars.chat.like', [$this->myWebinar, $theirs]))
            ->assertNotFound();

        $this->assertSame(0, $theirs->fresh()->likes_count);
        $this->assertSame(0, $mine->fresh()->likes_count);
        $this->assertSame(0, WebinarChatReaction::count());

        // The host's own webinar
        $this->actingAs($this->owner)
            ->postJson(route('webinars.reactions.add', $this->myWebinar), ['type' => 'heart'])
            ->assertOk();
        $this->actingAs($this->owner)
            ->getJson(route('webinars.reactions.stats', $this->myWebinar))
            ->assertOk();
        $this->actingAs($this->owner)
            ->getJson(route('webinars.host.viewers', $this->myWebinar))
            ->assertOk();

        $this->assertSame($this->myWebinar->id, WebinarChatReaction::sole()->webinar_id);
    }

    public function test_a_host_cannot_change_a_product_of_another_accounts_webinar(): void
    {
        $theirs = $this->product($this->theirWebinar);
        $this->product($this->myWebinar);

        $this->actingAs($this->owner)
            ->putJson(route('webinars.products.update', [$this->myWebinar, $theirs]), ['name' => 'Taken over', 'price' => 1])
            ->assertNotFound();
        $this->actingAs($this->owner)
            ->postJson(route('webinars.products.pin', [$this->myWebinar, $theirs]))
            ->assertNotFound();
        $this->actingAs($this->owner)
            ->postJson(route('webinars.products.unpin', [$this->myWebinar, $theirs]))
            ->assertNotFound();
        $this->actingAs($this->owner)
            ->deleteJson(route('webinars.products.destroy', [$this->myWebinar, $theirs]))
            ->assertNotFound();

        $theirs->refresh();
        $this->assertSame('Course', $theirs->name);
        $this->assertSame('100.00', $theirs->price);
        $this->assertFalse((bool) $theirs->is_pinned);
        $this->assertSame(0, WebinarChatMessage::count());
    }

    public function test_a_host_changes_the_products_of_their_own_webinar(): void
    {
        $this->product($this->theirWebinar);
        $mine = $this->product($this->myWebinar);

        $this->actingAs($this->owner)
            ->putJson(route('webinars.products.update', [$this->myWebinar, $mine]), ['name' => 'Course 2', 'price' => 120])
            ->assertOk();
        $this->actingAs($this->owner)
            ->postJson(route('webinars.products.unpin', [$this->myWebinar, $mine]))
            ->assertOk();

        $this->assertSame('Course 2', $mine->fresh()->name);

        $this->actingAs($this->owner)
            ->deleteJson(route('webinars.products.destroy', [$this->myWebinar, $mine]))
            ->assertOk();

        $this->assertSame(1, WebinarProduct::count());
    }
}

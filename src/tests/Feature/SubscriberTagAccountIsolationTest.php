<?php

namespace Tests\Feature;

use App\Models\Subscriber;
use App\Models\Tag;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The tag set of a subscriber is replaced with ids posted by the client. Each must be a
 * tag of the signed-in user. Both accounts hold a tag with the same name; the other
 * account's is the older one.
 */
class SubscriberTagAccountIsolationTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Tag $theirTag;

    private Tag $myTag;

    private Subscriber $subscriber;

    protected function setUp(): void
    {
        parent::setUp();

        $other = User::factory()->create();
        $this->theirTag = Tag::factory()->create(['user_id' => $other->id, 'name' => 'vip']);
        $this->owner = User::factory()->create();
        $this->myTag = Tag::factory()->create(['user_id' => $this->owner->id, 'name' => 'vip']);
        $this->subscriber = Subscriber::factory()->create(['user_id' => $this->owner->id]);
    }

    public function test_another_accounts_tag_cannot_be_put_on_a_subscriber(): void
    {
        $this->actingAs($this->owner)
            ->post(route('subscribers.tags.sync', $this->subscriber), ['tags' => [$this->myTag->id, $this->theirTag->id]])
            ->assertSessionHasErrors('tags.1');

        $this->assertSame([], $this->subscriber->tags()->pluck('tags.id')->all());
    }

    public function test_the_users_own_tags_are_put_on_a_subscriber(): void
    {
        $this->actingAs($this->owner)
            ->post(route('subscribers.tags.sync', $this->subscriber), ['tags' => [$this->myTag->id]])
            ->assertSessionHasNoErrors();

        $this->assertSame([$this->myTag->id], $this->subscriber->tags()->pluck('tags.id')->all());
    }
}

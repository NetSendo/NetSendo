<?php

namespace Tests\Feature;

use App\Events\PageVisited;
use App\Models\PageVisit;
use App\Models\Subscriber;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * /t/link-visitor ties the page visits of a browser to a subscriber. It is public, so
 * the visits it links must have been recorded for the subscriber's own account:
 * otherwise an account's automations run on another account's subscriber.
 */
class VisitorLinkAccountIsolationTest extends TestCase
{
    use RefreshDatabase;

    private User $other;

    private Subscriber $theirs;

    private User $owner;

    private Subscriber $mine;

    protected function setUp(): void
    {
        parent::setUp();

        $this->other = User::factory()->create();
        $this->theirs = Subscriber::factory()->create(['user_id' => $this->other->id, 'email' => 'anna@example.com']);
        $this->owner = User::factory()->create();
        $this->mine = Subscriber::factory()->create(['user_id' => $this->owner->id, 'email' => 'anna@example.com']);
    }

    private function visit(User $account, string $token): void
    {
        $this->postJson(route('tracking.page'), [
            'user_id' => $account->id,
            'page_url' => 'https://example.com/pricing',
            'visitor_token' => $token,
        ])->assertOk();
    }

    public function test_visits_recorded_for_one_account_are_not_linked_to_another_accounts_subscriber(): void
    {
        Event::fake([PageVisited::class]);

        $this->visit($this->owner, 'token-1');

        $this->postJson(route('tracking.link-visitor'), ['visitor_token' => 'token-1', 'subscriber_id' => $this->theirs->id])
            ->assertOk()
            ->assertJson(['linked_visits' => 0]);

        $this->assertNull(PageVisit::sole()->subscriber_id);

        // The next visit of that browser on the same account still has no subscriber
        $this->visit($this->owner, 'token-1');

        Event::assertNotDispatched(PageVisited::class);
        $this->assertSame(0, PageVisit::whereNotNull('subscriber_id')->count());
    }

    public function test_visits_are_linked_to_a_subscriber_of_the_same_account(): void
    {
        Event::fake([PageVisited::class]);

        $this->visit($this->other, 'token-1');
        $this->visit($this->owner, 'token-1');

        $this->postJson(route('tracking.link-visitor'), ['visitor_token' => 'token-1', 'subscriber_id' => $this->mine->id])
            ->assertOk()
            ->assertJson(['linked_visits' => 1]);

        $this->assertSame($this->mine->id, PageVisit::where('user_id', $this->owner->id)->sole()->subscriber_id);
        $this->assertNull(PageVisit::where('user_id', $this->other->id)->sole()->subscriber_id);

        $this->visit($this->owner, 'token-1');

        Event::assertDispatched(PageVisited::class, fn (PageVisited $event) => $event->subscriberId === $this->mine->id
            && $event->userId === $this->owner->id);
    }
}

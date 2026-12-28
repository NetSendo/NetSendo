<?php

namespace Tests\Feature\DirectMail;

use App\Models\ContactList;
use App\Models\Subscriber;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * The "do not write 1:1" switch on the CRM contact card and the subscriber page.
 */
class DoNotContactEndpointTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private Subscriber $subscriber;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create();
        $this->subscriber = Subscriber::factory()->create(['user_id' => $this->owner->id]);
        $this->actingAs($this->owner);
    }

    public function test_the_owner_turns_the_flag_on_and_off(): void
    {
        $this->freezeSecond();

        $this->postJson("/subscribers/{$this->subscriber->id}/do-not-contact", ['enabled' => true])
            ->assertOk()
            ->assertExactJson(['do_not_contact' => true, 'do_not_contact_at' => now()->toIso8601String()]);
        $this->assertSame('owner', $this->subscriber->fresh()->do_not_contact_source);
        $this->assertTrue($this->subscriber->fresh()->isDoNotContact());

        $this->postJson("/subscribers/{$this->subscriber->id}/do-not-contact", ['enabled' => false])
            ->assertOk()
            ->assertExactJson(['do_not_contact' => false, 'do_not_contact_at' => null]);
        $this->assertNull($this->subscriber->fresh()->do_not_contact_at);
        $this->assertNull($this->subscriber->fresh()->do_not_contact_source);
    }

    public function test_a_team_member_can_set_it(): void
    {
        $member = User::factory()->create(['admin_user_id' => $this->owner->id]);

        $this->actingAs($member)
            ->postJson("/subscribers/{$this->subscriber->id}/do-not-contact", ['enabled' => true])
            ->assertOk()
            ->assertJsonPath('do_not_contact', true);
        $this->assertNotNull($this->subscriber->fresh()->do_not_contact_at);
    }

    public function test_another_account_gets_403(): void
    {
        $this->actingAs(User::factory()->create())
            ->postJson("/subscribers/{$this->subscriber->id}/do-not-contact", ['enabled' => true])
            ->assertForbidden();
        $this->assertNull($this->subscriber->fresh()->do_not_contact_at);
    }

    public function test_the_flag_does_not_touch_list_subscriptions(): void
    {
        $list = ContactList::factory()->create(['user_id' => $this->owner->id]);
        $this->subscriber->contactLists()->attach($list->id, ['status' => 'active']);

        $this->postJson("/subscribers/{$this->subscriber->id}/do-not-contact", ['enabled' => true])->assertOk();

        $this->assertSame('active', $this->subscriber->contactLists()->sole()->pivot->status);
    }

    public function test_the_state_is_required(): void
    {
        $this->postJson("/subscribers/{$this->subscriber->id}/do-not-contact")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('enabled');
        $this->assertNull($this->subscriber->fresh()->do_not_contact_at);
    }

    public function test_the_subscriber_page_gets_the_date(): void
    {
        $this->withoutVite();
        $this->subscriber->setDoNotContact(true);

        $this->get("/subscribers/{$this->subscriber->id}")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Subscriber/Show')
                ->where('subscriber.do_not_contact_at', $this->subscriber->fresh()->do_not_contact_at->toIso8601String()));
    }
}

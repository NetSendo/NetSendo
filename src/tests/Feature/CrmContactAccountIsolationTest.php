<?php

namespace Tests\Feature;

use App\Models\CrmContact;
use App\Models\Subscriber;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A CRM contact is built on a subscriber of the same account. Both accounts here hold a
 * subscriber with the same address; the other account's row is the older one.
 */
class CrmContactAccountIsolationTest extends TestCase
{
    use RefreshDatabase;

    private User $other;

    private User $owner;

    private Subscriber $theirs;

    private Subscriber $mine;

    protected function setUp(): void
    {
        parent::setUp();

        $this->other = User::factory()->create();
        $this->theirs = Subscriber::factory()->create(['user_id' => $this->other->id, 'email' => 'anna@example.com']);
        $this->owner = User::factory()->create();
        $this->mine = Subscriber::factory()->create(['user_id' => $this->owner->id, 'email' => 'anna@example.com']);
    }

    public function test_a_contact_cannot_be_created_on_another_accounts_subscriber(): void
    {
        $this->actingAs($this->owner)
            ->post(route('crm.contacts.store'), ['subscriber_id' => $this->theirs->id, 'status' => 'lead'])
            ->assertSessionHasErrors('subscriber_id');

        $this->assertSame(0, CrmContact::withTrashed()->count());
    }

    public function test_a_contact_is_created_on_the_accounts_own_subscriber(): void
    {
        $this->actingAs($this->owner)
            ->post(route('crm.contacts.store'), ['subscriber_id' => $this->mine->id, 'status' => 'lead'])
            ->assertSessionHasNoErrors();

        $contact = CrmContact::sole();
        $this->assertSame($this->mine->id, $contact->subscriber_id);
        $this->assertSame($this->owner->id, $contact->user_id);
    }

    public function test_a_team_member_creates_a_contact_on_the_accounts_subscriber_only(): void
    {
        $member = User::factory()->create(['admin_user_id' => $this->owner->id]);

        $this->actingAs($member)
            ->post(route('crm.contacts.store'), ['subscriber_id' => $this->theirs->id, 'status' => 'lead'])
            ->assertSessionHasErrors('subscriber_id');
        $this->assertSame(0, CrmContact::withTrashed()->count());

        $this->actingAs($member)
            ->post(route('crm.contacts.store'), ['subscriber_id' => $this->mine->id, 'status' => 'lead'])
            ->assertSessionHasNoErrors();

        $contact = CrmContact::sole();
        $this->assertSame($this->mine->id, $contact->subscriber_id);
        $this->assertSame($this->owner->id, $contact->user_id);
    }
}

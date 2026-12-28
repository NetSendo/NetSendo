<?php

namespace Tests\Feature;

use App\Models\ContactList;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * An account owner who adds a team member can share only the account's own lists with
 * them. Both accounts hold a list with the same name; the other account's is the older one.
 */
class TeamListPermissionIsolationTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private ContactList $theirList;

    private ContactList $myList;

    protected function setUp(): void
    {
        parent::setUp();

        $other = User::factory()->create();
        $this->theirList = ContactList::factory()->create(['user_id' => $other->id, 'name' => 'Newsletter']);
        $this->owner = User::factory()->create();
        $this->myList = ContactList::factory()->create(['user_id' => $this->owner->id, 'name' => 'Newsletter']);
    }

    private function newMember(int $listId): array
    {
        return [
            'email' => 'member@example.com',
            'name' => 'Member',
            'password' => 'A-long-Passw0rd!',
            'password_confirmation' => 'A-long-Passw0rd!',
            'list_permissions' => [['list_id' => $listId, 'permission' => 'edit']],
        ];
    }

    public function test_a_new_team_member_cannot_be_given_another_accounts_list(): void
    {
        $this->actingAs($this->owner)
            ->post(route('settings.users.create-user'), $this->newMember($this->theirList->id))
            ->assertSessionHasErrors('list_permissions.0.list_id');

        $this->assertFalse(User::where('email', 'member@example.com')->exists());
        $this->assertDatabaseCount('contact_list_user', 0);
    }

    public function test_a_new_team_member_is_given_the_accounts_own_list(): void
    {
        $this->actingAs($this->owner)
            ->post(route('settings.users.create-user'), $this->newMember($this->myList->id))
            ->assertSessionHasNoErrors();

        $member = User::where('email', 'member@example.com')->sole();
        $this->assertSame($this->owner->id, $member->admin_user_id);
        $this->assertSame([$this->myList->id], $member->sharedLists()->pluck('contact_lists.id')->all());
        $this->assertTrue($member->canAccessList($this->myList));
        $this->assertFalse($member->canAccessList($this->theirList));
    }
}

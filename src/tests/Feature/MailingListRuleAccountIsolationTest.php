<?php

namespace Tests\Feature;

use App\Models\ContactList;
use App\Models\ContactListGroup;
use App\Models\SmsProvider;
use App\Models\Tag;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Tests\TestCase;

/**
 * The list form takes ids of a group, tags, a parent list and an SMS provider. Each must
 * be a row of the signed-in account. Both accounts hold the same rows; the other
 * account's are the older ones.
 */
class MailingListRuleAccountIsolationTest extends TestCase
{
    use RefreshDatabase;

    private User $other;

    private User $owner;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();

        $this->other = User::factory()->create();
        $this->owner = User::factory()->create();
        $this->member = User::factory()->create(['admin_user_id' => $this->owner->id]);
    }

    private function group(User $user): ContactListGroup
    {
        return ContactListGroup::create(['user_id' => $user->id, 'name' => 'Clients']);
    }

    private function smsProvider(User $user): SmsProvider
    {
        return SmsProvider::create([
            'user_id' => $user->id,
            'name' => 'Gateway',
            'provider' => 'smsapi',
            'credentials' => Crypt::encryptString('{"token":"test"}'),
            'is_active' => true,
            'is_default' => false,
        ]);
    }

    public function test_a_list_cannot_be_created_in_another_accounts_group(): void
    {
        $theirs = $this->group($this->other);
        $this->group($this->owner);

        $this->actingAs($this->owner)
            ->post(route('mailing-lists.store'), ['name' => 'Newsletter', 'contact_list_group_id' => $theirs->id])
            ->assertSessionHasErrors('contact_list_group_id');

        $this->assertSame(0, ContactList::count());
    }

    public function test_a_list_is_created_in_the_accounts_group_also_by_a_team_member(): void
    {
        $this->group($this->other);
        $mine = $this->group($this->owner);

        $this->actingAs($this->member)
            ->post(route('mailing-lists.store'), ['name' => 'Newsletter', 'contact_list_group_id' => $mine->id])
            ->assertSessionHasNoErrors();

        $this->assertSame($mine->id, ContactList::sole()->contact_list_group_id);
    }

    public function test_a_list_cannot_be_created_with_another_accounts_tags(): void
    {
        $theirs = Tag::factory()->create(['user_id' => $this->other->id, 'name' => 'vip']);
        Tag::factory()->create(['user_id' => $this->owner->id, 'name' => 'vip']);

        $this->actingAs($this->owner)
            ->post(route('mailing-lists.store'), ['name' => 'Newsletter', 'tags' => [$theirs->id]])
            ->assertSessionHasErrors('tags.0');

        $this->assertSame(0, ContactList::count());
    }

    public function test_a_list_is_created_with_the_accounts_tags_also_by_a_team_member(): void
    {
        Tag::factory()->create(['user_id' => $this->other->id, 'name' => 'vip']);
        $mine = Tag::factory()->create(['user_id' => $this->owner->id, 'name' => 'vip']);

        $this->actingAs($this->member)
            ->post(route('mailing-lists.store'), ['name' => 'Newsletter', 'tags' => [$mine->id]])
            ->assertSessionHasNoErrors();

        $this->assertSame([$mine->id], ContactList::sole()->tags()->pluck('tags.id')->all());
    }

    public function test_a_list_cannot_be_moved_to_another_accounts_group(): void
    {
        $theirs = $this->group($this->other);
        $list = ContactList::factory()->create(['user_id' => $this->owner->id]);

        $this->actingAs($this->owner)
            ->put(route('mailing-lists.update', $list), ['name' => $list->name, 'contact_list_group_id' => $theirs->id])
            ->assertSessionHasErrors('contact_list_group_id');

        $this->assertNull($list->refresh()->contact_list_group_id);
    }

    public function test_another_accounts_list_cannot_be_set_as_the_parent_list(): void
    {
        $theirs = ContactList::factory()->create(['user_id' => $this->other->id, 'name' => 'Main']);
        ContactList::factory()->create(['user_id' => $this->owner->id, 'name' => 'Main']);
        $list = ContactList::factory()->create(['user_id' => $this->owner->id]);

        $this->actingAs($this->owner)
            ->put(route('mailing-lists.update', $list), ['name' => $list->name, 'parent_list_id' => $theirs->id])
            ->assertSessionHasErrors('parent_list_id');

        $this->assertNull($list->refresh()->parent_list_id);
    }

    public function test_a_list_the_user_can_reach_is_accepted_as_the_parent_list(): void
    {
        ContactList::factory()->create(['user_id' => $this->other->id, 'name' => 'Main']);
        $shared = ContactList::factory()->create(['user_id' => $this->owner->id, 'name' => 'Main']);
        $this->member->sharedLists()->attach($shared->id, ['permission' => 'view', 'granted_by' => $this->owner->id]);
        $list = ContactList::factory()->create(['user_id' => $this->member->id]);

        // A team member: the parent is a list shared with them
        $this->actingAs($this->member)
            ->put(route('mailing-lists.update', $list), ['name' => $list->name, 'parent_list_id' => $shared->id])
            ->assertSessionHasNoErrors();
        $this->assertSame($shared->id, $list->refresh()->parent_list_id);

        // The account owner: the parent is a team member's list
        $this->actingAs($this->owner)
            ->put(route('mailing-lists.update', $shared), ['name' => $shared->name, 'parent_list_id' => $list->id])
            ->assertSessionHasNoErrors();
        $this->assertSame($list->id, $shared->refresh()->parent_list_id);
    }

    public function test_a_team_member_saves_a_shared_list_whose_parent_list_they_cannot_reach(): void
    {
        ContactList::factory()->create(['user_id' => $this->other->id, 'name' => 'Newsletter']);
        $parent = ContactList::factory()->create(['user_id' => $this->owner->id, 'name' => 'Newsletter']);
        $shared = ContactList::factory()->create(['user_id' => $this->owner->id, 'name' => 'Clients', 'parent_list_id' => $parent->id]);
        $this->member->sharedLists()->attach($shared->id, ['permission' => 'edit', 'granted_by' => $this->owner->id]);

        // The edit form posts the stored parent list back
        $this->actingAs($this->member)
            ->put(route('mailing-lists.update', $shared), ['name' => 'Clients 2', 'parent_list_id' => $parent->id])
            ->assertSessionHasNoErrors();

        $shared->refresh();
        $this->assertSame('Clients 2', $shared->name);
        $this->assertSame($parent->id, $shared->parent_list_id);
    }

    public function test_another_accounts_sms_provider_cannot_be_set_as_the_lists_default(): void
    {
        $theirs = $this->smsProvider($this->other);
        $this->smsProvider($this->owner);
        $list = ContactList::factory()->create(['user_id' => $this->owner->id]);

        $this->actingAs($this->owner)
            ->put(route('mailing-lists.update', $list), ['name' => $list->name, 'default_sms_provider_id' => $theirs->id])
            ->assertSessionHasErrors('default_sms_provider_id');

        $this->assertNull($list->refresh()->default_sms_provider_id);
    }

    public function test_the_accounts_sms_provider_is_accepted_also_from_a_team_member(): void
    {
        $this->smsProvider($this->other);
        $mine = $this->smsProvider($this->owner);
        $list = ContactList::factory()->create(['user_id' => $this->member->id]);

        $this->actingAs($this->member)
            ->put(route('mailing-lists.update', $list), ['name' => $list->name, 'default_sms_provider_id' => $mine->id])
            ->assertSessionHasNoErrors();

        $this->assertSame($mine->id, $list->refresh()->default_sms_provider_id);
    }
}

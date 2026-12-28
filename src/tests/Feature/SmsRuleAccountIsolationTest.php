<?php

namespace Tests\Feature;

use App\Models\ContactList;
use App\Models\ContactListGroup;
use App\Models\Message;
use App\Models\SmsProvider;
use App\Models\Tag;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Tests\TestCase;

/**
 * SMS campaigns take the id of an SMS provider; SMS lists take ids of a group, tags and
 * a parent list. Each must be a row of the signed-in account. Both accounts hold the
 * same rows; the other account's are the older ones.
 */
class SmsRuleAccountIsolationTest extends TestCase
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

    private function smsList(User $user): ContactList
    {
        return ContactList::factory()->create(['user_id' => $user->id, 'name' => 'SMS', 'type' => 'sms']);
    }

    private function campaign(array $overrides = []): array
    {
        return $overrides + ['subject' => 'Promo', 'content' => 'Hello', 'type' => 'broadcast', 'status' => 'draft'];
    }

    public function test_an_sms_campaign_cannot_use_another_accounts_provider(): void
    {
        $theirs = $this->smsProvider($this->other);
        $mine = $this->smsProvider($this->owner);

        $this->actingAs($this->owner)
            ->post(route('sms.store'), $this->campaign(['sms_provider_id' => $theirs->id]))
            ->assertSessionHasErrors('sms_provider_id');
        $this->assertSame(0, Message::count());

        $this->actingAs($this->owner)
            ->post(route('sms.store'), $this->campaign(['sms_provider_id' => $mine->id]))
            ->assertSessionHasNoErrors();
        $message = Message::sole();
        $this->assertSame($mine->id, $message->sms_provider_id);

        $this->actingAs($this->owner)
            ->put(route('sms.update', $message), $this->campaign(['sms_provider_id' => $theirs->id]))
            ->assertSessionHasErrors('sms_provider_id');
        $this->assertSame($mine->id, $message->refresh()->sms_provider_id);
    }

    public function test_an_sms_list_cannot_be_created_with_another_accounts_group_or_tags(): void
    {
        $theirGroup = ContactListGroup::create(['user_id' => $this->other->id, 'name' => 'Clients']);
        $theirTag = Tag::factory()->create(['user_id' => $this->other->id, 'name' => 'vip']);

        $this->actingAs($this->owner)
            ->post(route('sms-lists.store'), ['name' => 'SMS', 'contact_list_group_id' => $theirGroup->id])
            ->assertSessionHasErrors('contact_list_group_id');

        $this->actingAs($this->owner)
            ->post(route('sms-lists.store'), ['name' => 'SMS', 'tags' => [$theirTag->id]])
            ->assertSessionHasErrors('tags.0');

        $this->assertSame(0, ContactList::count());
    }

    public function test_a_team_member_creates_an_sms_list_with_the_accounts_group_and_tags(): void
    {
        ContactListGroup::create(['user_id' => $this->other->id, 'name' => 'Clients']);
        $group = ContactListGroup::create(['user_id' => $this->owner->id, 'name' => 'Clients']);
        Tag::factory()->create(['user_id' => $this->other->id, 'name' => 'vip']);
        $tag = Tag::factory()->create(['user_id' => $this->owner->id, 'name' => 'vip']);

        $this->actingAs($this->member)
            ->post(route('sms-lists.store'), ['name' => 'SMS', 'contact_list_group_id' => $group->id, 'tags' => [$tag->id]])
            ->assertSessionHasNoErrors();

        $list = ContactList::sole();
        $this->assertSame('sms', $list->type);
        $this->assertSame($group->id, $list->contact_list_group_id);
        $this->assertSame([$tag->id], $list->tags()->pluck('tags.id')->all());
    }

    public function test_an_sms_list_cannot_be_updated_with_another_accounts_group_tags_or_parent_list(): void
    {
        $theirGroup = ContactListGroup::create(['user_id' => $this->other->id, 'name' => 'Clients']);
        $theirTag = Tag::factory()->create(['user_id' => $this->other->id, 'name' => 'vip']);
        $theirList = $this->smsList($this->other);
        $list = $this->smsList($this->owner);

        $foreign = [
            'contact_list_group_id' => ['contact_list_group_id' => $theirGroup->id],
            'tags.0' => ['tags' => [$theirTag->id]],
            'parent_list_id' => ['parent_list_id' => $theirList->id],
        ];

        foreach ($foreign as $errorKey => $payload) {
            $this->actingAs($this->owner)
                ->put(route('sms-lists.update', $list), ['name' => 'SMS'] + $payload)
                ->assertSessionHasErrors($errorKey);
        }

        $list->refresh();
        $this->assertNull($list->contact_list_group_id);
        $this->assertNull($list->parent_list_id);
        $this->assertSame(0, $list->tags()->count());
    }

    public function test_an_sms_list_takes_a_parent_list_the_user_can_reach(): void
    {
        $this->smsList($this->other);
        $parent = $this->smsList($this->owner);
        $list = $this->smsList($this->owner);

        $this->actingAs($this->owner)
            ->put(route('sms-lists.update', $list), ['name' => 'SMS', 'parent_list_id' => $parent->id])
            ->assertSessionHasNoErrors();

        $this->assertSame($parent->id, $list->refresh()->parent_list_id);
    }

    public function test_a_team_member_saves_a_shared_sms_list_whose_parent_list_they_cannot_reach(): void
    {
        $this->smsList($this->other);
        $parent = $this->smsList($this->owner);
        $shared = $this->smsList($this->owner);
        $shared->update(['parent_list_id' => $parent->id]);
        $this->member->sharedLists()->attach($shared->id, ['permission' => 'edit', 'granted_by' => $this->owner->id]);

        // The edit form posts the stored parent list back
        $this->actingAs($this->member)
            ->put(route('sms-lists.update', $shared), ['name' => 'SMS 2', 'parent_list_id' => $parent->id])
            ->assertSessionHasNoErrors();

        $shared->refresh();
        $this->assertSame('SMS 2', $shared->name);
        $this->assertSame($parent->id, $shared->parent_list_id);
    }
}

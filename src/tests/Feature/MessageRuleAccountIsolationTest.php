<?php

namespace Tests\Feature;

use App\Models\ContactList;
use App\Models\CrmContact;
use App\Models\Message;
use App\Models\MessageTrackedLink;
use App\Models\Subscriber;
use App\Models\Tag;
use App\Models\Template;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The campaign form in the panel takes ids of lists (tracked link actions), CRM contacts,
 * a template and tags. Each must be a row the signed-in user can use. Both accounts hold
 * the same rows; the other account's are the older ones.
 */
class MessageRuleAccountIsolationTest extends TestCase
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

    private function draft(array $overrides = []): array
    {
        return $overrides + ['subject' => 'Hello', 'type' => 'broadcast', 'status' => 'draft', 'content' => '<p>Hi</p>'];
    }

    private function contactOf(User $accountOwner): CrmContact
    {
        $subscriber = Subscriber::factory()->create(['user_id' => $accountOwner->id, 'email' => 'anna@example.com']);

        return CrmContact::create([
            'subscriber_id' => $subscriber->id,
            'user_id' => $accountOwner->id,
            'owner_id' => $accountOwner->id,
            'status' => 'lead',
        ]);
    }

    private function template(?User $user, bool $public = false): Template
    {
        return Template::create(['user_id' => $user?->id, 'name' => 'Welcome', 'content' => '<p>Hi</p>', 'is_public' => $public]);
    }

    /**
     * @return array<string, array{0: string, 1: callable}>
     */
    private function foreignReferences(): array
    {
        $theirList = ContactList::factory()->create(['user_id' => $this->other->id, 'name' => 'Newsletter']);
        ContactList::factory()->create(['user_id' => $this->owner->id, 'name' => 'Newsletter']);
        $theirContact = $this->contactOf($this->other);
        $this->contactOf($this->owner);
        $theirTemplate = $this->template($this->other);
        $this->template($this->owner);
        $theirTag = Tag::factory()->create(['user_id' => $this->other->id, 'name' => 'vip']);
        Tag::factory()->create(['user_id' => $this->owner->id, 'name' => 'vip']);

        return [
            'tracked_links.0.subscribe_to_list_ids.0' => [
                'tracked_links' => [['url' => 'https://example.com', 'subscribe_to_list_ids' => [$theirList->id]]],
            ],
            'tracked_links.0.unsubscribe_from_list_ids.0' => [
                'tracked_links' => [['url' => 'https://example.com', 'unsubscribe_from_list_ids' => [$theirList->id]]],
            ],
            'crm_contact_ids.0' => ['crm_contact_ids' => [$theirContact->id]],
            'excluded_crm_contact_ids.0' => ['excluded_crm_contact_ids' => [$theirContact->id]],
            'template_id' => ['template_id' => $theirTemplate->id],
            'tag_ids.0' => ['tag_ids' => [$theirTag->id]],
        ];
    }

    public function test_a_campaign_cannot_be_created_with_another_accounts_rows(): void
    {
        foreach ($this->foreignReferences() as $errorKey => $payload) {
            $this->actingAs($this->owner)
                ->post(route('messages.store'), $this->draft($payload))
                ->assertSessionHasErrors($errorKey);
        }

        $this->assertSame(0, Message::count());
        $this->assertSame(0, MessageTrackedLink::count());
    }

    public function test_a_campaign_cannot_be_updated_with_another_accounts_rows(): void
    {
        $message = Message::factory()->create(['user_id' => $this->owner->id, 'status' => 'draft', 'type' => 'broadcast']);

        foreach ($this->foreignReferences() as $errorKey => $payload) {
            $this->actingAs($this->owner)
                ->put(route('messages.update', $message), $this->draft($payload))
                ->assertSessionHasErrors($errorKey);
        }

        $message->refresh();
        $this->assertNull($message->template_id);
        $this->assertSame(0, $message->trackedLinks()->count());
        $this->assertSame(0, $message->crmContacts()->count());
        $this->assertSame(0, $message->excludedCrmContacts()->count());
        $this->assertSame(0, $message->tags()->count());
    }

    public function test_a_campaign_is_saved_with_the_users_own_rows(): void
    {
        $this->foreignReferences();
        $list = ContactList::where('user_id', $this->owner->id)->sole();
        $contact = CrmContact::where('user_id', $this->owner->id)->sole();
        $template = Template::where('user_id', $this->owner->id)->sole();
        $tag = Tag::where('user_id', $this->owner->id)->sole();
        $systemTemplate = $this->template(null, public: true);

        $this->actingAs($this->owner)
            ->post(route('messages.store'), $this->draft([
                'tracked_links' => [[
                    'url' => 'https://example.com',
                    'subscribe_to_list_ids' => [$list->id],
                    'unsubscribe_from_list_ids' => [$list->id],
                ]],
                'crm_contact_ids' => [$contact->id],
                'template_id' => $template->id,
                'tag_ids' => [$tag->id],
            ]))
            ->assertSessionHasNoErrors();

        $message = Message::sole();
        $this->assertSame($template->id, $message->template_id);
        $this->assertSame([$list->id], $message->trackedLinks()->sole()->subscribe_to_list_ids);
        $this->assertSame([$list->id], $message->trackedLinks()->sole()->unsubscribe_from_list_ids);
        $this->assertSame([$contact->id], $message->crmContacts()->pluck('crm_contacts.id')->all());
        $this->assertSame([$tag->id], $message->tags()->pluck('tags.id')->all());

        // A public system template (no owner) stays available
        $this->actingAs($this->owner)
            ->put(route('messages.update', $message), $this->draft(['template_id' => $systemTemplate->id]))
            ->assertSessionHasNoErrors();
        $this->assertSame($systemTemplate->id, $message->refresh()->template_id);
    }

    public function test_a_team_member_uses_a_shared_list_and_the_accounts_crm_contacts(): void
    {
        ContactList::factory()->create(['user_id' => $this->other->id, 'name' => 'Newsletter']);
        $shared = ContactList::factory()->create(['user_id' => $this->owner->id, 'name' => 'Newsletter']);
        $this->member->sharedLists()->attach($shared->id, ['permission' => 'view', 'granted_by' => $this->owner->id]);
        $this->contactOf($this->other);
        $contact = $this->contactOf($this->owner);

        $this->actingAs($this->member)
            ->post(route('messages.store'), $this->draft([
                'tracked_links' => [['url' => 'https://example.com', 'subscribe_to_list_ids' => [$shared->id]]],
                'crm_contact_ids' => [$contact->id],
                'excluded_crm_contact_ids' => [$contact->id],
            ]))
            ->assertSessionHasNoErrors();

        $message = Message::sole();
        $this->assertSame($this->member->id, $message->user_id);
        $this->assertSame([$shared->id], $message->trackedLinks()->sole()->subscribe_to_list_ids);
        $this->assertSame([$contact->id], $message->crmContacts()->pluck('crm_contacts.id')->all());
        $this->assertSame([$contact->id], $message->excludedCrmContacts()->pluck('crm_contacts.id')->all());
    }
}

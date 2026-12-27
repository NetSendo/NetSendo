<?php

namespace Tests\Feature;

use App\Models\DomainConfiguration;
use App\Models\GoogleIntegration;
use App\Models\Mailbox;
use App\Models\Template;
use App\Models\TemplateCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\ActivatesGold;
use Tests\TestCase;

/**
 * Sending setup forms take the id of a mailbox (Deliverability Shield), of a Google
 * integration (Gmail mailbox) and of a template category. Each must be the signed-in
 * user's own row. Both accounts hold the same rows; the other account's are the older ones.
 */
class SendingSetupAccountIsolationTest extends TestCase
{
    use ActivatesGold;
    use RefreshDatabase;

    private User $other;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->other = User::factory()->create();
        $this->owner = User::factory()->create();
        $this->activateGold();
    }

    private function mailbox(User $user, string $fromEmail): Mailbox
    {
        return Mailbox::factory()->create(['user_id' => $user->id, 'name' => 'Main', 'from_email' => $fromEmail]);
    }

    private function googleIntegration(User $user, string $name): GoogleIntegration
    {
        return GoogleIntegration::create([
            'user_id' => $user->id,
            'name' => $name,
            'client_id' => 'client-' . $user->id,
            'client_secret' => 'secret',
            'status' => 'active',
        ]);
    }

    private function gmailMailbox(array $overrides = []): array
    {
        return $overrides + [
            'name' => 'Gmail',
            'provider' => 'gmail',
            'from_name' => 'News',
            'allowed_types' => ['autoresponder'],
        ];
    }

    private function category(User $user): TemplateCategory
    {
        return TemplateCategory::create(['user_id' => $user->id, 'name' => 'Offers', 'slug' => 'offers-' . $user->id]);
    }

    public function test_a_domain_cannot_be_linked_to_another_accounts_mailbox(): void
    {
        $theirs = $this->mailbox($this->other, 'news@their-shop.example');
        $this->mailbox($this->owner, 'news@my-shop.example');

        $this->actingAs($this->owner)
            ->post(route('deliverability.domains.store'), ['domain' => 'my-shop.example', 'mailbox_id' => $theirs->id])
            ->assertSessionHasErrors('mailbox_id');

        $this->assertSame(0, DomainConfiguration::count());
    }

    public function test_a_domain_is_linked_to_the_users_own_mailbox(): void
    {
        $this->mailbox($this->other, 'news@their-shop.example');
        $mine = $this->mailbox($this->owner, 'news@my-shop.example');

        $this->actingAs($this->owner)
            ->post(route('deliverability.domains.store'), ['domain' => 'my-shop.example', 'mailbox_id' => $mine->id])
            ->assertSessionHasNoErrors();

        $this->assertSame($mine->id, DomainConfiguration::sole()->mailbox_id);
    }

    public function test_the_quick_inbox_check_does_not_read_another_accounts_mailbox(): void
    {
        $theirs = $this->mailbox($this->other, 'news@their-shop.example');
        $mine = $this->mailbox($this->owner, 'news@my-shop.example');

        $this->actingAs($this->owner)
            ->postJson(route('deliverability.quick-simulate'), ['subject' => 'Hello', 'content' => '<p>Hi</p>', 'mailbox_id' => $theirs->id])
            ->assertStatus(422)
            ->assertJsonValidationErrors('mailbox_id');

        $this->actingAs($this->owner)
            ->postJson(route('deliverability.quick-simulate'), ['subject' => 'Hello', 'content' => '<p>Hi</p>', 'mailbox_id' => $mine->id])
            ->assertOk()
            ->assertJsonPath('provider', 'smtp');
    }

    public function test_a_gmail_mailbox_cannot_use_another_accounts_google_integration(): void
    {
        $theirs = $this->googleIntegration($this->other, 'their.owner@gmail.example');
        $mine = $this->googleIntegration($this->owner, 'my.owner@gmail.example');

        $this->actingAs($this->owner)
            ->post(route('settings.mailboxes.store'), $this->gmailMailbox(['google_integration_id' => $theirs->id]))
            ->assertSessionHasErrors('google_integration_id');

        $this->assertSame(0, Mailbox::count());
        // The integration's name is an address; it must not come back as the sender
        $this->assertNotSame('their.owner@gmail.example', session()->getOldInput('from_email'));

        $this->actingAs($this->owner)
            ->post(route('settings.mailboxes.store'), $this->gmailMailbox(['google_integration_id' => $mine->id]))
            ->assertSessionHasNoErrors();

        $mailbox = Mailbox::sole();
        $this->assertSame($mine->id, $mailbox->google_integration_id);
        $this->assertSame('my.owner@gmail.example', $mailbox->from_email);

        $this->actingAs($this->owner)
            ->put(route('settings.mailboxes.update', $mailbox), $this->gmailMailbox(['google_integration_id' => $theirs->id]))
            ->assertSessionHasErrors('google_integration_id');

        $mailbox->refresh();
        $this->assertSame($mine->id, $mailbox->google_integration_id);
        $this->assertSame('my.owner@gmail.example', $mailbox->from_email);
    }

    public function test_a_template_cannot_be_put_into_another_accounts_category(): void
    {
        $theirs = $this->category($this->other);
        $mine = $this->category($this->owner);

        $this->actingAs($this->owner)
            ->post(route('templates.store'), ['name' => 'Welcome', 'category_id' => $theirs->id])
            ->assertSessionHasErrors('category_id');
        $this->assertSame(0, Template::count());

        $this->actingAs($this->owner)
            ->post(route('templates.store'), ['name' => 'Welcome', 'category_id' => $mine->id])
            ->assertSessionHasNoErrors();
        $template = Template::sole();
        $this->assertSame($mine->id, $template->category_id);

        $this->actingAs($this->owner)
            ->put(route('templates.update', $template), ['name' => 'Welcome', 'category_id' => $theirs->id])
            ->assertSessionHasErrors('category_id');
        $this->assertSame($mine->id, $template->refresh()->category_id);
    }

    public function test_a_template_is_put_into_a_system_category(): void
    {
        $system = TemplateCategory::create(['user_id' => null, 'name' => 'Newsletter', 'slug' => 'newsletter-system', 'is_system' => true]);

        $this->actingAs($this->owner)
            ->post(route('templates.store'), ['name' => 'Welcome', 'category_id' => $system->id])
            ->assertSessionHasNoErrors();

        $this->assertSame($system->id, Template::sole()->category_id);
    }

    public function test_an_inbox_simulation_cannot_name_another_accounts_message(): void
    {
        $theirs = \App\Models\Message::factory()->create(['user_id' => $this->other->id]);
        $mine = \App\Models\Message::factory()->create(['user_id' => $this->owner->id]);

        // No domain is posted, so nothing is simulated: only the message rule is under test
        $this->actingAs($this->owner)
            ->post(route('deliverability.simulate'), ['subject' => 'Hello', 'content' => 'Text', 'message_id' => $theirs->id])
            ->assertSessionHasErrors(['domain_id', 'message_id']);

        $this->actingAs($this->owner)
            ->post(route('deliverability.simulate'), ['subject' => 'Hello', 'content' => 'Text', 'message_id' => $mine->id])
            ->assertSessionHasErrors('domain_id')
            ->assertSessionDoesntHaveErrors('message_id');
    }
}

<?php

namespace Tests\Feature;

use App\Models\ContactList;
use App\Models\Subscriber;
use App\Models\SubscriptionForm;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * A sign-up form can add the person to further lists ("co-registration"). The panel
 * stored whatever list ids it was sent, and a sign-up then landed on those lists.
 * Both accounts hold the same rows; the other account's are the older ones.
 */
class FormCoregistrationAccountIsolationTest extends TestCase
{
    use RefreshDatabase;

    private User $other;

    private User $owner;

    private ContactList $theirList;

    private ContactList $myList;

    private ContactList $mySecondList;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();

        $this->other = User::factory()->create();
        $this->owner = User::factory()->create();

        $this->theirList = ContactList::factory()->create(['user_id' => $this->other->id, 'name' => 'Newsletter']);
        $this->myList = ContactList::factory()->create(['user_id' => $this->owner->id, 'name' => 'Newsletter']);
        $this->mySecondList = ContactList::factory()->create(['user_id' => $this->owner->id, 'name' => 'Offers']);
    }

    private function formData(array $coregisterLists): array
    {
        return [
            'name' => 'Signup',
            'contact_list_id' => $this->myList->id,
            'status' => 'active',
            'double_optin' => false,
            'honeypot_enabled' => false,
            'fields' => [
                ['id' => 'email', 'type' => 'email', 'label' => 'Email', 'placeholder' => '', 'required' => true],
            ],
            'coregister_lists' => $coregisterLists,
        ];
    }

    private function savedForm(array $coregisterLists): SubscriptionForm
    {
        return SubscriptionForm::create([
            'user_id' => $this->owner->id,
            'slug' => Str::random(12),
            'label_position' => 'above',
            'show_placeholders' => true,
        ] + $this->formData($coregisterLists));
    }

    public function test_a_form_cannot_be_saved_with_another_accounts_list_for_co_registration(): void
    {
        $this->actingAs($this->owner)
            ->post(route('forms.store'), $this->formData([$this->mySecondList->id, $this->theirList->id]))
            ->assertSessionHasErrors('coregister_lists.1');

        $this->assertSame(0, SubscriptionForm::count());

        $form = $this->savedForm([]);

        $this->actingAs($this->owner)
            ->put(route('forms.update', $form), $this->formData([$this->theirList->id]))
            ->assertSessionHasErrors('coregister_lists.0');

        $this->assertSame([], $form->fresh()->coregister_lists);
    }

    public function test_a_form_is_saved_with_the_users_own_lists_for_co_registration(): void
    {
        $this->actingAs($this->owner)
            ->post(route('forms.store'), $this->formData([$this->mySecondList->id]))
            ->assertSessionHasNoErrors();

        $this->assertEquals([$this->mySecondList->id], SubscriptionForm::sole()->coregister_lists);
    }

    public function test_a_sign_up_never_lands_on_another_accounts_list(): void
    {
        // A form saved with the other account's list before the panel checked it
        $form = $this->savedForm([$this->theirList->id, $this->mySecondList->id]);

        $this->postJson('/subscribe/' . $form->slug, ['email' => 'jan@example.com'])
            ->assertSuccessful();

        $subscriber = Subscriber::sole();

        $this->assertSame($this->owner->id, $subscriber->user_id);
        $this->assertEqualsCanonicalizing(
            [$this->myList->id, $this->mySecondList->id],
            $subscriber->contactLists()->pluck('contact_lists.id')->all()
        );
        $this->assertSame(0, $this->theirList->subscribers()->count());
    }

    public function test_a_sign_up_is_not_sent_to_another_accounts_external_page(): void
    {
        $page = fn (User $user, string $url) => \App\Models\ExternalPage::create([
            'user_id' => $user->id,
            'name' => 'Thank you',
            'url' => $url,
            'is_redirect' => true,
        ]);

        $theirs = $page($this->other, 'https://their-shop.example/private-thanks');
        $mine = $page($this->owner, 'https://my-shop.example/thanks');

        $form = $this->savedForm([]);
        $form->update(['use_list_redirect' => true]);

        // Stored as sent: the list form does not check whose page it is
        $this->myList->update(['settings' => ['pages' => ['success' => ['type' => 'external', 'external_page_id' => $theirs->id]]]]);

        $this->postJson('/subscribe/' . $form->slug, ['email' => 'jan@example.com'])
            ->assertSuccessful()
            ->assertJsonMissing(['redirect' => $theirs->url]);

        $this->myList->update(['settings' => ['pages' => ['success' => ['type' => 'external', 'external_page_id' => $mine->id]]]]);

        $this->postJson('/subscribe/' . $form->slug, ['email' => 'anna@example.com'])
            ->assertSuccessful()
            ->assertJson(['redirect' => $mine->url]);
    }
}

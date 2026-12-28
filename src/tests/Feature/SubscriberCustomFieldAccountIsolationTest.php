<?php

namespace Tests\Feature;

use App\Events\SubscriberSignedUp;
use App\Models\ContactList;
use App\Models\CustomField;
use App\Models\Subscriber;
use App\Models\SubscriberFieldValue;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * The subscriber form sends the values of custom fields keyed by the field's id. Any
 * id was stored, so a subscriber could carry a value of another account's field and
 * show that field's name. Both accounts hold a field of the same name; the other
 * account's is the older one.
 */
class SubscriberCustomFieldAccountIsolationTest extends TestCase
{
    use RefreshDatabase;

    private User $other;

    private User $owner;

    private CustomField $theirField;

    private CustomField $myField;

    private ContactList $myList;

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake([SubscriberSignedUp::class]);

        $this->other = User::factory()->create();
        $this->owner = User::factory()->create();

        $field = fn (User $user) => CustomField::create([
            'user_id' => $user->id,
            'name' => 'city',
            'label' => 'City',
            'type' => 'text',
            'scope' => 'global',
        ]);

        $this->theirField = $field($this->other);
        $this->myField = $field($this->owner);

        $this->myList = ContactList::factory()->create(['user_id' => $this->owner->id, 'name' => 'Newsletter']);
    }

    private function formData(): array
    {
        return [
            'email' => 'jan@example.com',
            'first_name' => 'Jan',
            'last_name' => 'Kowalski',
            'phone' => null,
            'gender' => null,
            'language' => null,
            'timezone' => null,
            'status' => 'active',
            'contact_list_ids' => [$this->myList->id],
            'custom_fields' => [
                $this->theirField->id => 'Krakow',
                $this->myField->id => 'Gdansk',
            ],
        ];
    }

    public function test_a_new_subscriber_keeps_only_values_of_the_users_own_fields(): void
    {
        $this->actingAs($this->owner)
            ->post(route('subscribers.store'), $this->formData())
            ->assertSessionHasNoErrors();

        $this->assertSame(
            [$this->myField->id => 'Gdansk'],
            SubscriberFieldValue::where('subscriber_id', Subscriber::sole()->id)->pluck('value', 'custom_field_id')->all()
        );
    }

    public function test_an_edited_subscriber_keeps_only_values_of_the_users_own_fields(): void
    {
        $subscriber = Subscriber::create([
            'user_id' => $this->owner->id,
            'email' => 'jan@example.com',
            'status' => 'active',
            'is_active_global' => true,
        ]);
        $subscriber->contactLists()->attach($this->myList->id, ['status' => 'active', 'subscribed_at' => now()]);

        $this->actingAs($this->owner)
            ->put(route('subscribers.update', $subscriber), $this->formData())
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $this->assertSame(
            [$this->myField->id => 'Gdansk'],
            SubscriberFieldValue::where('subscriber_id', $subscriber->id)->pluck('value', 'custom_field_id')->all()
        );
    }
}

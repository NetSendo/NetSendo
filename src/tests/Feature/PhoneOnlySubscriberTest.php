<?php

namespace Tests\Feature;

use App\Events\SubscriberSignedUp;
use App\Models\ContactList;
use App\Models\Subscriber;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * A contact of an SMS list needs a phone number, not an e-mail address. The
 * panel has always offered that (the e-mail field is optional when only SMS
 * lists are ticked), but the contacts table refused a row without an e-mail,
 * so saving such a contact ended in a server error.
 */
class PhoneOnlySubscriberTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private ContactList $smsList;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();

        $this->user = User::factory()->create();
        $this->smsList = ContactList::factory()->sms()->create(['user_id' => $this->user->id]);
    }

    private function addByPhone(string $phone, array $extra = [], ?User $as = null, ?ContactList $list = null)
    {
        return $this->actingAs($as ?? $this->user)->post(route('subscribers.store'), $extra + [
            'phone' => $phone,
            'first_name' => 'Anna',
            'contact_list_ids' => [($list ?? $this->smsList)->id],
            'status' => 'active',
        ]);
    }

    private function phoneOnlyContact(string $phone, ?User $owner = null, ?ContactList $list = null): Subscriber
    {
        $subscriber = Subscriber::factory()->create([
            'user_id' => ($owner ?? $this->user)->id,
            'email' => null,
            'phone' => $phone,
        ]);
        $subscriber->contactLists()->attach(($list ?? $this->smsList)->id, [
            'status' => 'active',
            'subscribed_at' => now(),
        ]);

        return $subscriber;
    }

    public function test_a_contact_with_only_a_phone_number_is_saved_to_an_sms_list(): void
    {
        $this->addByPhone('+48 600100200')
            ->assertRedirect(route('subscribers.index'))
            ->assertSessionHasNoErrors();

        $subscriber = Subscriber::where('user_id', $this->user->id)->sole();
        $this->assertNull($subscriber->email);
        $this->assertSame('+48 600100200', $subscriber->phone);
        $this->assertSame('Anna', $subscriber->first_name);
        $this->assertSame(
            ['active'],
            $subscriber->contactLists()->where('contact_lists.id', $this->smsList->id)->get()->pluck('pivot.status')->all()
        );
    }

    public function test_two_different_phone_numbers_make_two_contacts(): void
    {
        $this->addByPhone('+48 600100200')->assertSessionHasNoErrors();
        $this->addByPhone('+48 600100300')->assertSessionHasNoErrors();

        $this->assertSame(
            ['+48 600100200', '+48 600100300'],
            Subscriber::where('user_id', $this->user->id)->orderBy('phone')->pluck('phone')->all()
        );
    }

    public function test_the_same_phone_number_again_does_not_make_a_second_contact(): void
    {
        $this->addByPhone('+48 600100200')->assertSessionHasNoErrors();
        $this->addByPhone('+48 600100200', ['first_name' => 'Anna Maria'])->assertSessionHasNoErrors();

        $subscriber = Subscriber::where('user_id', $this->user->id)->sole();
        $this->assertSame('Anna Maria', $subscriber->first_name);
    }

    public function test_the_sign_up_event_carries_the_contact_that_was_just_saved(): void
    {
        $earlier = $this->phoneOnlyContact('+48 600100100');
        Event::fake([SubscriberSignedUp::class]);

        $this->addByPhone('+48 600100200')->assertSessionHasNoErrors();

        $saved = Subscriber::where('phone', '+48 600100200')->sole();
        $this->assertNotSame($earlier->id, $saved->id);
        Event::assertDispatchedTimes(SubscriberSignedUp::class, 1);
        Event::assertDispatched(
            SubscriberSignedUp::class,
            fn (SubscriberSignedUp $event) => $event->subscriber->id === $saved->id
                && $event->list->id === $this->smsList->id
        );
    }

    public function test_another_accounts_contact_with_the_same_number_is_left_alone(): void
    {
        $other = User::factory()->create();
        $othersList = ContactList::factory()->sms()->create(['user_id' => $other->id]);
        // Older row, so an unscoped lookup by phone would find it first
        $theirs = $this->phoneOnlyContact('+48 600100200', $other, $othersList);
        Event::fake([SubscriberSignedUp::class]);

        $this->addByPhone('+48 600100200')->assertSessionHasNoErrors();

        $mine = Subscriber::where('user_id', $this->user->id)->sole();
        $this->assertNotSame($theirs->id, $mine->id);
        Event::assertDispatchedTimes(SubscriberSignedUp::class, 1);
        Event::assertDispatched(
            SubscriberSignedUp::class,
            fn (SubscriberSignedUp $event) => $event->subscriber->id === $mine->id
        );
        $this->assertSame([$othersList->id], $theirs->contactLists()->pluck('contact_lists.id')->all());
    }

    public function test_saving_a_phone_only_contact_runs_the_sign_up_listeners(): void
    {
        // Nothing faked: the listeners behind SubscriberSignedUp (autoresponder
        // queue, webhooks, funnels, the owner's notification, automations) all
        // get a contact that has no e-mail address
        $this->withoutExceptionHandling();

        $this->addByPhone('+48 600100200')->assertRedirect(route('subscribers.index'));

        $this->assertSame(1, Subscriber::where('user_id', $this->user->id)->whereNull('email')->count());
    }

    public function test_an_sms_list_still_needs_a_phone_number(): void
    {
        $this->actingAs($this->user)->post(route('subscribers.store'), [
            'first_name' => 'Anna',
            'contact_list_ids' => [$this->smsList->id],
            'status' => 'active',
        ])->assertSessionHasErrors('phone');

        $this->assertSame(0, Subscriber::count());
    }

    public function test_an_e_mail_list_still_needs_an_e_mail_address(): void
    {
        $emailList = ContactList::factory()->create(['user_id' => $this->user->id]);

        $this->addByPhone('+48 600100200', [], null, $emailList)->assertSessionHasErrors('email');

        $this->assertSame(0, Subscriber::count());
    }

    public function test_the_contact_pages_open_for_a_contact_without_an_e_mail(): void
    {
        $this->withoutExceptionHandling();
        $subscriber = $this->phoneOnlyContact('+48 600100200');

        $this->actingAs($this->user)->get(route('subscribers.index'))->assertOk();
        $this->actingAs($this->user)->get(route('subscribers.index', ['search' => '600100']))->assertOk();
        $this->actingAs($this->user)->get(route('subscribers.edit', $subscriber))->assertOk();
        $this->actingAs($this->user)->get(route('subscribers.show', $subscriber))->assertOk();
    }

    public function test_a_phone_only_contact_is_edited_without_an_e_mail(): void
    {
        $subscriber = $this->phoneOnlyContact('+48 600100200');

        $this->actingAs($this->user)->put(route('subscribers.update', $subscriber), [
            'email' => null,
            'first_name' => 'Anna',
            'last_name' => 'Nowak',
            'phone' => '+48 600100999',
            'gender' => null,
            'contact_list_ids' => [$this->smsList->id],
            'status' => 'active',
        ])->assertSessionHasNoErrors();

        $subscriber->refresh();
        $this->assertNull($subscriber->email);
        $this->assertSame('Nowak', $subscriber->last_name);
        $this->assertSame('+48 600100999', $subscriber->phone);
    }

    public function test_editing_cannot_leave_a_contact_with_neither_e_mail_nor_phone(): void
    {
        $subscriber = $this->phoneOnlyContact('+48 600100200');

        $this->actingAs($this->user)->put(route('subscribers.update', $subscriber), [
            'email' => null,
            'first_name' => 'Anna',
            'last_name' => null,
            'phone' => null,
            'gender' => null,
            'contact_list_ids' => [$this->smsList->id],
            'status' => 'active',
        ])->assertSessionHasErrors('phone');

        $this->assertSame('+48 600100200', $subscriber->refresh()->phone);
    }

    public function test_editing_still_needs_an_e_mail_for_an_e_mail_list(): void
    {
        $subscriber = $this->phoneOnlyContact('+48 600100200');
        $emailList = ContactList::factory()->create(['user_id' => $this->user->id]);

        $this->actingAs($this->user)->put(route('subscribers.update', $subscriber), [
            'email' => null,
            'first_name' => 'Anna',
            'last_name' => null,
            'phone' => '+48 600100200',
            'gender' => null,
            'contact_list_ids' => [$this->smsList->id, $emailList->id],
            'status' => 'active',
        ])->assertSessionHasErrors('email');

        $this->assertSame([$this->smsList->id], $subscriber->contactLists()->pluck('contact_lists.id')->all());
    }

    public function test_the_e_mail_cannot_be_removed_while_an_e_mail_list_remembers_the_contact(): void
    {
        // The edit form shows active memberships only. An unsubscribed one is
        // kept, and its history belongs to the address
        $emailList = ContactList::factory()->create(['user_id' => $this->user->id]);
        $subscriber = Subscriber::factory()->create([
            'user_id' => $this->user->id,
            'email' => 'anna@example.com',
            'phone' => '+48 600100200',
        ]);
        $subscriber->contactLists()->attach($this->smsList->id, ['status' => 'active', 'subscribed_at' => now()]);
        $subscriber->contactLists()->attach($emailList->id, [
            'status' => 'unsubscribed',
            'subscribed_at' => now()->subMonth(),
            'unsubscribed_at' => now()->subDay(),
        ]);

        $this->actingAs($this->user)->put(route('subscribers.update', $subscriber), [
            'email' => null,
            'first_name' => 'Anna',
            'last_name' => null,
            'phone' => '+48 600100200',
            'gender' => null,
            'contact_list_ids' => [$this->smsList->id],
            'status' => 'active',
        ])->assertSessionHasErrors('email');

        $this->assertSame('anna@example.com', $subscriber->refresh()->email);
    }

    public function test_the_edit_form_is_told_when_the_e_mail_must_stay(): void
    {
        // The form sees the ticked lists only, so the page says when a list
        // that is not ticked (an unsubscribed membership) still needs the address
        $emailList = ContactList::factory()->create(['user_id' => $this->user->id]);
        $remembered = Subscriber::factory()->create(['user_id' => $this->user->id, 'phone' => '+48 600100201']);
        $remembered->contactLists()->attach($this->smsList->id, ['status' => 'active', 'subscribed_at' => now()]);
        $remembered->contactLists()->attach($emailList->id, ['status' => 'unsubscribed', 'subscribed_at' => now()]);
        $smsOnly = $this->phoneOnlyContact('+48 600100200');

        $this->actingAs($this->user)->get(route('subscribers.edit', $remembered))
            ->assertInertia(fn ($page) => $page->where('subscriber.email_required', true));
        $this->actingAs($this->user)->get(route('subscribers.edit', $smsOnly))
            ->assertInertia(fn ($page) => $page->where('subscriber.email_required', false));
    }

    public function test_the_e_mail_can_be_removed_from_a_contact_that_is_on_sms_lists_only(): void
    {
        $subscriber = Subscriber::factory()->create([
            'user_id' => $this->user->id,
            'email' => 'anna@example.com',
            'phone' => '+48 600100200',
        ]);
        $subscriber->contactLists()->attach($this->smsList->id, ['status' => 'active', 'subscribed_at' => now()]);

        $this->actingAs($this->user)->put(route('subscribers.update', $subscriber), [
            'email' => null,
            'first_name' => 'Anna',
            'last_name' => null,
            'phone' => '+48 600100200',
            'gender' => null,
            'contact_list_ids' => [$this->smsList->id],
            'status' => 'active',
        ])->assertSessionHasNoErrors();

        $this->assertNull($subscriber->refresh()->email);
    }

    public function test_a_phone_only_contact_is_deleted(): void
    {
        $this->withoutExceptionHandling();
        $subscriber = $this->phoneOnlyContact('+48 600100200');

        $this->actingAs($this->user)->delete(route('subscribers.destroy', $subscriber))->assertRedirect();

        $this->assertSoftDeleted('subscribers', ['id' => $subscriber->id]);
    }
}

<?php

namespace Tests\Feature;

use App\Events\SubscriberSignedUp;
use App\Models\ApiKey;
use App\Models\ContactList;
use App\Models\CrmContact;
use App\Models\Funnel;
use App\Models\FunnelSubscriber;
use App\Models\Message;
use App\Models\MessageQueueEntry;
use App\Models\Subscriber;
use App\Models\SuppressionList;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A person deleted from the contacts keeps their row, and with it the address: the unique key
 * covers deleted rows too. Adding them to the CRM did not see that row and answered 500. A shop
 * order did, but put them back on every list they had been active on, with the messages planned
 * before the deletion.
 *
 * Both accounts here hold the same deleted person; the other account's row is the older one.
 */
class DeletedPersonReturnTest extends TestCase
{
    use RefreshDatabase;

    private const EMAIL = 'anna@example.com';

    private User $other;

    private Subscriber $theirs;

    private User $owner;

    private Subscriber $mine;

    private ContactList $newsletter;

    private ContactList $left;

    protected function setUp(): void
    {
        parent::setUp();

        $this->other = User::factory()->create();
        [$this->theirs] = $this->deletedPersonOf($this->other);

        $this->owner = User::factory()->create();
        [$this->mine, $this->newsletter, $this->left] = $this->deletedPersonOf($this->owner);
    }

    /**
     * A deleted person with mail still ahead of them.
     *
     * @return array{0: Subscriber, 1: ContactList, 2: ContactList} the person, the list they were on, the list they left
     */
    private function deletedPersonOf(User $user): array
    {
        $person = Subscriber::factory()->create([
            'user_id' => $user->id,
            'email' => self::EMAIL,
            'first_name' => 'Ania',
        ]);

        [$newsletter, $left] = ContactList::factory()->count(2)->create(['user_id' => $user->id])->all();
        $person->contactLists()->attach($newsletter, ['status' => 'active']);
        $person->contactLists()->attach($left, ['status' => 'unsubscribed', 'unsubscribed_at' => now()->subYear()]);

        $this->planMessageFor($person);

        foreach ([FunnelSubscriber::STATUS_WAITING, FunnelSubscriber::STATUS_COMPLETED] as $status) {
            FunnelSubscriber::create([
                'funnel_id' => Funnel::factory()->create(['user_id' => $user->id])->id,
                'subscriber_id' => $person->id,
                'status' => $status,
                'next_action_at' => $status === FunnelSubscriber::STATUS_WAITING ? now()->addWeek() : null,
                'entered_at' => now(),
            ]);
        }

        $person->delete();

        return [$person, $newsletter, $left];
    }

    private function planMessageFor(Subscriber $person): MessageQueueEntry
    {
        return MessageQueueEntry::create([
            'message_id' => Message::factory()->create(['user_id' => $person->user_id])->id,
            'subscriber_id' => $person->id,
            'status' => MessageQueueEntry::STATUS_PLANNED,
            'planned_at' => now(),
        ]);
    }

    /** The person's status on each of their lists, by the list's id. */
    private function memberships(Subscriber $person): array
    {
        return $person->contactLists()->get()->pluck('pivot.status', 'id')->all();
    }

    private function funnelStatuses(Subscriber $person): array
    {
        return FunnelSubscriber::where('subscriber_id', $person->id)->orderBy('id')->pluck('status')->all();
    }

    private function assertBackWithoutOldMail(): void
    {
        $this->assertSame($this->mine->id, Subscriber::sole()->id);
        $this->assertSame(0, MessageQueueEntry::where('subscriber_id', $this->mine->id)->count(), 'Messages from before the deletion are still planned');
        $this->assertSame(
            [FunnelSubscriber::STATUS_EXITED, FunnelSubscriber::STATUS_COMPLETED],
            $this->funnelStatuses($this->mine)
        );
    }

    private function assertOtherAccountUntouched(): void
    {
        $this->assertTrue($this->theirs->fresh()->trashed());
        $this->assertEqualsCanonicalizing(['active', 'unsubscribed'], $this->memberships($this->theirs));
        $this->assertSame(1, MessageQueueEntry::where('subscriber_id', $this->theirs->id)->count());
        $this->assertSame(
            [FunnelSubscriber::STATUS_WAITING, FunnelSubscriber::STATUS_COMPLETED],
            $this->funnelStatuses($this->theirs)
        );
    }

    // ==================== CRM ====================

    private function addToCrm(array $data, ?User $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->owner)
            ->post(route('crm.contacts.store'), $data + ['status' => 'lead'])
            ->assertRedirect();
    }

    public function test_a_deleted_person_is_added_to_the_crm_without_their_old_mail(): void
    {
        $response = $this->addToCrm(['email' => self::EMAIL, 'first_name' => 'Anna', 'phone' => '+48600100200']);

        $contact = CrmContact::sole();
        $response->assertSessionHasNoErrors()->assertRedirect(route('crm.contacts.show', $contact));
        $this->assertSame($this->mine->id, $contact->subscriber_id);
        $this->assertSame($this->owner->id, $contact->user_id);

        $this->assertBackWithoutOldMail();
        $this->assertSame([$this->left->id => 'unsubscribed'], $this->memberships($this->mine));
        $this->assertSame('Anna', $contact->subscriber->first_name);
        $this->assertSame('+48600100200', $contact->subscriber->phone);

        $this->assertOtherAccountUntouched();
    }

    public function test_a_team_member_adds_the_accounts_deleted_person(): void
    {
        $member = User::factory()->create(['admin_user_id' => $this->owner->id]);

        $this->addToCrm(['email' => self::EMAIL], $member)->assertSessionHasNoErrors();

        $contact = CrmContact::sole();
        $this->assertSame($this->mine->id, $contact->subscriber_id);
        $this->assertSame($this->owner->id, $contact->user_id);
        $this->assertBackWithoutOldMail();
        $this->assertOtherAccountUntouched();
    }

    public function test_a_person_deleted_together_with_their_crm_contact_comes_back_with_it(): void
    {
        $deleted = CrmContact::createFromSubscriber($this->mine);
        $deleted->delete();

        $this->addToCrm(['email' => self::EMAIL, 'status' => 'client'])->assertSessionHasNoErrors();

        $contact = CrmContact::sole();
        $this->assertSame($deleted->id, $contact->id);
        $this->assertSame('client', $contact->status);
        $this->assertBackWithoutOldMail();
    }

    public function test_a_person_deleted_while_the_crm_form_was_open_comes_back(): void
    {
        $this->addToCrm(['subscriber_id' => $this->mine->id])->assertSessionHasNoErrors();

        $this->assertSame($this->mine->id, CrmContact::sole()->subscriber_id);
        $this->assertBackWithoutOldMail();
        $this->assertOtherAccountUntouched();
    }

    public function test_a_person_who_was_not_deleted_keeps_their_mail_when_added_to_the_crm(): void
    {
        $this->mine->restore();

        $this->addToCrm(['email' => self::EMAIL])->assertSessionHasNoErrors();

        $this->assertSame($this->mine->id, CrmContact::sole()->subscriber_id);
        $this->assertEquals(
            [$this->newsletter->id => 'active', $this->left->id => 'unsubscribed'],
            $this->memberships($this->mine)
        );
        $this->assertSame(1, MessageQueueEntry::where('subscriber_id', $this->mine->id)->count());
        $this->assertSame(
            [FunnelSubscriber::STATUS_WAITING, FunnelSubscriber::STATUS_COMPLETED],
            $this->funnelStatuses($this->mine)
        );
    }

    #[DataProvider('statusesWithoutMail')]
    public function test_adding_to_the_crm_does_not_make_a_person_reachable_again(string $status, bool $isActive): void
    {
        $this->mine->forceFill(['status' => $status, 'is_active_global' => $isActive])->save();
        SuppressionList::suppress($this->owner->id, self::EMAIL, 'complaint');

        $this->addToCrm(['email' => self::EMAIL])->assertSessionHasNoErrors();

        $person = Subscriber::sole();
        $this->assertSame($status, $person->status);
        $this->assertSame($isActive, $person->is_active_global);
        $this->assertTrue(SuppressionList::isSuppressed($this->owner->id, self::EMAIL));
    }

    public static function statusesWithoutMail(): array
    {
        return [
            'unsubscribed' => [Subscriber::STATUS_UNSUBSCRIBED, true],
            'bounced' => [Subscriber::STATUS_BOUNCED, true],
            'inactive' => [Subscriber::STATUS_ACTIVE, false],
        ];
    }

    // ==================== Shops ====================

    public static function shops(): array
    {
        return ['WooCommerce' => ['woocommerce'], 'Shopify' => ['shopify']];
    }

    /** An order of the deleted person, as the shop reports it with the account's API key. */
    private function order(string $shop, ContactList $list): TestResponse
    {
        ['key' => $key] = ApiKey::generate($this->owner->id, 'Shop', ['subscribers:write']);

        [$payload, $headers] = match ($shop) {
            'woocommerce' => [[
                'event' => 'order_completed',
                'email' => self::EMAIL,
                'first_name' => 'Anna',
                'list_id' => $list->id,
                'order_id' => 4711,
                'order_total' => '199.00',
            ], []],
            'shopify' => [[
                'id' => 4711,
                'email' => self::EMAIL,
                'total_price' => '199.00',
                'currency' => 'PLN',
                'billing_address' => ['first_name' => 'Anna'],
                'netsendo_list_id' => $list->id,
            ], ['X-Shopify-Topic' => 'orders/paid']],
        };

        return $this->postJson("/webhooks/{$shop}", $payload, $headers + ['Authorization' => "Bearer {$key}"]);
    }

    #[DataProvider('shops')]
    public function test_a_deleted_buyer_comes_back_only_to_the_list_of_the_order(string $shop): void
    {
        Event::fake([SubscriberSignedUp::class]);
        $buyers = ContactList::factory()->create(['user_id' => $this->owner->id]);

        $this->order($shop, $buyers)
            ->assertOk()
            ->assertJson(['success' => true, 'subscriber_id' => $this->mine->id]);

        $this->assertBackWithoutOldMail();
        $this->assertEquals(
            [$buyers->id => 'active', $this->left->id => 'unsubscribed'],
            $this->memberships($this->mine)
        );
        $this->assertSame('Anna', $this->mine->fresh()->first_name);
        Event::assertDispatchedTimes(SubscriberSignedUp::class, 1);

        $this->assertOtherAccountUntouched();
    }

    #[DataProvider('shops')]
    public function test_a_deleted_buyer_who_was_on_the_list_of_the_order_joins_it_anew(string $shop): void
    {
        Event::fake([SubscriberSignedUp::class]);

        $this->order($shop, $this->newsletter)->assertOk();

        $this->assertBackWithoutOldMail();
        $membership = $this->mine->contactLists()->findOrFail($this->newsletter->id)->pivot;
        $this->assertSame('active', $membership->status);
        $this->assertSame($shop, $membership->source);

        // The list's sequence starts from the beginning, as for a new buyer
        Event::assertDispatched(
            SubscriberSignedUp::class,
            fn (SubscriberSignedUp $event) => $event->subscriber->is($this->mine) && $event->list->is($this->newsletter)
        );
    }

    #[DataProvider('shops')]
    public function test_the_next_order_keeps_what_the_first_one_started(string $shop): void
    {
        [$buyers, $joinedSince] = ContactList::factory()->count(2)->create(['user_id' => $this->owner->id])->all();

        $this->order($shop, $buyers)->assertOk();
        $this->mine->contactLists()->attach($joinedSince, ['status' => 'active']);
        $planned = $this->planMessageFor($this->mine);

        $this->order($shop, $buyers)->assertOk();

        $this->assertModelExists($planned);
        $this->assertEquals(
            [$buyers->id => 'active', $joinedSince->id => 'active', $this->left->id => 'unsubscribed'],
            $this->memberships($this->mine)
        );
    }

    // ==================== Both at the same moment ====================

    /** Shopify reports an order as created and as paid at once: both can find the person deleted. */
    public function test_a_person_brought_back_in_the_meantime_keeps_what_they_have_joined_since(): void
    {
        $first = Subscriber::withTrashed()->findOrFail($this->mine->id);
        $second = Subscriber::withTrashed()->findOrFail($this->mine->id);
        $buyers = ContactList::factory()->create(['user_id' => $this->owner->id]);

        $first->restoreWithoutOldMail();
        $first->contactLists()->attach($buyers, ['status' => 'active']);
        $planned = $this->planMessageFor($first);

        $second->restoreWithoutOldMail();

        $this->assertFalse($second->trashed());
        $this->assertSame('active', $this->memberships($this->mine)[$buyers->id]);
        $this->assertModelExists($planned);
    }
}

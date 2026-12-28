<?php

namespace Tests\Feature\Sales;

use App\Models\EmailClick;
use App\Models\Message;
use App\Models\RevenueEvent;
use App\Models\Subscriber;
use App\Models\User;
use App\Services\Brain\RevenueEventService;
use App\Services\Sales\BuyerMatcher;
use App\Services\Sales\SaleAttribution;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class BuyerMatchingTest extends TestCase
{
    use RefreshDatabase;

    public function test_own_contact_wins_over_a_teammates(): void
    {
        [$owner, $first, $second] = $this->team();
        // The account owner's contact gets the highest id, so taking the lowest one would not find it
        $ofSecond = $this->contact($second, 'anna@example.com');
        $ofFirst = $this->contact($first, 'anna@example.com');
        $ofOwner = $this->contact($owner, 'anna@example.com');

        $this->assertSame($ofSecond->id, $this->match($second, 'anna@example.com'));
        $this->assertSame($ofOwner->id, $this->match($owner, 'anna@example.com'));

        // Without a contact of their own: the account owner's first, then by user id
        $ofSecond->delete();
        $this->assertSame($ofOwner->id, $this->match($second, 'anna@example.com'));
        $ofOwner->delete();
        $this->assertSame($ofFirst->id, $this->match($second, 'anna@example.com'));
    }

    public function test_teammates_contact_is_found(): void
    {
        [$owner, $first] = $this->team();
        $contact = $this->contact($first, 'anna@example.com');

        $this->assertSame($contact->id, $this->match($owner, 'anna@example.com'));
    }

    public function test_another_accounts_contact_is_never_matched(): void
    {
        [$owner] = $this->team();
        $this->contact(User::factory()->create(), 'anna@example.com');

        $this->assertNull($this->match($owner, 'anna@example.com'));
    }

    public function test_letter_case_does_not_matter(): void
    {
        [$owner] = $this->team();
        $contact = $this->contact($owner, 'Anna@Example.com');
        // A case-sensitive database allows the pair, so the choice between them must be stable
        if (DB::getDriverName() === 'sqlite') {
            $this->contact($owner, 'ANNA@example.com');
        }

        $this->assertSame($contact->id, $this->match($owner, 'anna@example.com'));
        $this->assertSame($contact->id, $this->match($owner, 'aNNa@EXAMPLE.com'));
    }

    public function test_empty_address_matches_nobody(): void
    {
        [$owner] = $this->team();
        $this->contact($owner, '');

        $this->assertNull($this->match($owner, null));
        $this->assertNull($this->match($owner, ''));
        $this->assertNull($this->match($owner, '   '));
    }

    public function test_only_contacts_of_the_account_belong_to_it(): void
    {
        [$owner, $first] = $this->team();
        $contact = $this->contact($first, 'anna@example.com');
        $foreign = $this->contact(User::factory()->create(), 'ola@example.com');
        $matcher = app(BuyerMatcher::class);

        $this->assertTrue($matcher->belongsToAccount($owner->id, $contact->id));
        $this->assertFalse($matcher->belongsToAccount($owner->id, $foreign->id));
        $this->assertFalse($matcher->belongsToAccount($owner->id, null));

        $contact->delete();
        $this->assertFalse($matcher->belongsToAccount($owner->id, $contact->id));
    }

    public function test_click_on_a_teammates_message_attributes_the_sale(): void
    {
        [$owner, $first] = $this->team();
        $contact = $this->contact($owner, 'anna@example.com');
        $message = $this->click($first, $contact);
        $sale = $this->entry($owner, ['customer_email' => 'anna@example.com']);

        $this->assertSame(RevenueEvent::KIND_SALE, $sale->kind);
        $this->assertTrue(app(RevenueEventService::class)->attribute($sale));

        $sale->refresh();
        $this->assertSame($contact->id, $sale->subscriber_id);
        $this->assertSame(RevenueEvent::ATTRIBUTION_LAST_CLICK, $sale->attribution_type);
        $this->assertSame($message->id, $sale->attributed_message_id);
    }

    public function test_click_on_another_accounts_message_is_ignored(): void
    {
        [$owner] = $this->team();
        $contact = $this->contact($owner, 'anna@example.com');
        $this->click(User::factory()->create(), $contact);
        $sale = $this->entry($owner, ['subscriber_id' => $contact->id]);

        $this->assertFalse(app(SaleAttribution::class)->attribute($sale));

        $sale->refresh();
        $this->assertSame(RevenueEvent::ATTRIBUTION_NONE, $sale->attribution_type);
        $this->assertNull($sale->attributed_message_id);
    }

    public function test_only_sales_are_attributed(): void
    {
        [$owner, $first] = $this->team();
        $sale = $this->entry($owner);
        $refund = $this->entry($owner, ['kind' => RevenueEvent::KIND_REFUND, 'amount' => -1000]);
        $declared = $this->entry($owner, ['kind' => RevenueEvent::KIND_DECLARED]);
        $teammates = $this->entry($first);

        // For one user: that user's sales only, not the rest of the account
        app(RevenueEventService::class)->attributePending($owner);
        $this->assertSame(RevenueEvent::ATTRIBUTION_NONE, $sale->refresh()->attribution_type);
        $this->assertNull($teammates->refresh()->attribution_type);

        app(SaleAttribution::class)->attributePending();
        $this->assertSame(RevenueEvent::ATTRIBUTION_NONE, $teammates->refresh()->attribution_type);
        $this->assertNull($refund->refresh()->attribution_type);
        $this->assertNull($declared->refresh()->attribution_type);
    }

    /**
     * @return array{User, User, User} owner and two team members
     */
    private function team(): array
    {
        $owner = User::factory()->create();

        return [
            $owner,
            User::factory()->create(['admin_user_id' => $owner->id]),
            User::factory()->create(['admin_user_id' => $owner->id]),
        ];
    }

    private function contact(User $user, string $email): Subscriber
    {
        return Subscriber::factory()->create(['user_id' => $user->id, 'email' => $email]);
    }

    private function match(User $user, ?string $email): ?int
    {
        return app(BuyerMatcher::class)->match($user->id, $email);
    }

    /** A click two days ago on a message of the given user. */
    private function click(User $sender, Subscriber $contact): Message
    {
        $message = Message::factory()->create(['user_id' => $sender->id]);
        EmailClick::create([
            'message_id' => $message->id,
            'subscriber_id' => $contact->id,
            'url' => 'https://example.com/offer',
            'clicked_at' => now()->subDays(2),
        ]);

        return $message;
    }

    private function entry(User $user, array $attributes = []): RevenueEvent
    {
        static $number = 0;

        return RevenueEvent::create($attributes + [
            'user_id' => $user->id,
            'source' => RevenueEvent::SOURCE_STRIPE,
            'source_id' => 'match-' . ++$number,
            'amount' => 1000,
            'currency' => 'PLN',
            'occurred_at' => now(),
        ]);
    }
}

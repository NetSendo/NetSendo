<?php

namespace Tests\Feature\Sales;

use App\Models\RevenueEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LedgerShapeTest extends TestCase
{
    use RefreshDatabase;

    public function test_money_scope_leaves_declared_amounts_out(): void
    {
        $owner = User::factory()->create();
        $this->entry($owner, 1000);
        $this->entry($owner, -300, RevenueEvent::KIND_REFUND);
        $this->entry($owner, 5000, RevenueEvent::KIND_DECLARED);

        $this->assertSame(700, (int) RevenueEvent::money()->sum('amount'));
        $this->assertSame(1, RevenueEvent::sales()->count());
        $this->assertSame(1, RevenueEvent::query()->refunds()->count());
        $this->assertSame(1, RevenueEvent::declared()->count());
    }

    public function test_owner_sees_the_whole_account(): void
    {
        [$owner, $first, $second] = $this->team();
        foreach ([$owner, $first, $second, User::factory()->create()] as $user) {
            $this->entry($user, 100);
        }

        $this->assertSame(3, RevenueEvent::visibleTo($owner)->count());
        $this->assertSame(3, RevenueEvent::forAccount($first)->count());
    }

    public function test_team_member_sees_only_own_entries(): void
    {
        [$owner, $first, $second] = $this->team();
        foreach ([$owner, $first, $second] as $user) {
            $this->entry($user, 100);
        }

        $this->assertSame([$first->id], RevenueEvent::visibleTo($first)->pluck('user_id')->all());
    }

    public function test_account_user_ids_start_with_the_owner(): void
    {
        [$owner, $first, $second] = $this->team();
        $expected = [$owner->id, $first->id, $second->id];

        $this->assertSame($expected, $owner->accountUserIds());
        $this->assertSame($expected, $second->accountUserIds());
        $this->assertSame($expected, User::accountUserIdsOf($first->id));
        $this->assertSame([999999], User::accountUserIdsOf(999999));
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

    private function entry(User $user, int $amount, string $kind = RevenueEvent::KIND_SALE): RevenueEvent
    {
        static $number = 0;

        return RevenueEvent::create([
            'user_id' => $user->id,
            'kind' => $kind,
            'source' => RevenueEvent::SOURCE_STRIPE,
            'source_id' => 'entry-' . ++$number,
            'amount' => $amount,
            'currency' => 'PLN',
            'occurred_at' => now(),
        ]);
    }
}

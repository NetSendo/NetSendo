<?php

namespace Tests\Feature\Sales;

use App\Models\AiActionPlanStep;
use App\Models\RevenueEvent;
use App\Models\User;
use App\Services\Brain\Agents\RevenueAgent;
use App\Services\Brain\GoalOutcomeService;
use App\Services\Brain\WeeklyDigestService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Revenue figures are money that moved: sales less refunds, never a value
 * somebody only declared.
 */
class RevenueReadersTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create();
    }

    public function test_declared_goal_is_not_revenue(): void
    {
        $this->entry($this->owner, 100000);
        $this->declaredGoal($this->owner, 500000);

        $this->assertSame(1000.0, $this->revenue30d($this->owner));
    }

    public function test_refund_lowers_the_figure(): void
    {
        $this->entry($this->owner, 100000);
        $this->declaredGoal($this->owner, 500000);
        $this->entry($this->owner, -30000, RevenueEvent::KIND_REFUND);

        $this->assertSame(700.0, $this->revenue30d($this->owner));
    }

    public function test_owner_figure_includes_the_team(): void
    {
        $member = User::factory()->create(['admin_user_id' => $this->owner->id]);

        $this->entry($this->owner, 100000);
        $this->declaredGoal($this->owner, 500000);
        $this->entry($this->owner, -30000, RevenueEvent::KIND_REFUND);
        $this->entry($member, 20000);

        $this->assertSame(900.0, $this->revenue30d($this->owner));
        $this->assertSame(200.0, $this->revenue30d($member));
    }

    public function test_digest_leaves_declared_amounts_out(): void
    {
        $this->entry($this->owner, 100000);
        $this->declaredGoal($this->owner, 500000);
        $this->entry($this->owner, -30000, RevenueEvent::KIND_REFUND);

        $pnl = (new ReflectionMethod(WeeklyDigestService::class, 'getPnl'))
            ->invoke(app(WeeklyDigestService::class), $this->owner, now()->subDays(7), now());

        $this->assertSame(700.0, $pnl['revenue_total']);
        $this->assertSame(['stripe' => 700.0], $pnl['revenue_by_source']);
    }

    public function test_revenue_summary_counts_sales_and_subtracts_refunds(): void
    {
        $this->entry($this->owner, 100000);
        $this->declaredGoal($this->owner, 500000);
        $this->entry($this->owner, -30000, RevenueEvent::KIND_REFUND);

        $result = (new ReflectionMethod(RevenueAgent::class, 'revenueSummary'))->invoke(
            app(RevenueAgent::class),
            new AiActionPlanStep(['config' => ['days' => 30]]),
            $this->owner,
        );

        $this->assertSame(1, $result['data']['count']);
        $this->assertCount(1, $result['data']['by_currency']);
        $this->assertEquals(70000, $result['data']['by_currency'][0]['total']);
        $this->assertEquals(1, $result['data']['by_currency'][0]['cnt']);
        $this->assertCount(1, $result['data']['by_source']);
        $this->assertEquals(70000, $result['data']['by_source'][0]['total']);
        $this->assertEquals(1, $result['data']['by_source'][0]['cnt']);
    }

    private function revenue30d(User $user): ?float
    {
        return app(GoalOutcomeService::class)->computeMetric($user, 'revenue_30d');
    }

    private function declaredGoal(User $user, int $amount): RevenueEvent
    {
        return $this->entry($user, $amount, RevenueEvent::KIND_DECLARED, RevenueEvent::SOURCE_FUNNEL_GOAL);
    }

    private function entry(
        User $user,
        int $amount,
        string $kind = RevenueEvent::KIND_SALE,
        string $source = RevenueEvent::SOURCE_STRIPE,
    ): RevenueEvent {
        return RevenueEvent::create([
            'user_id' => $user->id,
            'source' => $source,
            'source_id' => (string) ++$this->sequence,
            'kind' => $kind,
            'amount' => $amount,
            'currency' => 'PLN',
            'occurred_at' => now()->subDay(),
        ]);
    }
}

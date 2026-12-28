<?php

namespace Tests\Feature\Sales;

use App\Models\AiActionPlanStep;
use App\Models\Message;
use App\Models\MessageQueueEntry;
use App\Models\RevenueEvent;
use App\Models\Subscriber;
use App\Models\User;
use App\Services\Brain\Agents\RevenueAgent;
use App\Services\Brain\GoalOutcomeService;
use App\Services\Brain\WeeklyDigestService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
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

    public function test_revenue_summary_reports_a_period_with_only_a_refund(): void
    {
        $this->entry($this->owner, -30000, RevenueEvent::KIND_REFUND);

        $result = (new ReflectionMethod(RevenueAgent::class, 'revenueSummary'))->invoke(
            app(RevenueAgent::class),
            new AiActionPlanStep(['config' => ['days' => 30]]),
            $this->owner,
        );

        $this->assertSame(0, $result['data']['count']);
        $this->assertEquals(-30000, $result['data']['by_currency'][0]['total']);
        $this->assertStringNotContainsString(__('brain.revenue.no_events', ['days' => 30]), $result['message']);
    }

    public function test_revenue_per_thousand_covers_the_sends_behind_the_revenue(): void
    {
        $member = User::factory()->create(['admin_user_id' => $this->owner->id]);
        $ownerMessage = $this->sent($this->owner, 1);
        $memberMessage = $this->sent($member, 3);
        $this->entry($member, 20000)->update(['attributed_message_id' => $memberMessage->id]);
        $this->entry($this->owner, 10000)->update(['attributed_message_id' => $ownerMessage->id]);
        $this->entry($this->owner, -5000, RevenueEvent::KIND_REFUND)->update(['attributed_message_id' => $ownerMessage->id]);
        $this->declaredGoal($this->owner, 500000);

        // 250.00 over all four e-mails of the account; the member's 200.00 over their three
        $figures = $this->revenueKpi($this->owner);
        $this->assertEquals(250, $figures['total_30d']);
        $this->assertEquals(62500, $figures['rpm_30d']);
        $figures = $this->revenueKpi($member);
        $this->assertEquals(200, $figures['total_30d']);
        $this->assertEquals(66666.67, $figures['rpm_30d']);
    }

    /** @return array<string, array{int, int, int}> */
    public static function attributedShares(): array
    {
        return [
            'half of the sales' => [50000, 50000, 50],
            'refund of an older sale no campaign led to' => [100000, -30000, 100],
            'refund of an older sale from a campaign' => [-30000, 100000, 0],
        ];
    }

    #[DataProvider('attributedShares')]
    public function test_attributed_share_stays_within_0_and_100(int $fromCampaign, int $other, int $share): void
    {
        $kind = fn (int $amount) => $amount < 0 ? RevenueEvent::KIND_REFUND : RevenueEvent::KIND_SALE;
        $message = Message::factory()->create(['user_id' => $this->owner->id]);
        $this->entry($this->owner, $fromCampaign, $kind($fromCampaign))->update(['attributed_message_id' => $message->id]);
        $this->entry($this->owner, $other, $kind($other));

        $this->assertEquals($share, $this->revenueKpi($this->owner)['attributed_share']);
    }

    private function sent(User $user, int $count): Message
    {
        $message = Message::factory()->create(['user_id' => $user->id]);

        for ($i = 0; $i < $count; $i++) {
            MessageQueueEntry::create([
                'message_id' => $message->id,
                'subscriber_id' => Subscriber::factory()->create(['user_id' => $user->id])->id,
                'status' => MessageQueueEntry::STATUS_SENT,
                'sent_at' => now()->subDay(),
            ]);
        }

        return $message;
    }

    /** @return array<string, mixed> the revenue part of the KPI answer */
    private function revenueKpi(User $user): array
    {
        return $this->actingAs($user)
            ->getJson(route('brain.api.kpi'))
            ->assertOk()
            ->json('data.revenue');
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

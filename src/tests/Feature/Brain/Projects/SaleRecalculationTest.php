<?php

namespace Tests\Feature\Brain\Projects;

use App\Http\Controllers\BrainProjectController;
use App\Jobs\RecalculateSaleProjects;
use App\Models\AiActionPlan;
use App\Models\AiBrainSettings;
use App\Models\AiGoal;
use App\Models\BrainProject;
use App\Models\Message;
use App\Models\PolarProduct;
use App\Models\RevenueEvent;
use App\Models\TpayProduct;
use App\Models\User;
use App\Services\Brain\Projects\ProjectResources;
use App\Services\Brain\Projects\SaleProject;
use App\Services\Sales\SalesLedger;
use Closure;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Feature\Brain\Projects\Concerns\MakesSales;
use Tests\Feature\Brain\Projects\Concerns\WorksWithProjects;
use Tests\TestCase;

/** History follows the assignments, and a project shows what it has sold. */
class SaleRecalculationTest extends TestCase
{
    use MakesSales;
    use RefreshDatabase;
    use WorksWithProjects;

    private User $user;

    private ProjectResources $resources;

    private SalesLedger $ledger;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->resources = app(ProjectResources::class);
        $this->ledger = app(SalesLedger::class);
        Queue::fake();
    }

    public function test_history_gets_its_project_when_the_assignments_are_saved(): void
    {
        $product = $this->stripeProduct('Course');
        [$sale] = $this->ledger->syncTransaction($this->paidStripeTransaction($product));   // before any project exists
        $gapli = $this->project('GAPLI');

        $this->resources->sync($gapli, 'stripe_product', [$product->id]);
        Queue::assertPushed(RecalculateSaleProjects::class, fn ($job) => $job->userId === $this->user->id);

        $this->assertSame(1, $this->recalculate());
        $this->assertSame($gapli->id, $sale->fresh()->brain_project_id);

        // A second run finds nothing to change
        $this->assertSame(0, $this->recalculate());
    }

    public function test_moving_a_product_moves_its_sales_and_their_refunds(): void
    {
        [$a, $b] = [$this->project('A'), $this->project('B')];
        $product = $this->stripeProduct('Course');
        $this->resources->sync($a, 'stripe_product', [$product->id]);
        [$sale] = $this->ledger->syncTransaction($this->paidStripeTransaction($product));
        [$refund] = $this->ledger->syncTransaction($this->refunded($sale, 400));
        $this->assertSame([$a->id, $a->id], [$sale->fresh()->brain_project_id, $refund->fresh()->brain_project_id]);

        $this->resources->sync($b, 'stripe_product', [$product->id]);

        $this->assertSame(1, $this->recalculate());
        $this->assertSame($b->id, $sale->fresh()->brain_project_id);
        $this->assertSame($b->id, $refund->fresh()->brain_project_id);
    }

    public function test_an_archived_project_loses_its_sales_and_gets_them_back_when_restored(): void
    {
        $this->project('Open');
        $old = $this->project('Old');
        $sale = $this->saleIn($old);

        $this->archive($old, true);
        $this->assertSame(1, $this->recalculate());
        $this->assertNull($sale->fresh()->brain_project_id);

        $this->archive($old, false);
        $this->assertSame(1, $this->recalculate());
        $this->assertSame($old->id, $sale->fresh()->brain_project_id);
    }

    public function test_the_sales_of_a_deleted_project_have_none(): void
    {
        $this->project('Open');
        $gone = $this->project('Gone');
        $sale = $this->saleIn($gone);

        $this->actingAs($this->user)->deleteJson(route('brain.api.projects.destroy', $gone->id))->assertOk();

        $this->recalculate();
        $this->assertNull($sale->fresh()->brain_project_id);
    }

    public function test_archive_restore_and_delete_dispatch_the_recalculation(): void
    {
        $gapli = $this->project('GAPLI');
        $mine = fn (RecalculateSaleProjects $job) => $job->userId === $this->user->id;

        foreach ([true, false] as $archived) {
            $this->freshQueue();
            $this->archive($gapli, $archived);
            Queue::assertPushed(RecalculateSaleProjects::class, $mine);
        }

        $this->freshQueue();
        $this->actingAs($this->user)->deleteJson(route('brain.api.projects.destroy', $gapli->id))->assertOk();
        Queue::assertPushed(RecalculateSaleProjects::class, $mine);
    }

    public function test_only_a_change_of_lists_or_products_dispatches_the_recalculation(): void
    {
        $gapli = $this->project('GAPLI');
        $list = $this->listIn(null, 'Readers');
        $product = $this->stripeProduct('Course');
        $mailbox = $this->mailbox('news@example.com');
        $connection = $this->connection();

        $this->freshQueue();
        $this->resources->sync($gapli, 'mailbox', [$mailbox->id]);
        $this->resources->sync($gapli, 'connection', [$connection->id]);
        $this->resources->sync($gapli, 'list', []);
        Queue::assertNothingPushed();

        $priced = ['user_id' => $this->user->id, 'name' => 'Course', 'price' => 1000, 'currency' => 'PLN'];
        $ids = [
            'list' => $list->id,
            'stripe_product' => $product->id,
            'polar_product' => PolarProduct::create($priced)->id,
            'tpay_product' => TpayProduct::create($priced)->id,
        ];

        foreach ($ids as $type => $id) {
            $this->freshQueue();
            $this->resources->sync($gapli, $type, [$id]);
            Queue::assertPushed(RecalculateSaleProjects::class, 1);

            $this->freshQueue();
            $this->resources->sync($gapli, $type, [$id]);
            Queue::assertNothingPushed();

            $this->freshQueue();
            $this->resources->sync($gapli, $type, []);
            Queue::assertPushed(RecalculateSaleProjects::class, 1);
        }

        // Archiving twice changes nothing the second time
        $this->archive($gapli, true);
        $this->freshQueue();
        $this->archive($gapli, true);
        Queue::assertNothingPushed();
    }

    public function test_the_job_is_unique_per_user_only_until_it_starts(): void
    {
        $job = new RecalculateSaleProjects($this->user->id);

        $this->assertInstanceOf(ShouldBeUniqueUntilProcessing::class, $job);
        $this->assertSame((string) $this->user->id, $job->uniqueId());
        // A run that carries on where one stopped must not keep a new save from getting its own
        $this->assertNotSame($job->uniqueId(), (new RecalculateSaleProjects($this->user->id, 500))->uniqueId());
        // A worker restart in mid-run must not leave the history half done
        $this->assertSame(3, $job->tries);
    }

    public function test_the_job_is_not_dispatched_before_the_commit_or_after_a_rollback(): void
    {
        $gapli = $this->project('GAPLI');
        $list = $this->listIn(null, 'Readers');

        try {
            DB::transaction(function () use ($gapli, $list) {
                $this->resources->sync($gapli, 'list', [$list->id]);
                Queue::assertNothingPushed();

                throw new RuntimeException('rolled back');
            });
        } catch (RuntimeException) {
        }

        Queue::assertNothingPushed();

        DB::transaction(fn () => $this->resources->sync($gapli, 'list', [$list->id]));
        Queue::assertPushed(RecalculateSaleProjects::class, 1);
    }

    public function test_the_job_recalculates_and_ends_quietly_for_a_user_who_is_gone(): void
    {
        $gapli = $this->project('GAPLI');
        $sale = $this->saleIn($gapli);
        RevenueEvent::query()->update(['brain_project_id' => null]);

        app()->call([new RecalculateSaleProjects($this->user->id), 'handle']);
        $this->assertSame($gapli->id, $sale->fresh()->brain_project_id);

        Log::spy();
        app()->call([new RecalculateSaleProjects(999999), 'handle']);
        Log::shouldNotHaveReceived('warning');
        Queue::assertNotPushed(RecalculateSaleProjects::class, fn ($job) => $job->afterId > 0);
    }

    public function test_a_run_that_is_out_of_time_says_where_to_carry_on(): void
    {
        $gapli = $this->project('GAPLI');
        $sales = [$this->saleIn($gapli), $this->saleIn($gapli), $this->saleIn($gapli)];
        RevenueEvent::query()->update(['brain_project_id' => null]);

        $first = app(SaleProject::class)->recalculateFrom($this->user->id, 0, 0);
        $this->assertSame(['changed' => 1, 'next' => $sales[0]->id], $first);
        $this->assertNull($sales[1]->fresh()->brain_project_id);

        $rest = app(SaleProject::class)->recalculateFrom($this->user->id, $first['next']);
        $this->assertSame(['changed' => 2, 'next' => null], $rest);
        $this->assertSame($gapli->id, $sales[2]->fresh()->brain_project_id);
    }

    public function test_a_run_that_is_out_of_time_queues_the_next_and_that_one_finishes(): void
    {
        $gapli = $this->project('GAPLI');
        $sales = [$this->saleIn($gapli), $this->saleIn($gapli), $this->saleIn($gapli)];
        RevenueEvent::query()->update(['brain_project_id' => null]);
        // The first write of the run takes more than the run has
        $slow = true;
        DB::listen(function ($query) use (&$slow) {
            if ($slow && str_starts_with($query->sql, 'update') && str_contains($query->sql, 'revenue_events')) {
                $slow = false;
                $this->travel(61)->seconds();
            }
        });
        $this->freshQueue();

        app()->call([new RecalculateSaleProjects($this->user->id), 'handle']);

        $this->assertNull($sales[1]->fresh()->brain_project_id);
        $next = Queue::pushed(RecalculateSaleProjects::class);
        $this->assertSame([[$this->user->id, $sales[0]->id]], $next->map(fn ($job) => [$job->userId, $job->afterId])->all());

        app()->call([$next->first(), 'handle']);

        $this->assertSame(
            [$gapli->id, $gapli->id, $gapli->id],
            array_map(fn (RevenueEvent $sale) => $sale->fresh()->brain_project_id, $sales),
        );
        Queue::assertPushed(RecalculateSaleProjects::class, 1);
    }

    public function test_the_resources_endpoints_do_not_name_what_is_deleted(): void
    {
        $gapli = $this->project('GAPLI');
        [$deleted, $kept] = [$this->listIn($gapli, 'Old'), $this->listIn($gapli, 'Kept')];
        $deleted->delete();
        $this->actingAs($this->user);

        $assigned = $this->getJson(route('brain.api.projects.resources', $gapli->id))->assertOk()->json('assigned');
        $this->assertSame([$kept->id], $assigned['list']);

        $this->freshQueue();
        $this->putJson(route('brain.api.projects.resources.update', $gapli->id), $assigned)
            ->assertOk()
            ->assertJsonPath('assigned', $assigned);
        Queue::assertNothingPushed();
        $this->assertSame([$deleted->id, $kept->id], $this->resources->ids($gapli, 'list'));
    }

    public function test_a_failing_row_does_not_stop_the_run(): void
    {
        $gapli = $this->project('GAPLI');
        $sales = [$this->saleIn($gapli), $this->saleIn($gapli), $this->saleIn($gapli)];
        RevenueEvent::query()->update(['brain_project_id' => null]);
        $broken = $sales[1];
        DB::beforeExecuting(function (string $query, array $bindings) use ($broken) {
            if (str_starts_with($query, 'update') && str_contains($query, 'revenue_events') && in_array($broken->id, $bindings, true)) {
                throw new RuntimeException('unknown column');
            }
        });
        Log::spy();

        $this->assertSame(2, $this->recalculate());

        $this->assertSame([$gapli->id, null, $gapli->id], array_map(fn (RevenueEvent $sale) => $sale->fresh()->brain_project_id, $sales));
        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context) => $context['entry_id'] === $broken->id);
    }

    public function test_another_users_rows_are_left_alone(): void
    {
        $gapli = $this->project('GAPLI');
        $foreign = $this->foreignProject();
        $mine = $this->saleIn($gapli);
        $theirs = $this->row(['user_id' => $foreign->user_id, 'brain_project_id' => null]);
        $labelled = $this->row(['user_id' => $foreign->user_id, 'brain_project_id' => $foreign->id]);
        RevenueEvent::whereKey($mine->id)->update(['brain_project_id' => null]);

        $this->assertSame(1, $this->recalculate());

        $this->assertNull($theirs->fresh()->brain_project_id);
        $this->assertSame($foreign->id, $labelled->fresh()->brain_project_id);
    }

    public function test_a_deleted_list_keeps_counting_when_the_lists_are_saved_again(): void
    {
        $gapli = $this->project('GAPLI');
        [$deleted, $kept] = [$this->listIn($gapli, 'Old'), $this->listIn($gapli, 'Kept')];
        $sale = $this->shopOrderAfterClickOn($this->sentCampaign([$deleted->id]));
        $this->assertSame($gapli->id, $sale->brain_project_id);
        $deleted->delete();

        $this->resources->sync($gapli, 'list', [$kept->id]);
        $this->recalculate();

        $this->assertSame($gapli->id, $sale->fresh()->brain_project_id);
        $this->assertContains($deleted->id, $this->resources->ids($gapli, 'list'));
        // Never shown or counted as one of the project's lists
        $this->assertSame(1, $this->resources->counts([$gapli])[$gapli->id]['lists']);
        $this->assertNotContains($deleted->id, array_column($this->resources->options($gapli)['list'], 'id'));

        // And not newly given to another project
        $other = $this->project('Other');
        $this->resources->sync($other, 'list', [$deleted->id]);
        $this->assertSame([], $this->resources->ids($other, 'list'));
        $this->assertContains($deleted->id, $this->resources->ids($gapli, 'list'));
    }

    #[DataProvider('gateways')]
    public function test_a_deleted_product_keeps_counting_when_the_offer_is_saved_again(string $type, Closure $sell): void
    {
        $gapli = $this->project('GAPLI');
        [$product, $transaction] = $sell($this->user);
        $this->resources->sync($gapli, $type, [$product->id]);
        [$sale] = $this->ledger->syncTransaction($transaction);
        $product->delete();

        $this->resources->sync($gapli, $type, []);
        $this->recalculate();

        $this->assertSame($gapli->id, $sale->fresh()->brain_project_id);
        $this->assertSame([$product->id], $this->resources->ids($gapli, $type));
        $this->assertSame(0, $this->resources->counts([$gapli])[$gapli->id]['offers']);
    }

    public static function gateways(): array
    {
        return SaleProjectTest::gateways();
    }

    public function test_the_command_recalculates_one_user(): void
    {
        $gapli = $this->project('GAPLI');
        $sale = $this->saleIn($gapli);
        $foreign = $this->foreignProject();
        $theirs = $this->row(['user_id' => $foreign->user_id, 'brain_project_id' => $foreign->id]);
        RevenueEvent::whereKey($sale->id)->update(['brain_project_id' => null]);

        $this->artisan('brain:recalculate-sale-projects', ['--user' => $this->user->id])
            ->expectsOutputToContain("User {$this->user->id}: 1")
            ->assertSuccessful();

        $this->assertSame($gapli->id, $sale->fresh()->brain_project_id);
        // The foreign sale has no product of its project, so a run for its owner would have taken it off
        $this->assertSame($foreign->id, $theirs->fresh()->brain_project_id);
    }

    public function test_the_command_recalculates_everyone_with_a_project_and_refuses_a_wrong_id(): void
    {
        $gapli = $this->project('GAPLI');
        $sale = $this->saleIn($gapli);
        $foreign = $this->foreignProject();
        $theirs = $this->row(['user_id' => $foreign->user_id, 'brain_project_id' => $foreign->id]);
        RevenueEvent::whereKey($sale->id)->update(['brain_project_id' => null]);

        $this->artisan('brain:recalculate-sale-projects')->assertSuccessful();

        $this->assertSame($gapli->id, $sale->fresh()->brain_project_id);
        $this->assertNull($theirs->fresh()->brain_project_id);

        $this->artisan('brain:recalculate-sale-projects', ['--user' => 'abc'])->assertFailed();
    }

    public function test_the_project_card_carries_its_results(): void
    {
        $gapli = $this->project('GAPLI');
        $other = $this->project('Other');
        $product = $this->stripeProduct('Course');
        $this->resources->sync($gapli, 'stripe_product', [$product->id]);
        [$sale] = $this->ledger->syncTransaction($this->paidStripeTransaction($product, ['amount' => 10000]));
        $this->ledger->syncTransaction($this->refunded($sale, 2000));
        $this->broadcast($this->listIn($gapli, 'A')->id);
        $this->broadcast($this->listIn($gapli, 'B')->id);
        // None of these is GAPLI's
        $this->broadcast($this->listIn($other, 'C')->id);
        $this->row(['amount' => 5000, 'brain_project_id' => $other->id]);
        $this->row(['amount' => 7000, 'brain_project_id' => null]);
        $this->row(['amount' => 9000, 'brain_project_id' => $gapli->id, 'occurred_at' => now()->subDays(31)]);
        $this->row(['amount' => 300, 'kind' => RevenueEvent::KIND_DECLARED, 'brain_project_id' => $gapli->id]);
        $this->row(['user_id' => User::factory()->create()->id, 'amount' => 800, 'brain_project_id' => $gapli->id]);

        $this->assertSame([
            'revenue_30d' => [['currency' => 'PLN', 'amount' => 80.0]],
            'sales_30d' => 1,
            'sends_this_week' => 2,
            'sends_limit' => 5,
        ], $this->statsOf($gapli));
    }

    public function test_the_results_are_apart_per_currency(): void
    {
        $gapli = $this->project('GAPLI');
        $this->row(['amount' => 1050, 'currency' => 'PLN', 'brain_project_id' => $gapli->id]);
        $this->row(['amount' => 2000, 'currency' => 'EUR', 'brain_project_id' => $gapli->id]);
        // A refund of an older sale is money of these 30 days
        $this->row(['amount' => -500, 'currency' => 'EUR', 'kind' => RevenueEvent::KIND_REFUND, 'brain_project_id' => $gapli->id]);

        $stats = $this->statsOf($gapli);

        $this->assertSame([['currency' => 'EUR', 'amount' => 15.0], ['currency' => 'PLN', 'amount' => 10.5]], $stats['revenue_30d']);
        $this->assertSame(2, $stats['sales_30d']);
    }

    public function test_a_project_without_sales_and_without_a_limit(): void
    {
        $gapli = $this->project('GAPLI');
        AiBrainSettings::getForUser($this->user->id)->update(['strategy_settings' => ['campaign' => ['max_sends_per_week' => 0]]]);

        $this->assertSame([
            'revenue_30d' => [], 'sales_30d' => 0, 'sends_this_week' => 0, 'sends_limit' => null,
        ], $this->statsOf($gapli));
    }

    public function test_an_archived_project_has_no_results(): void
    {
        $old = $this->project('Old', ['archived_at' => now()]);

        $this->actingAs($this->user)->getJson(route('brain.api.projects.index'))
            ->assertOk()
            ->assertJsonPath('projects.0.id', $old->id)
            ->assertJsonMissingPath('projects.0.stats');
    }

    public function test_the_list_costs_two_queries_more_for_each_project(): void
    {
        $count = function (): int {
            app()->forgetScopedInstances();
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($this->user)->getJson(route('brain.api.projects.index'))->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $this->project('One');
        // The first request creates the settings row
        $count();
        $one = $count();

        foreach (['Two', 'Three', 'Four', 'Five', 'Six'] as $name) {
            $this->project($name);
        }

        $this->assertSame($one + 5 * 2, $count());
    }

    public function test_the_page_of_a_project_lists_its_goals_and_last_plans(): void
    {
        [$gapli, $other] = [$this->project('GAPLI'), $this->project('Other')];
        $goal = AiGoal::create([...$this->goalFields(), 'brain_project_id' => $gapli->id]);
        AiGoal::create([...$this->goalFields(), 'status' => 'paused', 'brain_project_id' => $gapli->id]);
        AiGoal::create([...$this->goalFields(), 'brain_project_id' => $other->id]);
        AiGoal::create([...$this->goalFields(), 'brain_project_id' => null]);

        $plans = [];
        foreach (range(1, 6) as $i) {
            $plans[] = $this->planIn($gapli, 'campaign', []);
            $this->travel(1)->minutes();
        }
        $this->planIn($other, 'campaign', []);
        $foreign = $this->foreignProject();
        AiActionPlan::whereKey($this->planIn($gapli, 'campaign', [])->id)->update(['user_id' => $foreign->user_id]);

        $this->actingAs($this->user)->get(route('brain.projects.show', ['id' => $gapli->id, 'tab' => 'results']))
            ->assertInertia(fn ($page) => $page
                ->where('tab', 'results')
                ->has('goals', 1)
                ->where('goals.0.id', $goal->id)
                ->missing('goals.0.brain_project_id')
                ->has('plans', 5)
                ->where('plans.0.id', $plans[5]->id)
                ->where('plans.4.id', $plans[1]->id)
                ->missing('plans.0.brain_project_id'));
    }

    private function recalculate(): int
    {
        return app(SaleProject::class)->recalculate($this->user->id);
    }

    /** A lock left by an earlier dispatch would hide the next one. */
    private function freshQueue(): void
    {
        Cache::flush();
        Queue::fake();
    }

    private function archive(BrainProject $project, bool $archived): void
    {
        $this->actingAs($this->user)
            ->postJson(route('brain.api.projects.archive', $project->id), ['archived' => $archived])
            ->assertOk();
    }

    /** A sale of a product that the project holds. */
    private function saleIn(BrainProject $project): RevenueEvent
    {
        $product = $this->stripeProduct('Course');
        $this->resources->sync($project, 'stripe_product', [...$this->resources->ids($project, 'stripe_product'), $product->id]);
        [$sale] = $this->ledger->syncTransaction($this->paidStripeTransaction($product));
        $this->assertSame($project->id, $sale->fresh()->brain_project_id);

        return $sale->fresh();
    }

    /** A row written as it is, without the rule of the ledger. */
    private function row(array $attributes): RevenueEvent
    {
        return RevenueEvent::create($attributes + [
            'user_id' => $this->user->id, 'source' => RevenueEvent::SOURCE_WOOCOMMERCE, 'source_id' => 'row-'.++$this->sequence,
            'amount' => 1000, 'currency' => 'PLN', 'occurred_at' => now()->subDay(),
        ]);
    }

    private function broadcast(int $listId): void
    {
        Message::factory()->create(['user_id' => $this->user->id, 'type' => 'broadcast', 'status' => 'sent', 'scheduled_at' => now()])
            ->contactLists()->attach($listId);
    }

    private function statsOf(BrainProject $project): array
    {
        app()->forgetScopedInstances();

        return BrainProjectController::present($project)['stats'];
    }
}

<?php

namespace Tests\Feature\Brain\Projects;

use App\Models\BrainProject;
use App\Models\BrainProjectResource;
use App\Models\EmailClick;
use App\Models\Message;
use App\Models\PolarProduct;
use App\Models\PolarTransaction;
use App\Models\RevenueEvent;
use App\Models\StripeProduct;
use App\Models\StripeTransaction;
use App\Models\Subscriber;
use App\Models\TpayProduct;
use App\Models\TpayTransaction;
use App\Models\User;
use App\Services\Brain\Projects\CurrentProject;
use App\Services\Brain\Projects\ProjectResources;
use App\Services\Brain\Projects\SaleProject;
use App\Services\Sales\LedgerTransaction;
use App\Services\Sales\SaleAttribution;
use App\Services\Sales\SalesLedger;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Feature\Brain\Projects\Concerns\WorksWithProjects;
use Tests\TestCase;

/** Every sale in the ledger belongs to the project of what was sold, or of the campaign that sold it. */
class SaleProjectTest extends TestCase
{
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
    }

    public function test_a_sale_of_a_projects_product_belongs_to_the_project_and_so_does_its_refund(): void
    {
        $gapli = $this->project('GAPLI');
        $product = $this->stripeProduct('Course');
        $this->resources->sync($gapli, 'stripe_product', [$product->id]);

        [$sale] = $this->ledger->syncTransaction($this->paidStripeTransaction($product));
        $this->assertSame($gapli->id, $sale->fresh()->brain_project_id);

        $refund = collect($this->ledger->syncTransaction($this->refunded($sale)))->firstWhere('kind', RevenueEvent::KIND_REFUND);
        $this->assertSame($gapli->id, $refund->brain_project_id);
        $this->assertSame($gapli->id, $refund->fresh()->brain_project_id);
    }

    #[DataProvider('gateways')]
    public function test_the_products_of_every_gateway_give_their_project(string $type, Closure $sell): void
    {
        $gapli = $this->project('GAPLI');
        [$product, $transaction] = $sell($this->user);
        $this->resources->sync($gapli, $type, [$product->id]);

        [$sale] = $this->ledger->syncTransaction($transaction);

        $this->assertSame($gapli->id, $sale->fresh()->brain_project_id);
    }

    public static function gateways(): array
    {
        $paid = fn (User $user) => ['user_id' => $user->id, 'amount' => 1000, 'currency' => 'PLN', 'status' => 'completed'];
        $priced = fn (User $user) => ['user_id' => $user->id, 'name' => 'Course', 'price' => 1000, 'currency' => 'PLN'];

        return [
            'stripe' => ['stripe_product', function (User $user) use ($paid, $priced) {
                $product = StripeProduct::create($priced($user));

                return [$product, StripeTransaction::create($paid($user) + ['stripe_product_id' => $product->id])];
            }],
            'polar' => ['polar_product', function (User $user) use ($paid, $priced) {
                $product = PolarProduct::create($priced($user));

                return [$product, PolarTransaction::create($paid($user) + ['polar_product_id' => $product->id, 'type' => 'one_time'])];
            }],
            'tpay' => ['tpay_product', function (User $user) use ($paid, $priced) {
                $product = TpayProduct::create($priced($user));

                return [$product, TpayTransaction::create($paid($user) + ['tpay_product_id' => $product->id, 'customer_email' => 'buyer@example.com'])];
            }],
        ];
    }

    public function test_a_shop_order_takes_the_project_of_the_clicked_campaign(): void
    {
        $gapli = $this->project('GAPLI');
        $list = $this->listIn($gapli, 'GAPLI', 1);

        $sale = $this->shopOrderAfterClickOn($this->sentCampaign([$list->id]));

        $this->assertSame($gapli->id, $sale->brain_project_id);
    }

    public function test_lists_without_a_project_do_not_count(): void
    {
        $gapli = $this->project('GAPLI');
        $lists = [$this->listIn($gapli, 'GAPLI')->id, $this->listIn(null, 'Everyone')->id];

        $sale = $this->shopOrderAfterClickOn($this->sentCampaign($lists));

        $this->assertSame($gapli->id, $sale->brain_project_id);
    }

    public function test_a_campaign_to_two_projects_gives_the_project_of_the_buyers_list(): void
    {
        [$a, $b] = [$this->project('A'), $this->project('B')];
        [$listA, $listB] = [$this->listIn($a, 'A', 0), $this->listIn($b, 'B', 0)];

        $buyer = $this->subscriberOn([$listB->id]);
        $this->assertSame($b->id, $this->shopOrderAfterClickOn($this->sentCampaign([$listA->id, $listB->id]), $buyer)->brain_project_id);

        $both = $this->subscriberOn([$listA->id, $listB->id]);
        $this->assertNull($this->shopOrderAfterClickOn($this->sentCampaign([$listA->id, $listB->id]), $both)->brain_project_id);

        $neither = $this->subscriberOn([]);
        $this->assertNull($this->shopOrderAfterClickOn($this->sentCampaign([$listA->id, $listB->id]), $neither)->brain_project_id);
    }

    public function test_a_membership_the_buyer_ended_still_counts(): void
    {
        [$a, $b] = [$this->project('A'), $this->project('B')];
        [$listA, $listB] = [$this->listIn($a, 'A'), $this->listIn($b, 'B')];
        $buyer = $this->subscriberOn([$listB->id], 'unsubscribed');

        $sale = $this->shopOrderAfterClickOn($this->sentCampaign([$listA->id, $listB->id]), $buyer);

        $this->assertSame($b->id, $sale->brain_project_id);
    }

    public function test_the_product_comes_before_the_campaign_and_a_sale_with_neither_has_no_project(): void
    {
        [$a, $b] = [$this->project('A'), $this->project('B')];
        $listB = $this->listIn($b, 'B');
        $course = $this->stripeProduct('Course');
        $other = $this->stripeProduct('Other');
        $this->resources->sync($a, 'stripe_product', [$course->id]);

        $buyer = $this->subscriberOn([$listB->id]);
        $this->clickOn($this->sentCampaign([$listB->id]), $buyer);

        [$sale] = $this->ledger->syncTransaction($this->paidStripeTransaction($course, ['customer_email' => $buyer->email]));
        $this->assertNotNull($sale->fresh()->attributed_message_id);
        $this->assertSame($a->id, $sale->fresh()->brain_project_id);

        // A product nobody gave to a project leaves it to the campaign
        [$sale] = $this->ledger->syncTransaction($this->paidStripeTransaction($other, ['customer_email' => $buyer->email]));
        $this->assertSame($b->id, $sale->fresh()->brain_project_id);

        [$sale] = $this->ledger->syncTransaction($this->paidStripeTransaction($other));
        $this->assertNull($sale->fresh()->attributed_message_id);
        $this->assertNull($sale->fresh()->brain_project_id);
    }

    public function test_a_project_of_another_user_of_the_team_is_never_taken(): void
    {
        // The owner has projects of their own, so the rule runs in full
        $this->project('GAPLI');
        $member = User::factory()->create(['admin_user_id' => $this->user->id]);
        $theirs = BrainProject::create(['user_id' => $member->id, 'name' => 'Theirs']);
        $list = $this->listIn(null, 'Their list', 0, ['user_id' => $member->id]);
        $this->resources->sync($theirs, 'list', [$list->id]);
        $message = $this->sentCampaign([$list->id], $member);

        $sale = $this->shopOrderAfterClickOn($message);

        $this->assertSame($message->id, $sale->attributed_message_id);
        $this->assertSame([$list->id], $this->resources->ids($theirs, 'list'));
        $this->assertNull($sale->brain_project_id);
    }

    public function test_a_product_another_user_gave_to_their_project_gives_none(): void
    {
        $this->project('GAPLI');
        $foreign = $this->foreignProject();
        $product = $this->stripeProduct('Course');
        // sync() drops another user's product, so the row is written by hand
        BrainProjectResource::create([
            'brain_project_id' => $foreign->id, 'user_id' => $foreign->user_id,
            'resource_type' => 'stripe_product', 'resource_id' => $product->id,
        ]);

        [$sale] = $this->ledger->syncTransaction($this->paidStripeTransaction($product));

        $this->assertNull($sale->fresh()->brain_project_id);
    }

    public function test_the_product_of_an_archived_project_gives_none(): void
    {
        $this->project('Open');
        $old = $this->project('Old');
        $product = $this->stripeProduct('Course');
        $this->resources->sync($old, 'stripe_product', [$product->id]);
        $old->update(['archived_at' => now()]);

        [$sale] = $this->ledger->syncTransaction($this->paidStripeTransaction($product));

        $this->assertNull($sale->fresh()->brain_project_id);
    }

    public function test_the_project_of_the_running_task_is_never_taken(): void
    {
        [$sold, $working] = [$this->project('Sold'), $this->project('Working')];
        $course = $this->stripeProduct('Course');
        $this->resources->sync($sold, 'stripe_product', [$course->id]);

        [$ofCourse, $ofNothing, $refund] = CurrentProject::run($working, function () use ($course) {
            [$first] = $this->ledger->syncTransaction($this->paidStripeTransaction($course));
            [$second] = $this->ledger->syncTransaction($this->paidStripeTransaction($this->stripeProduct('Other')));
            [$back] = $this->ledger->syncTransaction($this->refunded($second));

            return [$first, $second, $back];
        });

        $this->assertSame($sold->id, $ofCourse->fresh()->brain_project_id);
        $this->assertNull($ofNothing->fresh()->brain_project_id);
        $this->assertNull($refund->fresh()->brain_project_id);
    }

    public function test_settling_again_reaches_the_refunds_and_changes_nothing_more(): void
    {
        $gapli = $this->project('GAPLI');
        $product = $this->stripeProduct('Course');
        [$sale] = $this->ledger->syncTransaction($this->paidStripeTransaction($product));
        [$refund] = $this->ledger->syncTransaction($this->refunded($sale, 400));
        $this->assertNull($refund->fresh()->brain_project_id);

        $this->resources->sync($gapli, 'stripe_product', [$product->id]);
        $this->assertSame($gapli->id, app(SaleProject::class)->settle($sale->fresh(), $product));
        $this->assertSame($gapli->id, $sale->fresh()->brain_project_id);
        $this->assertSame($gapli->id, $refund->fresh()->brain_project_id);

        $this->travel(1)->hours();
        $changed = RevenueEvent::orderBy('id')->pluck('updated_at', 'id')->map->toDateTimeString()->all();
        $this->assertSame($gapli->id, app(SaleProject::class)->settle($sale->fresh(), $product));
        $this->assertSame($changed, RevenueEvent::orderBy('id')->pluck('updated_at', 'id')->map->toDateTimeString()->all());

        // The rule alone decides: taken off the product, the project goes from the rows too
        $this->resources->sync($gapli, 'stripe_product', []);
        $this->assertNull(app(SaleProject::class)->settle($sale->fresh(), $product));
        $this->assertNull($sale->fresh()->brain_project_id);
        $this->assertNull($refund->fresh()->brain_project_id);
    }

    public function test_only_a_sale_is_settled(): void
    {
        $gapli = $this->project('GAPLI');
        $product = $this->stripeProduct('Course');
        [$sale] = $this->ledger->syncTransaction($this->paidStripeTransaction($product));
        [$refund] = $this->ledger->syncTransaction($this->refunded($sale));
        $this->resources->sync($gapli, 'stripe_product', [$product->id]);

        $this->assertNull(app(SaleProject::class)->settle($refund->fresh(), $product));
        $this->assertNull($refund->fresh()->brain_project_id);
        $this->assertNull($sale->fresh()->brain_project_id);
    }

    public function test_a_deleted_campaign_and_its_deleted_lists_still_give_their_project(): void
    {
        $gapli = $this->project('GAPLI');
        $list = $this->listIn($gapli, 'GAPLI');
        $message = $this->sentCampaign([$list->id]);
        $sale = $this->shopOrderAfterClickOn($message);

        $list->delete();
        $message->delete();

        $this->assertSame($gapli->id, app(SaleProject::class)->settle($sale->fresh()));
        $this->assertSame($gapli->id, $sale->fresh()->brain_project_id);

        // Worked out from nothing, as history would be
        RevenueEvent::query()->update(['brain_project_id' => null]);
        $this->assertSame($gapli->id, app(SaleProject::class)->settle($sale->fresh()));
    }

    public function test_a_campaign_that_is_really_gone_gives_no_project(): void
    {
        $gapli = $this->project('GAPLI');
        $message = $this->sentCampaign([$this->listIn($gapli, 'GAPLI')->id]);
        $sale = $this->shopOrderAfterClickOn($message);
        $this->assertSame($gapli->id, $sale->brain_project_id);

        $message->forceDelete();

        $this->assertNull(app(SaleProject::class)->settle($sale->fresh()));
        $this->assertNull($sale->fresh()->brain_project_id);
    }

    #[DataProvider('gateways')]
    public function test_settling_without_the_product_finds_it_on_the_transaction(string $type, Closure $sell): void
    {
        $gapli = $this->project('GAPLI');
        [$product, $transaction] = $sell($this->user);
        $this->resources->sync($gapli, $type, [$product->id]);
        [$sale] = $this->ledger->syncTransaction($transaction);

        $this->assertSame($gapli->id, app(SaleProject::class)->settle($sale->fresh()));
        $this->assertSame($gapli->id, $sale->fresh()->brain_project_id);

        RevenueEvent::query()->update(['brain_project_id' => null]);
        $this->assertSame($gapli->id, app(SaleProject::class)->settle($sale->fresh()));
    }

    public function test_a_sale_whose_transaction_is_gone_takes_the_project_of_its_campaign(): void
    {
        [$a, $b] = [$this->project('A'), $this->project('B')];
        $listB = $this->listIn($b, 'B');
        $product = $this->stripeProduct('Course');
        $this->resources->sync($a, 'stripe_product', [$product->id]);
        $buyer = $this->subscriberOn([$listB->id]);
        $this->clickOn($this->sentCampaign([$listB->id]), $buyer);
        [$sale] = $this->ledger->syncTransaction($this->paidStripeTransaction($product, ['customer_email' => $buyer->email]));
        $this->assertSame($a->id, $sale->fresh()->brain_project_id);

        StripeTransaction::query()->delete();

        $this->assertSame($b->id, app(SaleProject::class)->settle($sale->fresh()));
    }

    public function test_a_sale_credited_to_a_campaign_later_is_settled_then(): void
    {
        $gapli = $this->project('GAPLI');
        $buyer = $this->subscriberOn([]);
        [$sale, $refund] = $this->uncreditedSale($buyer);
        $this->assertNull($sale->fresh()->brain_project_id);

        $this->clickOn($this->sentCampaign([$this->listIn($gapli, 'GAPLI')->id]), $buyer);
        $this->assertSame(1, app(SaleAttribution::class)->attributePending($this->user->id));

        $this->assertSame($gapli->id, $sale->fresh()->brain_project_id);
        $this->assertSame($gapli->id, $refund->fresh()->brain_project_id);
    }

    public function test_a_later_credit_does_not_take_the_products_project_away(): void
    {
        [$a, $b] = [$this->project('A'), $this->project('B')];
        $product = $this->stripeProduct('Course');
        $this->resources->sync($a, 'stripe_product', [$product->id]);
        $buyer = $this->subscriberOn([]);
        $transaction = $this->paidStripeTransaction($product);
        [$sale] = $this->uncreditedSale($buyer, ['source' => 'stripe', 'source_id' => (string) $transaction->id]);

        $this->clickOn($this->sentCampaign([$this->listIn($b, 'B')->id]), $buyer);
        $this->assertSame(1, app(SaleAttribution::class)->attributePending($this->user->id));

        $this->assertSame($a->id, $sale->fresh()->brain_project_id);
    }

    public function test_a_shop_refund_that_credits_its_sale_first_carries_the_project(): void
    {
        $gapli = $this->project('GAPLI');
        $buyer = $this->subscriberOn([]);
        [$sale] = $this->uncreditedSale($buyer, ['source_id' => $this->user->id.':order-9']);
        $this->clickOn($this->sentCampaign([$this->listIn($gapli, 'GAPLI')->id]), $buyer);

        $refund = $this->ledger->recordOrderRefund($this->user, 'woocommerce', 'order-9', 100);

        $this->assertSame($gapli->id, $sale->fresh()->brain_project_id);
        $this->assertSame($gapli->id, $refund->fresh()->brain_project_id);
    }

    public function test_a_failing_project_step_does_not_stop_the_sale_or_its_refund(): void
    {
        $gapli = $this->project('GAPLI');
        $buyer = $this->subscriberOn([]);
        $message = $this->sentCampaign([$this->listIn($gapli, 'GAPLI')->id]);
        $this->clickOn($message, $buyer);
        $transaction = $this->paidStripeTransaction($this->stripeProduct('Course'), [
            'customer_email' => $buyer->email, 'status' => 'refunded', 'amount_refunded' => 1000,
        ]);
        $this->failingProjectStep();
        Log::spy();

        $created = $this->ledger->syncTransaction($transaction);

        $this->assertSame([RevenueEvent::KIND_SALE, RevenueEvent::KIND_REFUND], array_column($created, 'kind'));
        $sale = $created[0]->fresh();
        $this->assertSame($message->id, $sale->attributed_message_id);
        $this->assertSame([1000, -1000], RevenueEvent::orderBy('id')->pluck('amount')->all());
        $this->assertNull($sale->brain_project_id);
        Log::shouldHaveReceived('warning')->withArgs(fn (string $text, array $context) => $text === 'SaleProject: sale not settled'
            && $context['entry_id'] === $sale->id && $context['exception'] === RuntimeException::class);
    }

    public function test_a_failing_project_step_does_not_undo_or_hide_a_later_credit(): void
    {
        $gapli = $this->project('GAPLI');
        $buyer = $this->subscriberOn([]);
        [$sale] = $this->uncreditedSale($buyer);
        $sale->forceFill(['brain_project_id' => $gapli->id])->save();
        $message = $this->sentCampaign([]);
        $this->clickOn($message, $buyer);
        $this->failingProjectStep();
        Log::spy();

        $this->assertSame(1, app(SaleAttribution::class)->attributePending($this->user->id));

        $this->assertSame($message->id, $sale->fresh()->attributed_message_id);
        // The row keeps the project it had
        $this->assertSame($gapli->id, $sale->fresh()->brain_project_id);
        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $text, array $context) => $text === 'SaleProject: sale not settled'
            && $context['entry_id'] === $sale->id);
        Log::shouldNotHaveReceived('warning', fn (string $text) => $text === 'SaleAttribution: entry not attributed');
    }

    /** MySQL has undone the whole transaction by then: the caller has to start it over. */
    public function test_a_deadlock_inside_a_transaction_is_left_to_the_transaction(): void
    {
        $this->project('GAPLI');
        $transaction = $this->paidStripeTransaction($this->stripeProduct('Course'));
        $this->failingProjectStep('Deadlock found when trying to get lock');

        $this->assertThrows(
            fn () => DB::transaction(fn () => $this->ledger->syncTransaction($transaction)),
            RuntimeException::class,
        );
    }

    private function failingProjectStep(string $error = 'unknown column'): void
    {
        $this->app->bind(SaleProject::class, fn () => throw new RuntimeException($error));
    }

    /**
     * A sale written before anybody looked for its campaign, with one refund.
     *
     * @return array{0: RevenueEvent, 1: RevenueEvent}
     */
    private function uncreditedSale(Subscriber $buyer, array $attributes = []): array
    {
        $sale = RevenueEvent::create($attributes + [
            'user_id' => $this->user->id, 'source' => 'woocommerce', 'source_id' => 'by-hand-'.++$this->sequence,
            'subscriber_id' => $buyer->id, 'amount' => 1000, 'currency' => 'PLN', 'occurred_at' => now(),
        ]);
        $refund = RevenueEvent::create([
            'user_id' => $this->user->id, 'source' => $sale->source, 'source_id' => $sale->source_id.':refund:1',
            'kind' => RevenueEvent::KIND_REFUND, 'refund_of_id' => $sale->id, 'subscriber_id' => $buyer->id,
            'amount' => -500, 'currency' => 'PLN', 'occurred_at' => now(),
        ]);

        return [$sale, $refund];
    }

    public function test_a_sale_without_a_contact_has_a_project_only_when_the_campaign_has_one(): void
    {
        [$a, $b] = [$this->project('A'), $this->project('B')];
        [$listA, $listB] = [$this->listIn($a, 'A'), $this->listIn($b, 'B')];
        $sale = fn (Message $message) => RevenueEvent::create([
            'user_id' => $this->user->id, 'source' => 'woocommerce', 'source_id' => 'by-hand-'.++$this->sequence,
            'amount' => 1000, 'currency' => 'PLN', 'occurred_at' => now(), 'attributed_message_id' => $message->id,
        ]);

        $this->assertSame($a->id, app(SaleProject::class)->settle($sale($this->sentCampaign([$listA->id]))));
        $this->assertNull(app(SaleProject::class)->settle($sale($this->sentCampaign([$listA->id, $listB->id]))));
    }

    public function test_an_account_without_projects_gets_its_rows_as_before(): void
    {
        $list = $this->listIn(null, 'Everyone');
        $buyer = $this->subscriberOn([$list->id]);
        $this->clickOn($this->sentCampaign([$list->id]), $buyer);
        $transaction = $this->paidStripeTransaction($this->stripeProduct('Course'), ['customer_email' => $buyer->email]);

        $queries = $this->projectQueries(function () use ($transaction) {
            [$sale] = $this->ledger->syncTransaction($transaction);
            $this->ledger->syncTransaction($this->refunded($sale));
            $this->ledger->syncTransaction($transaction->fresh());
        });

        // One look for the user's projects, and nothing else about them is read or written
        $this->assertCount(1, $queries);
        $this->assertStringContainsString('brain_projects', $queries[0]);
        $this->assertSame([null, null], RevenueEvent::orderBy('id')->pluck('brain_project_id')->all());
        $this->assertArrayNotHasKey('brain_project_id', RevenueEvent::sales()->sole()->toArray());
    }

    /** @return list<string> the SQL run by $work that touches projects */
    private function projectQueries(Closure $work): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $work();
        DB::disableQueryLog();

        return array_values(array_filter(
            array_column(DB::getQueryLog(), 'query'),
            // The ledger's own inserts and copies name the column; only reads and changes of projects count
            fn (string $sql) => str_contains($sql, 'brain_project') && ! str_starts_with($sql, 'insert'),
        ));
    }

    private function stripeProduct(string $name): StripeProduct
    {
        return StripeProduct::create(['user_id' => $this->user->id, 'name' => $name, 'price' => 1000, 'currency' => 'PLN']);
    }

    private function paidStripeTransaction(StripeProduct $product, array $attributes = []): LedgerTransaction
    {
        return StripeTransaction::create($attributes + [
            'user_id' => $this->user->id, 'stripe_product_id' => $product->id,
            'amount' => 1000, 'currency' => 'PLN', 'status' => 'completed',
        ]);
    }

    /** The sale's transaction as the gateway reports it after a refund. */
    private function refunded(RevenueEvent $sale, int $amount = 1000): LedgerTransaction
    {
        $transaction = StripeTransaction::findOrFail((int) $sale->source_id);
        $transaction->update(['status' => $amount < 1000 ? 'completed' : 'refunded', 'amount_refunded' => $amount]);

        return $transaction;
    }

    /** @param  int[]  $listIds */
    private function sentCampaign(array $listIds, ?User $sender = null): Message
    {
        $message = Message::factory()->create(['user_id' => ($sender ?? $this->user)->id, 'status' => 'sent']);
        $message->contactLists()->attach($listIds);

        return $message;
    }

    /** @param  int[]  $listIds */
    private function subscriberOn(array $listIds, string $status = 'active'): Subscriber
    {
        $subscriber = Subscriber::factory()->create(['user_id' => $this->user->id]);
        $subscriber->contactLists()->attach($listIds, ['status' => $status, 'subscribed_at' => now()]);

        return $subscriber;
    }

    private function clickOn(Message $message, Subscriber $contact): void
    {
        EmailClick::create([
            'message_id' => $message->id, 'subscriber_id' => $contact->id,
            'url' => 'https://example.com/offer', 'clicked_at' => now()->subDays(2),
        ]);
    }

    private function shopOrderAfterClickOn(Message $message, ?Subscriber $buyer = null): RevenueEvent
    {
        $buyer ??= $this->subscriberOn([]);
        $this->clickOn($message, $buyer);

        return $this->ledger->recordOrder(
            $this->user,
            RevenueEvent::SOURCE_WOOCOMMERCE,
            'order-'.++$this->sequence,
            1000,
            'PLN',
            $buyer->email,
            $buyer->id,
        )->fresh();
    }
}

<?php

namespace Tests\Feature\Sales;

use App\Models\EmailClick;
use App\Models\Funnel;
use App\Models\FunnelGoalConversion;
use App\Models\FunnelStep;
use App\Models\FunnelSubscriber;
use App\Models\Message;
use App\Models\PolarTransaction;
use App\Models\RevenueEvent;
use App\Models\Setting;
use App\Models\StripeProduct;
use App\Models\StripeTransaction;
use App\Models\Subscriber;
use App\Models\TpayTransaction;
use App\Models\User;
use App\Services\Brain\RevenueEventService;
use App\Services\Sales\BuyerMatcher;
use App\Services\Sales\LedgerTransaction;
use App\Services\Sales\SaleAttribution;
use App\Services\Sales\SalesLedger;
use Carbon\CarbonInterface;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\PendingCommand;
use RuntimeException;
use Tests\TestCase;

class SyncSalesLedgerCommandTest extends TestCase
{
    use RefreshDatabase;

    private const MARKER = 'sales_ledger_catchup_at';

    // --- Transactions ---

    public function test_ledger_does_not_stall_past_id_599(): void
    {
        $owner = User::factory()->create();
        $transactions = $entries = [];
        foreach (range(99, 600) as $id) {
            $transactions[] = [
                'id' => $id,
                'user_id' => $owner->id,
                'amount' => 1000,
                'currency' => 'PLN',
                'status' => 'completed',
                'created_at' => now(),
                'updated_at' => now(),
            ];
            if ($id < 600) {
                $entries[] = [
                    'user_id' => $owner->id,
                    'source' => 'stripe',
                    'source_id' => (string) $id,
                    'amount' => 1000,
                    'currency' => 'PLN',
                    'occurred_at' => now(),
                ];
            }
        }
        StripeTransaction::insert($transactions);
        RevenueEvent::insert($entries);

        $this->sync();

        $this->assertSame(502, RevenueEvent::count());
        $this->assertTrue(RevenueEvent::where('source_id', '600')->exists());
    }

    public function test_late_payment_with_a_lower_id_is_booked(): void
    {
        $owner = User::factory()->create();
        $late = $this->tpay($owner, ['id' => 5, 'status' => 'pending']);
        $this->tpay($owner, ['id' => 6]);
        $this->sync();
        $this->assertSame(['6'], RevenueEvent::pluck('source_id')->all());

        $late->update(['status' => 'completed']);
        $this->sync();

        $this->assertSame(['6', '5'], RevenueEvent::orderBy('id')->pluck('source_id')->all());
    }

    public function test_first_run_catches_up_old_transactions(): void
    {
        $owner = User::factory()->create();
        $this->daysAgo(100, fn () => $this->stripe($owner));
        $this->travelTo('2026-12-28 12:00:00');

        $this->sync()->expectsOutputToContain('1 entries added');

        $this->assertSame(1, RevenueEvent::count());
        $this->assertSame('2026-12-28T12:00:00+00:00', Setting::where('key', self::MARKER)->value('value'));
    }

    public function test_later_runs_look_three_days_back(): void
    {
        $owner = User::factory()->create();
        $this->sync();
        $old = $this->daysAgo(100, fn () => $this->stripe($owner));
        $recent = $this->daysAgo(1, fn () => $this->stripe($owner));

        $this->sync();
        $this->assertSame([(string) $recent->id], RevenueEvent::pluck('source_id')->all());

        $this->sync(['--all' => true]);
        $this->assertSame(
            [(string) $recent->id, (string) $old->id],
            RevenueEvent::orderBy('id')->pluck('source_id')->all()
        );
    }

    public function test_days_option_sets_how_far_back_to_look_and_is_at_least_one(): void
    {
        $owner = User::factory()->create();
        $this->sync();
        $this->daysAgo(5, fn () => $this->stripe($owner));
        $this->travel(-12)->hours();
        $this->stripe($owner);
        $this->travelBack();

        $this->sync(['--days' => '0']);
        $this->assertSame(1, RevenueEvent::count());

        $this->sync(['--days' => '7']);
        $this->assertSame(2, RevenueEvent::count());
    }

    public function test_refund_done_outside_the_webhook_is_picked_up(): void
    {
        $transaction = $this->polar(User::factory()->create());
        $this->sync();

        $transaction->update(['metadata' => ['refunded_amount' => 2000]]);
        $this->sync();

        $this->assertSame([5000, -2000], RevenueEvent::orderBy('id')->pluck('amount')->all());
    }

    public function test_repeated_run_changes_nothing(): void
    {
        $owner = User::factory()->create();
        $this->polar($owner, ['customer_email' => 'ewa@example.com', 'metadata' => ['refunded_amount' => 2000]]);
        $this->conversion($owner, 250);
        $this->sync();
        $snapshot = fn () => RevenueEvent::orderBy('id')->get()
            ->map(fn (RevenueEvent $entry) => collect($entry->getAttributes())->except(['buyer_checked_at', 'updated_at'])->all())
            ->all();
        $before = $snapshot();
        $this->travel(5)->minutes();

        $this->sync()->expectsOutputToContain('0 entries added');

        $this->assertCount(3, $before);
        $this->assertSame($before, $snapshot());
    }

    public function test_archived_product_keeps_its_name_on_past_sales(): void
    {
        $owner = User::factory()->create();
        $product = StripeProduct::create(['user_id' => $owner->id, 'name' => 'Course', 'price' => 1000, 'currency' => 'PLN']);
        $this->stripe($owner, ['stripe_product_id' => $product->id]);
        $product->delete();

        $this->sync();

        $this->assertSame('Course', RevenueEvent::sole()->product_name);
    }

    // --- Errors ---

    public function test_one_broken_row_does_not_stop_the_run(): void
    {
        $owner = User::factory()->create();
        $broken = $this->stripe($owner);
        $healthy = $this->stripe($owner);
        $this->app->bind(SalesLedger::class, fn ($app) => new class($app->make(BuyerMatcher::class), $app->make(SaleAttribution::class), (string) $broken->id) extends SalesLedger {
            public function __construct(BuyerMatcher $buyers, SaleAttribution $attribution, private string $brokenId)
            {
                parent::__construct($buyers, $attribution);
            }

            public function syncTransaction(LedgerTransaction $transaction): array
            {
                if ((string) $transaction->getKey() === $this->brokenId) {
                    throw new RuntimeException('values of anna@example.com', 7);
                }

                return parent::syncTransaction($transaction);
            }
        });
        Log::spy();

        $this->sync();

        $this->assertSame([(string) $healthy->id], RevenueEvent::pluck('source_id')->all());
        $this->assertTrue(Setting::where('key', self::MARKER)->exists());
        Log::shouldHaveReceived('warning')->once()->withArgs(
            fn (string $message, array $context) => $context === [
                'source' => 'stripe',
                'transaction_id' => $broken->id,
                'exception' => RuntimeException::class,
                'code' => 7,
            ]
        );
    }

    public function test_catch_up_that_could_not_finish_is_started_over(): void
    {
        $this->app->bind(SalesLedger::class, fn ($app) => new class($app->make(BuyerMatcher::class), $app->make(SaleAttribution::class)) extends SalesLedger {
            public function syncDeclaredGoals(?CarbonInterface $since = null, ?int $userId = null): array
            {
                throw new RuntimeException('table cannot be read');
            }
        });

        $this->assertThrows(fn () => $this->artisan('sales:sync-ledger')->run(), RuntimeException::class);

        $this->assertFalse(Setting::where('key', self::MARKER)->exists());
    }

    public function test_catch_up_that_booked_nothing_is_not_marked_as_done(): void
    {
        $this->daysAgo(100, fn () => $this->stripe(User::factory()->create()));
        // As on tables that are behind: every row fails and is skipped, then the run itself fails
        $this->app->bind(SalesLedger::class, fn ($app) => new class($app->make(BuyerMatcher::class), $app->make(SaleAttribution::class)) extends SalesLedger {
            public function syncTransaction(LedgerTransaction $transaction): array
            {
                throw new RuntimeException('unknown column');
            }

            public function attachLateBuyers(int $limit = 200): int
            {
                throw new RuntimeException('unknown column');
            }
        });

        $this->assertThrows(fn () => $this->artisan('sales:sync-ledger')->run(), RuntimeException::class);
        $this->assertFalse(Setting::where('key', self::MARKER)->exists());

        $this->app->bind(SalesLedger::class);
        $this->sync()->expectsOutputToContain('1 entries added');
        $this->assertTrue(Setting::where('key', self::MARKER)->exists());
    }

    public function test_catch_up_is_not_done_before_the_sales_are_credited(): void
    {
        $this->app->bind(SaleAttribution::class, fn ($app) => new class($app->make(BuyerMatcher::class)) extends SaleAttribution {
            public function attributePending(?int $userId = null, int $limit = 500): int
            {
                throw new RuntimeException('down');
            }
        });

        $this->assertThrows(fn () => $this->artisan('sales:sync-ledger')->run(), RuntimeException::class);

        $this->assertFalse(Setting::where('key', self::MARKER)->exists());
    }

    public function test_rows_that_could_not_be_recorded_are_counted_in_the_output(): void
    {
        $owner = User::factory()->create();
        $this->stripe($owner);
        $this->conversion($owner, 250);
        $this->polar($owner);
        RevenueEvent::creating(function (RevenueEvent $entry) {
            if ($entry->source !== RevenueEvent::SOURCE_POLAR) {
                throw new RuntimeException('down');
            }
        });

        $this->sync()->expectsOutput(
            'Sales ledger: 1 entries added, 0 given a buyer, 0 sales left over from earlier credited to an e-mail.'
            . ' 2 could not be recorded, see the application log.'
        );
    }

    public function test_output_counts_only_left_over_sales_as_credited(): void
    {
        $owner = User::factory()->create();
        $contact = $this->contact($owner, 'anna@example.com');
        $this->click($owner, $contact);
        $this->entry($owner, 'earlier', ['source' => 'woocommerce', 'subscriber_id' => $contact->id]);
        $this->stripe($owner, ['customer_email' => 'anna@example.com']); // credited as it is booked

        $this->sync()->expectsOutput(
            'Sales ledger: 1 entries added, 0 given a buyer, 1 sales left over from earlier credited to an e-mail.'
        );

        $this->assertSame(2, RevenueEvent::attributed()->count());
    }

    public function test_one_entry_that_cannot_be_attributed_does_not_stop_the_others(): void
    {
        $owner = User::factory()->create();
        $broken = $this->entry($owner, '1');
        $healthy = $this->entry($owner, '2');
        $this->app->bind(SaleAttribution::class, fn ($app) => new class($app->make(BuyerMatcher::class), $broken->id) extends SaleAttribution {
            public function __construct(BuyerMatcher $buyers, private int $brokenId)
            {
                parent::__construct($buyers);
            }

            public function attribute(RevenueEvent $event): bool
            {
                if ($event->id === $this->brokenId) {
                    throw new RuntimeException('down');
                }

                return parent::attribute($event);
            }
        });

        $this->sync();

        $this->assertNull($broken->refresh()->attribution_type);
        $this->assertSame(RevenueEvent::ATTRIBUTION_NONE, $healthy->refresh()->attribution_type);
    }

    // --- Late buyers ---

    public function test_buyer_who_joins_later_is_attached(): void
    {
        $owner = User::factory()->create();
        $this->polar($owner, ['customer_email' => 'ewa@example.com', 'metadata' => ['refunded_amount' => 2000]]);
        $this->sync();
        [$sale, $refund] = RevenueEvent::orderBy('id')->get()->all();
        $this->assertNull($sale->subscriber_id);
        $this->contact(User::factory()->create(), 'ewa@example.com');
        $contact = $this->contact($owner, 'Ewa@Example.com');
        $this->travel(5)->minutes();

        $this->sync()->expectsOutputToContain('2 given a buyer');

        foreach ([$sale, $refund] as $before) {
            $after = $before->fresh();
            $this->assertSame($contact->id, $after->subscriber_id);
            $this->assertSame(RevenueEvent::ATTRIBUTION_NONE, $after->attribution_type);
            $this->assertEquals($before->attributed_at, $after->attributed_at);
            $this->assertNull($after->attributed_message_id);
        }
        $this->assertNotNull($sale->fresh()->buyer_checked_at);
    }

    public function test_sale_is_attached_together_with_its_refunds(): void
    {
        $owner = User::factory()->create();
        $sale = $this->entry($owner, '1', ['customer_email' => 'ewa@example.com', 'buyer_checked_at' => now()]);
        $refund = $this->entry($owner, '1:refund:100', [
            'customer_email' => 'ewa@example.com',
            'kind' => RevenueEvent::KIND_REFUND,
            'refund_of_id' => $sale->id,
            'amount' => -100,
        ]);
        $contact = $this->contact($owner, 'ewa@example.com');

        // Only the refund fits in the limit: it was never checked
        $this->assertSame(2, app(SalesLedger::class)->attachLateBuyers(1));

        $this->assertSame($contact->id, $sale->refresh()->subscriber_id);
        $this->assertSame($contact->id, $refund->refresh()->subscriber_id);
        $this->assertNotNull($refund->buyer_checked_at);
    }

    public function test_entries_checked_longest_ago_come_first(): void
    {
        $owner = User::factory()->create();
        $recent = $this->entry($owner, '1', ['customer_email' => 'a@example.com', 'buyer_checked_at' => now()->subHour()]);
        $old = $this->entry($owner, '2', ['customer_email' => 'b@example.com', 'buyer_checked_at' => now()->subDay()]);
        $never = $this->entry($owner, '3', ['customer_email' => 'c@example.com']);
        $alsoNever = $this->entry($owner, '4', ['customer_email' => 'd@example.com']);
        $this->travel(1)->minutes();
        $checked = fn () => RevenueEvent::where('buyer_checked_at', now()->startOfSecond())->orderBy('id')->pluck('id')->all();

        foreach ([$never, $alsoNever, $old, $recent] as $next) {
            app(SalesLedger::class)->attachLateBuyers(1);
            $this->assertSame([$next->id], $checked());
            $this->travel(1)->minutes();
        }
    }

    public function test_entries_without_an_address_and_declared_values_are_not_checked(): void
    {
        $owner = User::factory()->create();
        $this->entry($owner, '1');
        $this->entry($owner, '2', ['customer_email' => '']);
        $this->entry($owner, '3', ['customer_email' => '   ']);
        $this->entry($owner, '4', ['customer_email' => 'a@example.com', 'kind' => RevenueEvent::KIND_DECLARED]);

        $this->assertSame(0, app(SalesLedger::class)->attachLateBuyers());

        $this->assertSame(0, RevenueEvent::whereNotNull('buyer_checked_at')->count());
    }

    public function test_one_address_that_cannot_be_matched_does_not_stop_the_others(): void
    {
        $owner = User::factory()->create();
        $broken = $this->entry($owner, '1', ['customer_email' => 'broken@example.com']);
        $healthy = $this->entry($owner, '2', ['customer_email' => 'ewa@example.com']);
        $contact = $this->contact($owner, 'ewa@example.com');
        $this->app->bind(BuyerMatcher::class, fn () => new class extends BuyerMatcher {
            public function match(int $ownerUserId, ?string $email): ?int
            {
                if ($email === 'broken@example.com') {
                    throw new RuntimeException('down');
                }

                return parent::match($ownerUserId, $email);
            }
        });

        $this->assertSame(1, app(SalesLedger::class)->attachLateBuyers());

        $this->assertSame($contact->id, $healthy->refresh()->subscriber_id);
        $this->assertNotNull($broken->refresh()->buyer_checked_at);
    }

    // --- Plans, schedule, Brain ---

    public function test_runs_for_accounts_without_gold(): void
    {
        $owner = User::factory()->create(); // no licence: SILVER
        $contact = $this->contact($owner, 'anna@example.com');
        $message = $this->click($owner, $contact);
        $this->stripe($owner, ['customer_email' => 'anna@example.com']);

        $this->sync();

        $sale = RevenueEvent::sole();
        $this->assertSame(RevenueEvent::ATTRIBUTION_LAST_CLICK, $sale->attribution_type);
        $this->assertSame($message->id, $sale->attributed_message_id);
    }

    public function test_is_scheduled_every_five_minutes_on_every_plan(): void
    {
        $events = collect(app(Schedule::class)->events())
            ->filter(fn ($event) => str_contains((string) $event->command, 'sales:sync-ledger'));

        $this->assertCount(1, $events);
        $event = $events->first();
        $this->assertSame('*/5 * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertSame(60, $event->expiresAt); // minutes a killed run can hold the lock
        $this->assertTrue($event->runInBackground);
        $this->assertTrue($event->filtersPass($this->app)); // no licence here
    }

    public function test_brain_schedule_still_reports_counts(): void
    {
        $owner = User::factory()->create();
        $this->stripe($owner);
        $this->daysAgo(10, fn () => $this->stripe($owner));
        $this->stripe(User::factory()->create());
        $this->entry($owner, 'earlier', ['source' => 'woocommerce']);

        $result = app(RevenueEventService::class)->syncForUser($owner);

        $this->assertSame(['imported' => 1, 'attributed' => 0], $result);
        $this->assertSame(2, RevenueEvent::count());
        $this->assertSame(0, RevenueEvent::unattributed()->count());
    }

    // --- Helpers ---

    private function sync(array $options = []): PendingCommand
    {
        return $this->artisan('sales:sync-ledger', $options)->assertSuccessful();
    }

    private function daysAgo(int $days, \Closure $callback): mixed
    {
        $now = Carbon::getTestNow();
        $this->travel(-$days)->days();
        $result = $callback();
        Carbon::setTestNow($now);

        return $result;
    }

    private function contact(User $user, string $email): Subscriber
    {
        return Subscriber::factory()->create(['user_id' => $user->id, 'email' => $email]);
    }

    /** A click yesterday on a message of the given user. */
    private function click(User $sender, Subscriber $contact): Message
    {
        $message = Message::factory()->create(['user_id' => $sender->id]);
        EmailClick::create([
            'message_id' => $message->id,
            'subscriber_id' => $contact->id,
            'url' => 'https://example.com/offer',
            'clicked_at' => now()->subDay(),
        ]);

        return $message;
    }

    private function entry(User $owner, string $sourceId, array $attributes = []): RevenueEvent
    {
        return RevenueEvent::create($attributes + [
            'user_id' => $owner->id,
            'source' => 'stripe',
            'source_id' => $sourceId,
            'amount' => 1000,
            'currency' => 'PLN',
            'occurred_at' => now(),
        ]);
    }

    private function conversion(User $owner, int $value): void
    {
        $funnel = Funnel::factory()->create(['user_id' => $owner->id]);
        $step = FunnelStep::factory()->create(['funnel_id' => $funnel->id]);
        $subscriber = $this->contact($owner, 'goal@example.com');
        $enrolled = FunnelSubscriber::create(['funnel_id' => $funnel->id, 'subscriber_id' => $subscriber->id]);
        FunnelGoalConversion::create([
            'funnel_id' => $funnel->id,
            'subscriber_id' => $subscriber->id,
            'funnel_subscriber_id' => $enrolled->id,
            'funnel_step_id' => $step->id,
            'goal_name' => 'Purchase',
            'goal_type' => 'purchase',
            'value' => $value,
            'converted_at' => now(),
        ]);
    }

    private function stripe(User $user, array $attributes = []): StripeTransaction
    {
        return StripeTransaction::create($attributes + [
            'user_id' => $user->id,
            'amount' => 1000,
            'currency' => 'PLN',
            'status' => 'completed',
        ]);
    }

    private function polar(User $user, array $attributes = []): PolarTransaction
    {
        return PolarTransaction::create($attributes + [
            'user_id' => $user->id,
            'amount' => 5000,
            'currency' => 'USD',
            'status' => 'completed',
            'type' => 'one_time',
        ]);
    }

    private function tpay(User $user, array $attributes = []): TpayTransaction
    {
        return tap((new TpayTransaction())->forceFill($attributes + [
            'user_id' => $user->id,
            'customer_email' => 'buyer@example.com',
            'amount' => 7000,
            'currency' => 'PLN',
            'status' => 'completed',
        ]))->save();
    }
}

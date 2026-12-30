<?php

namespace Tests\Feature\Stripe;

use App\Jobs\DispatchWebhookJob;
use App\Jobs\ImportStripeHistory;
use App\Jobs\ReconcileStripeConnection;
use App\Models\RevenueEvent;
use App\Models\SalesFunnel;
use App\Models\Setting;
use App\Models\StripeConnection;
use App\Models\StripeEvent;
use App\Models\StripeProduct;
use App\Models\StripeTransaction;
use App\Models\User;
use App\Models\Webhook;
use App\Services\AffiliateConversionService;
use App\Services\SalesFunnelService;
use App\Services\Stripe\StripeHistoryImport;
use App\Services\Stripe\StripePayments;
use App\Services\Stripe\StripeReconciliation;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Stripe\Checkout\Session;
use Tests\Feature\Stripe\Concerns\TalksToStripe;
use Tests\TestCase;

/**
 * One Stripe account is one connection. Where its key cannot say whose it is, two
 * connections may still lead to one account: a payment is then stored and sold once.
 */
class StripeAccountUnderTwoConnectionsTest extends TestCase
{
    use RefreshDatabase;
    use TalksToStripe;

    private const OWN = 'own';

    private const OTHER = 'other';

    private User $owner;

    /** Sells the product. */
    private StripeConnection $own;

    /** Leads to the same Stripe account. */
    private StripeConnection $other;

    private StripeProduct $product;

    private MockInterface $affiliates;

    private MockInterface $funnels;

    /** @var array<string, string> the Stripe account by key; a key that is not here may not tell */
    private array $accounts = [];

    /** @var list<array> what the account has at Stripe */
    private array $charges = [];

    /** @var list<array> */
    private array $sessions = [];

    private bool $isSubscription = false;

    /** @var Closure|null gets the path before the answer is made */
    private ?Closure $whileAsked = null;

    private int $events = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(now()->startOfSecond());
        Sleep::fake();
        $this->withoutVite();
        config(['services.stripe' => []]);
        Queue::fake([DispatchWebhookJob::class, ImportStripeHistory::class]);
        $this->owner = User::factory()->create();
        $this->own = $this->stripeConnection(['user_id' => $this->owner->id, 'secret_key' => 'sk_test_own']);
        $this->product = StripeProduct::create([
            'user_id' => $this->owner->id,
            'stripe_connection_id' => $this->own->id,
            'name' => 'Course',
            'price' => 10000,
            'currency' => 'PLN',
            'sales_funnel_id' => SalesFunnel::create(['user_id' => $this->owner->id, 'name' => 'Course funnel'])->id,
        ]);
        Webhook::create([
            'user_id' => $this->owner->id,
            'name' => 'Shop',
            'url' => 'https://example.com/hook',
            'events' => ['stripe.purchase_completed', 'stripe.payment_refunded'],
            'is_active' => true,
        ]);
        $this->affiliates = $this->spy(AffiliateConversionService::class);
        $this->funnels = $this->spy(SalesFunnelService::class);

        $this->stripeAnswers(function (string $method, string $url, array $params, array $headers) {
            $path = parse_url($url, PHP_URL_PATH);
            $key = str_replace('Authorization: Bearer ', '', current(preg_grep('/^Authorization:/', $headers)));
            if ($this->whileAsked) {
                ($this->whileAsked)($path);
            }

            return match ($path) {
                '/v1/account' => isset($this->accounts[$key])
                    ? [json_encode(['id' => $this->accounts[$key], 'object' => 'account']), 200, []]
                    : $this->stripeError(403),
                '/v1/balance' => [json_encode(['object' => 'balance']), 200, []],
                '/v1/charges' => $this->stripeList($this->charges),
                '/v1/checkout/sessions' => $this->stripeList($this->sessions),
                '/v1/refunds', '/v1/customers', '/v1/subscriptions' => $this->stripeList([]),
                '/v1/invoice_payments' => $this->stripeList($this->isSubscription ? [[
                    'id' => 'inpay_1', 'object' => 'invoice_payment', 'invoice' => $this->invoice(),
                ]] : []),
                '/v1/customers/cus_1' => [json_encode(['id' => 'cus_1', 'object' => 'customer', 'email' => 'anna@example.com']), 200, []],
                '/oauth/token' => [json_encode([
                    'access_token' => 'sk_test_access', 'livemode' => false, 'stripe_user_id' => 'acct_1',
                ]), 200, []],
                default => $this->fail("Stripe was asked for something: {$path}"),
            };
        });
    }

    // --- Events that reach both connections ---

    /** @param list<array{string, string}> $steps which connection gets which event */
    #[DataProvider('orders')]
    public function test_payment_reported_to_both_connections_is_one_sale(array $steps, bool $isSubscription): void
    {
        $this->isSubscription = $isSubscription;
        $this->connectTwice();

        foreach ($steps as [$connection, $what]) {
            $this->send($connection, $what);
        }

        $this->assertOneSaleOfTheProduct();
    }

    public static function orders(): array
    {
        $orders = [
            'the other one first' => [[self::OTHER, 'charge'], [self::OWN, 'charge'], [self::OWN, 'session']],
            'the seller first' => [[self::OWN, 'charge'], [self::OTHER, 'charge'], [self::OWN, 'session']],
            'the checkout in between' => [[self::OTHER, 'charge'], [self::OWN, 'session'], [self::OWN, 'charge']],
            'the checkout first' => [[self::OWN, 'session'], [self::OTHER, 'charge'], [self::OWN, 'charge']],
            'everything twice' => [
                [self::OTHER, 'charge'], [self::OTHER, 'session'], [self::OWN, 'charge'], [self::OWN, 'session'],
                [self::OTHER, 'charge'], [self::OTHER, 'session'], [self::OWN, 'charge'], [self::OWN, 'session'],
            ],
        ];
        $cases = [];
        foreach ($orders as $name => $steps) {
            $cases["{$name}, one-time"] = [$steps, false];
            $cases["{$name}, subscription"] = [$steps, true];
        }

        return $cases;
    }

    /** @param list<string> $reportedTo the connections that get the event of the refund */
    #[DataProvider('refunds')]
    public function test_refund_is_booked_and_announced_once(string $paidFirstAt, array $reportedTo): void
    {
        $this->connectTwice();
        $this->send($paidFirstAt, 'charge');
        $this->send($paidFirstAt === self::OWN ? self::OTHER : self::OWN, 'charge');
        $this->send(self::OWN, 'session');

        foreach ($reportedTo as $connection) {
            $this->send($connection, 'refund');
        }

        $sale = RevenueEvent::query()->sales()->sole();
        $refund = RevenueEvent::query()->refunds()->sole();
        $this->assertSame([$sale->id, -10000, 'Course'], [$refund->refund_of_id, $refund->amount, $refund->product_name]);
        $this->assertSame('refunded', StripeTransaction::sole()->status);
        $this->assertSame(['stripe.purchase_completed', 'stripe.payment_refunded'], $this->announced());
        $this->affiliates->shouldHaveReceived('recordRefund')->once();
    }

    public static function refunds(): array
    {
        $cases = [];
        foreach ([self::OWN, self::OTHER] as $paidFirstAt) {
            foreach ([[self::OWN], [self::OTHER], [self::OWN, self::OTHER], [self::OTHER, self::OWN]] as $reportedTo) {
                $cases["paid at {$paidFirstAt}, refunded at " . implode(' and ', $reportedTo)] = [$paidFirstAt, $reportedTo];
            }
        }

        return $cases;
    }

    public function test_checkout_stored_by_the_other_connection_during_a_question_to_stripe_is_not_doubled(): void
    {
        $this->connectTwice();
        $this->whileAsked = function (string $path) {
            if ($path === '/v1/customers/cus_1') {
                $this->whileAsked = null;
                app(StripePayments::class)->recordCheckoutSession($this->own, Session::constructFrom($this->checkout()));
            }
        };

        $this->deliver($this->event('evt_1', 'charge.succeeded', [
            'billing_details' => ['email' => null, 'name' => null], 'customer' => 'cus_1',
        ] + $this->charge()), $this->other)->assertOk();

        $this->assertNull($this->whileAsked);
        $this->assertSame('cs_1', StripeTransaction::sole()->stripe_session_id);
        $this->assertSame(10000, (int) RevenueEvent::sole()->amount);
        $this->assertSkippedAsAnothers();
    }

    public function test_two_payments_of_one_invoice_under_two_connections_stay_two(): void
    {
        $this->isSubscription = true;
        $this->connectTwice();
        $this->send(self::OTHER, 'charge');

        $second = ['id' => 'ch_2', 'payment_intent' => 'pi_2'] + $this->charge();
        $this->deliver($this->event('evt_second', 'charge.succeeded', $second), $this->own)->assertOk();

        $this->assertSame(['ch_1', 'ch_2'], StripeTransaction::orderBy('id')->pluck('stripe_charge_id')->all());
        $this->assertSame(20000, (int) RevenueEvent::sum('amount'));
    }

    // --- Lists read by both connections ---

    public function test_check_with_stripe_of_both_connections_adds_nothing_and_differs_in_nothing(): void
    {
        $this->connectTwice();
        $this->send(self::OTHER, 'charge');
        $this->send(self::OWN, 'charge');
        $this->send(self::OWN, 'session');
        $this->charges = [$this->charge()];
        $this->sessions = [$this->checkout()];

        foreach ([$this->own, $this->other] as $connection) {
            $result = $this->reconcile($connection);
            $this->assertSame([0, false], [$result['added'], $result['differences']]);
        }

        $this->assertOneSaleOfTheProduct();
    }

    public function test_checkout_found_by_the_check_completes_the_payment_of_the_other_connection_once(): void
    {
        $this->connectTwice();
        $this->send(self::OTHER, 'charge');
        $this->charges = [$this->charge()];
        $this->sessions = [$this->checkout()];

        foreach ([$this->own, $this->other, $this->own] as $connection) {
            $result = $this->reconcile($connection);
            $this->assertSame([0, false], [$result['added'], $result['differences']]);
        }

        $this->assertOneSaleOfTheProduct();
    }

    public function test_refund_found_by_the_check_of_the_other_connection_is_booked_once_and_no_difference(): void
    {
        $this->connectTwice();
        $this->send(self::OWN, 'session');
        $this->send(self::OWN, 'charge');
        $this->charges = [$this->charge(refunded: true)];

        foreach ([$this->other, $this->own] as $connection) {
            $this->assertFalse($this->reconcile($connection)['differences']);
        }

        $this->assertSame([10000, -10000], RevenueEvent::orderBy('id')->pluck('amount')->all());
        $this->assertSame(['stripe.purchase_completed', 'stripe.payment_refunded'], $this->announced());
    }

    // --- Disconnected and added again ---

    public function test_account_added_again_comes_back_as_its_connection(): void
    {
        $this->isSubscription = true;
        $this->accounts = ['sk_test_own' => 'acct_1', 'sk_test_new' => 'acct_1'];
        $this->send(self::OWN, 'session');
        $this->charges = [$this->charge()];

        $this->disconnect($this->own);
        $this->assertSame('acct_1', $this->own->refresh()->stripe_account_id);
        $this->add('sk_test_new')->assertSessionHasNoErrors();

        $this->assertTrue(StripeConnection::sole()->isActive());
        $this->assertSame('sk_test_new', StripeConnection::sole()->secret_key);
        $this->assertTrue(app(StripeHistoryImport::class)->run(StripeConnection::sole()));
        $this->assertSame($this->product->id, StripeTransaction::sole()->stripe_product_id);
        $this->assertSame('ch_1', StripeTransaction::sole()->stripe_charge_id);
        $this->assertSame(10000, (int) RevenueEvent::sole()->amount);
    }

    public function test_history_read_by_a_new_connection_of_an_unknown_account_doubles_no_subscription(): void
    {
        $this->isSubscription = true;
        $this->send(self::OWN, 'session');
        $this->assertSame([null, 'in_1'], [StripeTransaction::sole()->stripe_payment_intent_id, StripeTransaction::sole()->stripe_invoice_id]);
        $this->charges = [$this->charge()];

        $this->disconnect($this->own);
        $this->add('sk_test_new')->assertSessionHasNoErrors();
        $added = StripeConnection::active()->sole();
        $this->assertNotSame($this->own->id, $added->id);
        $this->assertTrue(app(StripeHistoryImport::class)->run($added));

        $this->assertOneSaleOfTheProduct();
    }

    public function test_disconnecting_does_not_wait_for_what_the_key_can_say(): void
    {
        foreach ([401, 403, 500] as $status) {
            $connection = $this->stripeConnection(['user_id' => $this->owner->id, 'secret_key' => "sk_test_{$status}"]);
            $this->stripeAnswers(fn () => $this->stripeError($status));

            $this->disconnect($connection);

            $this->assertFalse($connection->refresh()->isActive());
            $this->assertNull($connection->stripe_account_id);
        }
    }

    public function test_second_connection_of_an_account_can_be_disconnected(): void
    {
        $this->accounts = ['sk_test_own' => 'acct_1'];
        $this->connectTwice(['stripe_account_id' => 'acct_1']);

        $this->disconnect($this->own);

        $this->assertFalse($this->own->refresh()->isActive());
        $this->assertTrue($this->other->refresh()->isActive());
    }

    // --- Adding what is connected already ---

    public function test_account_of_a_connection_that_did_not_know_it_is_not_added_again(): void
    {
        $this->accounts = ['sk_test_own' => 'acct_1', 'sk_test_new' => 'acct_1'];
        $this->own->update(['name' => 'Shop']);

        $this->add('sk_test_new')
            ->assertSessionHasErrors(['secret_key' => __('stripe.connection_duplicate_named', ['name' => 'Shop'])]);

        $this->assertSame('acct_1', StripeConnection::sole()->stripe_account_id);
        $this->assertSame('acct_1:test', StripeConnection::sole()->account_key);
        $this->assertSame('sk_test_own', StripeConnection::sole()->secret_key);
    }

    public function test_account_of_a_signed_in_connection_is_not_added_with_a_key(): void
    {
        $this->accounts = ['sk_test_new' => 'acct_1'];
        $this->own->update(['name' => 'Shop', 'mode' => 'oauth', 'stripe_account_id' => 'acct_1']);

        $this->add('sk_test_new')
            ->assertSessionHasErrors(['secret_key' => __('stripe.connection_duplicate_signed_in', ['name' => 'Shop'])]);
    }

    public function test_signing_in_to_an_account_connected_with_a_key_is_refused(): void
    {
        $this->accounts = ['sk_test_own' => 'acct_1'];
        $this->own->update(['name' => 'Shop']);

        $this->signIn()->assertSessionHas('error', __('stripe.connection_duplicate_named', ['name' => 'Shop']));

        $this->assertSame(['api_key', 'sk_test_own', 'acct_1'], [
            StripeConnection::sole()->mode, StripeConnection::sole()->secret_key, StripeConnection::sole()->stripe_account_id,
        ]);
    }

    public function test_signing_in_brings_a_disconnected_connection_back(): void
    {
        $this->accounts = ['sk_test_own' => 'acct_1'];
        $this->disconnect($this->own);

        $this->signIn()->assertSessionHas('success');

        $this->assertSame([$this->own->id, 'oauth'], [StripeConnection::sole()->id, StripeConnection::sole()->mode]);
        $this->assertTrue(StripeConnection::sole()->isActive());
    }

    // --- Two NetSendo accounts ---

    public function test_account_connected_by_another_netsendo_account_is_refused(): void
    {
        $this->accounts = ['sk_test_own' => 'acct_1', 'sk_test_new' => 'acct_1'];

        // Whose connection it is stays unsaid
        $this->add('sk_test_new', User::factory()->create())
            ->assertSessionHasErrors(['secret_key' => __('stripe.connection_duplicate')]);

        $this->assertSame($this->own->id, StripeConnection::sole()->id);
    }

    #[DataProvider('kinds')]
    public function test_payment_of_another_netsendo_account_is_left_to_it(bool $isSubscription): void
    {
        $this->isSubscription = $isSubscription;
        $stranger = User::factory()->create();
        $this->connectTwice(['user_id' => $stranger->id]);
        $this->send(self::OTHER, 'charge');
        $before = StripeTransaction::sole()->getAttributes();

        foreach (['session', 'charge', 'refund'] as $what) {
            $this->send(self::OWN, $what);
            $this->assertSkippedAsAnothers();
        }

        $this->assertSame($before, StripeTransaction::sole()->getAttributes());
        $this->assertSame([$stranger->id, 10000], [RevenueEvent::sole()->user_id, RevenueEvent::sole()->amount]);
        $this->assertSame([], $this->announced());
    }

    public static function kinds(): array
    {
        return ['one-time' => [false], 'subscription' => [true]];
    }

    // --- A connection learns its account ---

    public function test_each_run_learns_the_account_of_its_connection(): void
    {
        $this->accounts = ['sk_test_own' => 'acct_1', 'sk_test_other' => 'acct_2'];
        $this->connectTwice();
        $this->travel(5)->minutes();

        $this->reconcile($this->own);
        app(StripeHistoryImport::class)->run($this->other->fresh());

        foreach (['acct_1' => $this->own, 'acct_2' => $this->other] as $accountId => $connection) {
            $shown = $connection->updated_at;
            $connection->refresh();
            $this->assertSame([$accountId, "{$accountId}:test"], [$connection->stripe_account_id, $connection->account_key]);
            // To the page a newer one means that the keys changed
            $this->assertEquals($shown, $connection->updated_at);
        }

        $this->stripeRequests = [];
        $this->reconcile($this->own);
        $this->assertNotContains('/v1/account', array_map(fn (array $request) => parse_url($request['url'], PHP_URL_PATH), $this->stripeRequests));
    }

    public function test_run_goes_on_when_the_key_may_not_name_its_account(): void
    {
        $this->charges = [$this->charge()];

        $this->assertSame(1, $this->reconcile($this->own)['added']);
        $this->assertNull($this->own->refresh()->stripe_account_id);
    }

    public function test_account_of_a_disconnected_connection_can_be_learned(): void
    {
        $this->accounts = ['sk_test_own' => 'acct_1'];
        $this->connectTwice(['stripe_account_id' => 'acct_1', 'disconnected_at' => now()]);

        $this->reconcile($this->own);

        $this->assertSame('acct_1', $this->own->refresh()->stripe_account_id);
    }

    public function test_check_with_stripe_says_that_the_account_is_connected_twice(): void
    {
        $this->accounts = ['sk_test_own' => 'acct_1'];
        $this->connectTwice(['stripe_account_id' => 'acct_1']);
        $this->charges = [$this->charge()];

        rescue(fn () => ReconcileStripeConnection::dispatchSync($this->own->id), report: false);

        $this->assertSame('StripeAccountConnectedTwice', $this->own->refresh()->reconcile_result['error']);
        $this->assertNull($this->own->stripe_account_id);
        $this->assertSame(0, StripeTransaction::count());
        $this->assertCardSays('reconciliation');
    }

    public function test_import_that_ended_for_it_says_so_on_the_card(): void
    {
        $this->own->update(['history_state' => 'failed', 'history_error' => 'StripeAccountConnectedTwice']);

        $this->assertCardSays('history');
    }

    // --- Helpers ---

    private function connectTwice(array $attributes = []): void
    {
        $this->other = $this->stripeConnection($attributes + [
            'user_id' => $this->owner->id, 'secret_key' => 'sk_test_other', 'webhook_secret' => 'whsec_other',
        ]);
    }

    private function send(string $connection, string $what): void
    {
        [$type, $object] = match ($what) {
            'charge' => ['charge.succeeded', $this->charge()],
            'session' => ['checkout.session.completed', $this->checkout()],
            'refund' => ['charge.refunded', $this->charge(refunded: true)],
        };

        $this->deliver(
            $this->event('evt_' . ++$this->events, $type, $object),
            $connection === self::OWN ? $this->own : $this->other
        )->assertOk();
    }

    private function charge(bool $refunded = false): array
    {
        return [
            'id' => 'ch_1',
            'object' => 'charge',
            'amount' => 10000,
            'amount_captured' => 10000,
            'amount_refunded' => $refunded ? 10000 : 0,
            'billing_details' => ['email' => 'anna@example.com', 'name' => 'Anna Nowak'],
            'captured' => true,
            'created' => now()->subHour()->getTimestamp(),
            'currency' => 'pln',
            'customer' => null,
            'description' => null,
            'livemode' => false,
            'metadata' => [],
            'payment_intent' => 'pi_1',
            'receipt_email' => null,
            'refunded' => $refunded,
            'status' => 'succeeded',
        ];
    }

    private function checkout(): array
    {
        return [
            'id' => 'cs_1',
            'object' => 'checkout.session',
            'amount_total' => 10000,
            'created' => now()->subHour()->getTimestamp(),
            'currency' => 'pln',
            'customer' => null,
            'customer_details' => ['email' => 'anna@example.com', 'name' => 'Anna Nowak'],
            // The one of a subscription names the invoice, not the payment
            'invoice' => $this->isSubscription ? 'in_1' : null,
            'livemode' => false,
            'metadata' => ['netsendo_product_id' => (string) $this->product->id],
            'mode' => $this->isSubscription ? 'subscription' : 'payment',
            'payment_intent' => $this->isSubscription ? null : 'pi_1',
            'payment_status' => 'paid',
            'status' => 'complete',
            'subscription' => $this->isSubscription ? 'sub_1' : null,
        ];
    }

    private function invoice(): array
    {
        return [
            'id' => 'in_1',
            'object' => 'invoice',
            'billing_reason' => 'subscription_create',
            'lines' => ['object' => 'list', 'data' => [['id' => 'il_1', 'description' => '1 × Membership']]],
            'parent' => ['subscription_details' => ['subscription' => 'sub_1', 'metadata' => []]],
        ];
    }

    private function reconcile(StripeConnection $connection): array
    {
        return app(StripeReconciliation::class)->run($connection->fresh(), now()->subDays(3));
    }

    private function add(string $key, ?User $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->owner)
            ->post(route('settings.stripe.connections.store'), ['name' => 'Again', 'secret_key' => $key]);
    }

    private function disconnect(StripeConnection $connection): void
    {
        $this->actingAs($this->owner)->delete(route('settings.stripe.connections.destroy', $connection))
            ->assertSessionHasNoErrors();
    }

    private function signIn(): TestResponse
    {
        Setting::create(['key' => 'stripe_client_id', 'value' => 'ca_1']);
        Setting::create(['key' => 'stripe_platform_secret_key', 'value' => Crypt::encryptString('sk_test_platform')]);
        $address = $this->actingAs($this->owner)
            ->get(route('settings.stripe.oauth.authorize', ['name' => 'Again']))->headers->get('Location');
        parse_str(parse_url($address, PHP_URL_QUERY), $query);

        return $this->get(route('settings.stripe.oauth.callback', ['code' => 'ac_1', 'state' => $query['state']]));
    }

    /** @return list<string> the outgoing webhooks, in their order */
    private function announced(): array
    {
        return Queue::pushed(DispatchWebhookJob::class)->map(fn (DispatchWebhookJob $job) => $job->event)->all();
    }

    private function assertSkippedAsAnothers(): void
    {
        $entry = StripeEvent::orderByDesc('id')->first();
        $this->assertSame([StripeEvent::STATE_SKIPPED, StripeEvent::REASON_OTHER_CONNECTION], [$entry->state, $entry->reason]);
    }

    private function assertOneSaleOfTheProduct(): void
    {
        $this->assertSame([1, 1], [StripeTransaction::count(), RevenueEvent::count()], 'payments and sales');
        $payment = StripeTransaction::sole();
        $this->assertSame(['cs_1', $this->product->id], [$payment->stripe_session_id, $payment->stripe_product_id]);
        $sale = RevenueEvent::sole();
        $this->assertSame([10000, 'Course', $this->owner->id], [$sale->amount, $sale->product_name, $sale->user_id]);
        $this->assertSame(['stripe.purchase_completed'], $this->announced());
        $this->funnels->shouldHaveReceived('processPurchase')->once();
        $this->affiliates->shouldHaveReceived('processStripeCheckoutSession')->once();
    }

    private function assertCardSays(string $where): void
    {
        $words = trans('stripe.event_reasons')['StripeAccountConnectedTwice'];
        $this->actingAs($this->owner)->get(route('settings.stripe.index'))->assertInertia(fn (AssertableInertia $page) => $page
            ->where("connections.0.{$where}.error", 'StripeAccountConnectedTwice')
            ->where("connections.0.{$where}.error_label", $words));
    }
}

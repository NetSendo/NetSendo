<?php

namespace Tests\Feature\Stripe;

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Payments stored before every charge had a row get a time and a kind, and a
 * charge names one row only.
 */
class StripePaymentFactsMigrationTest extends TestCase
{
    use RefreshDatabase;

    private Migration $migration;

    protected function setUp(): void
    {
        parent::setUp();

        $this->migration = require database_path('migrations/2026_12_31_100020_add_payment_facts_to_stripe_transactions_table.php');
    }

    public function test_stored_payments_get_their_time_and_kind(): void
    {
        $this->migration->down();
        $this->assertFalse(Schema::hasColumn('stripe_transactions', 'paid_at'));
        $this->assertFalse(Schema::hasColumn('revenue_events', 'from_history'));
        $kinds = [
            $this->payment(['metadata' => '{"mode":"subscription"}']) => 'subscription_first',
            $this->payment(['metadata' => '{"mode":"payment"}']) => 'one_time',
            $this->payment() => 'one_time',
        ];

        $this->migration->up();

        $this->assertEquals($kinds, DB::table('stripe_transactions')->pluck('payment_kind', 'id')->all());
        $this->assertSame(['2026-11-01 10:00:00'], DB::table('stripe_transactions')->distinct()->pluck('paid_at')->all());
        $this->assertSame(['2026-11-02 10:00:00'], DB::table('stripe_transactions')->distinct()->pluck('updated_at')->all());
    }

    public function test_repeated_charge_stays_in_the_first_row(): void
    {
        $this->migration->down();
        $first = $this->payment(['stripe_charge_id' => 'ch_1']);
        $other = $this->payment(['stripe_charge_id' => 'ch_2']);
        $second = $this->payment(['stripe_charge_id' => 'ch_1']);
        $without = $this->payment();
        Log::spy();

        $this->migration->up();

        $this->assertEquals(
            [$first => 'ch_1', $other => 'ch_2', $second => null, $without => null],
            DB::table('stripe_transactions')->pluck('stripe_charge_id', 'id')->all()
        );
        $this->assertTrue(Schema::hasIndex('stripe_transactions', ['stripe_charge_id'], 'unique'));
        Log::shouldHaveReceived('warning')->once()->withArgs(
            fn (string $message, array $context) => $context === ['kept_id' => $first, 'other_ids' => [$second]]
        );
    }

    public function test_interrupted_run_can_be_repeated(): void
    {
        $complete = $this->shape();
        $this->assertTrue(Schema::hasIndex('stripe_transactions', ['stripe_subscription_id']));

        $this->migration->up();
        $this->assertEquals($complete, $this->shape());

        foreach ([
            fn (Blueprint $table) => $table->timestamp('paid_at')->nullable(),
            function (Blueprint $table) {
                $table->timestamp('paid_at')->nullable();
                $table->string('payment_kind', 24)->nullable();
                $table->string('description', 191)->nullable();
                $table->boolean('from_history')->default(false);
                $table->integer('dispute_lost_amount')->default(0);
            },
        ] as $halfDone) {
            $this->migration->down();
            $this->migration->down();
            $this->assertNotEquals($complete, $this->shape());
            Schema::table('stripe_transactions', $halfDone);

            $this->migration->up();
            $this->assertEquals($complete, $this->shape());
        }
    }

    public function test_later_run_leaves_a_payment_known_from_its_checkout_alone(): void
    {
        $id = $this->payment(['payment_kind' => 'one_time']);

        $this->migration->up();

        $this->assertNull(DB::table('stripe_transactions')->where('id', $id)->value('paid_at'));
    }

    public function test_payment_outlives_the_order_it_was_counted_in(): void
    {
        $order = DB::table('revenue_events')->insertGetId([
            'user_id' => User::factory()->create()->id,
            'source' => 'woocommerce',
            'source_id' => '1:1',
            'amount' => 1000,
            'occurred_at' => now(),
        ]);
        $id = $this->payment(['counted_in_revenue_event_id' => $order]);

        DB::table('revenue_events')->where('id', $order)->delete();

        $this->assertNull(DB::table('stripe_transactions')->where('id', $id)->sole()->counted_in_revenue_event_id);
    }

    private function payment(array $values = []): int
    {
        return DB::table('stripe_transactions')->insertGetId($values + [
            'user_id' => User::factory()->create()->id,
            'amount' => 1000,
            'created_at' => '2026-11-01 10:00:00',
            'updated_at' => '2026-11-02 10:00:00',
        ]);
    }

    private function shape(): array
    {
        return collect(['stripe_transactions', 'revenue_events'])->mapWithKeys(fn (string $table) => [$table => [
            'columns' => collect(Schema::getColumns($table))->sortBy('name')->values()->all(),
            'indexes' => collect(Schema::getIndexes($table))->sortBy('name')->values()->all(),
            'foreign_keys' => collect(Schema::getForeignKeys($table))
                ->map(fn (array $key) => [$key['columns'], $key['foreign_table'], $key['on_delete']])
                ->sort()->values()->all(),
        ]])->all();
    }
}

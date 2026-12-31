<?php

namespace Tests\Feature\Sales;

use App\Models\RevenueEvent;
use App\Models\StripeTransaction;
use App\Models\User;
use Closure;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * MySQL applies every column, key and index as a change of its own: a run
 * stopped between them leaves some of them, and the next run starts from there.
 */
class LedgerMigrationsRerunTest extends TestCase
{
    use RefreshDatabase;

    public function test_interrupted_run_of_the_entry_kinds_can_be_repeated(): void
    {
        $owner = User::factory()->create();
        $goal = $this->entry($owner, RevenueEvent::SOURCE_FUNNEL_GOAL);
        $payment = $this->entry($owner, RevenueEvent::SOURCE_STRIPE);

        $this->assertCanBeRepeated(
            require database_path('migrations/2026_12_28_100000_add_entry_kinds_to_revenue_events_table.php'),
            'revenue_events',
            [
                'only the first column' => function (Blueprint $table) {
                    $table->string('kind', 12)->default('sale');
                },
                'all columns, no index and no foreign key' => function (Blueprint $table) {
                    $table->string('kind', 12)->default('sale');
                    $table->foreignId('refund_of_id')->nullable();
                    $table->string('product_name', 191)->nullable();
                    $table->string('customer_name', 191)->nullable();
                    $table->string('payment_kind', 24)->nullable();
                    $table->string('provider_url', 500)->nullable();
                    $table->timestamp('buyer_checked_at')->nullable();
                },
            ],
            function (string $state) use ($goal, $payment) {
                $this->assertTrue(Schema::hasIndex('revenue_events', ['user_id', 'kind', 'occurred_at']), $state);
                $this->assertSame(
                    ['revenue_events', ['id'], 'cascade'],
                    collect(Schema::getForeignKeys('revenue_events'))
                        ->where('columns', ['refund_of_id'])
                        ->map(fn (array $key) => [$key['foreign_table'], $key['foreign_columns'], $key['on_delete']])
                        ->sole(),
                    $state
                );
                $this->assertSame(
                    [$goal->id => 'declared', $payment->id => 'sale'],
                    DB::table('revenue_events')->orderBy('id')->pluck('kind', 'id')->all(),
                    $state
                );
            }
        );
    }

    public function test_interrupted_run_of_the_refund_tracking_can_be_repeated(): void
    {
        $owner = User::factory()->create();
        $refunded = $this->transaction($owner, 'refunded');
        $completed = $this->transaction($owner, 'completed');
        // The later migration first, as a rollback does: its index is on a column of this one
        (require database_path('migrations/2026_12_31_100020_add_payment_facts_to_stripe_transactions_table.php'))->down();

        $this->assertCanBeRepeated(
            require database_path('migrations/2026_12_28_100100_add_refund_tracking_to_stripe_transactions_table.php'),
            'stripe_transactions',
            [
                'only the first column' => function (Blueprint $table) {
                    $table->integer('amount_refunded')->default(0);
                },
                'all columns, no index' => function (Blueprint $table) {
                    $table->integer('amount_refunded')->default(0);
                    $table->string('stripe_invoice_id')->nullable();
                    $table->string('stripe_subscription_id')->nullable();
                    $table->string('stripe_customer_id')->nullable();
                },
            ],
            function (string $state) use ($refunded, $completed) {
                $this->assertTrue(Schema::hasIndex('stripe_transactions', ['stripe_invoice_id']), $state);
                $this->assertEquals(
                    [$refunded->id => 1000, $completed->id => 0],
                    DB::table('stripe_transactions')->orderBy('id')->pluck('amount_refunded', 'id')->all(),
                    $state
                );
            }
        );
    }

    /**
     * From every half-done state up() gives the table an uninterrupted run
     * gives, and one more up() changes nothing.
     *
     * @param array<string, Closure(Blueprint): void> $states
     * @param Closure(string): void $assertDone
     */
    private function assertCanBeRepeated(Migration $migration, string $table, array $states, Closure $assertDone): void
    {
        $complete = $this->shape($table);

        foreach ($states as $state => $halfDone) {
            $migration->down();
            Schema::table($table, $halfDone);
            $this->assertNotEquals($complete, $this->shape($table), $state);

            foreach ([$state, "{$state}, then complete"] as $before) {
                $migration->up();

                $this->assertEquals($complete, $this->shape($table), $before);
                $assertDone($before);
            }
        }
    }

    private function shape(string $table): array
    {
        return [
            'columns' => collect(Schema::getColumns($table))->sortBy('name')->values()->all(),
            'indexes' => collect(Schema::getIndexes($table))->sortBy('name')->values()->all(),
            'foreign_keys' => collect(Schema::getForeignKeys($table))->sortBy('columns')->values()->all(),
        ];
    }

    private function entry(User $owner, string $source): RevenueEvent
    {
        return RevenueEvent::create([
            'user_id' => $owner->id,
            'source' => $source,
            'source_id' => '1',
            'amount' => 1000,
            'currency' => 'PLN',
            'occurred_at' => now(),
        ]);
    }

    private function transaction(User $owner, string $status): StripeTransaction
    {
        return StripeTransaction::create([
            'user_id' => $owner->id,
            'amount' => 1000,
            'currency' => 'PLN',
            'status' => $status,
        ]);
    }
}

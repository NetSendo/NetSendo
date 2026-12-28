<?php

namespace Tests\Feature\Sales;

use App\Models\RevenueEvent;
use App\Models\StripeTransaction;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Installations may hold one checkout session several times, from repeated
 * deliveries that were stored as new payments.
 */
class StripeSessionUniqueMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_repeated_sessions_are_removed_with_their_ledger_entries(): void
    {
        $migration = require database_path('migrations/2026_12_28_100200_make_stripe_session_unique_in_stripe_transactions_table.php');
        $migration->down();
        $this->assertFalse(Schema::hasIndex('stripe_transactions', ['stripe_session_id'], 'unique'));
        $this->assertTrue(Schema::hasIndex('stripe_transactions', ['stripe_session_id']));

        $owner = User::factory()->create();
        $first = $this->transaction($owner, 'cs_1');
        $other = $this->transaction($owner, 'cs_2');
        $second = $this->transaction($owner, 'cs_1');
        $third = $this->transaction($owner, 'cs_1');
        $withoutSession = [$this->transaction($owner, null), $this->transaction($owner, null)];

        $kept = [];
        foreach ([$first, $other, ...$withoutSession] as $transaction) {
            $kept[] = $this->entry($owner, (string) $transaction->id)->id;
        }
        $kept[] = $this->entry($owner, (string) $second->id, 'polar')->id; // same number, another gateway
        $repeated = $this->entry($owner, (string) $second->id);
        $this->entry($owner, "{$second->id}:refund:100", amount: -100, refundOf: $repeated);
        Log::spy();

        $migration->up();

        $this->assertSame(
            [$first->id, $other->id, $withoutSession[0]->id, $withoutSession[1]->id],
            StripeTransaction::orderBy('id')->pluck('id')->all()
        );
        $this->assertSame($kept, RevenueEvent::orderBy('id')->pluck('id')->all());
        Log::shouldHaveReceived('warning')->once()->withArgs(
            fn (string $message, array $context) => $context === ['kept_id' => $first->id, 'removed_ids' => [$second->id, $third->id]]
        );

        $this->assertSame(1, count(array_filter(
            Schema::getIndexes('stripe_transactions'),
            fn (array $index) => $index['columns'] === ['stripe_session_id']
        )));
        $this->expectException(UniqueConstraintViolationException::class);
        $this->transaction($owner, 'cs_1');
    }

    /**
     * MySQL applies the two index changes one by one: a run stopped between
     * them leaves both indexes, and the next run starts from there.
     */
    public function test_interrupted_run_can_be_repeated(): void
    {
        $migration = require database_path('migrations/2026_12_28_100200_make_stripe_session_unique_in_stripe_transactions_table.php');
        $bothIndexes = fn () => Schema::table('stripe_transactions', function (Blueprint $table) {
            $table->index('stripe_session_id');
        });

        $bothIndexes();
        $migration->up();
        $this->assertSame(['unique'], $this->sessionIndexes());
        $migration->up();
        $this->assertSame(['unique'], $this->sessionIndexes());

        $bothIndexes();
        $migration->down();
        $this->assertSame(['plain'], $this->sessionIndexes());
        $migration->down();
        $this->assertSame(['plain'], $this->sessionIndexes());

        $migration->up();
        $this->assertSame(['unique'], $this->sessionIndexes());
    }

    private function sessionIndexes(): array
    {
        return collect(Schema::getIndexes('stripe_transactions'))
            ->where('columns', ['stripe_session_id'])
            ->map(fn (array $index) => $index['unique'] ? 'unique' : 'plain')
            ->sort()
            ->values()
            ->all();
    }

    private function transaction(User $owner, ?string $sessionId): StripeTransaction
    {
        return StripeTransaction::create([
            'user_id' => $owner->id,
            'stripe_session_id' => $sessionId,
            'amount' => 1000,
            'currency' => 'PLN',
            'status' => 'completed',
        ]);
    }

    private function entry(
        User $owner,
        string $sourceId,
        string $source = 'stripe',
        int $amount = 1000,
        ?RevenueEvent $refundOf = null,
    ): RevenueEvent {
        return RevenueEvent::create([
            'user_id' => $owner->id,
            'kind' => $refundOf ? RevenueEvent::KIND_REFUND : RevenueEvent::KIND_SALE,
            'refund_of_id' => $refundOf?->id,
            'source' => $source,
            'source_id' => $sourceId,
            'amount' => $amount,
            'currency' => 'PLN',
            'occurred_at' => now(),
        ]);
    }
}

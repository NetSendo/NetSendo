<?php

namespace App\Services\Stripe;

use App\Models\SalesReactionItem;
use App\Models\StripeConnection;
use App\Models\StripeEvent;
use App\Models\StripeTransaction;
use App\Models\User;
use App\Services\Sales\ReactionFacts;
use App\Services\Sales\ReactionItems;
use App\Services\Sales\SalesLedger;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Stripe\Exception\ApiErrorException;
use Stripe\StripeObject;

/**
 * A dispute is an item to react to while it runs. A lost one takes its money
 * back from the sale like a refund does.
 *
 * Events come in any order, so each one is handled from what it says alone, and
 * an item that was closed stays closed.
 */
class StripeDisputes
{
    private const SOURCE = 'stripe';

    private const LOST = 'lost';

    /** The states that end a dispute with the money staying. */
    private const WON = ['won', 'warning_closed', 'prevented'];

    public function __construct(
        private StripePayments $payments,
        private ReactionItems $items,
        private SalesLedger $ledger
    ) {}

    /**
     * The caller holds the lock of the connection.
     *
     * @param int|null $reportedAt when the dispute was in this state, the time of the event
     * @param bool $fromHistory read from the past of the account
     *
     * @throws ApiErrorException when Stripe cannot be asked now
     * @throws StripeConnectionUnusable when Stripe has to be asked and there is no key
     */
    public function record(
        StripeConnection $connection,
        StripeObject $dispute,
        ?int $reportedAt = null,
        bool $fromHistory = false
    ): EventOutcome {
        $at = Carbon::createFromTimestamp($reportedAt ?? time())->setTimezone(config('app.timezone'));
        $chargeId = is_string($dispute->charge ?? null) ? $dispute->charge : ($dispute->charge->id ?? null);
        if ($chargeId === null) {
            return EventOutcome::skipped(StripeEvent::REASON_NOT_HANDLED, $dispute->id);
        }

        $transaction = StripeTransaction::where('stripe_connection_id', $connection->id)
            ->where('stripe_charge_id', $chargeId)
            ->first();
        if (!$transaction) {
            $charge = $this->payments->chargeOf($connection, $chargeId);
            if (!$charge) {
                return EventOutcome::skipped(StripeEvent::REASON_NOT_HANDLED, $dispute->id);
            }

            $transaction = $this->payments->recordCharge($connection, $charge);
            if (!$transaction) {
                return EventOutcome::skipped($this->payments->lastSkipReason(), $dispute->id);
            }
            // The event of a refund first seen here will find nothing new to announce
            if ($transaction->wasChanged('amount_refunded')) {
                app(StripeSideEffects::class)->afterRefund($transaction);
            }
            // The connection that has the payment gets its dispute as well
            if ($transaction->stripe_connection_id !== $connection->id) {
                return EventOutcome::skipped(StripeEvent::REASON_OTHER_CONNECTION, $dispute->id);
            }
        }

        $status = $dispute->status ?? null;
        if ($status === self::LOST) {
            return $this->lose($connection, $transaction, $dispute, $at, $fromHistory);
        }
        if (in_array($status, self::WON, true)) {
            return $this->close($connection, $transaction, $dispute, $at, 'won');
        }

        $item = $this->open($connection, $transaction, $dispute, $at);

        return $this->outcome($connection, $item, $dispute);
    }

    /** The money and the entry of its return are written together or not at all. */
    private function lose(
        StripeConnection $connection,
        StripeTransaction $transaction,
        StripeObject $dispute,
        Carbon $at,
        bool $fromHistory
    ): EventOutcome {
        $accountOwnerId = User::accountUserIdsOf($connection->user_id)[0];

        return DB::transaction(function () use ($connection, $transaction, $dispute, $at, $fromHistory, $accountOwnerId) {
            $this->ledger->lockAccount($accountOwnerId);
            $transaction = StripeTransaction::whereKey($transaction->id)->lockForUpdate()->firstOrFail();

            // A charge may be disputed in parts, so what was lost is kept per dispute
            $disputes = $transaction->metadata['disputes_lost'] ?? [];
            $disputes[$dispute->id] = (int) $dispute->amount;
            $transaction->metadata = array_merge($transaction->metadata ?? [], ['disputes_lost' => $disputes]);

            // What was refunded before cannot be lost again. The sum only grows.
            $lost = min(array_sum($disputes), $transaction->amount - $transaction->amount_refunded);
            if ($lost > $transaction->dispute_lost_amount) {
                $transaction->dispute_lost_amount = $lost;
                $transaction->noteReturn($at, $fromHistory);
            }
            $transaction->save();
            $this->ledger->syncTransaction($transaction);

            return $this->close($connection, $transaction, $dispute, $at, self::LOST);
        }, 3);
    }

    /** The end of a dispute may be the first news of it: the item is made closed. */
    private function close(
        StripeConnection $connection,
        StripeTransaction $transaction,
        StripeObject $dispute,
        Carbon $at,
        string $resolution
    ): EventOutcome {
        return DB::transaction(function () use ($connection, $transaction, $dispute, $at, $resolution) {
            $item = $this->open($connection, $transaction, $dispute, $at);
            $this->items->resolve($item->external_key, $resolution, $connection->id);

            return $this->outcome($connection, $item, $dispute);
        });
    }

    /** Also without an address: the dispute has a deadline and is answered at Stripe. */
    private function open(
        StripeConnection $connection,
        StripeTransaction $transaction,
        StripeObject $dispute,
        Carbon $at
    ): SalesReactionItem {
        $due = $dispute->evidence_details->due_by ?? null;

        return $this->items->open(new ReactionFacts(
            ownerUserId: $transaction->user_id,
            source: self::SOURCE,
            kind: SalesReactionItem::KIND_DISPUTE,
            externalKey: "stripe:{$dispute->id}",
            connectionId: $connection->id,
            customerEmail: $transaction->customer_email,
            customerName: $transaction->customer_name,
            productName: $transaction->product?->name ?? $transaction->description,
            amountMinor: $dispute->amount ?? null,
            currency: $dispute->currency ?? null,
            // Stripe says 0 when no evidence can be sent
            dueAt: $due ? Carbon::createFromTimestamp($due) : null,
            providerUrl: $connection->dashboardUrl("disputes/{$dispute->id}"),
            occurredAt: $at,
        ));
    }

    private function outcome(StripeConnection $connection, SalesReactionItem $item, StripeObject $dispute): EventOutcome
    {
        return $item->stripe_connection_id === $connection->id
            ? EventOutcome::accepted($dispute->id)
            : EventOutcome::skipped(StripeEvent::REASON_OTHER_CONNECTION, $dispute->id);
    }
}

<?php

namespace App\Services\Stripe;

use App\Models\RevenueEvent;
use App\Models\SalesReactionItem;
use App\Models\StripeConnection;
use App\Models\StripeEvent;
use App\Models\StripeProduct;
use App\Models\StripeSubscription;
use App\Models\StripeTransaction;
use App\Services\Sales\BuyerMatcher;
use App\Services\Sales\ReactionFacts;
use App\Services\Sales\ReactionItems;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Stripe\Exception\ApiErrorException;
use Stripe\StripeObject;

/**
 * Keeps the state of the subscriptions of a Stripe connection next to the
 * person, and opens an item to react to when the end of one is announced.
 *
 * Events come in any order, so a row only takes a state that is not older than
 * the one it has.
 */
class StripeSubscriptions
{
    private const NAME_LENGTH = 191;

    private const STATUS_LENGTH = 24;

    private const INTERVAL_LENGTH = 8;

    private const REASON_LENGTH = 40;

    private const LARGEST_AMOUNT = 2147483647;

    public function __construct(
        private StripePayments $payments,
        private BuyerMatcher $buyers,
        private ReactionItems $items
    ) {}

    /**
     * The caller holds the lock of the connection.
     *
     * @param CarbonInterface $asOf when Stripe reported this state
     * @param StripeObject|null $previous what the event says the changed fields were before
     * @param bool $fromHistory read from history: an ended subscription opens no item, and
     *                          one seen for the first time only when it is still running
     *                          and cancelled at the end of its period
     *
     * @throws ApiErrorException when Stripe cannot be asked now
     * @throws StripeConnectionUnusable when Stripe has to be asked and there is no key
     */
    public function record(
        StripeConnection $connection,
        StripeObject $subscription,
        CarbonInterface $asOf,
        ?StripeObject $previous = null,
        bool $fromHistory = false
    ): EventOutcome {
        $id = $subscription->id;
        $asOf = $asOf->avoidMutation()->setTimezone(config('app.timezone'));
        $row = StripeSubscription::where('stripe_subscription_id', $id)->first();

        if ($row && ($refused = $this->refusal($connection, $row, $subscription, $asOf))) {
            return EventOutcome::skipped($refused, $id);
        }

        // Asked outside the transaction: Stripe may be slow to answer
        $first = (new StripeTransaction([
            'stripe_connection_id' => $connection->id,
            'stripe_subscription_id' => $id,
        ]))->earlierPaymentOfSubscription();
        $product = $this->product($connection, $subscription, $first);
        $buyer = $this->buyer($connection, $subscription, $row, $first);

        // Together: a state stored without its item would not be seen as a change again
        return DB::transaction(function () use ($connection, $subscription, $asOf, $previous, $fromHistory, $id, $row, $first, $product, $buyer) {
            $state = $this->state($subscription) + ['state_as_of' => $asOf];
            $ownerId = $product?->user_id ?? $row?->user_id ?? $connection->user_id;
            $about = [
                'user_id' => $ownerId,
                'stripe_product_id' => $product?->id ?? $row?->stripe_product_id,
                'product_name' => $this->text($product?->name ?? $row?->product_name ?? $first?->description, self::NAME_LENGTH),
            ];
            if ($buyer !== []) {
                $about += $buyer + ['subscriber_id' => $this->buyers->match($ownerId, $buyer['customer_email'])];
            }

            $row ??= StripeSubscription::createOrFirst(['stripe_subscription_id' => $id], $about + $state + [
                'stripe_connection_id' => $connection->id,
            ]);
            $new = $row->wasRecentlyCreated;

            // Stored by another writer since it was looked for
            if (!$new && ($refused = $this->refusal($connection, $row, $subscription, $asOf))) {
                return EventOutcome::skipped($refused, $id);
            }

            $wasAnnounced = !$new && $row->isEndAnnounced();
            $wasCanceled = !$new && $row->status === StripeSubscription::STATUS_CANCELED;
            $wasAtPeriodEnd = !$new && $row->cancel_at_period_end;
            $cancelAtBefore = $new ? null : $row->cancel_at;
            $endBefore = $new ? null : $row->announcedEnd();
            if (!$new) {
                $row->fill($about + $state)->save();
            }

            $key = "stripe:{$id}:canceled";
            $announced = $row->isEndAnnounced();
            $canceled = $row->status === StripeSubscription::STATUS_CANCELED;
            if ($new) {
                // It may have been announced for long, like a plan sold with a fixed end. What
                // history shows for the first time was not watched as it happened
                $opens = $announced && ($fromHistory
                    ? !$canceled && $row->cancel_at_period_end
                    : $canceled || $row->cancel_at_period_end || $this->announcedJustNow($previous));
            } else {
                // Announced without an item, an end still matters when it comes sooner than that
                $sooner = (!$wasAtPeriodEnd && $row->cancel_at_period_end)
                    || ($cancelAtBefore !== null && (
                        $row->cancel_at?->lt($cancelAtBefore)
                        || ($canceled && !$wasCanceled && $asOf->lt($cancelAtBefore))
                    ));
                $opens = $announced && (!$wasAnnounced || $sooner) && !($fromHistory && $canceled);
            }

            if ($opens) {
                if (!$new) {
                    $this->items->reopen($key, 'kept', $connection->id);
                }
                $this->openItem($connection, $row, $key);
            } elseif ($wasAnnounced && !$announced) {
                $this->items->resolve($key, 'kept', $connection->id);
            } elseif (
                $wasAnnounced
                && (($canceled && !$wasCanceled) || $row->announcedEnd()?->getTimestamp() !== $endBefore?->getTimestamp())
                // Only an item there is: this opens none
                && $this->items->has($key, $connection->id)
            ) {
                $this->openItem($connection, $row, $key);
            }

            return EventOutcome::accepted($id);
        });
    }

    /** Why the event changes nothing in the row, or null when it may. */
    private function refusal(
        StripeConnection $connection,
        StripeSubscription $row,
        StripeObject $subscription,
        CarbonInterface $asOf
    ): ?string {
        if ($row->stripe_connection_id !== $connection->id) {
            return StripeEvent::REASON_OTHER_CONNECTION;
        }

        // The status refuses whatever its time: Stripe never leaves an ended one, nor goes back to
        // incomplete. Its times are whole seconds, so this also orders two states of one second
        return $asOf->lt($row->state_as_of) || $row->cannotBecome($this->status($subscription))
            ? StripeEvent::REASON_OUT_OF_DATE
            : null;
    }

    /** Whether the event itself is the one that announced the end. */
    private function announcedJustNow(?StripeObject $previous): bool
    {
        $before = $previous?->toArray() ?? [];

        return (array_key_exists('cancel_at', $before) && $before['cancel_at'] === null)
            || ($before['cancel_at_period_end'] ?? null) === false;
    }

    /** The product named by the subscription, else the one first paid for, else the one of the price. */
    private function product(
        StripeConnection $connection,
        StripeObject $subscription,
        ?StripeTransaction $first
    ): ?StripeProduct {
        $priced = $subscription->items->data[0]->price->product ?? null;

        return $this->payments->ownProduct($connection, $subscription->metadata['netsendo_product_id'] ?? null)
            ?? $this->payments->ownProduct($connection, $first?->stripe_product_id)
            ?? $this->payments->productNamedByStripe($connection, is_string($priced) ? $priced : ($priced->id ?? null));
    }

    /**
     * Who subscribes, when the row does not say yet: as the first payment says,
     * and for a new row without that, as the customer at Stripe does.
     *
     * @return array{customer_email?: ?string, customer_name?: ?string} empty to leave the row as it is
     */
    private function buyer(
        StripeConnection $connection,
        StripeObject $subscription,
        ?StripeSubscription $row,
        ?StripeTransaction $first
    ): array {
        if ($row?->customer_email !== null) {
            return [];
        }

        $email = $this->payments->address($first?->customer_email);
        $name = $first?->customer_name;

        if ($email === null && !$row) {
            $customer = $subscription->customer ?? null;
            if (is_string($customer)) {
                $customer = $this->payments->customerOf($connection, $customer);
            }
            $email = $this->payments->address($customer->email ?? null);
            $name ??= $customer->name ?? null;
        }

        if ($email === null && $row) {
            return [];
        }

        return ['customer_email' => $email, 'customer_name' => $this->text($name, self::NAME_LENGTH)];
    }

    /** What the row takes from every report of the subscription. */
    private function state(StripeObject $subscription): array
    {
        $items = $subscription->items->data ?? [];
        $price = $items ? ($items[0]->price ?? null) : null;
        $amount = 0;
        $periodEnd = null;
        foreach ($items as $item) {
            // A price in fractions of the smallest unit has only the decimal amount. A tiered
            // price has neither, and a metered one has no quantity: both add nothing
            $unit = $item->price->unit_amount ?? $item->price->unit_amount_decimal ?? 0;
            $amount += (int) round((float) $unit * (int) ($item->quantity ?? 0));
            $periodEnd = max($periodEnd, $item->current_period_end ?? null);
        }
        $customer = $subscription->customer ?? null;

        return [
            'stripe_customer_id' => is_string($customer) ? $customer : ($customer->id ?? null),
            'status' => $this->status($subscription),
            'amount' => min($amount, self::LARGEST_AMOUNT),
            'currency' => strtoupper($price->currency ?? $subscription->currency ?? 'PLN'),
            'interval' => $this->text($price->recurring->interval ?? null, self::INTERVAL_LENGTH),
            'interval_count' => (int) ($price->recurring->interval_count ?? 1),
            // Only older versions of Stripe's API give the period to the subscription itself
            'current_period_end' => $this->time($periodEnd ?? $subscription->current_period_end ?? null),
            'cancel_at' => $this->time($subscription->cancel_at ?? null),
            'canceled_at' => $this->time($subscription->canceled_at ?? null),
            'ended_at' => $this->time($subscription->ended_at ?? null),
            'started_at' => $this->time($subscription->start_date ?? null),
            'cancel_at_period_end' => (bool) ($subscription->cancel_at_period_end ?? false),
            'cancellation_reason' => $this->text($subscription->cancellation_details->reason ?? null, self::REASON_LENGTH),
            'livemode' => (bool) ($subscription->livemode ?? false),
        ];
    }

    private function status(StripeObject $subscription): string
    {
        return mb_substr((string) ($subscription->status ?? ''), 0, self::STATUS_LENGTH);
    }

    /** An item without an address is one nobody can react to. */
    private function openItem(StripeConnection $connection, StripeSubscription $row, string $key): void
    {
        if ($row->customer_email === null) {
            return;
        }

        $this->items->open(new ReactionFacts(
            ownerUserId: $row->user_id,
            source: RevenueEvent::SOURCE_STRIPE,
            kind: SalesReactionItem::KIND_SUBSCRIPTION_CANCELED,
            externalKey: $key,
            connectionId: $connection->id,
            customerEmail: $row->customer_email,
            customerName: $row->customer_name,
            productName: $row->product_name,
            amountMinor: $row->amount ?: null,
            currency: $row->currency,
            dueAt: $row->announcedEnd(),
            providerUrl: $connection->dashboardUrl("subscriptions/{$row->stripe_subscription_id}"),
            occurredAt: $row->state_as_of,
        ));
    }

    private function time(?int $timestamp): ?Carbon
    {
        return $timestamp === null
            ? null
            : Carbon::createFromTimestamp($timestamp)->setTimezone(config('app.timezone'));
    }

    /** Cut to the column: MySQL would refuse a longer text with every delivery. */
    private function text(?string $text, int $length): ?string
    {
        $text = mb_substr(trim((string) $text), 0, $length);

        return $text === '' ? null : $text;
    }
}

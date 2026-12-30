<?php

namespace Tests\Feature\Brain\Projects\Concerns;

use App\Models\EmailClick;
use App\Models\Message;
use App\Models\RevenueEvent;
use App\Models\StripeProduct;
use App\Models\StripeTransaction;
use App\Models\Subscriber;
use App\Models\User;
use App\Services\Sales\LedgerTransaction;

/**
 * Products, payments and campaigns that end up in the sales ledger. The test class keeps the user
 * in $this->user, the ledger in $this->ledger and a counter in $this->sequence.
 */
trait MakesSales
{
    protected function stripeProduct(string $name): StripeProduct
    {
        return StripeProduct::create(['user_id' => $this->user->id, 'name' => $name, 'price' => 1000, 'currency' => 'PLN']);
    }

    protected function paidStripeTransaction(StripeProduct $product, array $attributes = []): LedgerTransaction
    {
        return StripeTransaction::create($attributes + [
            'user_id' => $this->user->id, 'stripe_product_id' => $product->id,
            'amount' => 1000, 'currency' => 'PLN', 'status' => 'completed',
        ]);
    }

    /** The sale's transaction as the gateway reports it after a refund. */
    protected function refunded(RevenueEvent $sale, int $amount = 1000): LedgerTransaction
    {
        $transaction = StripeTransaction::findOrFail((int) $sale->source_id);
        $transaction->update(['status' => $amount < 1000 ? 'completed' : 'refunded', 'amount_refunded' => $amount]);

        return $transaction;
    }

    /** @param  int[]  $listIds */
    protected function sentCampaign(array $listIds, ?User $sender = null): Message
    {
        $message = Message::factory()->create(['user_id' => ($sender ?? $this->user)->id, 'status' => 'sent']);
        $message->contactLists()->attach($listIds);

        return $message;
    }

    /** @param  int[]  $listIds */
    protected function subscriberOn(array $listIds, string $status = 'active'): Subscriber
    {
        $subscriber = Subscriber::factory()->create(['user_id' => $this->user->id]);
        $subscriber->contactLists()->attach($listIds, ['status' => $status, 'subscribed_at' => now()]);

        return $subscriber;
    }

    protected function clickOn(Message $message, Subscriber $contact): void
    {
        EmailClick::create([
            'message_id' => $message->id, 'subscriber_id' => $contact->id,
            'url' => 'https://example.com/offer', 'clicked_at' => now()->subDays(2),
        ]);
    }

    protected function shopOrderAfterClickOn(Message $message, ?Subscriber $buyer = null): RevenueEvent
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

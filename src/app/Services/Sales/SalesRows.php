<?php

namespace App\Services\Sales;

use App\Models\Funnel;
use App\Models\Message;
use App\Models\RevenueEvent;
use App\Models\Subscriber;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * Ledger entries as the panel lists them: who paid, for what, how much, through which
 * source, and what the sale is attributed to.
 */
class SalesRows
{
    /**
     * @param  iterable<RevenueEvent>  $entries
     * @return list<array<string, mixed>>
     */
    public function present(iterable $entries): array
    {
        $entries = collect($entries);

        $messages = $this->names(Message::class, 'subject', $entries->pluck('attributed_message_id'));
        $funnels = $this->names(Funnel::class, 'name', $entries->pluck('attributed_funnel_id'));
        // A contact erased since the sale has no card to open
        $contacts = Subscriber::query()
            ->whereIn('id', $entries->pluck('subscriber_id')->filter()->unique())
            ->pluck('id')
            ->flip();

        return $entries->map(fn (RevenueEvent $entry) => [
            'id' => $entry->id,
            'kind' => $entry->kind,
            'occurred_at' => $entry->occurred_at?->toIso8601String(),
            'buyer' => $entry->customer_name ?: ($entry->customer_email ?: null),
            'email' => $entry->customer_email,
            'subscriber_id' => $contacts->has($entry->subscriber_id) ? $entry->subscriber_id : null,
            'product' => $entry->product_name,
            'amount' => $entry->amount_major,
            'currency' => $entry->currency,
            'source' => $entry->source,
            'payment_kind' => $entry->payment_kind,
            'thanks_to' => $this->thanksTo($entry, $messages, $funnels),
            // Shown as a link, so nothing but a web address may pass
            'provider_url' => str_starts_with((string) $entry->provider_url, 'https://') ? $entry->provider_url : null,
        ])->values()->all();
    }

    /** The label is null when the message or funnel is gone; the sale stays attributed. */
    private function thanksTo(RevenueEvent $entry, Collection $messages, Collection $funnels): ?array
    {
        if ($entry->attributed_message_id) {
            return [
                'type' => 'message',
                'id' => $entry->attributed_message_id,
                'label' => $messages->get($entry->attributed_message_id),
            ];
        }

        if ($entry->attributed_funnel_id) {
            return [
                'type' => 'funnel',
                'id' => $entry->attributed_funnel_id,
                'label' => $funnels->get($entry->attributed_funnel_id),
            ];
        }

        return null;
    }

    /** @param class-string<Model> $model */
    private function names(string $model, string $column, Collection $ids): Collection
    {
        $ids = $ids->filter()->unique();

        return $ids->isEmpty() ? collect() : $model::query()->whereIn('id', $ids)->pluck($column, 'id');
    }
}

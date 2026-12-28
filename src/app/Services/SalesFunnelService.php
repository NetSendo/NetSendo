<?php

namespace App\Services;

use App\Services\Erasure\AddressMatcher;
use App\Models\ContactList;
use App\Models\SalesFunnel;
use App\Models\Subscriber;
use App\Models\Tag;
use Illuminate\Support\Facades\Log;

class SalesFunnelService
{
    /**
     * Process purchase actions for a sales funnel.
     * - Subscribe customer to target list
     * - Add purchase tag
     */
    public function processPurchase(SalesFunnel $funnel, ?string $email, ?string $name = null): void
    {
        if (!$email) {
            Log::warning('Sales funnel: cannot process purchase without email', [
                'funnel_id' => $funnel->id,
            ]);
            return;
        }

        Log::info('Processing sales funnel purchase', [
            'funnel_id' => $funnel->id,
            'target_list_id' => $funnel->target_list_id,
            'purchase_tag' => $funnel->purchase_tag,
        ]);

        // Subscribe to target list
        if ($funnel->target_list_id) {
            $this->subscribeToList($funnel, $email, $name);
        }

        // Add purchase tag
        if ($funnel->purchase_tag) {
            $this->addPurchaseTag($funnel, $email);
        }
    }

    /**
     * Subscribe customer to target list.
     */
    private function subscribeToList(SalesFunnel $funnel, string $email, ?string $name): void
    {
        $subscriber = null;

        try {
            $list = ContactList::find($funnel->target_list_id);
            if (!$list) {
                Log::warning('Sales funnel: target list not found', [
                    'funnel_id' => $funnel->id,
                    'list_id' => $funnel->target_list_id,
                ]);
                return;
            }

            // Find or create subscriber (scoped to the list owner's account)
            $subscriber = Subscriber::firstOrCreate(
                ['email' => $email, 'user_id' => $list->user_id],
                [
                    'first_name' => $this->extractFirstName($name),
                    'last_name' => $this->extractLastName($name),
                    'source' => 'sales_funnel',
                ]
            );

            // Attach/reactivate on the list and start autoresponder sequences
            $subscriber->addToList($list->id, 'sales_funnel:' . $funnel->id);

            Log::info('Sales funnel: subscriber added to list', [
                'funnel_id' => $funnel->id,
                'subscriber_id' => $subscriber->id,
                'list_id' => $list->id,
            ]);

        } catch (\Exception $e) {
            Log::error('Sales funnel: failed to subscribe to list', [
                'funnel_id' => $funnel->id,
                'list_id' => $funnel->target_list_id,
                'subscriber_id' => $subscriber?->id,
                'error' => AddressMatcher::withoutAddress($e, $email),
            ]);
        }
    }

    /**
     * Add purchase tag to subscriber.
     */
    private function addPurchaseTag(SalesFunnel $funnel, string $email): void
    {
        try {
            // The same address can exist on several accounts: only the funnel owner's counts.
            $subscriber = $funnel->user_id
                ? Subscriber::where('user_id', $funnel->user_id)->where('email', $email)->first()
                : null;
            if (!$subscriber) {
                Log::info('Sales funnel: subscriber not found for tag', [
                    'funnel_id' => $funnel->id,
                ]);
                return;
            }

            $tag = Tag::firstOrCreate(['name' => $funnel->purchase_tag, 'user_id' => $funnel->user_id]);
            $subscriber->addTag($tag);

            Log::info('Sales funnel: tag added to subscriber', [
                'funnel_id' => $funnel->id,
                'subscriber_id' => $subscriber->id,
                'tag' => $funnel->purchase_tag,
            ]);

        } catch (\Exception $e) {
            Log::error('Sales funnel: failed to add tag', [
                'funnel_id' => $funnel->id,
                'error' => AddressMatcher::withoutAddress($e, $email),
            ]);
        }
    }

    /**
     * Extract first name from full name.
     */
    private function extractFirstName(?string $name): ?string
    {
        if (!$name) return null;
        $parts = explode(' ', trim($name), 2);
        return $parts[0] ?? null;
    }

    /**
     * Extract last name from full name.
     */
    private function extractLastName(?string $name): ?string
    {
        if (!$name) return null;
        $parts = explode(' ', trim($name), 2);
        return $parts[1] ?? null;
    }
}

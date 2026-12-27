<?php

namespace App\Services;

use App\Models\CrmActivity;
use App\Models\CrmContact;
use App\Models\Subscriber;
use App\Models\SuppressionList;
use Illuminate\Support\Facades\DB;

/**
 * The right to be forgotten: everything erasing a person removes, in one place, so the
 * panel and the confirmation link from the preferences page cannot drift apart.
 */
class SubscriberErasureService
{
    public function erase(Subscriber $subscriber): void
    {
        DB::transaction(function () use ($subscriber) {
            // The address goes on the suppression list, so it cannot be added again
            SuppressionList::suppress($subscriber->user_id, $subscriber->email, 'gdpr_erasure');

            $subscriber->fieldValues()->delete();
            $subscriber->tags()->detach();
            $subscriber->contactLists()->detach();

            if (method_exists($subscriber, 'emailEvents')) {
                $subscriber->emailEvents()->delete();
            }

            if (method_exists($subscriber, 'funnelSubscriptions')) {
                $subscriber->funnelSubscriptions()->delete();
            }

            $this->deleteCrmHistory($subscriber);

            // A hard delete: the database removes the rows that point at the subscriber
            $subscriber->forceDelete();
        });
    }

    /**
     * The database removes the CRM contact together with the subscriber, but the contact's
     * history hangs on a morph relation with no foreign key. Left alone, the notes, call
     * notes, mail subjects and reply excerpts stay, and the CRM dashboard keeps listing them.
     * A contact removed from the CRM is only hidden, so its history is included.
     */
    private function deleteCrmHistory(Subscriber $subscriber): void
    {
        $contactIds = CrmContact::withTrashed()
            ->where('subscriber_id', $subscriber->id)
            ->pluck('id');

        if ($contactIds->isEmpty()) {
            return;
        }

        CrmActivity::where('subject_type', (new CrmContact)->getMorphClass())
            ->whereIn('subject_id', $contactIds)
            ->delete();
    }
}

<?php

namespace App\Services;

use App\Models\CrmActivity;
use App\Models\CrmContact;
use App\Models\Subscriber;
use App\Models\SuppressionList;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The right to be forgotten: everything erasing a person removes, in one place, so the
 * panel and the confirmation link from the preferences page cannot drift apart.
 */
class SubscriberErasureService
{
    /**
     * Erases the person behind a subscriber from the whole account that subscriber is in.
     *
     * @return array{subscribers: int, crm_history: int}
     */
    public function erase(Subscriber $subscriber): array
    {
        $ownerId = User::findOrFail($subscriber->user_id)->getAdminUserId();

        return $this->eraseAddress($ownerId, $subscriber->email);
    }

    /**
     * A subscriber row belongs to one user, so the same person can sit under the account
     * owner and under any team member. All of those rows go, the ones in the trash too.
     *
     * @return array{subscribers: int, crm_history: int} what was deleted
     */
    public function eraseAddress(int $ownerId, string $email): array
    {
        $email = mb_strtolower($email);

        return DB::transaction(function () use ($ownerId, $email) {
            $userIds = $this->accountUserIds($ownerId);

            // The address goes on every user's suppression list, so none of them can add it again
            foreach ($userIds as $userId) {
                SuppressionList::suppress($userId, $email, 'gdpr_erasure');
            }

            $subscribers = $this->findSubscribers($ownerId, $email);

            $crmHistory = 0;

            foreach ($subscribers as $subscriber) {
                $crmHistory += $this->deleteSubscriber($subscriber);
            }

            return ['subscribers' => $subscribers->count(), 'crm_history' => $crmHistory];
        });
    }

    /**
     * The account's rows for one address, the ones in the trash too.
     *
     * The database only finds candidates: MySQL's accent-insensitive collation treats
     * josé@ and jose@ as equal, and those are two different people.
     *
     * @return Collection<int, Subscriber>
     */
    public function findSubscribers(int $ownerId, string $email): Collection
    {
        $email = mb_strtolower($email);

        return Subscriber::withTrashed()
            ->whereIn('user_id', $this->accountUserIds($ownerId))
            ->whereRaw('LOWER(email) = ?', [$email])
            ->get()
            ->filter(fn (Subscriber $subscriber) => mb_strtolower($subscriber->email) === $email)
            ->values();
    }

    /**
     * The account owner and their team members.
     *
     * @return array<int, int>
     */
    public function accountUserIds(int $ownerId): array
    {
        return [$ownerId, ...User::where('admin_user_id', $ownerId)->pluck('id')->all()];
    }

    /** Returns the number of CRM history entries deleted with the subscriber. */
    private function deleteSubscriber(Subscriber $subscriber): int
    {
        $subscriber->fieldValues()->delete();
        $subscriber->tags()->detach();
        $subscriber->contactLists()->detach();

        if (method_exists($subscriber, 'emailEvents')) {
            $subscriber->emailEvents()->delete();
        }

        if (method_exists($subscriber, 'funnelSubscriptions')) {
            $subscriber->funnelSubscriptions()->delete();
        }

        $crmHistory = $this->deleteCrmHistory($subscriber);

        // A hard delete: the database removes the rows that point at the subscriber
        $subscriber->forceDelete();

        return $crmHistory;
    }

    /**
     * The database removes the CRM contact together with the subscriber, but the contact's
     * history hangs on a morph relation with no foreign key. Left alone, the notes, call
     * notes, mail subjects and reply excerpts stay, and the CRM dashboard keeps listing them.
     * A contact removed from the CRM is only hidden, so its history is included.
     */
    private function deleteCrmHistory(Subscriber $subscriber): int
    {
        $contactIds = CrmContact::withTrashed()
            ->where('subscriber_id', $subscriber->id)
            ->pluck('id');

        if ($contactIds->isEmpty()) {
            return 0;
        }

        return CrmActivity::where('subject_type', (new CrmContact)->getMorphClass())
            ->whereIn('subject_id', $contactIds)
            ->delete();
    }
}

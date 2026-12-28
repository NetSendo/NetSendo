<?php

namespace App\Services;

use App\Models\Subscriber;
use App\Models\SuppressionList;
use App\Models\User;
use App\Services\Erasure\ErasureScope;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The right to be forgotten: everything erasing a person removes, in one place, so the
 * panel and the confirmation link from the preferences page cannot drift apart.
 */
class SubscriberErasureService
{
    /** The one spelling to store and compare: subscriber rows keep letter case, some also spaces around. */
    public static function normaliseAddress(string $email): string
    {
        return mb_strtolower(trim($email, ' '));
    }

    /**
     * A subscriber row belongs to one user, so the same person can sit under the account
     * owner and under any team member. All of those rows go, the ones in the trash too.
     *
     * @return array{removed: array<string, int>, leftovers: array<string, array<int, mixed>>}
     *     what was deleted, by area (ErasureScope::AREAS), and what is still to be removed
     *     outside the database (ErasureScope::leftovers())
     */
    public function eraseAddress(int $ownerId, string $email): array
    {
        $email = self::normaliseAddress($email);

        return DB::transaction(function () use ($ownerId, $email) {
            $userIds = $this->accountUserIds($ownerId);

            // The address goes on every user's suppression list, so none of them can add it again
            foreach ($userIds as $userId) {
                SuppressionList::suppress($userId, $email, 'gdpr_erasure');
            }

            $scope = ErasureScope::forPerson($ownerId, $email);
            // Read before the delete: afterwards the rows that say it are gone
            $leftovers = $scope->leftovers();

            return ['removed' => $scope->delete(), 'leftovers' => $leftovers];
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
        $email = self::normaliseAddress($email);

        return Subscriber::withTrashed()
            ->whereIn('user_id', $this->accountUserIds($ownerId))
            ->whereRaw('LOWER(TRIM(email)) = ?', [$email])
            ->get()
            ->filter(fn (Subscriber $subscriber) => self::normaliseAddress($subscriber->email) === $email)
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
}

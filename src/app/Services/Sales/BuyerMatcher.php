<?php

namespace App\Services\Sales;

use App\Models\Subscriber;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Finds the contact behind a buyer. Only the seller's account (the owner and
 * the team) is searched: a contact of another account is never linked.
 */
class BuyerMatcher
{
    /**
     * The contact with this e-mail address, ignoring letter case. The entry
     * owner's own contact wins, then the account owner's, then the other team
     * members' by user ID.
     */
    public function match(int $ownerUserId, ?string $email): ?int
    {
        $email = strtolower(trim((string) $email));
        if ($email === '') {
            return null;
        }

        // Lower position wins; the account IDs already list the account owner first
        $priority = array_flip(array_values(array_unique(
            [$ownerUserId, ...User::accountUserIdsOf($ownerUserId)]
        )));

        // LOWER() would keep MySQL off the unique index (user_id, email), and the
        // column's collation ignores letter case there anyway
        $caseIgnored = in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);

        return Subscriber::whereIn('user_id', array_keys($priority))
            ->whereRaw($caseIgnored ? 'email = ?' : 'LOWER(email) = ?', [$email])
            ->orderBy('id')
            ->get(['id', 'user_id'])
            ->sortBy(fn (Subscriber $subscriber) => $priority[$subscriber->user_id])
            ->first()?->id;
    }

    public function belongsToAccount(int $ownerUserId, ?int $subscriberId): bool
    {
        if ($subscriberId === null) {
            return false;
        }

        return Subscriber::whereKey($subscriberId)
            ->whereIn('user_id', User::accountUserIdsOf($ownerUserId))
            ->exists();
    }
}

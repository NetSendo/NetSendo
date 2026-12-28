<?php

namespace App\Services\Sales;

use App\Models\Subscriber;
use App\Models\User;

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

        return Subscriber::whereIn('user_id', array_keys($priority))
            ->whereRaw('LOWER(email) = ?', [$email])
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

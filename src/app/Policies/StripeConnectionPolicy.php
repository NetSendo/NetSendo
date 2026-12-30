<?php

namespace App\Policies;

use App\Models\StripeConnection;
use App\Models\User;

/**
 * Team members see the Stripe connections of their account; only its owner changes them.
 */
class StripeConnectionPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    /** Its state and journal: everyone on the account that has it. */
    public function view(User $user, StripeConnection $connection): bool
    {
        return $connection->user_id === $user->getAdminUserId();
    }

    public function create(User $user): bool
    {
        return $user->isAdmin();
    }

    public function update(User $user, StripeConnection $connection): bool
    {
        return $this->owns($user, $connection);
    }

    public function delete(User $user, StripeConnection $connection): bool
    {
        return $this->owns($user, $connection);
    }

    public function test(User $user, StripeConnection $connection): bool
    {
        return $this->owns($user, $connection);
    }

    public function handOver(User $user, StripeConnection $connection): bool
    {
        return $this->owns($user, $connection);
    }

    private function owns(User $user, StripeConnection $connection): bool
    {
        return $connection->user_id === $user->id;
    }
}

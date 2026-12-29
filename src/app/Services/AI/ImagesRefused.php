<?php

namespace App\Services\AI;

use App\Services\AI\ChatGptPlan\PlanException;

/** A request with pictures was turned down for a reason other than a limit, the key or the network. */
final class ImagesRefused
{
    /**
     * Client errors that say nothing about what was sent: the key, the credits, the access, a
     * wrong model or address, the time and the limit.
     */
    private const UNRELATED = [401, 402, 403, 404, 408, 429];

    public static function matches(\Throwable $e): bool
    {
        $status = match (true) {
            $e instanceof ProviderError => $e->status,
            // A plan that rests would turn down anything
            $e instanceof PlanException && ! $e->rests() => $e->status,
            default => null,
        };

        return $status >= 400 && $status < 500 && ! in_array($status, self::UNRELATED, true);
    }
}

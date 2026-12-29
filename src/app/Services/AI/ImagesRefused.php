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

    /** Errors that come back whatever is sent, so the same request without the pictures is no use */
    private const HOPELESS = [401, 402, 403, 429];

    /** Too slow or too large. Another request with pictures may pass, so nothing is known about the model. */
    private const ONLY_THIS_REQUEST = [408, 413];

    public static function matches(\Throwable $e): bool
    {
        $status = self::status($e);

        return ! self::rests($e) && $status >= 400 && $status < 500 && ! in_array($status, self::UNRELATED, true);
    }

    /** Whether an error says something about the model, and not only about this one request or this moment */
    public static function lasts(\Throwable $e): bool
    {
        $status = self::status($e);

        return $status >= 400 && $status < 500 && ! in_array($status, self::ONLY_THIS_REQUEST, true);
    }

    /** Whether an error that is no refusal may still have been about the pictures: some servers answer 404 or 500 to them */
    public static function possible(\Throwable $e): bool
    {
        return ! self::rests($e) && ! in_array(self::status($e), self::HOPELESS, true);
    }

    /** The HTTP status, null when there was no answer or it is not known */
    public static function status(\Throwable $e): ?int
    {
        return $e instanceof ProviderError || $e instanceof PlanException ? ($e->status ?: null) : null;
    }

    /** A plan that rests would turn down anything */
    private static function rests(\Throwable $e): bool
    {
        return $e instanceof PlanException && $e->rests();
    }
}

<?php

namespace App\Services\Stripe;

use Stripe\Exception\ApiErrorException;
use Stripe\Exception\ExceptionInterface;

/**
 * Stands for an error of the Stripe library where the queue logs and keeps what it
 * gets: Stripe's own text can quote the buyer's address. So the original is not
 * given as the previous one either.
 */
class StripeRequestFailed extends \RuntimeException
{
    private function __construct(string $message, public readonly string $error)
    {
        parent::__construct($message);
    }

    public static function from(ExceptionInterface $e): self
    {
        return new self(self::describe($e), class_basename($e));
    }

    /** The class of an error, with the HTTP status when Stripe answered with one. */
    public static function describe(\Throwable $e): string
    {
        $status = $e instanceof ApiErrorException ? $e->getHttpStatus() : null;

        return class_basename($e) . ($status ? " (HTTP {$status})" : '');
    }
}

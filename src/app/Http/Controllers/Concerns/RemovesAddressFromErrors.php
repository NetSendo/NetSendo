<?php

namespace App\Http\Controllers\Concerns;

use App\Services\SubscriberErasureService;
use Illuminate\Database\QueryException;

/**
 * For log lines about a person who asked to be forgotten: the error text without their address.
 */
trait RemovesAddressFromErrors
{
    /**
     * A database error repeats the values of the query, the address among them:
     * the driver's own message is taken instead, and the address is cut from it. A subscriber's
     * address can have spaces around it that the error does not repeat.
     */
    protected function errorWithoutAddress(\Throwable $e, string $email): string
    {
        $message = $e instanceof QueryException ? $e->getPrevious()->getMessage() : $e->getMessage();

        return str_ireplace([trim($email), SubscriberErasureService::normaliseAddress($email)], '[address]', $message);
    }
}

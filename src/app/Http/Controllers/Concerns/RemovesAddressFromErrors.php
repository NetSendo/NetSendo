<?php

namespace App\Http\Controllers\Concerns;

use Illuminate\Database\QueryException;

/**
 * For log lines about a person who asked to be forgotten: the error text without their address.
 */
trait RemovesAddressFromErrors
{
    /**
     * A database error repeats the values of the query, the address among them:
     * the driver's own message is taken instead, and the address is cut from it.
     */
    protected function errorWithoutAddress(\Throwable $e, string $email): string
    {
        $message = $e instanceof QueryException ? $e->getPrevious()->getMessage() : $e->getMessage();

        return str_ireplace([$email, mb_strtolower($email)], '[address]', $message);
    }
}

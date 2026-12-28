<?php

namespace App\Services\Brain\Tools\Exceptions;

use RuntimeException;

/** NetSendo does not send requests to this address. */
class ServerRefused extends RuntimeException
{
    /**
     * @param  'invalid_url'|'not_https'|'credentials'|'fragment'|'private_address'|'unresolvable'  $reason
     */
    public function __construct(public readonly string $reason)
    {
        parent::__construct("The server address was refused: {$reason}.");
    }
}

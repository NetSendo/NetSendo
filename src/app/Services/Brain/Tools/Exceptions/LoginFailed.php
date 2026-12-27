<?php

namespace App\Services\Brain\Tools\Exceptions;

use RuntimeException;

/** Signing in to a tool server did not work. */
class LoginFailed extends RuntimeException
{
    /**
     * @param  'manual_registration_required'|'no_pending_login'|'server_refused'|'server_unreachable'|'bad_token'  $reason
     */
    public function __construct(public readonly string $reason)
    {
        parent::__construct("The login failed: {$reason}.");
    }
}

<?php

namespace App\Services\Brain\Tools\Exceptions;

use RuntimeException;

/** The server works and knows the login, but does not let it use this tool. */
class ToolNotPermitted extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('The server does not allow this tool with the permissions of this login.');
    }
}

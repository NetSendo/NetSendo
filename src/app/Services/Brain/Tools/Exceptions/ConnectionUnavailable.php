<?php

namespace App\Services\Brain\Tools\Exceptions;

use RuntimeException;

/** The connection or the tool is not in a state in which it may be used. */
class ConnectionUnavailable extends RuntimeException
{
}

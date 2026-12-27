<?php

namespace App\Services\Brain\Tools\Exceptions;

use RuntimeException;

/** The server did not answer, or not as a tool server should. The message is safe to store and log. */
class ServerUnreachable extends RuntimeException
{
}

<?php

namespace App\Http\Controllers\Webhooks;

use RuntimeException;

/**
 * An order brings no contact that could be saved: it has no e-mail, or no list
 * of the account. The same order sent again changes nothing.
 */
class UnusableOrderContact extends RuntimeException
{
}

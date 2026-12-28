<?php

namespace App\Services\Brain\Tools\Enums;

/** How NetSendo signs in to a tool server. */
enum ConnectionAuth: string
{
    case OAuth = 'oauth';
    case Token = 'token';
    case None = 'none';
}

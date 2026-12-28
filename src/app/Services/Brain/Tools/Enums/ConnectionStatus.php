<?php

namespace App\Services\Brain\Tools\Enums;

/** State of a connection to a tool server. */
enum ConnectionStatus: string
{
    case Pending = 'pending';
    case Connected = 'connected';
    case NeedsReauth = 'needs_reauth';
    case Error = 'error';
    case Disconnected = 'disconnected';
}

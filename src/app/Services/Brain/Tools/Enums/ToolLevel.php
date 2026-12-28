<?php

namespace App\Services\Brain\Tools\Enums;

/** What a tool of a connected server may do; a tool that is `off` is not used at all. */
enum ToolLevel: string
{
    case Off = 'off';
    case Read = 'read';
    case Write = 'write';
    case Send = 'send';
    case Destructive = 'destructive';
}

<?php

namespace App\Services\Brain\Operator\Enums;

/** State of an operator task. */
enum TaskStatus: string
{
    case Running = 'running';
    case Waiting = 'waiting_approval';
    case Completed = 'completed';
    case Failed = 'failed';
    case Stopped = 'stopped';
}

<?php

namespace App\Services\Brain\Operator\Enums;

/** Whether calls that change something wait for the owner. */
enum OperatorMode: string
{
    case Approval = 'approval';
    case Auto = 'auto';
}

<?php

namespace App\Services\Brain\Operator\Enums;

/** What was decided about a tool call. */
enum CallOutcome: string
{
    case Pending = 'pending'; // waits for the owner
    case Auto = 'auto'; // made without asking
    case Approved = 'approved';
    case Rejected = 'rejected'; // by the owner
    case Refused = 'refused'; // by a rule
    case Expired = 'expired';
    case DryRun = 'dry_run';
}

<?php

namespace App\Services\AI;

/** A provider did not answer a text request. */
class ProviderError extends \Exception
{
    /** @param  ?int  $status  the HTTP status, null when there was no answer */
    public function __construct(string $message, public readonly ?int $status = null)
    {
        parent::__construct($message);
    }
}

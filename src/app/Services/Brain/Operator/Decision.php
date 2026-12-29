<?php

namespace App\Services\Brain\Operator;

/** What happens with a tool call the model asked for. */
final readonly class Decision
{
    public const EXECUTE = 'execute';

    public const ASK = 'ask';

    public const REFUSE = 'refuse';

    public const DRY_RUN = 'dry_run';

    /**
     * @param  ?string  $reason  code of a refusal
     * @param  ?string  $message  the refusal in words, for the model
     * @param  bool  $outsideBase  the message goes to an address that is not in the contact base
     */
    public function __construct(
        public string $kind,
        public ?string $reason = null,
        public ?string $message = null,
        public bool $outsideBase = false,
    ) {}
}

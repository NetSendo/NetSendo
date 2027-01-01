<?php

namespace App\Services\Mail\DirectMail;

/**
 * The answer of RecipientPolicy: either blocked with a reason code, or allowed
 * with the warning codes a human should see before writing.
 */
final readonly class RecipientCheck
{
    public const DELETED = 'deleted';
    public const BOUNCED = 'bounced';
    public const SUPPRESSED = 'suppressed';
    public const NO_ADDRESS = 'no_address';
    public const NOT_ACTIVE = 'not_active';
    public const DO_NOT_CONTACT = 'do_not_contact';
    public const CRM_CONTACT_DELETED = 'crm_contact_deleted';
    public const NO_ACTIVE_SUBSCRIPTION = 'no_active_subscription';

    /**
     * @param list<string> $warnings
     */
    private function __construct(
        public bool $blocked,
        public ?string $reason,
        public array $warnings,
    ) {
    }

    public static function blockedBy(string $reason): self
    {
        return new self(true, $reason, []);
    }

    /**
     * @param list<string> $warnings
     */
    public static function allowed(array $warnings = []): self
    {
        return new self(false, null, $warnings);
    }

    /**
     * @return array{blocked: bool, reason: ?string, warnings: list<string>}
     */
    public function toArray(): array
    {
        return [
            'blocked' => $this->blocked,
            'reason' => $this->reason,
            'warnings' => $this->warnings,
        ];
    }
}

<?php

namespace App\Services\Mail\DirectMail;

/**
 * A one-to-one mail that was not queued. Nothing was stored.
 */
class DirectMailRefused extends \RuntimeException
{
    public const RECIPIENT_BLOCKED = 'recipient_blocked';
    public const WARNINGS_NOT_CONFIRMED = 'warnings_not_confirmed';
    public const NO_MAILBOX = 'no_mailbox';
    public const MAILBOX_NOT_ALLOWED = 'mailbox_not_allowed';
    public const THREAD_MISMATCH = 'thread_mismatch';

    public function __construct(
        public readonly string $reasonCode,
        public readonly ?RecipientCheck $check = null,
    ) {
        parent::__construct("Direct mail refused: {$reasonCode}");
    }
}

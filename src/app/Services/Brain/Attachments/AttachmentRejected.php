<?php

namespace App\Services\Brain\Attachments;

use RuntimeException;

/**
 * A file that cannot be taken. The message is written for the user; `reason` is one of
 * disabled, too_large (limit, in MB), too_many_pixels, unsupported, corrupt, pdf_password,
 * pdf_unavailable, too_many_files (max), not_found.
 */
class AttachmentRejected extends RuntimeException
{
    public function __construct(public readonly string $reason, public readonly array $params = [])
    {
        parent::__construct(__('brain.attachments.rejected.'.$reason, $params));
    }
}

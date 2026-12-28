<?php

namespace App\Services\Mail\Providers\Concerns;

use Symfony\Component\Mime\Email;

/**
 * Puts the custom headers of a send on a Symfony email.
 */
trait AppliesCustomHeaders
{
    /**
     * Message-ID is an identification header: added as text, Symfony throws.
     *
     * @param array<string, string> $headers
     */
    protected function applyCustomHeaders(Email $email, array $headers): void
    {
        foreach ($headers as $name => $value) {
            if (strcasecmp($name, 'Message-ID') === 0) {
                $email->getHeaders()->remove('Message-ID');
                $email->getHeaders()->addIdHeader('Message-ID', trim($value, '<> '));

                continue;
            }

            $email->getHeaders()->addTextHeader($name, $value);
        }
    }
}

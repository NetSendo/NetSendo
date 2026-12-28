<?php

namespace Tests\Unit\Mail;

use App\Services\Mail\Providers\Concerns\AppliesCustomHeaders;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mime\Email;

class AppliesCustomHeadersTest extends TestCase
{
    public function test_message_id_becomes_an_id_header_and_the_rest_stay_text(): void
    {
        $provider = new class {
            use AppliesCustomHeaders {
                applyCustomHeaders as public;
            }
        };
        $email = new Email();

        $provider->applyCustomHeaders($email, [
            'Message-ID' => '<abc@example.com>',
            'In-Reply-To' => '<prev@example.com>',
            'X-Test' => '1',
        ]);

        $this->assertSame('<abc@example.com>', $email->getHeaders()->get('Message-ID')->getBodyAsString());
        $this->assertSame('<prev@example.com>', $email->getHeaders()->get('In-Reply-To')->getBodyAsString());
        $this->assertSame('1', $email->getHeaders()->get('X-Test')->getBodyAsString());

        // Whatever the spelling, it replaces the one already there
        $provider->applyCustomHeaders($email, ['message-id' => '<next@example.com>']);

        $this->assertCount(1, iterator_to_array($email->getHeaders()->all('Message-ID'), false));
        $this->assertSame('<next@example.com>', $email->getHeaders()->get('Message-ID')->getBodyAsString());
    }
}

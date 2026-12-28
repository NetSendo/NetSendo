<?php

namespace App\Services\Brain\Tools\Data;

/** How a tool server introduces itself. */
final readonly class ServerHello
{
    public function __construct(
        public string $name,
        public ?string $title = null,
        public ?string $version = null,
    ) {
    }
}

<?php

namespace App\Services\Brain\Tools\Exceptions;

use RuntimeException;

/** The server wants a (new) login. Both values come from the server and are not checked. */
class LoginRequired extends RuntimeException
{
    public function __construct(
        public readonly ?string $resourceMetadataUrl = null,
        public readonly ?string $scope = null,
    ) {
        parent::__construct('The server requires a login.');
    }
}

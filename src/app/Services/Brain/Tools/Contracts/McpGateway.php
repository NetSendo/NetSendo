<?php

namespace App\Services\Brain\Tools\Contracts;

use App\Services\Brain\Tools\Data\ServerHello;
use App\Services\Brain\Tools\Data\ToolCallResult;
use App\Services\Brain\Tools\Data\ToolDefinition;
use App\Services\Brain\Tools\Exceptions\LoginRequired;
use App\Services\Brain\Tools\Exceptions\ServerRefused;
use App\Services\Brain\Tools\Exceptions\ServerUnreachable;
use App\Services\Brain\Tools\Exceptions\ToolNotPermitted;

/** Talks to one tool server. Each call stands alone: no connection is kept between calls. */
interface McpGateway
{
    /** @throws LoginRequired|ServerRefused|ServerUnreachable */
    public function hello(string $url, #[\SensitiveParameter] ?string $token): ServerHello;

    /**
     * @return list<ToolDefinition>
     *
     * @throws LoginRequired|ServerRefused|ServerUnreachable
     */
    public function listTools(string $url, #[\SensitiveParameter] ?string $token): array;

    /**
     * An error the server answers the call with is a result with isError, not an exception.
     *
     * @param  array<string, mixed>  $arguments
     *
     * @throws LoginRequired|ServerRefused|ServerUnreachable|ToolNotPermitted
     */
    public function callTool(string $url, #[\SensitiveParameter] ?string $token, string $name, array $arguments): ToolCallResult;
}

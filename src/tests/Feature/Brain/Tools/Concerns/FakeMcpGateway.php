<?php

namespace Tests\Feature\Brain\Tools\Concerns;

use App\Services\Brain\Tools\Contracts\McpGateway;
use App\Services\Brain\Tools\Data\ServerHello;
use App\Services\Brain\Tools\Data\ToolCallResult;
use App\Services\Brain\Tools\Data\ToolDefinition;
use App\Services\Brain\Tools\Exceptions\LoginRequired;

/** A tool server in memory. Every call is recorded, also one that ends in an exception. */
class FakeMcpGateway implements McpGateway
{
    /** @var list<array{method: string, url: string, token: ?string, tool: ?string, arguments: ?array<string, mixed>}> */
    public array $calls = [];

    private ServerHello $server;

    /** @var list<ToolDefinition> */
    private array $tools = [];

    /** @var array<string, ToolCallResult> */
    private array $answers = [];

    private ?string $loginMetadataUrl = null;

    /** The metadata address named to a caller without the expected token. */
    private ?string $loginChallenge = null;

    private ?\Closure $during = null;

    private ?string $expectedToken = null;

    private ?\Throwable $failure = null;

    /** Calls left to fail; null means every call until recover(). */
    private ?int $failuresLeft = null;

    public function __construct()
    {
        $this->server = new ServerHello('example-tools', 'Example Tools', '1.0');
    }

    public function withServer(string $name, ?string $title = null, ?string $version = null): static
    {
        $this->server = new ServerHello($name, $title, $version);

        return $this;
    }

    /**
     * @param  list<ToolDefinition|array{name: string, title?: ?string, description?: ?string, inputSchema?: array<string, mixed>, annotations?: array<string, mixed>}>  $definitions
     */
    public function withTools(array $definitions): static
    {
        $this->tools = array_map(fn (ToolDefinition|array $tool) => $tool instanceof ToolDefinition ? $tool : new ToolDefinition(
            name: $tool['name'],
            title: $tool['title'] ?? null,
            description: $tool['description'] ?? null,
            inputSchema: $tool['inputSchema'] ?? [],
            annotations: $tool['annotations'] ?? [],
        ), array_values($definitions));

        return $this;
    }

    public function answer(string $tool, string $text, bool $isError = false): static
    {
        $this->answers[$tool] = new ToolCallResult($text, truncated: false, isError: $isError);

        return $this;
    }

    /** Every call throws LoginRequired until allowAccess(). */
    public function requireLogin(string $metadataUrl): static
    {
        $this->loginMetadataUrl = $metadataUrl;

        return $this;
    }

    /** Every call without this token throws LoginRequired, as a server that needs a login does. */
    public function requireToken(string $token, ?string $metadataUrl = null): static
    {
        $this->expectedToken = $token;
        $this->loginChallenge = $metadataUrl;

        return $this;
    }

    public function allowAccess(): static
    {
        $this->loginMetadataUrl = null;
        $this->expectedToken = null;

        return $this;
    }

    /** The next $times calls throw $e, or every call until recover() when $times is null. */
    public function fail(\Throwable $e, ?int $times = null): static
    {
        $this->failure = $e;
        $this->failuresLeft = $times;

        return $this;
    }

    public function recover(): static
    {
        $this->failure = null;
        $this->failuresLeft = null;

        return $this;
    }

    /** Runs $hook, given the method name, inside every call: what happens elsewhere while the server answers. */
    public function during(\Closure $hook): static
    {
        $this->during = $hook;

        return $this;
    }

    public function hello(string $url, ?string $token): ServerHello
    {
        $this->receive('hello', $url, $token);

        return $this->server;
    }

    public function listTools(string $url, ?string $token): array
    {
        $this->receive('listTools', $url, $token);

        return $this->tools;
    }

    /** A listed tool without an answer returns an empty text; an unknown tool an error result. */
    public function callTool(string $url, ?string $token, string $name, array $arguments): ToolCallResult
    {
        $this->receive('callTool', $url, $token, $name, $arguments);

        if (isset($this->answers[$name])) {
            return $this->answers[$name];
        }

        $listed = in_array($name, array_map(fn (ToolDefinition $tool) => $tool->name, $this->tools), true);

        return $listed
            ? new ToolCallResult('', truncated: false, isError: false)
            : new ToolCallResult("Unknown tool: {$name}", truncated: false, isError: true);
    }

    /** @param  ?array<string, mixed>  $arguments */
    private function receive(string $method, string $url, ?string $token, ?string $tool = null, ?array $arguments = null): void
    {
        $this->calls[] = compact('method', 'url', 'token', 'tool', 'arguments');

        if ($this->during !== null) {
            ($this->during)($method);
        }

        if ($this->failure !== null && $this->failuresLeft !== 0) {
            if ($this->failuresLeft !== null) {
                $this->failuresLeft--;
            }

            throw $this->failure;
        }

        if ($this->loginMetadataUrl !== null) {
            throw new LoginRequired($this->loginMetadataUrl);
        }

        if ($this->expectedToken !== null && $token !== $this->expectedToken) {
            throw new LoginRequired($this->loginChallenge);
        }
    }
}

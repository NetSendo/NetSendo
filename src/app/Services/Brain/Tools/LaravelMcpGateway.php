<?php

namespace App\Services\Brain\Tools;

use App\Services\Brain\Tools\Contracts\McpGateway;
use App\Services\Brain\Tools\Data\ServerHello;
use App\Services\Brain\Tools\Data\ToolCallResult;
use App\Services\Brain\Tools\Data\ToolDefinition;
use App\Services\Brain\Tools\Exceptions\LoginRequired;
use App\Services\Brain\Tools\Exceptions\ServerRefused;
use App\Services\Brain\Tools\Exceptions\ServerUnreachable;
use App\Services\Brain\Tools\Exceptions\ToolNotPermitted;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Laravel\Mcp\Client\Exceptions\AuthorizationRequiredException;
use Laravel\Mcp\Client\Primitives\Tool;
use Laravel\Mcp\Exceptions\ClientException;
use Laravel\Mcp\Exceptions\JsonRpcException;
use Laravel\Mcp\WebClient;

/** The gateway over the laravel/mcp client: the only class that knows its results and exceptions. */
class LaravelMcpGateway implements McpGateway
{
    /** For a whole call of the gateway, with all the requests it takes. */
    private const TIMEOUT_SECONDS = 30;

    private const MAX_MESSAGE_CHARS = 500;

    /** An address in a message: the scheme, a user name if any, the host with its port, the rest. */
    private const ADDRESS = '~(https?://)(?:[^\s/?#]*@)?(\[[^\s/?#\]]*\](?::\d+)?|[^\s/?#\]@]+)(\S*+)~i';

    /** What a sentence puts right after an address; the package writes addresses in brackets. */
    private const PUNCTUATION = '])>"\'.,:;';

    public function hello(string $url, #[\SensitiveParameter] ?string $token): ServerHello
    {
        return $this->withClient($url, $token, function (WebClient $client) use ($url): ServerHello {
            $server = $client->serverInfo();

            return new ServerHello(
                $server->name ?? (string) parse_url($url, PHP_URL_HOST),
                $server?->title,
                $server?->version,
            );
        });
    }

    public function listTools(string $url, #[\SensitiveParameter] ?string $token): array
    {
        return $this->withClient($url, $token, fn (WebClient $client): array => $client->tools()
            ->map(fn (Tool $tool) => new ToolDefinition(
                name: $tool->name,
                title: $tool->title,
                description: $tool->description,
                inputSchema: $tool->inputSchema,
                annotations: $tool->annotations,
            ))
            ->values()
            ->all());
    }

    public function callTool(string $url, #[\SensitiveParameter] ?string $token, string $name, array $arguments): ToolCallResult
    {
        return $this->withClient($url, $token, function (WebClient $client, GuardedHttpTransport $transport) use ($name, $arguments): ToolCallResult {
            // First the greeting: an error in it is about the server, not about this call.
            $client->connect();

            try {
                $result = $client->callTool($name, $arguments);
            } catch (JsonRpcException $e) {
                return $this->result($e->getMessage(), isError: true);
            } catch (AuthorizationRequiredException $e) {
                // The package takes a 403 for a missing login. The greeting went through with
                // this login, so it is about this tool, unless the server says otherwise.
                if ($transport->lastStatus() === 403 && $e->challenge?->error !== 'invalid_token') {
                    throw new ToolNotPermitted;
                }

                throw $e;
            }

            $texts = array_filter(
                $result->content,
                fn (array $item) => ($item['type'] ?? null) === 'text' && is_string($item['text'] ?? null),
            );

            return $this->result(implode("\n", array_column($texts, 'text')), $result->isError);
        });
    }

    private function result(string $text, bool $isError): ToolCallResult
    {
        $limit = (int) config('netsendo.brain_tools.max_result_chars');

        return new ToolCallResult(mb_substr($text, 0, $limit), mb_strlen($text) > $limit, $isError);
    }

    /**
     * Runs $use with a new client and turns the package's exceptions into those of this module.
     *
     * @template T
     *
     * @param  callable(WebClient, GuardedHttpTransport): T  $use
     * @return T
     */
    private function withClient(string $url, #[\SensitiveParameter] ?string $token, callable $use): mixed
    {
        $transport = new GuardedHttpTransport($url, self::TIMEOUT_SECONDS);
        $client = $this->client($transport)->withTimeout(self::TIMEOUT_SECONDS);

        if ($token !== null && $token !== '') {
            $client->withToken($token);
        }

        try {
            return $use($client, $transport);
        } catch (AuthorizationRequiredException $e) {
            throw new LoginRequired($e->resourceMetadataUrl(), $e->scope());
        } catch (ClientException|JsonRpcException $e) {
            // The client wraps whatever stopped its second greeting, a refusal included.
            for ($cause = $e->getPrevious(); $cause !== null; $cause = $cause->getPrevious()) {
                if ($cause instanceof ServerRefused) {
                    throw $cause;
                }
            }

            throw new ServerUnreachable($this->safeMessage($e->getMessage(), $token));
        } catch (InvalidArgumentException) {
            // Guzzle repeats a header it cannot send, and the header is the token.
            throw new ServerUnreachable('The request to the server could not be built.');
        }
    }

    /**
     * The package's client with a limit on every tool list, also on the one the package
     * asks for by itself when a server rejects the headers of a call. Without a limit it
     * asks for pages without end.
     */
    private function client(GuardedHttpTransport $transport): WebClient
    {
        return new class($transport) extends WebClient
        {
            public function tools(?int $limit = null, ?iterable $default = null): Collection
            {
                // One more than the maximum, so that the caller can tell there were too many.
                return parent::tools($limit ?? (int) config('netsendo.brain_tools.max_tools_per_connection') + 1, $default);
            }
        };
    }

    /**
     * The message without the token, and with only the host of every address: a path or a query
     * may hold a key.
     * The original exception is not attached: a log would print its message.
     */
    private function safeMessage(string $message, #[\SensitiveParameter] ?string $token): string
    {
        if ($token !== null && $token !== '') {
            $message = str_replace($token, '[token]', $message);
        }

        $message = (string) preg_replace_callback(
            self::ADDRESS,
            fn (array $part): string => $part[1].$part[2].substr($part[3], strlen(rtrim($part[3], self::PUNCTUATION))),
            $message,
        );

        return Str::limit($message, self::MAX_MESSAGE_CHARS);
    }
}

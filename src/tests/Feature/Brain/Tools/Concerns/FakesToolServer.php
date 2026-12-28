<?php

namespace Tests\Feature\Brain\Tools\Concerns;

use App\Services\Brain\Tools\Contracts\McpGateway;
use App\Services\Net\HostResolver;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/** Stands in for the outside world of a tool connection: DNS and the tool server. */
trait FakesToolServer
{
    /**
     * Hosts that are not listed do not resolve. Call it again to change what a host points to.
     *
     * @param  array<string, list<string>>  $hostToAddresses
     */
    protected function fakeHosts(array $hostToAddresses): void
    {
        $this->app->instance(HostResolver::class, new class($hostToAddresses) extends HostResolver
        {
            /** @param  array<string, list<string>>  $hosts */
            public function __construct(private readonly array $hosts)
            {
                parent::__construct();
            }

            public function addresses(string $host): array
            {
                return $this->hosts[$host] ?? [];
            }
        });
    }

    protected function fakeGateway(): FakeMcpGateway
    {
        return $this->app->instance(McpGateway::class, new FakeMcpGateway);
    }

    /** The gateway of the package again, for a server faked at the HTTP level with fakeServer(). */
    protected function realGateway(): McpGateway
    {
        $this->app->forgetInstance(McpGateway::class);

        return $this->app->make(McpGateway::class);
    }

    /**
     * Answers by JSON-RPC method: ['result' => …] or ['error' => …], a whole HTTP response, or a
     * closure that is given the message and returns one of them. A method that is not
     * listed is unknown to the server, which sends the client from server/discover to initialize.
     *
     * @param  array<string, array<string, mixed>|PromiseInterface|\Closure>  $answers
     */
    protected function fakeServer(array $answers = []): void
    {
        $answers += [
            'initialize' => ['result' => [
                'protocolVersion' => '2025-11-25',
                'capabilities' => ['tools' => []],
                'serverInfo' => ['name' => 'mail', 'title' => 'Mail server', 'version' => '2.1'],
            ]],
            'tools/list' => ['result' => ['tools' => [[
                'name' => 'mail_list',
                'title' => 'List mail',
                'description' => 'Lists messages',
                'inputSchema' => ['type' => 'object', 'properties' => ['mailbox' => ['type' => 'string']]],
                'annotations' => ['readOnlyHint' => true],
            ]]]],
            'tools/call' => $this->content([['type' => 'text', 'text' => 'hello']]),
        ];

        Http::fake(function (Request $request) use ($answers) {
            $message = json_decode($request->body(), true);

            if ($message['method'] === 'notifications/initialized') {
                return Http::response('', 202);
            }

            $answer = $answers[$message['method']] ?? ['error' => ['code' => -32601, 'message' => 'Method not found']];
            $answer = $answer instanceof \Closure ? $answer($message) : $answer;

            return $answer instanceof PromiseInterface
                ? $answer
                : Http::response(['jsonrpc' => '2.0', 'id' => $message['id'], ...$answer]);
        });
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return array<string, mixed>
     */
    protected function content(array $items): array
    {
        return ['result' => ['content' => $items]];
    }

    /** A server that turns a request away; with $challenge = null it does not say why. */
    protected function refusal(int $status = 403, ?string $challenge = 'Bearer error="insufficient_scope", scope="admin"'): PromiseInterface
    {
        return Http::response('{"error":"server-text"}', $status, $challenge === null ? [] : ['WWW-Authenticate' => $challenge]);
    }
}

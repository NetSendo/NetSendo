<?php

namespace Tests\Feature\Brain\Tools;

use App\Services\Brain\Tools\Contracts\McpGateway;
use App\Services\Brain\Tools\Exceptions\LoginRequired;
use App\Services\Brain\Tools\Exceptions\ServerRefused;
use App\Services\Brain\Tools\Exceptions\ServerUnreachable;
use App\Services\Brain\Tools\Exceptions\ToolNotPermitted;
use App\Services\Brain\Tools\GuardedHttpTransport;
use App\Services\Brain\Tools\LaravelMcpGateway;
use App\Services\Net\HostResolver;
use GuzzleHttp\Exception\ResponseException;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Brain\Tools\Concerns\FakesToolServer;
use Tests\TestCase;

/** The real laravel/mcp client against a tool server faked at the HTTP level. */
class McpGatewayTest extends TestCase
{
    use FakesToolServer;

    private const URL = 'https://tools.example.com/mcp';

    protected function setUp(): void
    {
        parent::setUp();

        config(['netsendo.brain_tools.allow_private_hosts' => false]);
        $this->fakeHosts(['tools.example.com' => ['93.184.216.34']]);
    }

    private function gateway(): McpGateway
    {
        return $this->app->make(McpGateway::class);
    }

    private function unreachable(callable $call): ServerUnreachable
    {
        try {
            $call();
        } catch (ServerUnreachable $e) {
            return $e;
        }

        $this->fail('The server was not reported as unreachable');
    }

    public function test_the_container_resolves_the_package_gateway(): void
    {
        $this->assertInstanceOf(LaravelMcpGateway::class, $this->gateway());
    }

    public function test_the_gateway_lists_and_calls_tools_on_a_fake_server(): void
    {
        $this->fakeServer();

        $tools = $this->gateway()->listTools(self::URL, 't0ken');

        $this->assertCount(1, $tools);
        $this->assertSame('mail_list', $tools[0]->name);
        $this->assertSame('List mail', $tools[0]->title);
        $this->assertSame('Lists messages', $tools[0]->description);
        $this->assertSame(['type' => 'object', 'properties' => ['mailbox' => ['type' => 'string']]], $tools[0]->inputSchema);
        $this->assertSame(['readOnlyHint' => true], $tools[0]->annotations);

        $result = $this->gateway()->callTool(self::URL, 't0ken', 'mail_list', ['mailbox' => 'a@b.pl']);

        $this->assertSame('hello', $result->text);
        $this->assertFalse($result->isError);
        $this->assertFalse($result->truncated);
        Http::assertSent(fn (Request $r) => $r->hasHeader('Authorization', 'Bearer t0ken'));
        Http::assertNotSent(fn (Request $r) => ! $r->hasHeader('Authorization', 'Bearer t0ken'));
        Http::assertSent(fn (Request $r) => $r['method'] === 'tools/call'
            && $r['params'] === ['name' => 'mail_list', 'arguments' => ['mailbox' => 'a@b.pl']]);
    }

    public function test_hello_names_the_server_and_works_without_a_token(): void
    {
        $this->fakeServer();

        $hello = $this->gateway()->hello(self::URL, null);

        $this->assertSame(['mail', 'Mail server', '2.1'], [$hello->name, $hello->title, $hello->version]);
        Http::assertNotSent(fn (Request $r) => $r->hasHeader('Authorization'));
    }

    public function test_hello_falls_back_to_the_host_when_the_server_gives_no_name(): void
    {
        $this->fakeServer(['server/discover' => ['result' => [
            'supportedVersions' => ['2026-07-28'],
            'capabilities' => [],
        ]]]);

        $hello = $this->gateway()->hello(self::URL, null);

        $this->assertSame(['tools.example.com', null, null], [$hello->name, $hello->title, $hello->version]);
    }

    public function test_a_401_becomes_login_required_with_the_metadata_url(): void
    {
        $metadata = 'https://tools.example.com/.well-known/oauth-protected-resource/mcp';
        Http::fake(['*' => Http::response('', 401, [
            'WWW-Authenticate' => 'Bearer resource_metadata="'.$metadata.'", scope="mail.read mail.write"',
        ])]);

        foreach ([
            fn () => $this->gateway()->hello(self::URL, null),
            fn () => $this->gateway()->listTools(self::URL, null),
            fn () => $this->gateway()->callTool(self::URL, null, 'mail_list', []),
        ] as $call) {
            try {
                $call();
                $this->fail('No login was asked for');
            } catch (LoginRequired $e) {
                $this->assertSame($metadata, $e->resourceMetadataUrl);
                $this->assertSame('mail.read mail.write', $e->scope);
            }
        }
    }

    /** @return array<string, array{int, ?string, class-string<\Throwable>}> */
    public static function refusedCalls(): array
    {
        return [
            'a missing permission' => [403, 'Bearer error="insufficient_scope", scope="admin"', ToolNotPermitted::class],
            'no reason given' => [403, null, ToolNotPermitted::class],
            'a token that is no longer good' => [403, 'Bearer error="invalid_token"', LoginRequired::class],
            'no login' => [401, null, LoginRequired::class],
            'no login, whatever the reason says' => [401, 'Bearer error="insufficient_scope"', LoginRequired::class],
        ];
    }

    /** @param  class-string<\Throwable>  $expected */
    #[DataProvider('refusedCalls')]
    public function test_a_refused_call_is_about_the_tool_unless_the_login_is_no_longer_good(int $status, ?string $challenge, string $expected): void
    {
        $this->fakeServer(['tools/call' => $this->refusal($status, $challenge)]);

        try {
            $this->gateway()->callTool(self::URL, 't0ken', 'mail_list', []);
            $this->fail('The call was not refused');
        } catch (LoginRequired|ToolNotPermitted $e) {
            $this->assertInstanceOf($expected, $e);
            $this->assertStringNotContainsString('server-text', $e->getMessage());
            $this->assertStringNotContainsString('admin', $e->getMessage());
            $this->assertNull($e->getPrevious());
        }
    }

    public function test_a_403_to_anything_but_a_call_asks_for_a_login(): void
    {
        $everything = ['initialize' => $this->refusal(), 'server/discover' => $this->refusal()];

        foreach ([
            [$everything, fn () => $this->gateway()->hello(self::URL, 't0ken')],
            [['tools/list' => $this->refusal()], fn () => $this->gateway()->listTools(self::URL, 't0ken')],
            // The greeting before the call: the server lets nobody in.
            [$everything, fn () => $this->gateway()->callTool(self::URL, 't0ken', 'mail_list', [])],
        ] as [$answers, $request]) {
            Http::swap(new Factory);
            $this->fakeServer($answers);

            try {
                $request();
                $this->fail('No login was asked for');
            } catch (LoginRequired $e) {
                $this->assertSame('admin', $e->scope);
            }
        }
    }

    public function test_a_redirect_is_not_followed(): void
    {
        Http::fake(['*' => Http::response('', 302, ['Location' => 'https://elsewhere.example.com/mcp'])]);

        $this->unreachable(fn () => $this->gateway()->listTools(self::URL, 't0ken'));

        // The client tries both of its greetings (server/discover, then initialize), each once
        // and each at the original address.
        Http::assertSentCount(2);
        Http::assertNotSent(fn (Request $r) => $r->url() !== self::URL);
    }

    public function test_a_json_rpc_error_on_a_call_is_an_error_result_not_a_dead_server(): void
    {
        $this->fakeServer(['tools/call' => ['error' => ['code' => -32602, 'message' => 'Missing mailbox']]]);

        $result = $this->gateway()->callTool(self::URL, 't0ken', 'mail_list', []);

        $this->assertTrue($result->isError);
        $this->assertSame('Missing mailbox', $result->text);
        $this->assertFalse($result->truncated);
    }

    public function test_a_json_rpc_error_elsewhere_means_the_server_does_not_work(): void
    {
        $this->fakeServer(['tools/list' => ['error' => ['code' => -32603, 'message' => 'Boom']]]);
        $e = $this->unreachable(fn () => $this->gateway()->listTools(self::URL, 't0ken'));
        $this->assertSame('Boom', $e->getMessage());

        Http::swap(new Factory);
        $this->fakeServer(['initialize' => ['error' => ['code' => -32603, 'message' => 'Boom']]]);
        $e = $this->unreachable(fn () => $this->gateway()->callTool(self::URL, 't0ken', 'mail_list', []));
        $this->assertSame('Boom', $e->getMessage());
    }

    public function test_an_error_reported_by_the_tool_is_kept(): void
    {
        $answer = $this->content([['type' => 'text', 'text' => 'No such mailbox']]);
        $answer['result']['isError'] = true;
        $this->fakeServer(['tools/call' => $answer]);

        $result = $this->gateway()->callTool(self::URL, 't0ken', 'mail_list', []);

        $this->assertTrue($result->isError);
        $this->assertSame('No such mailbox', $result->text);
    }

    public function test_long_results_are_cut_at_the_limit(): void
    {
        $this->fakeServer(['tools/call' => $this->content([['type' => 'text', 'text' => str_repeat('ż', 25000)]])]);

        $result = $this->gateway()->callTool(self::URL, 't0ken', 'mail_list', []);

        $this->assertSame(20000, mb_strlen($result->text));
        $this->assertTrue($result->truncated);
    }

    public function test_content_that_is_not_text_is_dropped(): void
    {
        $this->fakeServer(['tools/call' => $this->content([
            ['type' => 'text', 'text' => 'one'],
            ['type' => 'image', 'data' => 'AAAA', 'mimeType' => 'image/png', 'text' => 'hidden'],
            ['type' => 'text', 'text' => 'two'],
        ])]);

        $result = $this->gateway()->callTool(self::URL, 't0ken', 'mail_list', []);

        $this->assertSame("one\ntwo", $result->text);
        $this->assertFalse($result->truncated);
    }

    public function test_pin_options_name_the_checked_address(): void
    {
        $pin = fn (string $url, array $addresses) => GuardedHttpTransport::pinOptions($url, $addresses);

        $this->assertSame(
            ['curl' => [CURLOPT_RESOLVE => ['tools.example.com:443:93.184.216.34']]],
            $pin(self::URL, ['93.184.216.34']),
        );
        $this->assertSame(
            ['curl' => [CURLOPT_RESOLVE => ['tools.example.com:8443:93.184.216.34,93.184.216.35']]],
            $pin('HTTPS://Tools.Example.com:8443/mcp', ['93.184.216.34', '93.184.216.35']),
        );
        $this->assertSame([], $pin(self::URL, []));
        $this->assertSame([], $pin('https://93.184.216.34/mcp', ['93.184.216.34'])); // nothing to look up
    }

    public function test_every_request_of_a_call_is_pinned(): void
    {
        $pins = [];
        Http::fake(function (Request $request, array $options) use (&$pins) {
            $pins[] = $options['curl'][CURLOPT_RESOLVE] ?? null;
            $this->assertFalse($options['allow_redirects']);
        });
        $this->fakeServer();

        $this->gateway()->listTools(self::URL, 't0ken');

        // server/discover, initialize, notifications/initialized, tools/list
        $this->assertSame(array_fill(0, 4, ['tools.example.com:443:93.184.216.34']), $pins);
    }

    public function test_a_pinned_request_really_goes_out_through_curl(): void
    {
        // Not faked: Guzzle hands streamed requests to PHP streams, which refuse a pin, unless
        // the transport asks for curl. The proxy is a closed local port, so nothing leaves.
        Http::globalOptions(['proxy' => 'http://127.0.0.1:1']);

        $e = $this->unreachable(fn () => $this->gateway()->hello(self::URL, null));

        $this->assertStringContainsString('cURL error', $e->getMessage());
    }

    public function test_an_address_that_turns_private_between_requests_is_refused(): void
    {
        // The first greeting is rejected, and by the second one the host points inside.
        Http::fake(function () {
            $this->fakeHosts(['tools.example.com' => ['10.0.0.5']]);

            return Http::response('', 400);
        });

        try {
            $this->gateway()->listTools(self::URL, 't0ken');
            $this->fail('The address was not refused');
        } catch (ServerRefused $e) {
            $this->assertSame('private_address', $e->reason);
        }

        Http::assertSentCount(1);
    }

    public function test_the_failure_message_names_the_endpoint_but_no_secret(): void
    {
        Http::fake(['*' => Http::response([
            'jsonrpc' => '2.0', 'id' => 1, 'error' => ['code' => -32603, 'message' => 'Bad token s3cret-token'],
        ])]);
        $e = $this->unreachable(fn () => $this->gateway()->hello(self::URL, 's3cret-token'));
        $this->assertStringContainsString('Bad token', $e->getMessage());
        $this->assertStringNotContainsString('s3cret-token', $e->getMessage());

        Http::swap(new Factory);
        Http::fake(['*' => Http::response('', 503)]);
        $e = $this->unreachable(fn () => $this->gateway()->hello(self::URL.'?key=url-secret', null));
        $this->assertStringContainsString('https://tools.example.com', $e->getMessage());
        $this->assertStringNotContainsString('url-secret', $e->getMessage());
        $this->assertNull($e->getPrevious());
    }

    /** @return array<string, array{\Closure, string}> what the server does, and the message about it */
    public static function failuresThatNameTheAddress(): array
    {
        $server = 'https://tools.example.com';

        return [
            'a redirect' => [
                fn () => Http::response('', 302, ['Location' => '/elsewhere']),
                "The endpoint [{$server}] responded with a redirect [302], which is not followed.",
            ],
            'an error status' => [
                fn () => Http::response('', 500),
                "Unexpected HTTP status [500] from endpoint [{$server}].",
            ],
            'no connection' => [
                fn (string $url) => Http::failedConnection("cURL error 7: Failed to connect for {$url}"),
                "HTTP request to [{$server}] failed: cURL error 7: Failed to connect for {$server}",
            ],
            'an answer that is too large' => [
                fn () => Http::response(str_repeat(' ', GuardedHttpTransport::MAX_TOTAL_RESPONSE_BYTES + 1)),
                "The response from [{$server}] was too large.",
            ],
            'an error of its own with addresses in it' => [
                fn () => Http::response(['jsonrpc' => '2.0', 'id' => 1, 'error' => [
                    'code' => -32603,
                    'message' => 'See https://me:SECRET@help.example.com/SECRET, (http://[2001:db8::1]:8080/SECRET?a=SECRET) or HTTPS://plain.example.com.',
                ]]),
                'See https://help.example.com, (http://[2001:db8::1]:8080) or HTTPS://plain.example.com.',
            ],
        ];
    }

    #[DataProvider('failuresThatNameTheAddress')]
    public function test_only_the_host_of_an_address_stays_in_the_failure_message(\Closure $answer, string $message): void
    {
        $url = 'https://tools.example.com/s/SECRET-IN-PATH/mcp?key=a]SECRET-IN-QUERY';
        Http::fake(fn () => $answer($url));

        $this->assertStringContainsString($message, $this->unreachable(fn () => $this->gateway()->hello($url, null))->getMessage());
        $this->assertStringNotContainsString('SECRET', $this->unreachable(fn () => $this->gateway()->hello($url, null))->getMessage());
    }

    public function test_a_token_that_does_not_fit_in_a_header_is_not_repeated_in_the_message(): void
    {
        Http::fake();

        $e = $this->unreachable(fn () => $this->gateway()->hello(self::URL, "s3cret\ntoken"));

        $this->assertStringNotContainsString('s3cret', $e->getMessage());
        Http::assertNothingSent();
    }

    public function test_the_requests_of_one_call_share_one_time_budget(): void
    {
        $this->freezeTime();
        $timeouts = [];
        Http::fake(function (Request $request, array $options) use (&$timeouts) {
            $timeouts[] = (float) $options['timeout'];
            $this->travel(10)->seconds();
        });
        $this->fakeServer();

        // server/discover, initialize and notifications/initialized use up the 30 seconds.
        $e = $this->unreachable(fn () => $this->gateway()->listTools(self::URL, 't0ken'));

        $this->assertSame([30.0, 20.0, 10.0], $timeouts);
        $this->assertStringContainsString('30 seconds', $e->getMessage());

        // The next call has a budget of its own.
        $this->unreachable(fn () => $this->gateway()->listTools(self::URL, 't0ken'));
        $this->assertSame([30.0, 20.0, 10.0, 30.0, 20.0, 10.0], $timeouts);
    }

    public function test_the_dns_lookup_counts_against_the_budget(): void
    {
        Http::fake();
        $this->app->instance(HostResolver::class, new class(fn () => $this->travel(31)->seconds()) extends HostResolver
        {
            public function __construct(private readonly \Closure $wait)
            {
                parent::__construct();
            }

            public function addresses(string $host): array
            {
                ($this->wait)();

                return ['93.184.216.34'];
            }
        });

        $this->unreachable(fn () => $this->gateway()->hello(self::URL, null));

        Http::assertNothingSent();
    }

    public function test_a_response_that_is_too_large_is_refused(): void
    {
        $this->fakeServer(['tools/call' => $this->content([
            ['type' => 'text', 'text' => str_repeat('a', GuardedHttpTransport::MAX_TOTAL_RESPONSE_BYTES)],
        ])]);

        $e = $this->unreachable(fn () => $this->gateway()->callTool(self::URL, 't0ken', 'mail_list', []));

        $this->assertStringContainsString('too large', $e->getMessage());
    }

    public function test_the_transfer_of_a_response_that_is_too_large_is_stopped(): void
    {
        $limit = GuardedHttpTransport::MAX_TOTAL_RESPONSE_BYTES;

        // Stand in for curl, which calls these while the answer comes in.
        $stops = [
            fn (array $options) => $options['progress'](0, $limit + 1, 0, 0),
            fn (array $options) => $options['on_headers'](new PsrResponse(200, ['Content-Length' => (string) ($limit + 1)])),
        ];

        foreach ($stops as $stop) {
            Http::swap(new Factory);
            Http::fake(function (Request $request, array $options) use ($stop, $limit) {
                $options['progress']($limit, $limit, 0, 0);
                $options['on_headers'](new PsrResponse(200, ['Content-Length' => (string) $limit]));

                try {
                    $stop($options);
                } catch (\Throwable $e) {
                    // What Guzzle makes of it, here for an answer with an error status.
                    throw new ResponseException('Aborted', $request->toPsrRequest(), new PsrResponse(500), $e);
                }
            });

            $e = $this->unreachable(fn () => $this->gateway()->hello(self::URL, null));

            $this->assertStringContainsString('too large', $e->getMessage());
        }
    }

    public function test_a_compressed_answer_is_neither_asked_for_nor_unpacked(): void
    {
        // A small compressed body could grow far over the limit when unpacked.
        Http::fake(function (Request $request, array $options) {
            $this->assertFalse($options['decode_content']);
            $this->assertSame(['identity'], $request->header('Accept-Encoding'));
        });
        $this->fakeServer();

        $this->assertSame('mail', $this->gateway()->hello(self::URL, null)->name);
    }

    public function test_an_error_answer_that_breaks_off_means_the_server_does_not_work(): void
    {
        Http::fake(fn (Request $request) => throw new ResponseException(
            'cURL error 28: timed out', $request->toPsrRequest(), new PsrResponse(500, [], 'half of a pa'),
        ));

        $e = $this->unreachable(fn () => $this->gateway()->hello(self::URL, null));

        $this->assertStringContainsString('https://tools.example.com', $e->getMessage());
    }

    public function test_listing_stops_just_over_the_maximum(): void
    {
        config(['netsendo.brain_tools.max_tools_per_connection' => 5]);
        $pages = 0;
        $this->fakeServer(['tools/list' => function () use (&$pages) {
            $pages++;

            return ['result' => [
                'tools' => array_map(fn (int $i) => ['name' => "tool_{$pages}_{$i}", 'inputSchema' => []], range(1, 4)),
                'nextCursor' => "page-{$pages}",
            ]];
        }]);

        $this->assertCount(6, $this->gateway()->listTools(self::URL, 't0ken'));
        $this->assertSame(2, $pages);
    }

    /** Tool pages without an end; the server gives up after 50, so that a missing limit fails instead of hanging. */
    private function endlessPages(int &$pages, int $toolsPerPage, int $padding = 0): \Closure
    {
        return function () use (&$pages, $toolsPerPage, $padding) {
            $pages++;
            $tools = [];

            for ($i = 1; $i <= $toolsPerPage; $i++) {
                $tools[] = ['name' => "tool_{$pages}_{$i}", 'inputSchema' => []];
            }

            return ['result' => [
                'tools' => $tools,
                'padding' => str_repeat('a', $padding),
                'nextCursor' => $pages < 50 ? "page-{$pages}" : null,
            ]];
        };
    }

    public function test_a_header_mismatch_on_a_call_does_not_list_tools_without_a_limit(): void
    {
        // The package answers this error by listing the tools again and repeating the call.
        config(['netsendo.brain_tools.max_tools_per_connection' => 5]);
        $pages = 0;
        $this->fakeServer([
            'tools/call' => ['error' => ['code' => -32020, 'message' => 'Header mismatch']],
            'tools/list' => $this->endlessPages($pages, toolsPerPage: 4),
        ]);

        $result = $this->gateway()->callTool(self::URL, 't0ken', 'mail_list', []);

        $this->assertTrue($result->isError);
        $this->assertSame('Header mismatch', $result->text);
        $this->assertSame(2, $pages);
    }

    public function test_listing_after_a_header_mismatch_shares_the_size_budget(): void
    {
        $pages = 0;
        $this->fakeServer([
            'tools/call' => ['error' => ['code' => -32020, 'message' => 'Header mismatch']],
            'tools/list' => $this->endlessPages($pages, toolsPerPage: 0, padding: 500_000),
        ]);

        $e = $this->unreachable(fn () => $this->gateway()->callTool(self::URL, 't0ken', 'mail_list', []));

        $this->assertStringContainsString('too large', $e->getMessage());
        $this->assertSame(5, $pages); // four pages fit in 2 MiB
    }

    public function test_pages_that_are_too_large_together_are_refused(): void
    {
        $pages = 0;
        $this->fakeServer(['tools/list' => $this->endlessPages($pages, toolsPerPage: 1, padding: 500_000)]);

        $e = $this->unreachable(fn () => $this->gateway()->listTools(self::URL, 't0ken'));

        $this->assertStringContainsString('too large', $e->getMessage());
        $this->assertSame(5, $pages);
    }

    public function test_the_size_budget_covers_every_response_of_a_call(): void
    {
        $padding = str_repeat('a', 600_000);
        $progressLimit = null;
        Http::fake(function (Request $request, array $options) use ($padding, &$progressLimit) {
            $method = $request['method'];

            if ($method === 'notifications/initialized') {
                return Http::response($padding, 202);
            }

            if ($method === 'tools/list') {
                // The running transfer is measured together with what came before it.
                $options['progress'](0, 290_000, 0, 0);
                try {
                    $options['progress'](0, 300_000, 0, 0);
                } catch (\RuntimeException $e) {
                    $progressLimit = $e->getMessage();
                    throw $e;
                }
            }
        });
        $this->fakeServer([
            'server/discover' => ['error' => ['code' => -32601, 'message' => 'Method not found', 'data' => ['padding' => $padding]]],
            'initialize' => ['result' => [
                'protocolVersion' => '2025-11-25',
                'capabilities' => [],
                'serverInfo' => ['name' => 'mail', 'version' => '2.1'],
                'padding' => $padding,
            ]],
        ]);

        // The greeting alone fits; what follows it does not. Each call starts from nothing.
        $this->assertSame('mail', $this->gateway()->hello(self::URL, null)->name);
        $e = $this->unreachable(fn () => $this->gateway()->listTools(self::URL, null));

        $this->assertStringContainsString('too large', $e->getMessage());
        $this->assertNotNull($progressLimit);
    }
}

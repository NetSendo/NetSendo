<?php

namespace Tests\Feature\Brain\Tools;

use App\Services\Brain\Tools\Exceptions\ServerRefused;
use App\Services\Brain\Tools\GuardedHttpTransport;
use App\Services\Brain\Tools\ServerAddressGuard;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Brain\Tools\Concerns\FakesToolServer;
use Tests\TestCase;

class ServerAddressGuardTest extends TestCase
{
    use FakesToolServer;

    protected function setUp(): void
    {
        parent::setUp();

        config(['netsendo.brain_tools.allow_private_hosts' => false]);
        $this->fakeHosts(['tools.example.com' => ['93.184.216.34']]);
    }

    /** @return list<string> */
    private function check(string $url): array
    {
        return $this->app->make(ServerAddressGuard::class)->check($url);
    }

    private function assertRefused(string $reason, string $url): void
    {
        try {
            $this->check($url);
        } catch (ServerRefused $e) {
            $this->assertSame($reason, $e->reason, $url);

            return;
        }

        $this->fail("Accepted {$url}");
    }

    public function test_http_urls_are_refused(): void
    {
        $this->assertRefused('not_https', 'http://tools.example.com/mcp');
        $this->assertRefused('not_https', 'ftp://tools.example.com/mcp');
    }

    public function test_urls_with_credentials_or_a_fragment_are_refused(): void
    {
        $this->assertRefused('credentials', 'https://u:p@tools.example.com/mcp');
        $this->assertRefused('credentials', 'https://@tools.example.com/mcp');
        $this->assertRefused('credentials', 'https://tools.example.com\@evil.example/mcp');
        $this->assertRefused('fragment', 'https://tools.example.com/mcp#x');
        $this->assertRefused('fragment', 'https://tools.example.com/mcp#');
    }

    public function test_malformed_urls_are_refused(): void
    {
        // Names curl would read differently from the check are refused as well: a pin for
        // them would not match, and curl would look the host up by itself.
        $this->fakeHosts(array_fill_keys(
            ['tools.example.com.', '2130706433', '0x7f.1', '127.1', '0177.0.0.1', 'a%2ecom', '--version', 'exämple.com'],
            ['93.184.216.34'],
        ));

        foreach ([
            '', 'tools.example.com/mcp', '/mcp', 'https:///mcp', 'https://', 'https://tools.example.com:99999/mcp',
            'https://tools.example.com:0/mcp', 'https://tools.example.com/m cp', "https://tools.example.com/mcp\n",
            'https://tools.example.com./mcp', 'https://2130706433/mcp', 'https://0x7f.1/mcp', 'https://127.1/mcp',
            'https://0177.0.0.1/mcp', 'https://a%2ecom/mcp', 'https://--version/mcp', 'https://exämple.com/mcp',
            'https://[::1/mcp', 'https://[tools.example.com]/mcp',
        ] as $url) {
            $this->assertRefused('invalid_url', $url);
        }
    }

    public function test_a_host_with_any_private_address_is_refused(): void
    {
        $this->fakeHosts(['tools.example.com' => ['93.184.216.34', '10.0.0.5']]);

        $this->assertRefused('private_address', 'https://tools.example.com/mcp');
    }

    public function test_a_private_ip_literal_is_refused(): void
    {
        foreach ([
            '192.168.1.10', '127.0.0.1', '100.64.0.1', '169.254.169.254', '0.0.0.0', '198.18.0.1', '224.0.0.1',
            '[::1]', '[fd00::1]', '[::ffff:10.0.0.5]', '[64:ff9b::a00:5]', '[2002:a00:5::]', '[ff02::1]',
        ] as $host) {
            $this->assertRefused('private_address', "https://{$host}/mcp");
        }
    }

    public function test_an_unresolvable_host_is_refused(): void
    {
        $this->fakeHosts(['tools.example.com' => []]);

        $this->assertRefused('unresolvable', 'https://tools.example.com/mcp');
    }

    public function test_a_public_host_returns_the_addresses_to_pin(): void
    {
        $this->assertSame(['93.184.216.34'], $this->check('https://tools.example.com/mcp'));
        $this->assertSame(['93.184.216.34'], $this->check('HTTPS://Tools.Example.COM:8443/mcp?a=b'));
        $this->assertSame(['93.184.216.34'], $this->check('https://93.184.216.34/mcp'));
        $this->assertSame(['2606:4700::1111'], $this->check('https://[2606:4700::1111]/mcp'));
    }

    public function test_the_opt_out_allows_private_hosts_and_http_to_them(): void
    {
        config(['netsendo.brain_tools.allow_private_hosts' => true]);
        $this->fakeHosts([
            'tools.example.com' => ['93.184.216.34'],
            'mixed.example.com' => ['93.184.216.34', '10.0.0.5'],
            'crm-server' => ['172.18.0.4'],
        ]);

        $this->assertSame([], $this->check('http://10.0.0.5/mcp'));
        $this->assertSame([], $this->check('http://crm-server:8080/mcp'));
        $this->assertSame([], $this->check('https://mixed.example.com/mcp'));

        // Everything else stays as it was.
        $this->assertSame(['93.184.216.34'], $this->check('https://tools.example.com/mcp'));
        $this->assertRefused('not_https', 'http://tools.example.com/mcp');
        $this->assertRefused('not_https', 'http://mixed.example.com/mcp');
        $this->assertRefused('not_https', 'ftp://10.0.0.5/mcp');
        $this->assertRefused('credentials', 'http://u:p@10.0.0.5/mcp');
        $this->assertRefused('unresolvable', 'https://unknown.example.com/mcp');
    }

    public function test_the_check_runs_again_on_every_request(): void
    {
        Http::fake(['*' => Http::response('', 202)]);
        $transport = new GuardedHttpTransport('https://tools.example.com/mcp');

        $transport->send('{}');
        Http::assertSentCount(1);

        $this->fakeHosts(['tools.example.com' => ['10.0.0.5']]);

        try {
            $transport->send('{}');
            $this->fail('The second request was sent to a private address');
        } catch (ServerRefused $e) {
            $this->assertSame('private_address', $e->reason);
        }

        Http::assertSentCount(1);
    }
}

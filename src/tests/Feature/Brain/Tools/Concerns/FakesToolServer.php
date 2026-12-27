<?php

namespace Tests\Feature\Brain\Tools\Concerns;

use App\Services\Brain\Tools\Contracts\McpGateway;
use App\Services\Net\HostResolver;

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
}

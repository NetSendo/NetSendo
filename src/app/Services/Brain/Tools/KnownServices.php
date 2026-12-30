<?php

namespace App\Services\Brain\Tools;

use App\Models\BrainConnection;
use App\Services\Brain\Tools\Enums\ConnectionStatus;

/**
 * The services the panel connects with one button (`netsendo.brain_tools.services`). A
 * connection belongs to a service when it goes to the service's host, however it was added.
 */
final class KnownServices
{
    /** The connection of a service that counts: a working one before one that waits for a login. */
    private const ORDER = [
        ConnectionStatus::Connected,
        ConnectionStatus::Error,
        ConnectionStatus::NeedsReauth,
        ConnectionStatus::Pending,
    ];

    /** @return array{key: string, name: string, url: string}|null */
    public function find(string $key): ?array
    {
        $service = config('netsendo.brain_tools.services')[$key] ?? null;

        return is_array($service) ? ['key' => $key, 'name' => $service['name'], 'url' => $service['url']] : null;
    }

    /** The key of the service a connection goes to, or null for any other server. */
    public function keyOf(BrainConnection $connection): ?string
    {
        $host = strtolower($connection->host());

        foreach ($this->hosts() as $key => $serviceHost) {
            if ($host !== '' && $host === $serviceHost) {
                return $key;
            }
        }

        return null;
    }

    /** The owner's connection to a service, without the disconnected ones. */
    public function connectionOf(int $userId, string $key): ?BrainConnection
    {
        return $this->connections($userId)[$key] ?? null;
    }

    /**
     * Every service with what the owner has of it; never its address.
     *
     * @return list<array{key: string, name: string, connection: ?array{id: int, status: string}}>
     */
    public function states(int $userId): array
    {
        $connections = $this->connections($userId);
        $states = [];

        foreach (array_keys($this->hosts()) as $key) {
            $states[] = $this->state($key, $connections[$key] ?? null);
        }

        return $states;
    }

    /** @return array{key: string, name: string, connection: ?array{id: int, status: string}} */
    public function state(string $key, ?BrainConnection $connection): array
    {
        return [
            'key' => $key,
            'name' => $this->find($key)['name'],
            'connection' => $connection === null ? null : [
                'id' => $connection->id,
                'status' => $connection->status->value,
            ],
        ];
    }

    /** @return array<string, BrainConnection> by service key */
    private function connections(int $userId): array
    {
        $found = [];

        $rows = BrainConnection::forOwner($userId)
            ->where('status', '!=', ConnectionStatus::Disconnected)
            ->orderBy('id')
            ->get()
            ->sortBy(fn (BrainConnection $connection) => array_search($connection->status, self::ORDER, true));

        foreach ($rows as $connection) {
            $key = $this->keyOf($connection);

            if ($key !== null) {
                $found[$key] ??= $connection;
            }
        }

        return $found;
    }

    /** @return array<string, string> service key => host of its tool server */
    private function hosts(): array
    {
        $hosts = [];

        foreach ((array) config('netsendo.brain_tools.services') as $key => $service) {
            $hosts[(string) $key] = strtolower((string) parse_url((string) ($service['url'] ?? ''), PHP_URL_HOST));
        }

        return $hosts;
    }
}

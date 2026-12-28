<?php

namespace App\Services\Brain\Tools;

use App\Models\AiBrainActivityLog;
use App\Models\BrainConnection;
use App\Models\BrainConnectionTool;
use App\Services\Brain\Tools\Contracts\McpGateway;
use App\Services\Brain\Tools\Data\ServerHello;
use App\Services\Brain\Tools\Data\SyncReport;
use App\Services\Brain\Tools\Data\ToolCallResult;
use App\Services\Brain\Tools\Enums\ConnectionStatus;
use App\Services\Brain\Tools\Exceptions\ConnectionUnavailable;
use App\Services\Brain\Tools\Exceptions\LoginRequired;
use App\Services\Brain\Tools\Exceptions\ServerRefused;
use App\Services\Brain\Tools\Exceptions\ServerUnreachable;
use App\Services\Brain\Tools\Exceptions\ToolNotPermitted;
use Closure;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Uses a connection and keeps its state: what worked, what failed and when the owner has to act.
 * A call that ends late never undoes a disconnect or a new login made in the meantime.
 */
final class ConnectionClient
{
    private const FAILURES_UNTIL_DOWN = 3;

    /** Width of the name column. */
    private const MAX_NAME_LENGTH = 120;

    private const MAX_SERVER_INFO_LENGTH = 191;

    private const MAX_ERROR_LENGTH = 500;

    /** The largest value of the failure counter's column. */
    private const MAX_FAILURES = 255;

    public function __construct(
        private readonly McpGateway $gateway,
        private readonly ConnectionAuthorizer $authorizer,
        private readonly ToolCatalogue $catalogue,
        private readonly ConnectionNotifier $notifier,
    ) {
    }

    /**
     * Reads the server's tool list into the catalogue. Allowed when connected, and when down.
     *
     * @throws ConnectionUnavailable|LoginRequired|ServerRefused|ServerUnreachable
     */
    public function syncTools(BrainConnection $connection): SyncReport
    {
        $this->reload($connection);

        if (! $this->isInUse($connection)) {
            throw new ConnectionUnavailable('The connection is not signed in.');
        }

        // One failure for the whole operation, however many attempts it took.
        [$token, $tools] = $this->tracked($connection, fn (): array => retry(
            2,
            function () use ($connection): array {
                $token = $this->authorizer->validToken($connection);

                return [$token, $this->gateway->listTools($connection->url, $token)];
            },
            0,
            fn (Throwable $e): bool => $e instanceof ServerUnreachable,
        ));

        $hello = blank($connection->server_info) ? $this->greeting($connection->url, $token) : null;

        $report = null;

        $this->changeState($connection, function (BrainConnection $row) use ($tools, $hello, &$report): void {
            $report = $this->catalogue->sync($row, $tools);

            if ($hello !== null && blank($row->server_info)) {
                $this->introduce($row, $hello);
            }

            $this->markWorking($row);
        });

        if ($report === null) {
            throw new ConnectionUnavailable('The connection was closed while its tools were being read.');
        }

        if ($report->changed !== [] || $report->switchedOff !== []) {
            $this->notifier->toolsChanged($connection, $report);
        }

        return $report;
    }

    /**
     * Runs a tool the owner switched on. Never repeated: the tool may have acted already.
     * A result with isError set is returned like any other.
     *
     * @param  array<string, mixed>  $arguments
     * @param  string  $origin  who asked for the call, for the activity log
     *
     * @throws ConnectionUnavailable|LoginRequired|ServerRefused|ServerUnreachable|ToolNotPermitted
     */
    public function call(BrainConnection $connection, BrainConnectionTool $tool, array $arguments, string $origin): ToolCallResult
    {
        $started = hrtime(true);
        $succeeded = false;

        try {
            $this->reload($connection);
            $stored = BrainConnectionTool::find($tool->getKey());

            if (! $connection->isUsable()
                || $stored === null
                || (int) $stored->brain_connection_id !== (int) $connection->id
                || ! $stored->isEnabled()) {
                throw new ConnectionUnavailable('This tool cannot be used now.');
            }

            $result = $this->tracked($connection, fn (): ToolCallResult => $this->gateway->callTool(
                $connection->url,
                $this->authorizer->validToken($connection),
                $stored->name,
                $arguments,
            ));
            $succeeded = ! $result->isError;

            // An error reported by the tool is still an answer of the server.
            $this->changeState($connection, $this->markWorking(...));

            return $result;
        } catch (ToolNotPermitted $e) {
            // A refusal of this one tool is an answer too; the other tools still work.
            $this->changeState($connection, $this->markWorking(...));

            throw $e;
        } finally {
            AiBrainActivityLog::logEvent(
                $connection->user_id,
                'brain_tool_call',
                $succeeded ? 'success' : 'error',
                'tools',
                ['connection_id' => $connection->id, 'tool' => $tool->name, 'origin' => $origin],
                intdiv(hrtime(true) - $started, 1_000_000),
            );
        }
    }

    /**
     * Runs a request to the server and records how it failed. Anything else that goes wrong
     * says nothing about the server and passes through uncounted.
     *
     * @template T
     *
     * @param  Closure(): T  $request
     * @return T
     */
    private function tracked(BrainConnection $connection, Closure $request): mixed
    {
        try {
            return $request();
        } catch (LoginRequired $e) {
            $this->markNeedsLogin($connection, $e->getMessage());

            throw $e;
        } catch (ServerUnreachable|ServerRefused $e) {
            $this->countFailure($connection, $e->getMessage());

            throw $e;
        }
    }

    private function markNeedsLogin(BrainConnection $connection, string $reason): void
    {
        $error = $this->errorText($connection, $reason);
        $marked = false;

        $this->changeState($connection, function (BrainConnection $row) use ($error, &$marked): void {
            $row->fill(['status' => ConnectionStatus::NeedsReauth, 'last_error' => $error])->save();
            $marked = true;
        }, ofSameLogin: true);

        if ($marked) {
            $this->notifier->needsLogin($connection);
        }
    }

    private function countFailure(BrainConnection $connection, string $reason): void
    {
        $error = $this->errorText($connection, $reason);
        $wentDown = false;

        $this->changeState($connection, function (BrainConnection $row) use ($error, &$wentDown): void {
            $failures = min($row->consecutive_failures + 1, self::MAX_FAILURES);

            if ($failures >= self::FAILURES_UNTIL_DOWN && $row->status !== ConnectionStatus::Error) {
                $row->status = ConnectionStatus::Error;
                $wentDown = true;
            }

            $row->fill(['consecutive_failures' => $failures, 'last_error' => $error])->save();
        }, ofSameLogin: true);

        if ($wentDown) {
            $this->notifier->unreachable($connection);
        }
    }

    private function markWorking(BrainConnection $row): void
    {
        $row->fill([
            'status' => ConnectionStatus::Connected,
            'consecutive_failures' => 0,
            'last_error' => null,
            'last_used_at' => now(),
        ])->save();
    }

    /**
     * Applies $change to the stored row, locked, if the connection is still in use. Afterwards
     * $connection shows what is stored.
     *
     * @param  Closure(BrainConnection): void  $change
     * @param  bool  $ofSameLogin  only if the row still holds the tokens $connection was used with
     */
    private function changeState(BrainConnection $connection, Closure $change, bool $ofSameLogin = false): void
    {
        $row = DB::transaction(function () use ($connection, $change, $ofSameLogin): ?BrainConnection {
            $row = BrainConnection::whereKey($connection->id)->lockForUpdate()->first();

            // Tokens are compared decrypted: the same one is stored differently every time.
            if ($row !== null
                && $this->isInUse($row)
                && (! $ofSameLogin || ($row->access_token === $connection->access_token
                    && $row->refresh_token === $connection->refresh_token))) {
                $change($row);
            }

            return $row;
        });

        if ($row !== null) {
            $connection->setRawAttributes($row->getAttributes(), true);
        }
    }

    /** @throws ConnectionUnavailable */
    private function reload(BrainConnection $connection): void
    {
        $row = BrainConnection::find($connection->getKey())
            ?? throw new ConnectionUnavailable('The connection no longer exists.');

        $connection->setRawAttributes($row->getAttributes(), true);
    }

    private function isInUse(BrainConnection $connection): bool
    {
        return in_array($connection->status, [ConnectionStatus::Connected, ConnectionStatus::Error], true);
    }

    /** The server's introduction, or null: a list that was read is not lost for want of it. */
    private function greeting(string $url, #[\SensitiveParameter] ?string $token): ?ServerHello
    {
        try {
            return $this->gateway->hello($url, $token);
        } catch (Throwable) {
            return null;
        }
    }

    /** Stores how the server introduced itself and, for a connection still named after its host, its name. */
    private function introduce(BrainConnection $row, ServerHello $hello): void
    {
        $cut = fn (?string $value): ?string => $value === null ? null : mb_substr($value, 0, self::MAX_SERVER_INFO_LENGTH);

        $row->server_info = [
            'name' => $cut($hello->name),
            'title' => $cut($hello->title),
            'version' => $cut($hello->version),
        ];

        $name = trim(filled($hello->title) ? $hello->title : $hello->name);

        if ($name !== '' && $row->name === mb_substr($row->host(), 0, self::MAX_NAME_LENGTH)) {
            $row->name = mb_substr($name, 0, self::MAX_NAME_LENGTH);
        }
    }

    /** What is stored as the last error: short, and never with a secret of the connection in it. */
    private function errorText(BrainConnection $connection, string $reason): string
    {
        $secrets = array_filter([$connection->access_token, $connection->refresh_token, $connection->oauth_client_secret]);

        return mb_substr(str_replace($secrets, '[token]', $reason), 0, self::MAX_ERROR_LENGTH);
    }
}

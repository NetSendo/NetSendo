<?php

namespace Tests\Feature\Brain\Tools;

use App\Models\AiBrainActivityLog;
use App\Models\AiBrainSettings;
use App\Models\BrainConnection;
use App\Models\BrainConnectionTool;
use App\Models\Notification;
use App\Models\User;
use App\Services\Brain\Telegram\TelegramAuthService;
use App\Services\Brain\Telegram\TelegramBotService;
use App\Services\Brain\Tools\ConnectionClient;
use App\Services\Brain\Tools\Data\SyncReport;
use App\Services\Brain\Tools\Enums\ConnectionStatus;
use App\Services\Brain\Tools\Exceptions\ConnectionUnavailable;
use App\Services\Brain\Tools\Exceptions\LoginRequired;
use App\Services\Brain\Tools\Exceptions\ServerRefused;
use App\Services\Brain\Tools\Exceptions\ServerUnreachable;
use App\Services\Brain\Tools\Exceptions\ToolNotPermitted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Mcp\Client\OAuth\AuthServerDiscovery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Brain\Tools\Concerns\FakeMcpGateway;
use Tests\Feature\Brain\Tools\Concerns\FakesLoginServer;
use Tests\Feature\Brain\Tools\Concerns\FakesToolServer;
use Tests\TestCase;

class ConnectionClientTest extends TestCase
{
    use FakesLoginServer, FakesToolServer, RefreshDatabase;

    private User $owner;

    private FakeMcpGateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
        $this->gateway = $this->fakeGateway()->withTools([['name' => 'mail_send']]);
        $this->owner = User::factory()->create(['locale' => 'en']);
    }

    protected function tearDown(): void
    {
        AuthServerDiscovery::resolveHostsUsing(null);

        parent::tearDown();
    }

    private function client(): ConnectionClient
    {
        return $this->app->make(ConnectionClient::class);
    }

    private function connection(array $attributes = []): BrainConnection
    {
        return BrainConnection::create($attributes + [
            'user_id' => $this->owner->id,
            'name' => 'CRM server',
            'url' => self::URL,
            'auth' => 'token',
            'status' => 'connected',
            'access_token' => 'secret-token',
        ]);
    }

    private function tool(BrainConnection $connection, array $attributes = []): BrainConnectionTool
    {
        return BrainConnectionTool::create($attributes + [
            'brain_connection_id' => $connection->id,
            'name' => 'mail_send',
            'definition_hash' => str_repeat('a', 64),
            'level' => 'read',
        ]);
    }

    private function useTool(BrainConnection $connection, BrainConnectionTool $tool, array $arguments = []): mixed
    {
        return $this->client()->call($connection, $tool, $arguments, 'test');
    }

    /** @param  class-string<\Throwable>  $expected */
    private function assertFails(string $expected, \Closure $operation): \Throwable
    {
        try {
            $operation();
        } catch (\Throwable $e) {
            $this->assertInstanceOf($expected, $e);

            return $e;
        }

        $this->fail("No {$expected} was thrown.");
    }

    private function linkTelegram(): void
    {
        AiBrainSettings::getForUser($this->owner->id)->update([
            'telegram_chat_id' => '123456',
            'telegram_linked_at' => now(),
            'telegram_bot_token' => 'bot-token',
        ]);
    }

    public function test_a_refused_login_marks_the_connection_and_notifies_once(): void
    {
        $connection = $this->connection();
        $tool = $this->tool($connection);
        $this->gateway->requireLogin(self::RESOURCE_METADATA);

        $this->assertFails(LoginRequired::class, fn () => $this->useTool($connection, $tool));
        $this->assertSame(ConnectionStatus::NeedsReauth, $connection->status);
        $this->assertFails(ConnectionUnavailable::class, fn () => $this->useTool($connection, $tool));

        $this->assertSame(ConnectionStatus::NeedsReauth, $connection->fresh()->status);
        $this->assertNotEmpty($connection->fresh()->last_error);
        $this->assertSame(1, Notification::count());
        $notification = Notification::first();
        $this->assertSame($this->owner->id, $notification->user_id);
        $this->assertSame('warning', $notification->type);
        $this->assertSame('/brain/tools', $notification->action_url);
        $this->assertStringContainsString('CRM server', $notification->message);
        Http::assertNothingSent();
    }

    public function test_a_missing_token_marks_the_connection_without_contacting_the_server(): void
    {
        $connection = $this->connection(['auth' => 'oauth', 'access_token' => null]);

        $this->assertFails(LoginRequired::class, fn () => $this->client()->syncTools($connection));

        $this->assertSame(ConnectionStatus::NeedsReauth, $connection->status);
        $this->assertSame([], $this->gateway->calls);
        $this->assertSame(1, Notification::count());
    }

    public function test_three_failures_in_a_row_mark_the_connection_as_down(): void
    {
        $connection = $this->connection();
        $tool = $this->tool($connection);
        $this->gateway->fail(new ServerUnreachable('No answer.'));

        foreach ([1, 2] as $failures) {
            $this->assertFails(ServerUnreachable::class, fn () => $this->useTool($connection, $tool));
            $this->assertSame(ConnectionStatus::Connected, $connection->status);
            $this->assertSame($failures, $connection->consecutive_failures);
        }
        $this->assertSame(0, Notification::count());

        $this->assertFails(ServerUnreachable::class, fn () => $this->client()->syncTools($connection));
        $this->assertSame(ConnectionStatus::Error, $connection->fresh()->status);
        $this->assertSame(3, $connection->fresh()->consecutive_failures);
        $this->assertSame('No answer.', $connection->fresh()->last_error);
        $this->assertSame(1, Notification::count());

        // A fourth failure says nothing new.
        $this->assertFails(ServerUnreachable::class, fn () => $this->client()->syncTools($connection));
        $this->assertSame(4, $connection->consecutive_failures);
        $this->assertSame(1, Notification::count());
    }

    public function test_the_stored_error_is_short_and_holds_no_token(): void
    {
        $connection = $this->connection();
        $this->gateway->fail(new ServerUnreachable('secret-token '.str_repeat('ż', 600)));

        $this->assertFails(ServerUnreachable::class, fn () => $this->client()->syncTools($connection));

        $error = $connection->fresh()->last_error;
        $this->assertStringNotContainsString('secret-token', $error);
        $this->assertSame(500, mb_strlen($error));
        $this->assertTrue(mb_check_encoding($error, 'UTF-8'));
    }

    public function test_a_refused_address_counts_as_a_failure_and_is_not_retried(): void
    {
        $connection = $this->connection(['consecutive_failures' => 2]);
        $this->gateway->fail(new ServerRefused('private_address'));

        $this->assertFails(ServerRefused::class, fn () => $this->client()->syncTools($connection));

        $this->assertCount(1, $this->gateway->calls);
        $this->assertSame(ConnectionStatus::Error, $connection->status);
        $this->assertSame(3, $connection->consecutive_failures);
        $this->assertStringContainsString('private_address', $connection->last_error);
        $this->assertSame(1, Notification::count());
    }

    public function test_a_success_clears_the_failures_and_brings_the_connection_back(): void
    {
        $connection = $this->connection(['status' => 'error', 'consecutive_failures' => 5, 'last_error' => 'No answer.']);

        $this->client()->syncTools($connection);

        $stored = $connection->fresh();
        $this->assertSame(ConnectionStatus::Connected, $stored->status);
        $this->assertSame(0, $stored->consecutive_failures);
        $this->assertNull($stored->last_error);
        $this->assertNotNull($stored->last_used_at);
        $this->assertNotNull($stored->tools_synced_at);
        $this->assertSame(ConnectionStatus::Connected, $connection->status);
        $this->assertFalse($connection->isDirty());
    }

    public function test_the_first_sync_names_the_connection_after_the_server(): void
    {
        $unnamed = $this->connection(['name' => 'tools.example.com']);
        $named = $this->connection();

        $this->client()->syncTools($unnamed);
        $this->client()->syncTools($named);

        $this->assertSame('Example Tools', $unnamed->fresh()->name);
        $this->assertSame('CRM server', $named->fresh()->name);
        $this->assertSame('example-tools', $named->fresh()->server_info['name']);
        $this->assertSame('1.0', $named->fresh()->server_info['version']);

        // Only the first successful sync asks and renames.
        $unnamed->update(['name' => 'tools.example.com']);
        $this->gateway->calls = [];
        $this->client()->syncTools($unnamed);

        $this->assertSame(['listTools'], array_column($this->gateway->calls, 'method'));
        $this->assertSame('tools.example.com', $unnamed->fresh()->name);
    }

    public function test_a_long_server_name_is_cut_to_the_column(): void
    {
        $connection = $this->connection(['name' => 'tools.example.com']);
        $this->gateway->withServer(str_repeat('ń', 300));

        $this->client()->syncTools($connection);

        $this->assertSame(str_repeat('ń', 120), $connection->fresh()->name);
    }

    public function test_a_connection_named_after_a_host_longer_than_the_column_is_renamed_too(): void
    {
        $host = str_repeat('a', 60).'.'.str_repeat('b', 60).'.example.com';
        $connection = $this->connection(['url' => "https://{$host}/mcp", 'name' => mb_substr($host, 0, 120)]);

        $this->client()->syncTools($connection);

        $this->assertSame('Example Tools', $connection->fresh()->name);
    }

    public function test_a_server_that_does_not_introduce_itself_does_not_fail_the_sync(): void
    {
        $connection = $this->connection(['name' => 'tools.example.com']);
        $this->gateway->during(function (string $method): void {
            if ($method === 'hello') {
                throw new ServerUnreachable('No greeting.');
            }
        });

        $report = $this->client()->syncTools($connection);

        $this->assertSame(['mail_send'], $report->added);
        $this->assertNull($connection->fresh()->server_info);
        $this->assertSame(0, $connection->fresh()->consecutive_failures);
        $this->assertSame('tools.example.com', $connection->fresh()->name);

        $this->gateway->during(fn () => null);
        $this->client()->syncTools($connection);

        $this->assertSame('Example Tools', $connection->fresh()->name);
    }

    public function test_listing_tools_retries_once_but_a_call_never_does(): void
    {
        $connection = $this->connection();
        $tool = $this->tool($connection);
        $this->gateway->fail(new ServerUnreachable('No answer.'));

        $this->assertFails(ServerUnreachable::class, fn () => $this->client()->syncTools($connection));
        $this->assertCount(2, $this->gateway->calls);
        $this->assertSame(1, $connection->consecutive_failures);

        $this->gateway->calls = [];
        $this->assertFails(ServerUnreachable::class, fn () => $this->useTool($connection, $tool));
        $this->assertCount(1, $this->gateway->calls);
    }

    public function test_a_second_attempt_that_works_counts_no_failure(): void
    {
        $connection = $this->connection(['server_info' => ['name' => 'x']]);
        $this->gateway->fail(new ServerUnreachable('No answer.'), times: 1);

        $this->assertSame(['mail_send'], $this->client()->syncTools($connection)->added);

        $this->assertSame(0, $connection->consecutive_failures);
        $this->assertCount(2, $this->gateway->calls);
    }

    public function test_a_login_server_that_is_down_counts_like_the_tool_server(): void
    {
        $this->resolveLoginHosts();
        $this->fakeLoginServer(answers: [self::LOGIN.'/token' => Http::response('', 503)]);
        $connection = $this->connection([
            'auth' => 'oauth',
            'refresh_token' => 'old-refresh',
            'token_expires_at' => now()->addSeconds(30),
            'oauth_client_id' => 'my-client',
            'oauth_client_source' => 'registered',
            'auth_server' => ['resource_metadata_url' => self::RESOURCE_METADATA],
        ]);

        $this->assertFails(ServerUnreachable::class, fn () => $this->client()->syncTools($connection));

        $this->assertSame(1, $connection->consecutive_failures);
        $this->assertSame(ConnectionStatus::Connected, $connection->status);
        $this->assertSame([], $this->gateway->calls);
    }

    #[DataProvider('unusableTools')]
    public function test_a_switched_off_or_missing_tool_cannot_be_called(array $attributes): void
    {
        $connection = $this->connection();
        $tool = $this->tool($connection);
        // The caller still holds the model from before the change.
        BrainConnectionTool::whereKey($tool->id)->update($attributes);

        $this->assertFails(ConnectionUnavailable::class, fn () => $this->useTool($connection, $tool));

        $this->assertSame([], $this->gateway->calls);
        $this->assertSame(['error'], AiBrainActivityLog::pluck('status')->all());
    }

    public static function unusableTools(): array
    {
        return [
            'switched off' => [['level' => 'off']],
            'missing' => [['missing_at' => '2026-01-01 00:00:00']],
        ];
    }

    public function test_a_tool_of_another_connection_is_refused(): void
    {
        $connection = $this->connection();
        $foreign = $this->tool($this->connection(['user_id' => User::factory()->create()->id]));

        $this->assertFails(ConnectionUnavailable::class, fn () => $this->useTool($connection, $foreign));

        // Not even a model that claims to belong here.
        $foreign->brain_connection_id = $connection->id;
        $this->assertFails(ConnectionUnavailable::class, fn () => $this->useTool($connection, $foreign));

        $this->assertSame([], $this->gateway->calls);
    }

    #[DataProvider('unusableStates')]
    public function test_a_disconnected_connection_cannot_be_used(string $status): void
    {
        $connection = $this->connection(['consecutive_failures' => 1]);
        $tool = $this->tool($connection);
        BrainConnection::whereKey($connection->id)->update(['status' => $status]);

        $this->assertFails(ConnectionUnavailable::class, fn () => $this->useTool($connection, $tool));
        $this->assertFails(ConnectionUnavailable::class, fn () => $this->client()->syncTools($connection));

        $this->assertSame([], $this->gateway->calls);
        $this->assertSame($status, $connection->fresh()->status->value);
        $this->assertSame(1, $connection->fresh()->consecutive_failures);
        $this->assertNull($connection->fresh()->last_error);
    }

    public static function unusableStates(): array
    {
        return ['pending' => ['pending'], 'needs_reauth' => ['needs_reauth'], 'disconnected' => ['disconnected']];
    }

    public function test_a_connection_that_is_down_lists_tools_but_runs_none(): void
    {
        $connection = $this->connection(['status' => 'error']);
        $tool = $this->tool($connection);

        $this->assertFails(ConnectionUnavailable::class, fn () => $this->useTool($connection, $tool));
        $this->assertSame([], $this->gateway->calls);
    }

    #[DataProvider('outcomes')]
    public function test_a_disconnect_during_a_call_stays(?\Throwable $failure): void
    {
        $connection = $this->connection(['consecutive_failures' => 2]);
        $tool = $this->tool($connection);
        $this->gateway->during(function () use ($connection, $failure): void {
            BrainConnection::find($connection->id)->update(['status' => 'disconnected', 'access_token' => null]);

            if ($failure !== null) {
                throw $failure;
            }
        });

        try {
            $this->useTool($connection, $tool);
        } catch (ServerUnreachable|LoginRequired $e) {
            $this->assertSame($failure, $e);
        }

        $stored = $connection->fresh();
        $this->assertSame(ConnectionStatus::Disconnected, $stored->status);
        $this->assertSame(2, $stored->consecutive_failures);
        $this->assertNull($stored->last_used_at);
        $this->assertNull($stored->last_error);
        $this->assertSame(ConnectionStatus::Disconnected, $connection->status);
        $this->assertSame(0, Notification::count());
        $this->assertSame([$failure === null ? 'success' : 'error'], AiBrainActivityLog::pluck('status')->all());
    }

    public static function outcomes(): array
    {
        return [
            'success' => [null],
            'unreachable' => [new ServerUnreachable('No answer.')],
            'login refused' => [new LoginRequired],
        ];
    }

    public function test_a_disconnect_during_a_sync_stores_no_tools(): void
    {
        $connection = $this->connection(['server_info' => ['name' => 'x']]);
        $this->gateway->during(function () use ($connection): void {
            BrainConnection::find($connection->id)->update(['status' => 'disconnected']);
        });

        $this->assertFails(ConnectionUnavailable::class, fn () => $this->client()->syncTools($connection));

        $this->assertSame(0, BrainConnectionTool::count());
        $this->assertSame(ConnectionStatus::Disconnected, $connection->fresh()->status);
    }

    #[DataProvider('oldLoginFailures')]
    public function test_a_failure_of_an_old_login_does_not_touch_a_new_one(\Throwable $failure): void
    {
        $connection = $this->connection();
        $tool = $this->tool($connection);
        $this->gateway->during(function () use ($connection, $failure): void {
            BrainConnection::find($connection->id)->update(['access_token' => 'token-of-the-new-login']);

            throw $failure;
        });

        $this->assertFails($failure::class, fn () => $this->useTool($connection, $tool));

        $stored = $connection->fresh();
        $this->assertSame(ConnectionStatus::Connected, $stored->status);
        $this->assertSame(0, $stored->consecutive_failures);
        $this->assertNull($stored->last_error);
        $this->assertSame('token-of-the-new-login', $connection->access_token);
        $this->assertSame(0, Notification::count());
    }

    public static function oldLoginFailures(): array
    {
        return ['login refused' => [new LoginRequired], 'unreachable' => [new ServerUnreachable('No answer.')]];
    }

    public function test_changed_tools_are_reported_with_their_names(): void
    {
        $connection = $this->connection();
        $this->gateway->withTools([['name' => 'mail_send', 'description' => 'One'], ['name' => 'mail_list']]);
        $this->client()->syncTools($connection);
        $this->assertSame(0, Notification::count());

        $this->gateway->withTools([['name' => 'mail_send', 'description' => 'Two'], ['name' => 'mail_list']]);
        $report = $this->client()->syncTools($connection);
        $this->client()->syncTools($connection);

        $this->assertInstanceOf(SyncReport::class, $report);
        $this->assertSame(['mail_send'], $report->changed);
        $this->assertSame(1, Notification::count());
        $this->assertStringContainsString('mail_send', Notification::first()->message);
        $this->assertStringNotContainsString('mail_list', Notification::first()->message);
        $this->assertStringContainsString('CRM server', Notification::first()->message);
    }

    public function test_a_tool_switched_off_by_a_sync_is_named_as_such(): void
    {
        $connection = $this->connection();
        $schema = fn (string $field) => ['type' => 'object', 'properties' => [$field => ['type' => 'string']]];
        $this->gateway->withTools([['name' => 'mail_send', 'inputSchema' => $schema('to')]]);
        $this->client()->syncTools($connection);
        $connection->tools()->sole()->update(['level' => 'send', 'send_profile' => ['recipients' => ['to']]]);
        $this->gateway->withTools([['name' => 'mail_send', 'inputSchema' => $schema('address')]]);

        $report = $this->client()->syncTools($connection);

        $this->assertSame(['mail_send'], $report->switchedOff);
        $this->assertStringContainsString('Switched off until you check them: mail_send', Notification::sole()->message);
    }

    public function test_long_lists_are_shortened_and_names_stay_on_one_line(): void
    {
        $connection = $this->connection(['name' => "CRM\r\nserver\t:tools"]);
        $names = ["bad\nname\u{2028}here"];
        foreach (range(1, 12) as $i) {
            $names[] = sprintf('tool_%02d', $i);
        }
        $this->gateway->withTools(array_map(fn (string $name) => ['name' => $name, 'description' => 'One'], $names));
        $this->client()->syncTools($connection);
        $this->gateway->withTools(array_map(fn (string $name) => ['name' => $name, 'description' => 'Two'], $names));

        $this->client()->syncTools($connection);

        $message = Notification::first()->message;
        $this->assertStringContainsString('bad name here', $message);
        $this->assertStringContainsString('CRM server :tools', $message);
        $this->assertStringContainsString('tool_09', $message);
        $this->assertStringNotContainsString('tool_10', $message);
        $this->assertStringContainsString('and 3 more', $message);
    }

    #[DataProvider('languages')]
    public function test_the_text_follows_the_owners_language(string $preferred, string $locale, string $expected): void
    {
        $this->owner->update(['locale' => $locale]);
        AiBrainSettings::getForUser($this->owner->id)->update(['preferred_language' => $preferred]);
        $this->gateway->requireLogin(self::RESOURCE_METADATA);
        $connection = $this->connection();

        $this->assertFails(LoginRequired::class, fn () => $this->client()->syncTools($connection));

        $this->assertSame($expected, Notification::first()->title);
        $this->assertSame('en', app()->getLocale());
    }

    public static function languages(): array
    {
        return [
            'chosen for Brain' => ['pl', 'en', 'Zaloguj się ponownie w połączeniu'],
            'the panel language' => ['auto', 'de', 'Bei einer Verbindung neu anmelden'],
            'spanish' => ['es', 'en', 'Vuelve a iniciar sesión en una conexión'],
        ];
    }

    public function test_the_call_is_logged_without_arguments_or_result(): void
    {
        $connection = $this->connection();
        $tool = $this->tool($connection);
        $this->gateway->answer('mail_send', 'confidential-result');

        $result = $this->useTool($connection, $tool, ['to' => 'private-argument']);

        $this->assertSame('confidential-result', $result->text);
        $this->assertSame(
            ['method' => 'callTool', 'url' => self::URL, 'token' => 'secret-token', 'tool' => 'mail_send', 'arguments' => ['to' => 'private-argument']],
            $this->gateway->calls[0],
        );
        $log = AiBrainActivityLog::sole();
        $this->assertSame($this->owner->id, $log->user_id);
        $this->assertSame('brain_tool_call', $log->event_type);
        $this->assertSame('tools', $log->agent_name);
        $this->assertSame('success', $log->status);
        $this->assertEquals(['connection_id' => $connection->id, 'tool' => 'mail_send', 'origin' => 'test'], $log->metadata);
        $this->assertStringNotContainsString('private-argument', $log->toJson());
        $this->assertStringNotContainsString('confidential-result', $log->toJson());
        $this->assertStringNotContainsString('secret-token', $log->toJson());
    }

    public function test_a_tool_error_is_still_a_successful_contact(): void
    {
        $connection = $this->connection(['consecutive_failures' => 2, 'last_error' => 'No answer.']);
        $tool = $this->tool($connection);
        $this->gateway->answer('mail_send', 'No such address.', isError: true);

        $result = $this->useTool($connection, $tool);

        $this->assertTrue($result->isError);
        $this->assertSame(0, $connection->fresh()->consecutive_failures);
        $this->assertNull($connection->fresh()->last_error);
        $this->assertSame('error', AiBrainActivityLog::sole()->status);
    }

    /** Over HTTP the server allows `mail_list` and answers `mail_send` with this refusal. */
    private function serverRefusingToSend(int $status, ?string $challenge): void
    {
        $this->fakeHosts(['tools.example.com' => ['93.184.216.34']]);
        $this->realGateway();
        $this->fakeServer(['tools/call' => fn (array $message) => $message['params']['name'] === 'mail_send'
            ? $this->refusal($status, $challenge)
            : $this->content([['type' => 'text', 'text' => 'Two messages.']])]);
    }

    #[DataProvider('missingPermissions')]
    public function test_a_tool_the_server_does_not_permit_leaves_the_connection_working(?string $challenge): void
    {
        $this->serverRefusingToSend(403, $challenge);
        $connection = $this->connection(['consecutive_failures' => 2, 'last_error' => 'No answer.']);
        $refused = $this->tool($connection);
        $allowed = $this->tool($connection, ['name' => 'mail_list']);

        foreach (range(1, 3) as $i) {
            $this->assertFails(ToolNotPermitted::class, fn () => $this->useTool($connection, $refused));
        }

        $stored = $connection->fresh();
        $this->assertSame(ConnectionStatus::Connected, $stored->status);
        // The server answered, as it does when a tool reports an error.
        $this->assertSame(0, $stored->consecutive_failures);
        $this->assertNull($stored->last_error);
        $this->assertNotNull($stored->last_used_at);
        $this->assertSame(0, Notification::count());

        $this->assertSame('Two messages.', $this->useTool($connection, $allowed)->text);
        $this->assertSame(['error', 'error', 'error', 'success'], AiBrainActivityLog::orderBy('id')->pluck('status')->all());
    }

    public static function missingPermissions(): array
    {
        return ['named' => ['Bearer error="insufficient_scope", scope="admin"'], 'without a reason' => [null]];
    }

    #[DataProvider('deadLogins')]
    public function test_a_login_the_server_no_longer_takes_still_stops_the_connection(int $status, string $challenge): void
    {
        $this->serverRefusingToSend($status, $challenge);
        $connection = $this->connection();
        $tool = $this->tool($connection);

        $this->assertFails(LoginRequired::class, fn () => $this->useTool($connection, $tool));

        $this->assertSame(ConnectionStatus::NeedsReauth, $connection->fresh()->status);
        $this->assertSame(1, Notification::count());
    }

    public static function deadLogins(): array
    {
        return ['401' => [401, 'Bearer'], '403 for a bad token' => [403, 'Bearer error="invalid_token"']];
    }

    public function test_a_disconnect_while_a_tool_is_refused_stays(): void
    {
        $connection = $this->connection(['consecutive_failures' => 2]);
        $tool = $this->tool($connection);
        $this->gateway->during(function () use ($connection): void {
            BrainConnection::find($connection->id)->update(['status' => 'disconnected', 'access_token' => null]);

            throw new ToolNotPermitted;
        });

        $this->assertFails(ToolNotPermitted::class, fn () => $this->useTool($connection, $tool));

        $this->assertSame(ConnectionStatus::Disconnected, $connection->fresh()->status);
        $this->assertSame(2, $connection->fresh()->consecutive_failures);
        $this->assertNull($connection->fresh()->last_used_at);
    }

    public function test_an_unexpected_exception_is_logged_but_not_counted(): void
    {
        $connection = $this->connection();
        $tool = $this->tool($connection);
        $this->gateway->fail(new \LogicException('A bug.'));

        $this->assertFails(\LogicException::class, fn () => $this->useTool($connection, $tool));
        $this->assertFails(\LogicException::class, fn () => $this->client()->syncTools($connection));

        $this->assertSame(0, $connection->fresh()->consecutive_failures);
        $this->assertNull($connection->fresh()->last_error);
        $this->assertSame('error', AiBrainActivityLog::sole()->status);
    }

    public function test_telegram_gets_plain_text_with_underscores_intact(): void
    {
        $this->linkTelegram();
        $connection = $this->connection(['name' => 'my_crm *server*']);
        $this->gateway->withTools([['name' => 'mail_send', 'description' => 'One']]);
        $this->client()->syncTools($connection);
        $this->gateway->withTools([['name' => 'mail_send', 'description' => 'Two']]);

        $this->client()->syncTools($connection);

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://api.telegram.org/botbot-token/sendMessage'
            && $request['chat_id'] === '123456'
            && ! array_key_exists('parse_mode', $request->data())
            && str_contains($request['text'], 'mail_send')
            && str_contains($request['text'], 'my_crm *server*'));
    }

    public function test_existing_telegram_messages_still_use_markdown(): void
    {
        $this->linkTelegram();

        $this->app->make(TelegramBotService::class)->sendMessage('123456', 'x');

        Http::assertSent(fn (Request $request) => $request['parse_mode'] === 'Markdown');
    }

    public function test_a_telegram_failure_does_not_break_the_operation(): void
    {
        $this->linkTelegram();
        $this->app->instance(TelegramBotService::class, new class($this->app->make(TelegramAuthService::class)) extends TelegramBotService
        {
            public function sendMessage(string $chatId, string $text, ?array $replyMarkup = null, ?string $parseMode = 'Markdown'): ?array
            {
                throw new \Error('Telegram broke.');
            }
        });
        $connection = $this->connection();
        $this->gateway->requireLogin(self::RESOURCE_METADATA);

        $this->assertFails(LoginRequired::class, fn () => $this->client()->syncTools($connection));

        $this->assertSame(ConnectionStatus::NeedsReauth, $connection->status);
        $this->assertSame(1, Notification::count());
    }
}

<?php

namespace Tests\Feature\Brain\Operator;

use App\Models\AiBrainActivityLog;
use App\Models\BrainConnection;
use App\Models\BrainConnectionTool;
use App\Models\BrainOperatorSettings;
use App\Models\BrainOperatorTask;
use App\Models\BrainToolCall;
use App\Models\Subscriber;
use App\Models\User;
use App\Services\Brain\Operator\CallExecutor;
use App\Services\Brain\Operator\Enums\CallOutcome;
use App\Services\Brain\Operator\Enums\TaskStatus;
use App\Services\Brain\Operator\PersonHashes;
use App\Services\Brain\Operator\ResolvedTool;
use App\Services\Brain\Tools\Data\ToolCallResult;
use App\Services\Brain\Tools\Enums\ConnectionStatus;
use App\Services\Brain\Tools\Enums\ToolLevel;
use App\Services\Brain\Tools\Exceptions\LoginRequired;
use App\Services\Brain\Tools\Exceptions\ServerRefused;
use App\Services\Brain\Tools\Exceptions\ServerUnreachable;
use App\Services\Brain\Tools\Exceptions\ToolNotPermitted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Feature\Brain\Operator\Concerns\MakesOperatorRecords;
use Tests\Feature\Brain\Tools\Concerns\FakeMcpGateway;
use Tests\Feature\Brain\Tools\Concerns\FakesToolServer;
use Tests\TestCase;

class CallExecutorTest extends TestCase
{
    use FakesToolServer, MakesOperatorRecords, RefreshDatabase;

    private const TOKEN = 'secret-token';

    private const STOPPED = 'task stopped before the result was stored';

    private User $owner;

    private FakeMcpGateway $gateway;

    private BrainConnection $connection;

    private BrainOperatorTask $task;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        $this->gateway = $this->fakeGateway()->withTools([['name' => 'mail_tool']]);
        $this->owner = User::factory()->create();
        $this->task = $this->operatorTask($this->owner, ['status' => TaskStatus::Running]);
        $this->connection = BrainConnection::create([
            'user_id' => $this->owner->id, 'name' => 'Mail', 'url' => 'https://tools.example.com/mcp',
            'auth' => 'token', 'status' => ConnectionStatus::Connected, 'access_token' => self::TOKEN,
        ]);
    }

    private function tool(ToolLevel $level = ToolLevel::Read): BrainConnectionTool
    {
        return $this->connection->tools()->create([
            'name' => 'mail_tool', 'definition_hash' => str_repeat('a', 64), 'level' => $level,
        ]);
    }

    private function stored(array $attributes = []): BrainToolCall
    {
        return $this->toolCall($this->task, ['result' => null, ...$attributes]);
    }

    private function runCall(BrainToolCall $record, ?BrainConnectionTool $tool = null): ToolCallResult
    {
        $tool ??= $this->tool();

        return app(CallExecutor::class)->run($record, new ResolvedTool(
            'c1_mail_tool', ResolvedTool::EXTERNAL, $tool->id, null, $tool->level, 'Mail · mail_tool',
        ));
    }

    private function runBuiltIn(BrainToolCall $record, string $key = 'find_person'): ToolCallResult
    {
        return app(CallExecutor::class)->run($record, new ResolvedTool(
            "ns_{$key}", ResolvedTool::INTERNAL, null, $key, ToolLevel::Read, "NetSendo · {$key}",
        ));
    }

    public function test_the_stored_arguments_are_sent_and_the_answer_is_stored(): void
    {
        $this->gateway->answer('mail_tool', 'Mail from anna@example.com');
        $record = $this->stored(['arguments' => ['folder' => 'sent']]);

        $result = $this->runCall($record);

        $this->assertSame(['mail_tool', ['folder' => 'sent']], [$this->gateway->calls[0]['tool'], $this->gateway->calls[0]['arguments']]);
        $this->assertEquals(new ToolCallResult('Mail from anna@example.com'), $result);

        $stored = $record->fresh();
        $this->assertSame('Mail from anna@example.com', $stored->result);
        $this->assertFalse($stored->is_error);
        $this->assertFalse($stored->result_truncated);
        $this->assertNotNull($stored->executed_at);
        $this->assertNotNull($stored->duration_ms);
        $this->assertContains(PersonHashes::of('anna@example.com'), $stored->person_hashes);
        $this->assertSame($stored->result, $record->result);
        $this->assertSame('operator', AiBrainActivityLog::where('event_type', 'brain_tool_call')->sole()->metadata['origin']);
    }

    public function test_an_error_of_the_tool_is_stored_as_one(): void
    {
        $this->gateway->answer('mail_tool', 'No such folder', isError: true);
        $record = $this->stored();

        $this->assertTrue($this->runCall($record)->isError);
        $this->assertTrue($record->fresh()->is_error);
        $this->assertSame('No such folder', $record->fresh()->result);
    }

    public function test_a_read_is_repeated_once(): void
    {
        $this->gateway->answer('mail_tool', 'Two messages')->fail(new ServerUnreachable('timeout'), 1);

        $this->assertSame('Two messages', $this->runCall($this->stored())->text);
        $this->assertCount(2, $this->gateway->calls);
    }

    public function test_a_read_is_not_repeated_twice(): void
    {
        $this->gateway->fail(new ServerUnreachable('timeout'));

        $this->assertTrue($this->runCall($this->stored())->isError);
        $this->assertCount(2, $this->gateway->calls);
    }

    #[DataProvider('acting')]
    public function test_a_call_that_does_something_is_never_repeated(ToolLevel $level): void
    {
        $this->gateway->fail(new ServerUnreachable('timeout'), 1);

        $this->assertTrue($this->runCall($this->stored(), $this->tool($level))->isError);
        $this->assertCount(1, $this->gateway->calls);
    }

    public static function acting(): array
    {
        return [[ToolLevel::Write], [ToolLevel::Send], [ToolLevel::Destructive]];
    }

    #[DataProvider('obstacles')]
    public function test_what_changed_since_the_decision_stops_the_call(\Closure $change, string $text, ?string $reason): void
    {
        $tool = $this->tool();
        $record = $this->stored();
        $change($this, $tool);

        $result = $this->runCall($record, $tool);

        $this->assertSame([], $this->gateway->calls);
        $this->assertEquals(new ToolCallResult($text, isError: true), $result);
        $row = $record->fresh();
        $this->assertTrue($row->is_error);
        $this->assertNull($row->executed_at);

        // Nothing but a note once the task is over, and nothing in a record that was emptied
        $emptied = $reason === 'arguments_gone';
        $this->assertSame($reason === null || $emptied ? null : $text, $row->result);
        $this->assertSame($emptied, $row->content_pruned_at !== null);
        $this->assertSame($reason, $row->refusal_reason);
        $this->assertSame($reason === null ? CallOutcome::Auto : CallOutcome::Refused, $row->outcome);
    }

    #[DataProvider('obstacles')]
    public function test_what_changed_during_a_read_stops_its_repeat(\Closure $change, string $text, ?string $reason): void
    {
        $tool = $this->tool();
        $record = $this->stored();
        $snapshot = clone $tool;
        $this->gateway->fail(new ServerUnreachable('timeout'), 1)->during(fn () => $change($this, $tool));

        $result = $this->runCall($record, $snapshot);

        $this->assertCount(1, $this->gateway->calls);
        $this->assertEquals(new ToolCallResult($text, isError: true), $result);
        $this->assertTrue($record->fresh()->is_error);
        $this->assertNotNull($record->fresh()->executed_at);
        $this->assertSame(CallOutcome::Auto, $record->fresh()->outcome);
        $this->assertSame($reason === 'arguments_gone', $record->fresh()->content_pruned_at !== null);
    }

    public static function obstacles(): array
    {
        $changed = 'The account owner has changed what this tool may do. It cannot be used any more in this task.';
        $level = fn (ToolLevel $level) => fn (self $t, BrainConnectionTool $tool) => BrainConnectionTool::whereKey($tool->id)->update(['level' => $level]);

        return [
            'level raised' => [$level(ToolLevel::Destructive), $changed, 'tool_changed'],
            'switched off' => [$level(ToolLevel::Off), 'This tool is not available now.', 'tool_off'],
            'kill switch' => [
                fn (self $t) => BrainOperatorSettings::updateOrCreate(['user_id' => $t->owner->id], ['stopped' => true]),
                'The account owner has stopped the use of connected tools.', 'stopped',
            ],
            'connection paused' => [
                fn (self $t) => BrainConnection::whereKey($t->connection->id)->update(['paused_at' => now()]),
                'This tool is not available now.', 'tool_off',
            ],
            'arguments removed' => [
                fn () => BrainToolCall::query()->update(BrainToolCall::withoutContent()),
                'The arguments of this call are no longer stored.', 'arguments_gone',
            ],
            'task stopped' => [
                fn (self $t) => BrainOperatorTask::whereKey($t->task->id)->update(['status' => TaskStatus::Stopped]),
                self::STOPPED, null,
            ],
        ];
    }

    public function test_a_lowered_level_stops_the_call_too(): void
    {
        $tool = $this->tool(ToolLevel::Send);
        BrainConnectionTool::whereKey($tool->id)->update(['level' => ToolLevel::Read]);
        $record = $this->stored(['level' => ToolLevel::Send]);

        $this->assertTrue($this->runCall($record, $tool)->isError);
        $this->assertSame('tool_changed', $record->fresh()->refusal_reason);
        $this->assertSame([], $this->gateway->calls);
    }

    public function test_the_arguments_sent_are_those_in_the_database(): void
    {
        $record = $this->stored(['arguments' => ['folder' => 'sent']]);
        $record->arguments = ['folder' => 'trash'];

        $this->runCall($record);

        $this->assertSame(['folder' => 'sent'], $this->gateway->calls[0]['arguments']);
    }

    public function test_other_failures_are_not_repeated(): void
    {
        $this->gateway->fail(new ToolNotPermitted);

        $this->runCall($this->stored());

        $this->assertCount(1, $this->gateway->calls);
    }

    #[DataProvider('failures')]
    public function test_a_failure_gives_a_fixed_sentence(\Throwable $failure, string $sentence): void
    {
        $this->gateway->fail($failure);
        $record = $this->stored();

        $result = $this->runCall($record);

        $this->assertEquals(new ToolCallResult($sentence, isError: true), $result);
        $this->assertSame($sentence, $record->fresh()->result);
        $this->assertTrue($record->fresh()->is_error);
        $this->assertNotNull($record->fresh()->executed_at);
    }

    public static function failures(): array
    {
        return [
            [new LoginRequired('https://tools.example.com/meta'), 'The tool server requires a new login by the account owner.'],
            [new ServerRefused('private_address'), 'NetSendo does not connect to the address of this tool server.'],
            [new ServerUnreachable('https://10.0.0.1 said no'), 'The tool server did not give a usable answer. The call may still have taken effect.'],
            [new ToolNotPermitted, 'The tool server does not allow this tool with the current login.'],
            [new RuntimeException('Bearer '.self::TOKEN), 'The tool failed because of an internal error.'],
        ];
    }

    public function test_a_tool_that_cannot_be_used_or_is_not_the_owners_is_not_called(): void
    {
        $tool = $this->tool();
        $this->connection->update(['status' => ConnectionStatus::Disconnected]);
        $this->assertSame('This tool is not available now.', $this->runCall($this->stored(), $tool)->text);

        $this->connection->update(['status' => ConnectionStatus::Connected, 'user_id' => User::factory()->create()->id]);
        $this->assertSame('This tool is not available now.', $this->runCall($this->stored(), $tool)->text);

        $this->assertSame([], $this->gateway->calls);
    }

    public function test_an_unexpected_failure_is_logged_without_its_message(): void
    {
        $this->gateway->fail(new RuntimeException('Bearer '.self::TOKEN));
        Log::spy();

        $this->runCall($this->stored());

        Log::shouldHaveReceived('error')->once()->withArgs(
            fn (string $message, array $context) => $context['exception'] === RuntimeException::class
                && ! str_contains($message.json_encode($context), self::TOKEN),
        );
    }

    public function test_a_long_result_is_cut_and_marked_once(): void
    {
        $marker = "\n[result cut at 20000 characters]";
        $this->gateway->answer('mail_tool', str_repeat('ż', 25_000));
        $record = $this->stored();

        $result = $this->runCall($record);

        $this->assertSame(str_repeat('ż', 20_000).$marker, $result->text);
        $this->assertSame($result->text, $record->fresh()->result);
        $this->assertTrue($record->fresh()->result_truncated);
    }

    public function test_a_result_the_tools_module_has_cut_is_marked_too(): void
    {
        $this->realGateway();
        $this->fakeHosts(['tools.example.com' => ['93.184.216.34']]);
        $this->fakeServer(['tools/call' => $this->content([['type' => 'text', 'text' => str_repeat('a', 25_000)]])]);

        $result = $this->runCall($this->stored());

        $this->assertSame(str_repeat('a', 20_000)."\n[result cut at 20000 characters]", $result->text);
        $this->assertTrue($result->truncated);
    }

    public function test_a_result_of_exactly_the_limit_is_whole(): void
    {
        $this->gateway->answer('mail_tool', str_repeat('a', 20_000));

        $this->assertEquals(new ToolCallResult(str_repeat('a', 20_000)), $this->runCall($this->stored()));
    }

    public function test_the_token_of_the_connection_is_taken_out_of_the_result(): void
    {
        $this->gateway->answer('mail_tool', 'You sent Authorization: Bearer '.self::TOKEN);
        $record = $this->stored();

        $this->assertSame('You sent Authorization: Bearer [token]', $this->runCall($record)->text);
        $this->assertStringNotContainsString(self::TOKEN, json_encode($record->fresh()->toArray()));
    }

    public function test_a_result_that_is_not_utf8_is_stored(): void
    {
        $this->gateway->answer('mail_tool', "Za\xBF\xF3\xB3\xE6 list");
        $record = $this->stored();

        $result = $this->runCall($record);

        $this->assertTrue(mb_check_encoding($result->text, 'UTF-8'));
        $this->assertStringEndsWith(' list', $record->fresh()->result);
        $this->assertFalse($result->isError);
    }

    public function test_a_built_in_tool_works_for_the_owner_of_the_task(): void
    {
        Subscriber::factory()->create(['user_id' => $this->owner->id, 'email' => 'anna@example.com']);
        Subscriber::factory()->create(['user_id' => User::factory()->create()->id, 'email' => 'anna@example.org']);
        $record = $this->stored(['internal' => true, 'arguments' => ['query' => 'anna@']]);

        $this->runBuiltIn($record);

        $this->assertStringContainsString('anna@example.com', $record->fresh()->result);
        $this->assertStringNotContainsString('anna@example.org', $record->fresh()->result);
        $this->assertSame([], $this->gateway->calls);
    }

    public function test_an_exception_of_a_built_in_tool_stays_out_of_the_result(): void
    {
        Subscriber::factory()->create(['user_id' => $this->owner->id, 'email' => 'anna@example.com']);
        Subscriber::retrieved(fn () => throw new RuntimeException('private detail'));
        $record = $this->stored(['internal' => true, 'arguments' => ['query' => 'anna']]);

        $result = $this->runBuiltIn($record);

        $this->assertEquals(new ToolCallResult('The tool failed because of an internal error.', isError: true), $result);
        $this->assertSame($result->text, $record->fresh()->result);
        $this->assertSame('This tool is not available now.', $this->runBuiltIn($this->stored(), 'gone')->text);
    }

    #[DataProvider('ended')]
    public function test_a_result_is_not_stored_once_the_task_has_ended(TaskStatus $status): void
    {
        $this->gateway->answer('mail_tool', 'Mail from anna@example.com')
            ->during(fn () => BrainOperatorTask::whereKey($this->task->id)->update(['status' => $status]));
        $record = $this->stored();

        $result = $this->runCall($record);

        $this->assertEquals(new ToolCallResult(self::STOPPED, isError: true), $result);
        $stored = $record->fresh();
        $this->assertNull($stored->result);
        $this->assertSame(self::STOPPED, $stored->note);
        $this->assertTrue($stored->is_error);
        $this->assertNotNull($stored->executed_at);
        $this->assertNotNull($stored->duration_ms);
    }

    public static function ended(): array
    {
        return [[TaskStatus::Stopped], [TaskStatus::Failed], [TaskStatus::Completed], [TaskStatus::Waiting]];
    }

    public function test_what_an_erasure_removed_during_the_call_does_not_come_back(): void
    {
        $this->gateway->answer('mail_tool', 'Mail from anna@example.com')->during(function () {
            BrainOperatorTask::whereKey($this->task->id)->update(['status' => TaskStatus::Stopped, 'stop_reason' => 'person_erased']);
            BrainToolCall::query()->update(BrainToolCall::withoutContent());
        });
        $record = $this->stored(['arguments' => ['from' => 'anna@example.com']]);

        $this->runCall($record);

        $row = DB::table('brain_tool_calls')->find($record->id);
        $this->assertNull($row->arguments);
        $this->assertNull($row->result);
        $this->assertNull($row->person_hashes);
        $this->assertNull($record->arguments);
    }

    public function test_an_approved_call_is_stored_while_its_task_waits(): void
    {
        $this->gateway->answer('mail_tool', 'Sent');
        $this->task->update(['status' => TaskStatus::Waiting]);
        $record = $this->stored(['outcome' => CallOutcome::Approved]);

        $this->assertSame('Sent', $this->runCall($record, $this->tool(ToolLevel::Send))->text);
        $this->assertSame('Sent', $record->fresh()->result);
    }

    public function test_a_call_without_stored_arguments_is_not_made(): void
    {
        $record = $this->stored(['arguments' => null]);

        $this->assertTrue($this->runCall($record)->isError);
        $this->assertSame([], $this->gateway->calls);
        $this->assertNull($record->fresh()->executed_at);
    }

    public function test_a_record_deleted_during_the_call_is_not_written_again(): void
    {
        $this->gateway->during(fn () => BrainOperatorTask::whereKey($this->task->id)->delete());

        $this->assertSame(self::STOPPED, $this->runCall($this->stored())->text);
        $this->assertSame(0, BrainToolCall::count());
    }
}

<?php

namespace Tests\Feature\Brain\Operator;

use App\Models\AiBrainSettings;
use App\Models\BrainOperatorSettings;
use App\Models\BrainToolCall;
use App\Models\User;
use App\Services\Brain\Operator\Enums\CallOutcome;
use App\Services\Brain\Operator\Enums\OperatorMode;
use App\Services\Brain\Operator\Enums\TaskStatus;
use App\Services\Brain\Tools\Enums\ConnectionStatus;
use App\Services\Brain\Tools\Enums\ToolLevel;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Brain\Operator\Concerns\MakesOperatorRecords;
use Tests\Feature\Brain\Operator\Concerns\RunsOperatorTasks;
use Tests\TestCase;

class OperatorRoutesTest extends TestCase
{
    use MakesOperatorRecords, RefreshDatabase, RunsOperatorTasks;

    private const CARD_KEYS = [
        'id', 'task_id', 'label', 'connection', 'tool', 'level', 'outcome', 'refusal_reason', 'arguments', 'result',
        'result_truncated', 'is_error', 'outside_base', 'note', 'created_at', 'executed_at', 'expires_at',
    ];

    private const LIMITS = [
        'daily_tasks' => 300, 'daily_sends' => 30, 'daily_changes' => 200, 'daily_irreversible' => 10,
        'recipients_per_message' => 5, 'task_rounds' => 15, 'task_calls' => 30, 'task_minutes' => 10, 'task_tokens' => 300000,
    ];

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        $this->setUpOperator();
        config(['netsendo.brain_tools.operator.task_tokens' => 300000]);
        $this->actingAs($this->owner);
    }

    /** A task that waits for the approval of its one call. */
    private function waitingCall(): BrainToolCall
    {
        $this->model->then($this->calls($this->mail()));

        return $this->advance($this->start())->calls()->sole();
    }

    /** @return array<string, array{string, string}> */
    private function everyRoute(int $task, int $call, int $connection): array
    {
        return [
            'state' => ['GET', '/brain/operator/state'],
            'settings' => ['PUT', '/brain/operator/settings'],
            'stop' => ['PUT', '/brain/operator/stop'],
            'task' => ['GET', "/brain/operator/tasks/{$task}"],
            'stop task' => ['POST', "/brain/operator/tasks/{$task}/stop"],
            'approve' => ['POST', "/brain/operator/calls/{$call}/approve"],
            'reject' => ['POST', "/brain/operator/calls/{$call}/reject"],
            'calls' => ['GET', '/brain/operator/calls'],
            'call' => ['GET', "/brain/operator/calls/{$call}"],
            'pause' => ['PUT', "/brain/tools/connections/{$connection}/pause"],
        ];
    }

    private function assertEveryRoute(int $status): void
    {
        $call = $this->waitingCall();

        foreach ($this->everyRoute($call->brain_operator_task_id, $call->id, $this->connection->id) as $name => [$method, $url]) {
            $this->assertSame($status, $this->json($method, $url)->status(), $name);
        }

        $this->assertSame([CallOutcome::Pending, TaskStatus::Waiting], [$call->fresh()->outcome, $call->task->fresh()->status]);
        $this->assertDatabaseCount('brain_operator_settings', 0);
        $this->assertNull($this->connection->fresh()->paused_at);
        $this->assertSame([], $this->made());
    }

    // Who may use the routes

    public function test_a_guest_is_turned_away(): void
    {
        auth()->logout();

        $this->assertEveryRoute(401);
    }

    public function test_a_team_member_gets_403(): void
    {
        $this->actingAs(User::factory()->create(['admin_user_id' => $this->owner->id]));

        $this->assertEveryRoute(403);
    }

    public function test_every_route_answers_404_when_the_switch_is_off(): void
    {
        $call = $this->waitingCall();
        config(['netsendo.brain_tools.enabled' => false]);

        foreach ($this->everyRoute($call->brain_operator_task_id, $call->id, $this->connection->id) as $name => [$method, $url]) {
            $this->assertSame(404, $this->json($method, $url)->status(), $name);
        }
    }

    public function test_without_gold_only_looking_stopping_and_pausing_work(): void
    {
        $call = $this->waitingCall();
        $task = $call->brain_operator_task_id;
        $this->activateGold(now()->subDay()->toDateString());

        foreach ($this->everyRoute($task, $call->id, $this->connection->id) as $name => [$method, $url]) {
            if (in_array($name, ['settings', 'task', 'approve', 'reject', 'calls', 'call'], true)) {
                $this->assertSame(402, $this->json($method, $url)->status(), $name);
            }
        }

        $this->getJson('/brain/operator/state')->assertOk()
            ->assertJsonPath('available', false)->assertJsonPath('unavailable_reason', 'no_licence');
        $this->putJson('/brain/operator/stop', ['stopped' => true])->assertOk()->assertJsonPath('stopped', true);
        $this->putJson('/brain/operator/stop', ['stopped' => false])->assertStatus(402);
        $this->assertTrue(BrainOperatorSettings::sole()->stopped);
        $this->putJson("/brain/tools/connections/{$this->connection->id}/pause", ['paused' => true])->assertOk();
        $this->postJson("/brain/operator/tasks/{$task}/stop")->assertOk()->assertJsonPath('status', 'stopped');
    }

    public function test_another_accounts_records_are_not_found(): void
    {
        $call = $this->waitingCall();
        $routes = $this->everyRoute($call->brain_operator_task_id, $call->id, $this->connection->id);
        $this->actingAs(User::factory()->create());

        foreach (['task', 'stop task', 'approve', 'reject', 'call', 'pause'] as $name) {
            [$method, $url] = $routes[$name];
            $this->assertSame(404, $this->json($method, $url, ['paused' => true])->status(), $name);
        }

        $this->getJson('/brain/operator/state')->assertOk()->assertJsonPath('pending', [])->assertJsonPath('used_today.tasks', 0);
        $this->getJson('/brain/operator/calls')->assertOk()->assertJsonPath('total', 0);
        $this->getJson("/brain/operator/calls?connection_id={$this->connection->id}")->assertOk()->assertJsonPath('total', 0);
        $this->assertSame([CallOutcome::Pending, TaskStatus::Waiting], [$call->fresh()->outcome, $call->task->fresh()->status]);
        $this->assertNull($this->connection->fresh()->paused_at);
    }

    public function test_nothing_of_it_is_under_api(): void
    {
        $routes = collect(Route::getRoutes())->filter(fn ($route) => str_contains($route->uri(), 'operator'));

        $this->assertCount(9, $routes);
        $this->assertSame([], $routes->reject(fn ($route) => str_starts_with($route->uri(), 'brain/operator/'))->all());
    }

    // State

    public function test_the_state_of_a_new_owner(): void
    {
        $this->getJson('/brain/operator/state')->assertOk()->assertExactJson([
            'mode' => 'approval',
            'stopped' => false,
            'dry_run' => false,
            'limits' => self::LIMITS,
            'defaults' => self::LIMITS,
            'used_today' => ['tasks' => 0, 'sends' => 0, 'changes' => 0, 'irreversible' => 0],
            'pending' => [],
            'available' => true,
            'unavailable_reason' => null,
        ]);
        $this->assertDatabaseCount('brain_operator_settings', 0);
    }

    public function test_the_state_shows_what_waits_and_what_was_used(): void
    {
        $call = $this->waitingCall();
        $this->toolCall($call->task, ['level' => ToolLevel::Send, 'executed_at' => now()]);
        AiBrainSettings::getForUser($this->owner->id)->update(['preferences' => ['dry_run_mode' => true]]);
        $this->settings(['stopped' => true, 'limits' => ['daily_sends' => 7]]);

        $this->getJson('/brain/operator/state')->assertOk()
            ->assertJsonPath('dry_run', true)
            ->assertJsonPath('limits.daily_sends', 7)
            ->assertJsonPath('defaults.daily_sends', 30)
            ->assertJsonPath('used_today', ['tasks' => 1, 'sends' => 1, 'changes' => 0, 'irreversible' => 0])
            ->assertJsonCount(1, 'pending')
            ->assertJsonPath('pending.0.id', $call->id)
            ->assertJsonPath('pending.0.connection', 'Mail')
            ->assertJsonPath('available', false)
            ->assertJsonPath('unavailable_reason', 'stopped');
    }

    // Settings

    public function test_the_automatic_mode_needs_the_confirmation(): void
    {
        foreach ([[], ['confirm_auto' => false], ['confirm_auto' => null]] as $answer) {
            $this->putJson('/brain/operator/settings', ['mode' => 'auto', 'limits' => ['daily_sends' => 1], ...$answer])
                ->assertStatus(422)->assertJsonValidationErrors('confirm_auto');
        }
        $this->assertDatabaseCount('brain_operator_settings', 0);

        $this->freezeSecond();
        $this->putJson('/brain/operator/settings', ['mode' => 'auto', 'confirm_auto' => true])
            ->assertOk()->assertJsonPath('mode', 'auto');
        $enabled = BrainOperatorSettings::sole();
        $this->assertSame(OperatorMode::Auto, $enabled->mode);
        $this->assertEquals(now(), $enabled->auto_enabled_at);

        // Saved once more, it is still on since then
        $since = now();
        $this->travel(5)->minutes();
        $this->putJson('/brain/operator/settings', ['mode' => 'auto', 'confirm_auto' => true])->assertOk();
        $this->assertEquals($since, $enabled->fresh()->auto_enabled_at);

        $this->putJson('/brain/operator/settings', ['mode' => 'approval'])->assertOk()->assertJsonPath('mode', 'approval');
        $this->putJson('/brain/operator/settings', ['mode' => 'auto', 'confirm_auto' => true])->assertOk();
        $this->assertEquals(now(), $enabled->fresh()->auto_enabled_at);
        $this->assertDatabaseCount('brain_operator_settings', 1);
    }

    public function test_limits_are_saved_one_by_one(): void
    {
        $this->settings(['mode' => OperatorMode::Auto, 'stopped' => true]);

        $this->putJson('/brain/operator/settings', ['limits' => ['daily_sends' => 0, 'task_tokens' => 5_000_000]])->assertOk();
        $this->putJson('/brain/operator/settings', ['limits' => ['task_minutes' => 10_000]])->assertOk()
            ->assertJsonPath('limits', array_replace(self::LIMITS, ['daily_sends' => 0, 'task_tokens' => 5_000_000, 'task_minutes' => 10_000]))
            ->assertJsonPath('defaults', self::LIMITS);

        $settings = BrainOperatorSettings::sole();
        $this->assertEquals(['daily_sends' => 0, 'task_tokens' => 5_000_000, 'task_minutes' => 10_000], $settings->limits);
        $this->assertSame([OperatorMode::Auto, true], [$settings->mode, $settings->stopped]);
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function badSettings(): array
    {
        return [
            'unknown mode' => [['mode' => 'always'], 'mode'],
            'unknown limit' => [['limits' => ['daily_sends' => 1, 'approval_hours' => 9000]], 'limits'],
            'limits as text' => [['limits' => 'none'], 'limits'],
            'negative' => [['limits' => ['daily_sends' => -1]], 'limits.daily_sends'],
            'too many' => [['limits' => ['task_calls' => 10_001]], 'limits.task_calls'],
            'a fraction' => [['limits' => ['task_minutes' => 1.5]], 'limits.task_minutes'],
            'empty' => [['limits' => ['task_rounds' => '']], 'limits.task_rounds'],
            'too few tokens' => [['limits' => ['task_tokens' => 9_999]], 'limits.task_tokens'],
            'too many tokens' => [['limits' => ['task_tokens' => 5_000_001]], 'limits.task_tokens'],
        ];
    }

    #[DataProvider('badSettings')]
    public function test_bad_settings_change_nothing(array $settings, string $field): void
    {
        $this->putJson('/brain/operator/settings', $settings)->assertStatus(422)->assertJsonValidationErrors($field);

        $this->assertDatabaseCount('brain_operator_settings', 0);
    }

    public function test_the_kill_switch(): void
    {
        $this->auto();

        $this->putJson('/brain/operator/stop')->assertStatus(422);
        $this->putJson('/brain/operator/stop', ['stopped' => true])->assertOk()
            ->assertJsonPath('stopped', true)->assertJsonPath('unavailable_reason', 'stopped')->assertJsonPath('mode', 'auto');
        $this->putJson('/brain/operator/stop', ['stopped' => false])->assertOk()
            ->assertJsonPath('stopped', false)->assertJsonPath('available', true);
    }

    // A task and its calls

    public function test_a_finished_task(): void
    {
        $this->model->then($this->calls('list'), $this->says('You have two messages.'));
        $task = $this->advance($this->start());

        $answer = $this->getJson("/brain/operator/tasks/{$task->id}")->assertOk();

        $this->assertSame(['id', 'status', 'stop_reason', 'calls', 'reply'], array_keys($answer->json()));
        $this->assertSame([$task->id, 'completed', null, 'You have two messages.'], [
            $answer->json('id'), $answer->json('status'), $answer->json('stop_reason'), $answer->json('reply'),
        ]);
        $card = $answer->json('calls.0');
        $this->assertSame(self::CARD_KEYS, array_keys($card));
        $this->assertSame(['Mail · list', 'Mail', 'list', 'read', 'auto', 'Two messages'], [
            $card['label'], $card['connection'], $card['tool'], $card['level'], $card['outcome'], $card['result'],
        ]);
        // An object for the page also when it is empty
        $this->assertStringContainsString('"arguments":{}', $answer->getContent());
        $this->assertLeaksNothing($answer->getContent());
    }

    private function assertLeaksNothing(string $body): void
    {
        foreach ([self::TOKEN, 'transcript', 'tool_scope', 'system_prompt', 'You are NetSendo Brain', 'instruction', 'person_hashes', 'provider_call_id'] as $secret) {
            $this->assertStringNotContainsString($secret, $body);
        }
    }

    public function test_no_answer_gives_away_more_than_it_should(): void
    {
        $call = $this->waitingCall();
        $this->model->then($this->says('Sent.'));

        foreach (['state', 'task', 'calls', 'call', 'approve', 'pause'] as $name) {
            [$method, $url] = $this->everyRoute($call->brain_operator_task_id, $call->id, $this->connection->id)[$name];
            $this->assertLeaksNothing($this->json($method, $url, ['paused' => true])->assertOk()->getContent());
        }
    }

    public function test_an_approval_makes_the_call_once(): void
    {
        $call = $this->waitingCall();
        $this->model->then($this->says('Sent.'));

        $this->postJson("/brain/operator/calls/{$call->id}/approve")->assertOk()
            ->assertJsonPath('call.outcome', 'approved')
            ->assertJsonPath('call.result', 'Sent')
            ->assertJsonPath('task.status', 'completed')
            ->assertJsonPath('task.reply', 'Sent.');

        $this->postJson("/brain/operator/calls/{$call->id}/approve")->assertStatus(409)->assertExactJson(['reason' => 'already_decided']);
        $this->postJson("/brain/operator/calls/{$call->id}/reject")->assertStatus(409);
        $this->assertSame(['send'], $this->made());
    }

    public function test_while_the_tools_are_stopped_an_approval_answers_why_and_keeps_the_request(): void
    {
        $call = $this->waitingCall();
        $this->settings(['stopped' => true]);
        $texts = [];

        foreach (['en', 'pl', 'de', 'es'] as $language) {
            $this->owner->update(['locale' => $language]);
            $texts[] = $text = __('brain.operator.decision.stopped', [], $language);

            $this->postJson("/brain/operator/calls/{$call->id}/approve")->assertStatus(409)
                ->assertExactJson(['reason' => 'stopped', 'message' => $text]);
        }

        $this->assertCount(4, array_unique($texts));
        $this->getJson('/brain/operator/state')->assertJsonPath('pending.0.id', $call->id);
        $this->assertSame([], $this->made());
    }

    public function test_a_rejection_with_a_note(): void
    {
        $call = $this->waitingCall();

        $this->postJson("/brain/operator/calls/{$call->id}/reject", ['note' => str_repeat('x', 501)])
            ->assertStatus(422)->assertJsonValidationErrors('note');

        $this->model->then($this->says('Not sent.'));
        $this->postJson("/brain/operator/calls/{$call->id}/reject", ['note' => 'Wrong address'])->assertOk()
            ->assertJsonPath('call.outcome', 'rejected')
            ->assertJsonPath('call.note', 'Wrong address')
            ->assertJsonPath('task.status', 'completed');
        $this->assertSame([], $this->made());
    }

    /** @return array<string, array{string, int, Closure}> */
    public static function changesMeanwhile(): array
    {
        return [
            'not the owner any more' => ['not_owner', 403, fn (self $test) => $test->owner->admin_user_id = 999],
            'licence over' => ['no_licence', 403, fn (self $test) => $test->activateGold(now()->subDay()->toDateString())],
            'switched off' => ['switched_off', 404, fn () => config(['netsendo.brain_tools.enabled' => false])],
        ];
    }

    /** The middleware asks the same, but before the call is read. */
    #[DataProvider('changesMeanwhile')]
    public function test_a_decision_refused_after_the_middleware_says_why(string $reason, int $status, Closure $change): void
    {
        $call = $this->waitingCall();
        BrainToolCall::retrieved(fn () => $change($this));

        $this->postJson("/brain/operator/calls/{$call->id}/approve")->assertStatus($status)->assertExactJson(['reason' => $reason]);

        $this->assertSame([], $this->made());
        $this->assertDatabaseHas('brain_tool_calls', ['id' => $call->id, 'outcome' => 'pending']);
    }

    public function test_a_stopped_task_rejects_what_waits(): void
    {
        $call = $this->waitingCall();

        $stopped = $this->postJson("/brain/operator/tasks/{$call->brain_operator_task_id}/stop")->assertOk()
            ->assertJsonPath('status', 'stopped')
            ->assertJsonPath('stop_reason', 'by_owner')
            ->assertJsonPath('calls.0.outcome', 'rejected')
            ->assertJsonPath('calls.0.note', 'task stopped by the owner');

        $said = $this->conversation->messages()->where('role', 'assistant')->sole();
        $this->assertSame(__('brain.operator.ended.by_owner', [], 'en'), $said->content);
        $this->assertNotSame(__('brain.operator.ended.other', [], 'en'), $said->content);
        $this->assertSame('rejected', $said->tool_calls[0]['outcome']);

        // A task that is over stays as it is
        $this->postJson("/brain/operator/tasks/{$call->brain_operator_task_id}/stop")->assertOk()->assertExactJson($stopped->json());
        $this->assertSame(1, $this->conversation->messages()->count());
    }

    // The journal

    public function test_the_journal_has_pages_and_filters(): void
    {
        $task = $this->operatorTask($this->owner);
        $other = $this->operatorTask(User::factory()->create());
        foreach (range(1, 26) as $i) {
            $last = $this->toolCall($task, ['brain_connection_id' => $this->connection->id, 'brain_connection_tool_id' => $this->list->id]);
        }
        $internal = $this->toolCall($task, ['tool_name' => 'NetSendo · find', 'internal' => true, 'outcome' => CallOutcome::Refused]);
        $this->toolCall($other, ['brain_connection_id' => $this->connection->id]);

        $page = $this->getJson('/brain/operator/calls')->assertOk()
            ->assertJsonPath('total', 27)->assertJsonPath('per_page', 25)->assertJsonPath('last_page', 2)->assertJsonCount(25, 'data')
            ->assertJsonPath('data.0.id', $internal->id)->assertJsonPath('data.0.connection', null)->assertJsonPath('data.0.tool', 'c1_list')
            ->assertJsonPath('data.1.id', $last->id);
        $this->assertSame(self::CARD_KEYS, array_keys($page->json('data.0')));
        $this->getJson('/brain/operator/calls?page=2')->assertJsonCount(2, 'data');

        $this->getJson("/brain/operator/calls?connection_id={$this->connection->id}")->assertJsonPath('total', 26);
        $this->getJson('/brain/operator/calls?outcome=refused')->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $internal->id);
        $this->getJson("/brain/operator/calls?outcome=refused&connection_id={$this->connection->id}")->assertJsonPath('total', 0);
        $this->getJson('/brain/operator/calls?outcome=unknown')->assertStatus(422);
        $this->getJson('/brain/operator/calls?connection_id=x')->assertStatus(422);
        $this->getJson('/brain/operator/calls?connection_id=0')->assertStatus(422);
    }

    /** The task is asked for every few seconds, so its answer stays small. */
    public function test_a_long_result_is_whole_only_in_the_answer_about_one_call(): void
    {
        $result = str_repeat('ż', 2001);
        $text = str_repeat('a', 5000);
        $task = $this->operatorTask($this->owner);
        $long = $this->toolCall($task, ['arguments' => ['text' => $text], 'result' => $result]);
        $this->toolCall($task, ['result' => str_repeat('ż', 2000)]);
        $cutAtTheSource = $this->toolCall($task, ['result' => 'short', 'result_truncated' => true]);

        $cards = $this->getJson("/brain/operator/tasks/{$task->id}")->assertOk()->json('calls');
        $this->assertSame([[2000, true], [2000, false], [5, true]], array_map(
            fn (array $card) => [mb_strlen($card['result']), $card['result_truncated']], $cards,
        ));
        $this->assertSame($text, $cards[0]['arguments']['text']);
        $this->assertSame(array_reverse($cards), $this->getJson('/brain/operator/calls')->json('data'));

        $card = $this->getJson("/brain/operator/calls/{$long->id}")->assertOk()->json();
        $this->assertSame(self::CARD_KEYS, array_keys($card));
        $this->assertSame([$result, false, $text], [$card['result'], $card['result_truncated'], $card['arguments']['text']]);
        $this->getJson("/brain/operator/calls/{$cutAtTheSource->id}")->assertJsonPath('result_truncated', true);
    }

    public function test_content_that_is_gone_or_unreadable_is_null(): void
    {
        $task = $this->operatorTask($this->owner);
        $gone = $this->toolCall($task);
        BrainToolCall::whereKey($gone->id)->update(BrainToolCall::withoutContent());
        $damaged = $this->toolCall($task);
        DB::table('brain_tool_calls')->where('id', $damaged->id)->update(['arguments' => 'damaged', 'result' => 'damaged']);

        $cards = $this->getJson('/brain/operator/calls')->assertOk()->json('data');

        $this->assertSame([[null, null], [null, null]], array_map(fn (array $card) => [$card['arguments'], $card['result']], $cards));
    }

    // Pausing a connection

    public function test_a_connection_is_paused_and_goes_on(): void
    {
        $url = "/brain/tools/connections/{$this->connection->id}/pause";

        $this->putJson($url)->assertStatus(422);
        $this->putJson($url, ['paused' => true])->assertOk()->assertJsonPath('connection.paused', true);
        $since = $this->connection->fresh()->paused_at;
        $this->travel(5)->minutes();
        $this->putJson($url, ['paused' => true])->assertOk();
        $this->assertEquals($since, $this->connection->fresh()->paused_at);
        $this->getJson('/brain/operator/state')->assertJsonPath('unavailable_reason', 'no_tools');

        $this->putJson($url, ['paused' => false])->assertOk()->assertJsonPath('connection.paused', false);
        $this->assertNull($this->connection->fresh()->paused_at);

        $this->connection->update(['status' => ConnectionStatus::Disconnected]);
        $this->putJson($url, ['paused' => true])->assertNotFound();
    }
}

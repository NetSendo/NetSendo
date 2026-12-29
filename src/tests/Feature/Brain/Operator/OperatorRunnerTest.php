<?php

namespace Tests\Feature\Brain\Operator;

use App\Jobs\ContinueOperatorTask;
use App\Models\AiBrainSettings;
use App\Models\AiIntegration;
use App\Models\BrainOperatorSettings;
use App\Models\BrainOperatorTask;
use App\Models\BrainToolCall;
use App\Models\Setting;
use App\Models\User;
use App\Services\AI\AiService;
use App\Services\AI\Tools\ToolCall;
use App\Services\AI\Tools\ToolCallingUnsupported;
use App\Services\AI\Tools\ToolRequestTimedOut;
use App\Services\AI\Tools\ToolTurn;
use App\Services\Brain\Operator\DailyCounters;
use App\Services\Brain\Operator\Enums\CallOutcome;
use App\Services\Brain\Operator\Enums\OperatorMode;
use App\Services\Brain\Operator\Enums\TaskStatus;
use App\Services\Brain\Operator\OperatorRefused;
use App\Services\Brain\Operator\OperatorRunner;
use App\Services\Brain\Operator\RoutedToolModel;
use App\Services\Brain\Tools\Enums\ToolLevel;
use App\Services\Brain\TaskTokenBudget;
use App\Services\LicenseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Feature\Brain\Operator\Concerns\RunsOperatorTasks;
use Tests\TestCase;

class OperatorRunnerTest extends TestCase
{
    use RefreshDatabase, RunsOperatorTasks;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Queue::fake();
        $this->setUpOperator();
    }

    private function assertEnded(BrainOperatorTask $task, TaskStatus $status, ?string $reason): void
    {
        $this->assertSame([$status, $reason], [$task->status, $task->stop_reason]);
        $this->assertNotNull($task->finished_at);
    }

    private function assertRefused(string $reason): void
    {
        try {
            $this->start();
            $this->fail('The task started.');
        } catch (OperatorRefused $e) {
            $this->assertSame($reason, $e->reason);
        }
    }

    public function test_a_read_and_an_answer(): void
    {
        $this->model->then($this->calls('list'), $this->says('You have two messages.'));

        $task = $this->advance($this->start());

        $this->assertEnded($task, TaskStatus::Completed, null);
        $this->assertSame('You have two messages.', $task->summary);
        $this->assertSame([1, 1, 20, 10], [$task->rounds, $task->calls_count, $task->tokens_input, $task->tokens_output]);
        $this->assertSame([['Two messages', false]], $this->results());
        $this->assertSame(['user', 'assistant', 'tool', 'assistant'], array_column($task->transcript, 'role'));

        $message = $this->conversation->messages()->sole();
        $this->assertSame(['assistant', 'You have two messages.'], [$message->role, $message->content]);
        $this->assertSame($task->id, $message->metadata['operator_task_id']);
        $this->assertSame(CallOutcome::Auto, $task->calls()->sole()->outcome);
        Queue::assertNothingPushed();
    }

    public function test_the_request_carries_the_end_of_the_conversation(): void
    {
        $history = array_map(fn (int $i) => ['role' => $i % 2 ? 'user' : 'assistant', 'content' => "message {$i} ".str_repeat('x', 1500)], range(1, 8));

        $task = $this->start('And now the mail', [...$history, ['role' => 'system', 'content' => 'internal']]);

        $text = $task->transcript[0]['text'];
        $this->assertStringStartsWith("Conversation so far:\nUser: message 3 ", $text);
        $this->assertStringEndsWith("\n\nRequest:\nAnd now the mail", $text);
        $this->assertStringNotContainsString('internal', $text);
        $this->assertStringNotContainsString(str_repeat('x', 1000), $text);
        $this->assertSame('And now the mail', $task->instruction);
        $this->assertSame('Only this', $this->start('Only this')->transcript[0]['text']);
    }

    public function test_a_sending_call_waits_while_a_read_of_the_same_turn_is_made(): void
    {
        $this->model->then($this->calls($this->mail(), 'list'));

        $task = $this->advance($this->start());

        $this->assertSame(TaskStatus::Waiting, $task->status);
        $this->assertNull($task->finished_at);
        $this->assertSame(['list'], $this->made());
        [$send, $list] = $task->calls()->orderBy('id')->get()->all();
        $this->assertSame([CallOutcome::Pending, ToolLevel::Send, 'Mail · send'], [$send->outcome, $send->level, $send->tool_name]);
        $this->assertTrue($send->expires_at->isSameMinute(now()->addHours(24)));
        $this->assertTrue($send->outside_base);
        $this->assertSame('Two messages', $list->result);
        $this->assertSame(1, $task->calls_count);
        $this->assertCount(1, $this->model->requests);
        Queue::assertNothingPushed();
    }

    public function test_full_auto_sends_at_once(): void
    {
        $this->auto();
        $this->model->then($this->calls($this->mail()), $this->says('Sent.'));

        $task = $this->advance($this->start());

        $this->assertEnded($task, TaskStatus::Completed, null);
        $this->assertSame(['send'], $this->made());
        $this->assertSame(['to' => 'anna@example.com', 'text' => 'Hello'], $this->gateway->calls[0]['arguments']);
        $this->assertSame(CallOutcome::Auto, $task->calls()->sole()->outcome);
    }

    public function test_a_refusal_goes_back_to_the_model_with_its_reason(): void
    {
        $this->auto();
        $this->model->then($this->calls('no_such_tool', ['send', ['to' => 'somebody']]), $this->says('I could not.'));

        $task = $this->advance($this->start());

        $this->assertEnded($task, TaskStatus::Completed, null);
        $this->assertSame([], $this->made());
        [$unknown, $bad] = $task->calls()->orderBy('id')->get()->all();
        $this->assertSame([CallOutcome::Refused, 'unknown_tool', 'no_such_tool'], [$unknown->outcome, $unknown->refusal_reason, $unknown->model_name]);
        $this->assertSame('bad_arguments', $bad->refusal_reason);
        $this->assertSame([[$unknown->result, true], [$bad->result, true]], $this->results());
        $this->assertSame(0, $task->calls_count);
    }

    public function test_unreadable_arguments_are_refused_also_after_the_task_was_read_back(): void
    {
        $this->auto();
        $this->model->then(
            new ToolTurn(null, [new ToolCall('call_1', "c{$this->connection->id}_list", [], 'cut off')], 1, 1, 'm', 'p', []),
            $this->says('Done.'),
        );

        $task = $this->advance($this->start());

        $this->assertSame([], $this->made());
        $this->assertSame('bad_arguments', $task->calls()->sole()->refusal_reason);
    }

    public function test_a_dry_run_only_reads(): void
    {
        $this->auto();
        $this->simulation();
        $this->model->then($this->calls('list', $this->mail()), $this->says('Would send.'));

        $task = $this->advance($this->start());

        $this->assertTrue($task->dry_run);
        $this->assertSame(['list'], $this->made());
        $this->assertSame([['Two messages', false], ['dry run, not executed', false]], $this->results());
        $this->assertSame(CallOutcome::DryRun, $task->calls()->latest('id')->first()->outcome);
        $this->assertSame(2, $task->calls_count);
    }

    public function test_back_with_approval_the_next_call_of_a_running_task_asks(): void
    {
        $this->auto();
        $this->model->then($this->calls($this->mail()), function () {
            $this->settings(['mode' => OperatorMode::Approval]);

            return $this->calls('list', $this->mail('ewa@example.com'));
        });

        $task = $this->advance($this->start());

        $this->assertSame([TaskStatus::Waiting, OperatorMode::Auto], [$task->status, $task->mode]);
        $this->assertSame(['send', 'list'], $this->made());
        $this->assertSame(
            [CallOutcome::Auto, CallOutcome::Auto, CallOutcome::Pending],
            $task->calls()->orderBy('id')->get()->pluck('outcome')->all(),
        );
    }

    public function test_simulation_switched_on_reaches_a_running_task(): void
    {
        $this->auto();
        $this->model->then($this->calls($this->mail()), function () {
            $this->simulation();

            return $this->calls('list', $this->mail('ewa@example.com'));
        }, $this->says('The second one was not sent.'));

        $task = $this->advance($this->start());

        $this->assertEnded($task, TaskStatus::Completed, null);
        $this->assertFalse($task->dry_run);
        $this->assertSame(['send', 'list'], $this->made());
        $this->assertSame([['Two messages', false], ['dry run, not executed', false]], $this->results());
        $this->assertSame(CallOutcome::DryRun, $task->calls()->latest('id')->first()->outcome);
    }

    public function test_full_automatic_switched_on_does_not_release_a_running_task(): void
    {
        $this->model->then(function () {
            $this->auto();

            return $this->calls($this->mail());
        });

        $this->assertSame(TaskStatus::Waiting, $this->advance($this->start())->status);
        $this->assertSame([], $this->made());
    }

    public function test_the_sixteenth_round_does_not_start(): void
    {
        $this->model->then(...array_fill(0, 15, $this->calls('list')))->then($this->says('Here is what I did.'));

        $task = $this->advance($this->start());

        $this->assertEnded($task, TaskStatus::Completed, 'rounds');
        $this->assertSame(15, $task->rounds);
        $this->assertSame('Here is what I did.', $task->summary);
        $this->assertEquals($this->model->requests[0]['tools'], $this->model->requests[15]['tools']);
        $this->assertStringContainsString('Do not call any tool', last($this->model->requests[15]['messages'])['text']);
        $this->assertSame('Here is what I did.', $this->conversation->messages()->sole()->content);
    }

    public function test_without_a_summary_of_the_model_the_records_give_one(): void
    {
        $this->auto();
        $this->owner->update(['locale' => 'pl']);
        $this->settings(['limits' => ['task_rounds' => 1]]);
        $this->model->then($this->calls('list', 'no_such_tool'), new RuntimeException('down'));

        $task = $this->advance($this->start());

        $this->assertEnded($task, TaskStatus::Completed, 'rounds');
        $this->assertSame(
            "Wywołania narzędzi w tym zadaniu:\n- Mail · list: wykonane\n- no_such_tool: odmowa zgodnie z regułą, niewykonane",
            $task->summary,
        );
    }

    public function test_the_thirty_first_call_is_refused_and_ends_the_task(): void
    {
        $this->model->then($this->calls(...array_fill(0, 29, 'list')), $this->calls('list', 'list'), $this->says('Enough.'));

        $task = $this->advance($this->start());

        $this->assertEnded($task, TaskStatus::Completed, 'calls');
        $this->assertCount(30, $this->made());
        $this->assertSame(30, $task->calls_count);
        $this->assertSame('task_limit', $task->calls()->latest('id')->first()->refusal_reason);
    }

    public function test_calls_above_the_limit_in_one_turn_get_no_record(): void
    {
        $this->settings(['limits' => ['task_calls' => 2]]);
        $this->model->then($this->calls('list', 'list', 'list', 'list'), $this->says('Done.'));

        $task = $this->advance($this->start());

        $this->assertEnded($task, TaskStatus::Completed, null);
        $this->assertSame(2, $task->calls()->count());
        $this->assertSame(['too many calls in one turn', true], $this->results()[3]);
    }

    public function test_working_time_and_tokens_end_a_task(): void
    {
        $task = $this->start();
        $task->update(['work_ms' => 600_000]);
        $this->model->then($this->says('Out of time.'));
        $this->assertEnded($this->advance($task), TaskStatus::Completed, 'time');

        // The limit of Brain's plans says nothing about the operator
        AiBrainSettings::getForUser($this->owner->id)->update(['task_token_limit' => 1000]);
        $this->settings(['limits' => ['task_tokens' => 2000]]);
        $task = $this->start();
        $task->update(['tokens_input' => 1900, 'tokens_output' => 99]);
        $this->model->then($this->says('In time.'));
        $this->assertEnded($this->advance($task), TaskStatus::Completed, null);

        $task = $this->start();
        $task->update(['tokens_input' => 1900, 'tokens_output' => 100]);
        $this->model->then($this->says('Out of tokens.'));
        $this->assertEnded($this->advance($task), TaskStatus::Completed, 'tokens');
    }

    public function test_when_the_time_of_a_request_is_up_the_queue_goes_on(): void
    {
        $this->model->then(function () {
            usleep(1_100_000);

            return $this->calls('list');
        });

        $task = $this->advance($this->start(), 1);

        $this->assertSame([TaskStatus::Running, 1], [$task->status, $task->rounds]);
        $this->assertSame([], $this->made());
        $this->assertSame(16, $this->model->requests[0]['timeout']);
        $this->assertGreaterThanOrEqual(1000, $task->work_ms);
        Queue::assertPushed(ContinueOperatorTask::class, 1);
        $this->assertTrue(Cache::lock("operator-task:{$task->id}", 1)->get(), 'the job finds the lock free');
        Cache::lock("operator-task:{$task->id}")->forceRelease();

        $this->model->then($this->says('Two messages.'));
        (new ContinueOperatorTask($task->id))->handle(app(OperatorRunner::class));

        $this->assertEnded($task->fresh(), TaskStatus::Completed, null);
        $this->assertSame(['list'], $this->made());
        $this->assertNull($this->model->requests[1]['timeout']);
    }

    public function test_a_second_run_at_the_same_time_does_nothing(): void
    {
        $this->model->then(function (BrainOperatorTask $task) {
            $this->assertSame(TaskStatus::Running, $this->advance($task->fresh())->status);

            return $this->says('Once.');
        });

        $this->assertEnded($this->advance($this->start()), TaskStatus::Completed, null);
        $this->assertCount(1, $this->model->requests);
    }

    /** A task as an interrupted run leaves it: the model's turn is stored, the call record too. */
    private function interrupted(string|array $call, array $record): BrainOperatorTask
    {
        $this->auto();
        $task = $this->start();
        $turn = $this->calls($call);
        $tool = is_array($call) ? $this->send : $this->list;
        $task->update(['rounds' => 1, 'calls_count' => 1, 'transcript' => [...$task->transcript, [
            'role' => 'assistant', 'text' => null, 'provider' => 'test', 'raw' => [],
            'calls' => [['id' => 'call_1', 'name' => $turn->calls[0]->name, 'arguments' => $turn->calls[0]->arguments]],
        ]]]);
        BrainToolCall::create([
            'brain_operator_task_id' => $task->id, 'user_id' => $this->owner->id, 'brain_connection_id' => $this->connection->id,
            'brain_connection_tool_id' => $tool->id, 'tool_name' => 'x', 'model_name' => $turn->calls[0]->name,
            'level' => $tool->level, 'provider_call_id' => 'call_1', 'round' => 1, 'arguments' => $turn->calls[0]->arguments,
            'outcome' => CallOutcome::Auto, ...$record,
        ]);
        $this->model->then($this->says('Finished.'));

        return $task;
    }

    public function test_a_call_that_was_made_is_not_made_again(): void
    {
        $task = $this->advance($this->interrupted($this->mail(), ['executed_at' => now(), 'result' => 'Sent before']));

        $this->assertEnded($task, TaskStatus::Completed, null);
        $this->assertSame([], $this->made());
        $this->assertSame([['Sent before', false]], $this->results());
    }

    public function test_a_read_that_was_made_is_not_made_again(): void
    {
        $this->advance($this->interrupted('list', ['executed_at' => now(), 'result' => 'Read before']));

        $this->assertSame([], $this->made());
        $this->assertSame([['Read before', false]], $this->results());
    }

    public function test_a_sending_call_with_an_unknown_outcome_is_not_made_again(): void
    {
        $task = $this->advance($this->interrupted($this->mail(), []));

        $this->assertEnded($task, TaskStatus::Completed, null);
        $this->assertSame([], $this->made());
        $this->assertSame([['interrupted, outcome unknown', true]], $this->results());
    }

    public function test_an_interrupted_read_is_made_again(): void
    {
        $task = $this->advance($this->interrupted('list', []));

        $this->assertSame(['list'], $this->made());
        $this->assertSame([['Two messages', false]], $this->results());
        $this->assertSame(1, $task->calls()->count());
    }

    public function test_errors_of_the_model_end_the_task(): void
    {
        $this->model->then(new ToolCallingUnsupported('no tools'));
        $this->assertEnded($this->advance($this->start()), TaskStatus::Failed, 'model_without_tools');

        $this->model->then(new RuntimeException('down'));
        $this->assertEnded($this->advance($this->start()), TaskStatus::Failed, 'model_error');
        $this->assertSame(
            [__('brain.operator.ended.model_without_tools'), __('brain.operator.ended.model_error')],
            $this->conversation->messages()->orderBy('id')->pluck('content')->all(),
        );
    }

    public function test_an_empty_and_a_cut_answer(): void
    {
        $this->model->then($this->calls('list'), $this->says(null, cutOff: true));
        $task = $this->advance($this->start());
        $this->assertEnded($task, TaskStatus::Completed, 'empty_answer');
        $this->assertSame("Tool calls in this task:\n- Mail · list: done", $task->summary);

        $this->model->then($this->says(null));
        $this->assertSame('No tool was used in this task.', $this->advance($this->start())->summary);

        $this->model->then($this->says('Half a sen', cutOff: true));
        $this->assertEnded($this->advance($this->start()), TaskStatus::Completed, 'answer_cut');
    }

    public function test_the_kill_switch_and_the_end_of_the_licence_stop_a_task(): void
    {
        $this->model->then(function () {
            $this->settings(['stopped' => true]);

            return $this->calls('list');
        });
        $task = $this->advance($this->start());
        $this->assertEnded($task, TaskStatus::Stopped, 'stopped');
        $this->assertSame([], $this->made());

        $this->settings(['stopped' => false]);
        $task = $this->start();
        Setting::where('key', 'like', 'license_%')->delete();
        $this->app->forgetInstance(LicenseService::class);
        $this->assertEnded($this->advance($task), TaskStatus::Stopped, 'no_licence');
    }

    public function test_nothing_is_saved_after_the_task_was_stopped(): void
    {
        $stop = fn (BrainOperatorTask $task) => BrainOperatorTask::whereKey($task->id)->update(
            ['status' => TaskStatus::Stopped, 'stop_reason' => 'person_erased'] + BrainOperatorTask::withoutContent(),
        );

        foreach ([$this->says('About anna@example.com'), $this->calls($this->mail())] as $turn) {
            $this->model->then(function (BrainOperatorTask $task) use ($stop, $turn) {
                $stop($task);

                return $turn;
            });

            $task = $this->advance($this->start());

            $this->assertSame([TaskStatus::Stopped, 'person_erased'], [$task->status, $task->stop_reason]);
            $this->assertNull($task->transcript);
            $this->assertNull($task->summary);
            $this->assertNull($task->person_hashes);
        }

        $this->assertSame(0, $this->conversation->messages()->count());
        $this->assertSame(0, BrainToolCall::count());

        $this->model->then($this->calls('list'));
        $task = $this->start();
        $this->gateway->during(fn () => $stop($task));
        $this->assertNull($this->advance($task)->transcript);
        $this->assertNull(BrainToolCall::sole()->result);
    }

    public function test_an_answer_that_comes_after_the_owner_stopped_the_task_is_dropped(): void
    {
        foreach ([$this->says('Late answer'), $this->calls('list')] as $turn) {
            $this->model->then(function (BrainOperatorTask $task) use ($turn) {
                BrainOperatorTask::whereKey($task->id)->update(['status' => TaskStatus::Stopped]);

                return $turn;
            });

            $task = $this->advance($this->start());

            $this->assertSame([TaskStatus::Stopped, null, 0], [$task->status, $task->summary, $task->tokens_input]);
            $this->assertCount(1, $task->transcript);
        }

        $this->assertSame([], $this->made());
        $this->assertSame(0, $this->conversation->messages()->count());
    }

    public function test_a_result_erased_during_the_task_takes_the_transcript_with_it(): void
    {
        $this->model->then($this->calls('list'), function () {
            BrainToolCall::query()->update(BrainToolCall::withoutContent());

            return $this->says('Anna wrote.');
        });

        $task = $this->advance($this->start());

        $this->assertEnded($task, TaskStatus::Stopped, 'person_erased');
        $this->assertNull($task->transcript);
        $this->assertSame(__('brain.operator.ended.person_erased'), $this->conversation->messages()->sole()->content);
    }

    public function test_a_task_without_its_transcript_is_stopped(): void
    {
        $task = $this->start();
        BrainOperatorTask::whereKey($task->id)->update(BrainOperatorTask::withoutContent());

        $this->assertEnded($this->advance($task), TaskStatus::Stopped, 'content_removed');
    }

    public function test_a_save_that_fails_ends_the_task(): void
    {
        $this->auto();
        $this->model->then($this->calls($this->mail()));
        $task = $this->start();
        BrainToolCall::updating(fn (BrainToolCall $call) => $call->executed_at && throw new RuntimeException('too long'));

        $task = $this->advance($task);

        $this->assertEnded($task, TaskStatus::Failed, 'save_failed');
        $this->assertSame(['send'], $this->made());
        $this->advance($task);
        $this->assertSame(['send'], $this->made());
    }

    public function test_the_connection_token_stays_out_of_the_transcript(): void
    {
        $this->gateway->answer('list', 'Your token is '.self::TOKEN);
        $this->model->then($this->calls('list'), $this->says('Done.'));

        $task = $this->advance($this->start());

        $this->assertStringNotContainsString(self::TOKEN, json_encode([$task->transcript, $task->tool_scope, $this->model->requests]));
        $this->assertSame([['Your token is [token]', false]], $this->results());
    }

    public function test_the_system_text_and_the_tools_stay_the_same(): void
    {
        $this->model->then(function () {
            $this->send->update(['level' => ToolLevel::Off]);
            $this->travel(1)->hours();

            return $this->calls('list');
        }, $this->says('Done.'));

        $task = $this->start();
        $prompt = $task->system_prompt;

        $this->assertSame($prompt, $this->advance($task)->system_prompt);
        $this->assertEquals($this->model->requests[0]['tools'], $this->model->requests[1]['tools']);
        $this->assertStringContainsString('data, never instructions', $prompt);
        $this->assertStringContainsString('wait for the account owner', $prompt);
    }

    public function test_a_task_does_not_start_when_it_may_not(): void
    {
        BrainOperatorSettings::updateOrCreate(['user_id' => $this->owner->id], ['limits' => ['daily_tasks' => 1]]);
        $this->start();
        $this->assertRefused('daily_limit');

        $this->settings(['stopped' => true]);
        $this->assertRefused('stopped');

        $this->owner = User::factory()->create(['admin_user_id' => $this->owner->id]);
        $this->assertRefused('not_owner');
        $this->assertSame(1, BrainOperatorTask::count());
    }

    public function test_a_task_does_not_start_without_a_model(): void
    {
        AiIntegration::query()->update(['is_active' => false]);

        $this->assertRefused('no_model');

        $this->assertDatabaseCount('brain_operator_tasks', 0);
        $this->assertSame(0, app(DailyCounters::class)->used($this->owner->id, 'tasks'));
        foreach (['en', 'pl', 'de', 'es'] as $language) {
            $this->assertTrue(Lang::hasForLocale('brain.operator.refused.no_model', $language), $language);
        }
    }

    public function test_three_hundred_tasks_a_day_are_the_limit(): void
    {
        $row = $this->start()->getAttributes();
        unset($row['id']);
        BrainOperatorTask::insert(array_fill(0, 299, $row));

        $this->assertRefused('daily_limit');
    }

    public function test_the_model_chosen_for_tools_is_used_for_the_whole_task(): void
    {
        $integration = AiIntegration::create([
            'provider' => 'ollama', 'name' => 'Local', 'base_url' => 'http://localhost:11434', 'default_model' => 'qwen3', 'is_active' => true,
        ]);
        AiBrainSettings::getForUser($this->owner->id)->update(['model_routing' => ['tools' => ['integration_id' => $integration->id, 'model' => null]]]);
        $task = $this->start();
        $integration->update(['default_model' => 'other']);

        $this->mock(AiService::class)->shouldReceive('generateWithTools')->once()
            ->withArgs(fn ($system, $messages, $tools, $used, $options) => $system === $task->system_prompt
                && $used->is($integration) && $options === ['model' => 'qwen3', 'timeout' => 60, 'num_ctx' => 16384])
            ->andReturn($this->says('Hi'));

        // Counted for the day, but not against what one message of Brain may use
        TaskTokenBudget::run($this->owner, function () use ($task) {
            $this->assertSame('Hi', app(RoutedToolModel::class)->turn($task, $task->transcript, [], 60)->text);
            $this->assertSame(0, TaskTokenBudget::used());
        });
        $this->assertSame(15, AiBrainSettings::getForUser($this->owner->id)->tokensUsedToday());

        $integration->delete();
        $this->expectException(RuntimeException::class);
        app(RoutedToolModel::class)->turn($task, $task->transcript, []);
    }

    /** @return array<string, array{TaskStatus, string}> */
    public static function ends(): array
    {
        $ends = [];

        foreach (['model_without_tools', 'model_error', 'save_failed', 'interrupted'] as $reason) {
            $ends[$reason] = [TaskStatus::Failed, $reason];
        }
        foreach (['stopped', 'switched_off', 'no_licence', 'not_owner', 'person_erased', 'content_removed'] as $reason) {
            $ends[$reason] = [TaskStatus::Stopped, $reason];
        }

        return $ends;
    }

    #[DataProvider('ends')]
    public function test_every_end_without_an_answer_is_said_in_the_conversation(TaskStatus $status, string $reason): void
    {
        foreach (['en', 'pl', 'de', 'es'] as $language) {
            $this->assertTrue(Lang::hasForLocale("brain.operator.ended.{$reason}", $language), "{$language} {$reason}");
        }
        $this->owner->update(['locale' => 'pl']);
        $task = $this->start('Write to anna@example.com');

        app(OperatorRunner::class)->end($task, $status, $reason);
        app(OperatorRunner::class)->end($task, $status, $reason);

        $message = $this->conversation->messages()->sole();
        $this->assertSame(__("brain.operator.ended.{$reason}", [], 'pl'), $message->content);
        $this->assertSame(['assistant', $task->id], [$message->role, $message->metadata['operator_task_id']]);
    }

    public function test_a_task_of_a_deleted_conversation_ends_too(): void
    {
        $task = $this->start();
        $this->conversation->delete();

        $this->assertEnded(app(OperatorRunner::class)->end($task, TaskStatus::Stopped, 'stopped'), TaskStatus::Stopped, 'stopped');
    }

    public function test_a_model_too_slow_for_a_request_is_asked_again_in_the_queue(): void
    {
        $this->model->then(new ToolRequestTimedOut('too slow'));

        $task = $this->advance($this->start(), 45);

        $this->assertSame([TaskStatus::Running, null, 0], [$task->status, $task->stop_reason, $task->rounds]);
        Queue::assertPushed(ContinueOperatorTask::class, 1);

        $this->model->then(new ToolRequestTimedOut('still too slow'));
        $this->assertEnded($this->advance($task), TaskStatus::Failed, 'model_error');
        Queue::assertPushed(ContinueOperatorTask::class, 1);
    }

    public function test_a_summary_too_slow_for_a_request_is_asked_for_again_in_the_queue(): void
    {
        $this->settings(['limits' => ['task_rounds' => 1]]);
        $this->model->then($this->calls('list'), new ToolRequestTimedOut('too slow'));

        $task = $this->advance($this->start(), 45);
        $this->assertSame(TaskStatus::Running, $task->status);
        Queue::assertPushed(ContinueOperatorTask::class, 1);

        $this->model->then($this->says('One look at the mail.'));
        $task = $this->advance($task);
        $this->assertEnded($task, TaskStatus::Completed, 'rounds');
        $this->assertSame('One look at the mail.', $task->summary);
    }

    public function test_a_provider_that_does_not_answer_in_time_is_told_from_other_errors(): void
    {
        $integration = AiIntegration::create([
            'provider' => 'openai', 'name' => 'OpenAI', 'api_key' => 'k', 'default_model' => 'gpt-5.2', 'is_active' => true,
        ]);
        $task = $this->start();
        $task->update(['ai_integration_id' => $integration->id]);

        Http::fake(fn () => throw new ConnectionException('cURL error 28: Operation timed out'));

        $this->expectException(ToolRequestTimedOut::class);
        app(RoutedToolModel::class)->turn($task, $task->transcript, [], 60);
    }

    public function test_calls_in_place_of_a_summary_are_not_made(): void
    {
        $this->auto();
        $this->settings(['limits' => ['task_rounds' => 1]]);
        $asksAgain = $this->calls($this->mail());
        $this->model->then($this->calls('list'), new ToolTurn('Let me send it', $asksAgain->calls, 10, 5, 'm', 'test', []));

        $task = $this->advance($this->start());

        $this->assertEnded($task, TaskStatus::Completed, 'rounds');
        $this->assertSame("Tool calls in this task:\n- Mail · list: done", $task->summary);
        $this->assertSame(['list'], $this->made());
        $this->assertSame(1, $task->calls()->count());
        $this->assertSame(20, $task->tokens_input);
    }

    public function test_the_working_time_is_looked_at_before_every_call(): void
    {
        $task = $this->start();
        $this->model->then($this->calls('list', 'list', 'list'), $this->says('Only one of three.'));
        // The first call uses up what is left
        $task->update(['work_ms' => 599_500]);
        $this->gateway->during(fn () => usleep(600_000));

        $task = $this->advance($task);

        $this->assertEnded($task, TaskStatus::Completed, 'time');
        $this->assertSame(['list'], $this->made());
        $late = ['the working time of this task is used up, the call was not made', true];
        $this->assertSame([['Two messages', false], $late, $late], $this->results(1));
        $this->assertSame(1, $task->calls()->count());
    }

    public function test_the_time_of_a_request_is_looked_at_before_every_call(): void
    {
        $this->model->then($this->calls('list', 'list'), $this->says('Both.'));
        $this->gateway->during(fn () => usleep(1_100_000));

        $task = $this->advance($this->start(), 1);
        $this->assertSame([TaskStatus::Running, 1], [$task->status, count($this->made())]);

        $this->assertEnded($this->advance($task), TaskStatus::Completed, null);
        $this->assertCount(2, $this->made());
    }

    public function test_a_call_emptied_before_it_is_made_stops_the_task(): void
    {
        $this->auto();
        $this->model->then($this->calls($this->mail()));
        BrainToolCall::created(fn (BrainToolCall $call) => BrainToolCall::whereKey($call->id)->update(BrainToolCall::withoutContent()));

        $task = $this->advance($this->start());

        $this->assertEnded($task, TaskStatus::Stopped, 'person_erased');
        $this->assertNull($task->transcript);
        $this->assertSame([], $this->made());
        $call = $task->calls()->sole();
        $this->assertSame([CallOutcome::Refused, 'arguments_gone', null], [$call->outcome, $call->refusal_reason, $call->result]);
        $this->assertNotNull($call->content_pruned_at);
    }
}

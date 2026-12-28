<?php

namespace Tests\Feature\Brain\Operator\Concerns;

use App\Models\AiBrainSettings;
use App\Models\AiConversation;
use App\Models\AiIntegration;
use App\Models\BrainConnection;
use App\Models\BrainConnectionTool;
use App\Models\BrainOperatorSettings;
use App\Models\BrainOperatorTask;
use App\Models\User;
use App\Services\AI\Tools\ToolCall;
use App\Services\AI\Tools\ToolTurn;
use App\Services\Brain\Operator\Contracts\ToolModel;
use App\Services\Brain\Operator\Enums\OperatorMode;
use App\Services\Brain\Operator\OperatorRunner;
use App\Services\Brain\Tools\Enums\ConnectionStatus;
use App\Services\Brain\Tools\Enums\ToolLevel;
use Tests\Feature\Brain\Tools\Concerns\FakeMcpGateway;
use Tests\Feature\Brain\Tools\Concerns\FakesToolServer;
use Tests\Feature\Concerns\ActivatesGold;

/** An owner with a mail server of two tools, `list` (reads) and `send`, and a scripted model. */
trait RunsOperatorTasks
{
    use ActivatesGold, FakesToolServer;

    protected const TOKEN = 'secret-connection-token';

    protected User $owner;

    protected FakeMcpGateway $gateway;

    protected ScriptedToolModel $model;

    protected BrainConnection $connection;

    protected BrainConnectionTool $list;

    protected BrainConnectionTool $send;

    protected AiConversation $conversation;

    protected function setUpOperator(): void
    {
        config(['netsendo.brain_tools.enabled' => true]);
        $this->activateGold();

        $this->gateway = $this->fakeGateway()->withTools([['name' => 'list'], ['name' => 'send']])
            ->answer('list', 'Two messages')->answer('send', 'Sent');
        $this->model = $this->app->instance(ToolModel::class, new ScriptedToolModel);

        // A task starts only when there is a model for it; what it answers comes from the script
        AiIntegration::create([
            'provider' => 'anthropic', 'name' => 'Anthropic', 'api_key' => 'a-test', 'default_model' => 'claude-sonnet-4-5', 'is_active' => true,
        ]);

        $this->owner = User::factory()->create(['locale' => 'en']);
        $this->conversation = AiConversation::create(['user_id' => $this->owner->id, 'channel' => 'web', 'status' => 'active']);
        $this->connection = BrainConnection::create([
            'user_id' => $this->owner->id, 'name' => 'Mail', 'url' => 'https://tools.example.com/mcp',
            'auth' => 'token', 'status' => ConnectionStatus::Connected, 'access_token' => self::TOKEN,
        ]);
        $this->list = $this->connection->tools()->create([
            'name' => 'list', 'definition_hash' => str_repeat('a', 64), 'level' => ToolLevel::Read,
        ]);
        $this->send = $this->connection->tools()->create([
            'name' => 'send', 'definition_hash' => str_repeat('b', 64), 'level' => ToolLevel::Send,
            'send_profile' => [
                'recipients' => ['to'], 'subject' => null, 'text' => 'text', 'html' => null, 'reply_to' => null,
                'no_email_recipient' => false,
            ],
        ]);
    }

    protected function settings(array $settings): void
    {
        BrainOperatorSettings::updateOrCreate(['user_id' => $this->owner->id], $settings);
    }

    protected function auto(): void
    {
        $this->settings(['mode' => OperatorMode::Auto]);
    }

    protected function simulation(bool $on = true): void
    {
        AiBrainSettings::getForUser($this->owner->id)->update(['preferences' => ['dry_run_mode' => $on]]);
    }

    protected function start(string $instruction = 'Check the mailbox', array $history = []): BrainOperatorTask
    {
        return app(OperatorRunner::class)->start($this->owner, $this->conversation, $instruction, $history);
    }

    protected function advance(BrainOperatorTask $task, ?int $seconds = null): BrainOperatorTask
    {
        return app(OperatorRunner::class)->advance($task, $seconds);
    }

    /** Ids repeat from turn to turn, as those made up for providers without ids do. */
    protected function calls(string|array ...$tools): ToolTurn
    {
        $calls = [];

        foreach ($tools as $i => $tool) {
            [$name, $arguments] = is_array($tool) ? $tool : [$tool, []];
            $calls[] = new ToolCall('call_'.($i + 1), in_array($name, ['list', 'send'], true) ? "c{$this->connection->id}_{$name}" : $name, $arguments);
        }

        return $this->turn(null, $calls);
    }

    /** @return array{string, array<string, string>} for calls() */
    protected function mail(string $to = 'anna@example.com'): array
    {
        return ['send', ['to' => $to, 'text' => 'Hello']];
    }

    protected function says(?string $text, bool $cutOff = false): ToolTurn
    {
        return $this->turn($text, [], $cutOff);
    }

    /** @return list<string> tools the server was asked to run */
    protected function made(): array
    {
        return array_column(array_filter($this->gateway->calls, fn (array $call) => $call['method'] === 'callTool'), 'tool');
    }

    /**
     * @param  int  $after  messages that follow the results, such as the question for a summary
     * @return list<array{string, bool}> text and error flag of the results the model read last
     */
    protected function results(int $after = 0): array
    {
        $messages = $this->model->requests[array_key_last($this->model->requests)]['messages'];
        $messages = array_slice($messages, 0, count($messages) - $after);
        $results = [];

        foreach (array_reverse($messages) as $message) {
            if ($message['role'] !== 'tool') {
                break;
            }

            array_unshift($results, [$message['text'], $message['is_error']]);
        }

        return $results;
    }

    private function turn(?string $text, array $calls, bool $cutOff = false): ToolTurn
    {
        return new ToolTurn($text, $calls, 10, 5, 'test-model', 'test', ['json' => '{}'], $cutOff);
    }
}

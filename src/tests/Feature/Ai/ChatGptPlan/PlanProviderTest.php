<?php

namespace Tests\Feature\Ai\ChatGptPlan;

use App\Models\AiBrainSettings;
use App\Models\AiIntegration;
use App\Models\BrainOperatorTask;
use App\Services\AI\AiCostEstimator;
use App\Services\AI\AiService;
use App\Services\AI\ChatGptPlan\PlanLimitReached;
use App\Services\AI\ChatGptPlan\PlanRefused;
use App\Services\AI\Tools\ResponsesToolFormat;
use App\Services\AI\Tools\ToolRequestTimedOut;
use App\Services\AI\Tools\ToolSpec;
use App\Services\AI\Tools\ToolTurn;
use App\Services\Brain\Operator\Contracts\ToolModel;
use App\Services\Brain\Operator\Enums\TaskStatus;
use App\Services\Brain\Operator\RoutedToolModel;
use GuzzleHttp\Psr7\PumpStream;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Feature\Ai\ChatGptPlan\Concerns\FakesChatGptPlan;
use Tests\Feature\Brain\Operator\Concerns\RunsOperatorTasks;
use Tests\TestCase;

/** The ChatGPT plan behind AiService: text, text with usage, the live stream and turns with tools. */
class PlanProviderTest extends TestCase
{
    use FakesChatGptPlan;
    use RefreshDatabase;
    use RunsOperatorTasks;

    private const RESPONSES = 'https://chatgpt.com/backend-api/codex/responses';

    private const MODELS = 'https://chatgpt.com/backend-api/codex/models*';

    private const SYSTEM = 'You are the operator.';

    private const USER = ['role' => 'user', 'text' => 'Write to Anna'];

    private const USER_ITEM = ['type' => 'message', 'role' => 'user', 'content' => [['type' => 'input_text', 'text' => 'Write to Anna']]];

    private const REASONING = ['type' => 'reasoning', 'id' => 'rs_1', 'summary' => [], 'encrypted_content' => 'sealed'];

    private const CALL = [
        'type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'call_a', 'name' => 'send_mail',
        'arguments' => '{"to":"anna@example.com","meta":{}}', 'status' => 'completed',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
    }

    private function ai(): AiService
    {
        return app(AiService::class);
    }

    private function delta(string $text): array
    {
        return ['type' => 'response.output_text.delta', 'delta' => $text];
    }

    private function done(array $item): array
    {
        return ['type' => 'response.output_item.done', 'item' => $item];
    }

    private function message(string $text): array
    {
        return $this->done([
            'type' => 'message', 'id' => 'msg_1', 'status' => 'completed', 'role' => 'assistant',
            'content' => [['type' => 'output_text', 'text' => $text, 'annotations' => []]],
        ]);
    }

    private function completed(): array
    {
        return ['type' => 'response.completed', 'response' => ['model' => 'gpt-5.5', 'usage' => ['input_tokens' => 12, 'output_tokens' => 7]]];
    }

    private function incomplete(string $reason): array
    {
        return ['type' => 'response.incomplete', 'response' => [
            'incomplete_details' => ['reason' => $reason], 'usage' => ['input_tokens' => 3, 'output_tokens' => 2],
        ]];
    }

    /** Each list of events answers one request, in turn. */
    private function answers(array ...$streams): void
    {
        $sequence = Http::sequence();

        foreach ($streams as $events) {
            $sequence->push($this->sse(...$events));
        }

        Http::fake([self::RESPONSES => $sequence]);
    }

    private function hello(): void
    {
        $this->answers([$this->delta('Hel'), $this->delta('lo'), $this->message('Hello'), $this->completed()]);
    }

    private function sent(int $index = 0): Request
    {
        return Http::recorded()[$index][0];
    }

    /** The body as objects, because an empty object and an empty list are not the same there. */
    private function body(int $index = 0): \stdClass
    {
        return json_decode($this->sent($index)->body());
    }

    private function assertInput(array $items, int $index = 0): void
    {
        $this->assertSame(json_encode($items), json_encode($this->body($index)->input));
    }

    /** @return ToolSpec[] */
    private function specs(): array
    {
        return [
            new ToolSpec('send_mail', 'Sends an e-mail', [
                'type' => 'object', 'properties' => ['to' => ['type' => 'string'], 'meta' => []], 'required' => ['to'],
            ]),
            new ToolSpec('list_mail', 'Lists e-mails', []),
        ];
    }

    private function ask(AiIntegration $plan, array $messages = [self::USER], array $options = [], ?array $tools = null): ToolTurn
    {
        return $this->ai()->generateWithTools(self::SYSTEM, $messages, $tools ?? $this->specs(), $plan, $options);
    }

    /** The turn as the operator stores it and reads it back. */
    private function stored(ToolTurn $turn): array
    {
        return json_decode(json_encode([
            'role' => 'assistant', 'text' => $turn->text, 'calls' => array_map(fn ($call) => (array) $call, $turn->calls),
            'provider' => $turn->provider, 'raw' => $turn->raw,
        ]), true);
    }

    private function toolResult(string $id, string $text, bool $error = false): array
    {
        return ['role' => 'tool', 'call_id' => $id, 'name' => 'send_mail', 'text' => $text, 'is_error' => $error];
    }

    /**
     * @template T of \Throwable
     *
     * @param  class-string<T>  $class
     * @return T
     */
    private function thrown(string $class, \Closure $work): \Throwable
    {
        try {
            $work();
        } catch (\Throwable $e) {
            $this->assertSame($class, $e::class, $e->getMessage());

            return $e;
        }

        $this->fail("{$class} was not thrown.");
    }

    public function test_plain_text_sends_the_whole_prompt_as_one_message(): void
    {
        $this->hello();

        $text = $this->ai()->generateContent('Say hello', $this->plan(), ['max_tokens' => 100, 'temperature' => 0.7, 'top_p' => 1]);

        $this->assertSame('Hello', $text);
        Http::assertSentCount(1);
        $body = $this->sent()->data();
        $this->assertSame($this->sent()->header('session_id')[0], $body['prompt_cache_key']);
        unset($body['prompt_cache_key']);
        // The whole body, so nothing else is in it: no token limit, no sampling, no tools
        $this->assertEquals([
            'model' => 'gpt-5.5',
            'instructions' => config('netsendo.ai.chatgpt_plan.instructions'),
            'input' => [['type' => 'message', 'role' => 'user', 'content' => [['type' => 'input_text', 'text' => 'Say hello']]]],
            'store' => false,
            'stream' => true,
            'include' => ['reasoning.encrypted_content'],
            'reasoning' => ['effort' => 'low', 'summary' => 'auto'],
        ], $body);
        $this->assertFalse($body['store']);
        $this->assertTrue($body['stream']);
    }

    public function test_empty_settings_leave_out_the_effort_and_never_the_instructions(): void
    {
        config(['netsendo.ai.chatgpt_plan.reasoning_effort' => '', 'netsendo.ai.chatgpt_plan.instructions' => '']);
        $this->hello();

        $this->ai()->generateContent('Say hello', $this->plan());

        $this->assertSame(['summary' => 'auto'], $this->sent()->data()['reasoning']);
        $this->assertSame('You are a helpful assistant.', $this->sent()->data()['instructions']);
    }

    public function test_usage_is_recorded_under_the_marked_model_name(): void
    {
        $this->hello();

        $this->assertSame(
            ['text' => 'Hello', 'tokens_input' => 12, 'tokens_output' => 7, 'model' => 'gpt-5.5 (ChatGPT plan)'],
            $this->ai()->generateContentWithUsage('Say hello', $this->plan()),
        );
        $this->assertSame('gpt-5.5', $this->body()->model);
    }

    public function test_a_model_the_plan_does_not_know_is_replaced_by_the_default(): void
    {
        $events = [$this->message('Hello'), $this->completed()];
        $this->answers($events, $events, $events, $events, $events);
        $plan = $this->plan();
        $plan->models()->create(['model_id' => 'gpt-mine', 'display_name' => 'Mine', 'is_custom' => true]);
        $configured = config('netsendo.ai.chatgpt_plan.models.1.model_id');

        $this->assertSame('gpt-5.5 (ChatGPT plan)', $this->ai()->generateContentWithUsage('Hi', $plan, ['model' => 'claude-opus-4-8'])['model']);
        $this->assertSame('gpt-mine (ChatGPT plan)', $this->ai()->generateContentWithUsage('Hi', $plan, ['model' => 'gpt-mine'])['model']);
        $this->assertSame('gpt-5.5 (ChatGPT plan)', $this->ask($plan, options: ['model' => 'gpt-4o'])->model);
        $this->ai()->generateContent('Hi', $plan, ['model' => $configured]);
        $plan->forceFill(['default_model' => null])->save();
        $this->ai()->generateContent('Hi', $plan, ['model' => 'gpt-4o']);

        $this->assertSame(
            ['gpt-5.5', 'gpt-mine', 'gpt-5.5', $configured, config('netsendo.ai.chatgpt_plan.models.0.model_id')],
            array_map(fn (int $i) => $this->body($i)->model, range(0, 4)),
        );
    }

    public function test_the_accounts_models_replace_the_configured_ones(): void
    {
        $configured = config('netsendo.ai.chatgpt_plan.models');
        $plan = $this->plan();
        $plan->models()->create(['model_id' => 'gpt-mine', 'display_name' => 'Mine', 'is_custom' => true]);
        $offered = fn () => array_column($plan->fresh()->availableModels(), 'model_id');

        $this->assertSame([...array_column($configured, 'model_id'), 'gpt-mine'], $offered());

        $plan->models()->create(['model_id' => 'gpt-9', 'display_name' => 'GPT-9', 'is_custom' => false]);
        $this->assertEqualsCanonicalizing(['gpt-9', 'gpt-mine'], $offered());

        // A configured model the account does not offer is not asked for
        $this->hello();
        $this->ai()->generateContent('Hi', $plan->fresh(), ['model' => $configured[1]['model_id']]);
        $this->assertSame('gpt-5.5', $this->body()->model);
    }

    public function test_the_stream_gives_the_deltas_as_they_come(): void
    {
        $this->hello();

        $stream = $this->ai()->getProvider($this->plan())->generateTextStream('Say hello', null, ['max_tokens' => 8000, 'temperature' => 0.7]);

        $this->assertSame(['Hel', 'lo'], iterator_to_array($stream, false));
        $this->assertEqualsCanonicalizing(
            ['model', 'instructions', 'input', 'store', 'stream', 'include', 'reasoning', 'prompt_cache_key'],
            array_keys($this->sent()->data()),
        );
    }

    public function test_text_without_a_good_end_is_never_an_answer(): void
    {
        $plan = $this->plan();
        $ends = [
            [],
            [$this->incomplete('max_output_tokens')],
            [$this->incomplete('content_filter')],
            [['type' => 'response.failed', 'response' => ['error' => ['code' => 'server_is_overloaded']]]],
        ];

        foreach ($ends as $i => $end) {
            $events = [$this->delta('Hel'), $this->message('Hel'), ...$end];
            Http::swap(new Factory);
            Http::preventStrayRequests();
            $this->answers($events, $events, $events);
            $reason = $i === 3 ? 'temporary' : 'incomplete';

            $this->assertSame($reason, $this->thrown(PlanRefused::class, fn () => $this->ai()->generateContent('Hi', $plan))->reason);
            $this->assertSame($reason, $this->thrown(PlanRefused::class, fn () => $this->ai()->generateContentWithUsage('Hi', $plan))->reason);

            $seen = [];
            $this->assertSame($reason, $this->thrown(PlanRefused::class, function () use ($plan, &$seen) {
                foreach ($this->ai()->getProvider($plan)->generateTextStream('Hi') as $piece) {
                    $seen[] = $piece;
                }
            })->reason);
            $this->assertSame(['Hel'], $seen);
        }
    }

    public function test_a_turn_offers_the_tools_and_reads_the_calls(): void
    {
        $this->answers([$this->delta('I will'), $this->message('I will write.'), $this->done(self::CALL), $this->completed()]);
        $plan = $this->plan();

        $this->assertTrue($this->ai()->supportsTools($plan));
        $turn = $this->ask($plan, options: ['max_tokens' => 100, 'temperature' => 0.1]);

        $body = $this->body();
        $this->assertSame(self::SYSTEM, $body->instructions);
        $this->assertSame(['auto', true], [$body->tool_choice, $body->parallel_tool_calls]);
        $this->assertSame(json_encode([
            ['type' => 'function', 'name' => 'send_mail', 'description' => 'Sends an e-mail', 'strict' => false, 'parameters' => [
                'type' => 'object', 'properties' => ['to' => ['type' => 'string'], 'meta' => new \stdClass], 'required' => ['to'],
            ]],
            ['type' => 'function', 'name' => 'list_mail', 'description' => 'Lists e-mails', 'strict' => false, 'parameters' => [
                'type' => 'object', 'properties' => new \stdClass,
            ]],
        ]), json_encode($body->tools));
        $this->assertSame([], array_intersect(['max_output_tokens', 'max_tokens', 'temperature', 'top_p'], array_keys((array) $body)));

        $this->assertSame('I will write.', $turn->text);
        $this->assertCount(1, $turn->calls);
        $this->assertSame(
            ['call_a', 'send_mail', ['to' => 'anna@example.com', 'meta' => []], null],
            [$turn->calls[0]->id, $turn->calls[0]->name, $turn->calls[0]->arguments, $turn->calls[0]->invalid],
        );
        $this->assertSame(
            [12, 7, 'gpt-5.5 (ChatGPT plan)', 'openai_chatgpt', false],
            [$turn->tokensInput, $turn->tokensOutput, $turn->model, $turn->provider, $turn->cutOff],
        );
    }

    public function test_a_turn_without_tools_does_not_mention_them(): void
    {
        $this->hello();

        $this->ask($this->plan(), tools: []);

        $this->assertSame([], array_intersect(['tools', 'tool_choice', 'parallel_tool_calls'], array_keys($this->sent()->data())));
    }

    public function test_a_turn_goes_back_as_it_came_but_without_ids(): void
    {
        $second = array_replace(self::CALL, ['call_id' => 'call_b', 'id' => 'fc_2']);
        $this->answers(
            [
                $this->done(self::REASONING),
                $this->done(['type' => 'reasoning', 'id' => 'rs_2', 'summary' => []]),
                $this->message('Zażółć/1'),
                $this->done(self::CALL),
                $this->done($second),
                $this->completed(),
            ],
            [$this->message('Done.'), $this->completed()],
        );
        $plan = $this->plan();

        $turn = $this->ask($plan);
        $this->assertSame(['json'], array_keys($turn->raw));
        $last = $this->ask($plan, [
            self::USER, $this->stored($turn), $this->toolResult('call_a', 'Sent'), $this->toolResult('call_b', 'No such address', true),
        ]);

        $call = array_diff_key(self::CALL, ['id' => 1, 'status' => 1]);
        $this->assertInput([
            self::USER_ITEM,
            ['type' => 'reasoning', 'summary' => [], 'encrypted_content' => 'sealed'],
            ['type' => 'message', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'Zażółć/1', 'annotations' => []]]],
            $call,
            array_replace($call, ['call_id' => 'call_b']),
            ['type' => 'function_call_output', 'call_id' => 'call_a', 'output' => 'Sent'],
            ['type' => 'function_call_output', 'call_id' => 'call_b', 'output' => 'Error: No such address'],
        ], 1);
        $this->assertSame('Done.', $last->text);
    }

    public function test_a_turn_of_another_provider_is_rebuilt_from_the_common_fields(): void
    {
        $this->hello();
        $calls = [
            ['id' => 'call_x', 'name' => 'send_mail', 'arguments' => ['to' => 'zażółć@example.com']],
            ['id' => 'call_y', 'name' => 'list_mail', 'arguments' => []],
        ];

        $this->ask($this->plan(), [
            self::USER,
            ['role' => 'assistant', 'text' => 'I will', 'calls' => $calls, 'provider' => 'openai', 'raw' => ['json' => '{"role":"assistant","content":"native"}']],
            $this->toolResult('call_x', 'Sent'),
            $this->toolResult('call_y', 'None'),
            // Nothing in it: providers reject empty messages
            ['role' => 'assistant', 'text' => null, 'calls' => [], 'provider' => 'openai_chatgpt', 'raw' => ['json' => '[]']],
            // Ours, but without a usable form of its own
            ['role' => 'assistant', 'text' => 'One', 'calls' => [], 'provider' => 'openai_chatgpt', 'raw' => []],
            ['role' => 'assistant', 'text' => 'Two', 'calls' => [], 'provider' => 'openai_chatgpt', 'raw' => ['json' => '{}']],
            ['role' => 'assistant', 'text' => null, 'calls' => [$calls[1]], 'provider' => 'gemini', 'raw' => []],
        ]);

        $said = fn (string $text) => ['type' => 'message', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => $text]]];
        $list = ['type' => 'function_call', 'call_id' => 'call_y', 'name' => 'list_mail', 'arguments' => '{}'];
        $this->assertInput([
            self::USER_ITEM,
            $said('I will'),
            ['type' => 'function_call', 'call_id' => 'call_x', 'name' => 'send_mail', 'arguments' => '{"to":"zażółć@example.com"}'],
            $list,
            ['type' => 'function_call_output', 'call_id' => 'call_x', 'output' => 'Sent'],
            ['type' => 'function_call_output', 'call_id' => 'call_y', 'output' => 'None'],
            $said('One'),
            $said('Two'),
            $list,
        ]);
    }

    public function test_arguments_that_cannot_be_read_make_the_call_invalid(): void
    {
        $call = fn (string $id, string $arguments) => $this->done(['call_id' => $id, 'arguments' => $arguments] + self::CALL);
        $this->answers([$call('call_1', '{"a":'), $call('call_2', '[1]'), $call('call_3', ''), $this->completed()]);

        $calls = $this->ask($this->plan())->calls;

        $this->assertSame(['call_1', 'call_2', 'call_3'], array_column($calls, 'id'));
        $this->assertNotNull($calls[0]->invalid);
        $this->assertNotNull($calls[1]->invalid);
        $this->assertSame([null, []], [$calls[2]->invalid, $calls[2]->arguments]);
    }

    public function test_a_call_without_an_id_gets_one_and_the_turn_is_rebuilt_with_it(): void
    {
        $this->answers([$this->done(['call_id' => ''] + self::CALL), $this->completed()], [$this->message('Done.'), $this->completed()]);
        $plan = $this->plan();

        $turn = $this->ask($plan);
        $this->assertSame(['call_1', []], [$turn->calls[0]->id, $turn->raw]);
        $this->ask($plan, [self::USER, $this->stored($turn), $this->toolResult('call_1', 'Sent')]);

        $this->assertSame(['call_1', 'call_1'], array_column(array_slice($this->body(1)->input, 1), 'call_id'));
    }

    public function test_an_answer_cut_at_the_limit_is_marked_and_its_last_call_does_not_run(): void
    {
        $this->answers(
            [$this->message('Half'), $this->incomplete('max_output_tokens')],
            [$this->done(self::CALL), $this->done(['call_id' => 'call_b'] + self::CALL), $this->incomplete('max_output_tokens')],
            [$this->incomplete('max_output_tokens')],
            [$this->message('Half'), $this->incomplete('content_filter')],
            [$this->incomplete('content_filter')],
        );
        $plan = $this->plan();

        $text = $this->ask($plan);
        $this->assertSame(['Half', true, 3, 2], [$text->text, $text->cutOff, $text->tokensInput, $text->tokensOutput]);

        $calls = $this->ask($plan);
        $this->assertTrue($calls->cutOff);
        $this->assertNull($calls->calls[0]->invalid);
        $this->assertNotNull($calls->calls[1]->invalid);

        $empty = $this->ask($plan);
        $this->assertSame([null, [], true], [$empty->text, $empty->calls, $empty->cutOff]);

        $this->assertTrue($this->ask($plan)->cutOff);

        $refused = $this->thrown(RuntimeException::class, fn () => $this->ask($plan));
        $this->assertStringContainsString('content_filter', $refused->getMessage());
    }

    public function test_a_refusal_in_words_is_the_text_and_an_empty_turn_is_fine(): void
    {
        $this->answers(
            [$this->done(['type' => 'message', 'role' => 'assistant', 'content' => [['type' => 'refusal', 'refusal' => 'I cannot do that.']]]), $this->completed()],
            [$this->completed()],
        );
        $plan = $this->plan();

        $this->assertSame('I cannot do that.', $this->ask($plan)->text);
        $empty = $this->ask($plan);
        $this->assertSame([null, [], false], [$empty->text, $empty->calls, $empty->cutOff]);
    }

    public function test_no_connection_is_a_timeout_and_a_used_up_limit_comes_out_as_it_is(): void
    {
        $plan = $this->plan();
        $timeout = null;
        $answer = fn () => throw new ConnectionException('cURL error 28');
        Http::fake([self::RESPONSES => function (Request $request, array $options) use (&$answer, &$timeout) {
            $timeout = $options['timeout'];

            return $answer();
        }]);

        $this->thrown(ToolRequestTimedOut::class, fn () => $this->ask($plan, options: ['timeout' => 20]));
        $this->assertSame(20, $timeout);
        $this->thrown(ToolRequestTimedOut::class, fn () => $this->ask($plan));
        $this->assertSame(120, $timeout);
        $this->assertSame('temporary', $this->thrown(PlanRefused::class, fn () => $this->ai()->generateContent('Hi', $plan))->reason);
        $this->assertSame(240, $timeout);
        config(['netsendo.ai.chatgpt_plan.stream_deadline' => 60, 'netsendo.ai.chatgpt_plan.request_deadline' => 50]);
        $this->thrown(PlanRefused::class, fn () => $this->ai()->generateContent('Hi', $plan));
        $this->assertSame(50, $timeout);
        $this->thrown(PlanRefused::class, fn () => iterator_to_array($this->ai()->getProvider($plan)->generateTextStream('Hi')));
        $this->assertSame(60, $timeout);

        $answer = fn () => Http::response('down', 503);
        $this->assertSame(503, $this->thrown(PlanRefused::class, fn () => $this->ask($plan))->status);

        $answer = fn () => Http::response($this->sse($this->message('Half')));
        $this->assertSame('incomplete', $this->thrown(PlanRefused::class, fn () => $this->ask($plan, options: ['timeout' => 20]))->reason);

        $until = now()->addHour()->startOfSecond();
        $answer = fn () => Http::response(['error' => ['type' => 'usage_limit_reached', 'resets_at' => $until->getTimestamp()]], 429);
        $this->assertTrue($until->equalTo($this->thrown(PlanLimitReached::class, fn () => $this->ask($plan))->until));
    }

    /**
     * An answer whose pieces arrive $seconds apart, on the clock of the test.
     *
     * @param  int  $read  counts the pieces that were taken
     */
    private function slow(int $seconds, int &$read, string ...$parts): PumpStream
    {
        return new PumpStream(function () use ($seconds, &$read, &$parts) {
            $this->travel($seconds)->seconds();

            if ($parts === []) {
                return false;
            }

            $read++;

            // Padded to the size of a read: the stream asks for more until a read is full
            return str_pad(array_shift($parts), 8192, "\n");
        });
    }

    /** The time limit of the connection starts again with every piece that arrives. */
    #[DataProvider('limits')]
    public function test_a_turn_with_tools_is_bounded_as_a_whole(array $options, int $limit): void
    {
        $piece = $this->sse($this->delta('x'));
        $apart = intdiv($limit, 2);
        $read = 0;
        Http::fake([self::RESPONSES => Http::sequence()
            // Steady, never silent for as long as the limit
            ->push($this->slow($apart, $read, ...array_fill(0, 6, $piece)))
            // Silent after the first piece
            ->push($this->slow($limit - 1, $read, $piece))
            // Broken off in time
            ->push($this->slow(1, $read, $piece))]);
        $plan = $this->plan();

        $this->thrown(ToolRequestTimedOut::class, fn () => $this->ask($plan, options: $options));
        $this->assertSame(2, $read);
        $this->thrown(ToolRequestTimedOut::class, fn () => $this->ask($plan, options: $options));
        $this->assertSame('incomplete', $this->thrown(PlanRefused::class, fn () => $this->ask($plan, options: $options))->reason);
    }

    /** @return array<string, array{array<string, int>, int}> */
    public static function limits(): array
    {
        return ['the limit of the caller' => [['timeout' => 20], 20], 'the default' => [[], 120]];
    }

    public function test_an_answer_whose_last_event_is_late_still_counts(): void
    {
        $read = 0;
        Http::fake([self::RESPONSES => Http::response(
            $this->slow(119, $read, $this->sse($this->message('Hello')), $this->sse($this->completed()))
        )]);

        $this->assertSame('Hello', $this->ask($this->plan())->text);
    }

    public function test_a_conversation_named_by_its_caller_keeps_its_session_whatever_is_said(): void
    {
        $done = [$this->message('Done.'), $this->completed()];
        $this->answers($done, $done, $done, $done);
        $plan = $this->plan();
        $provider = $this->ai()->getProvider($plan);

        $provider->generateText('First', null, ['session' => 'chat:7']);
        iterator_to_array($provider->generateTextStream('Second', null, ['session' => 'chat:7']));
        $provider->generateText('Second', null, ['session' => 'chat:8']);
        $provider->generateText('Second');

        $sessions = array_map(fn (int $i) => $this->sent($i)->header('session_id')[0], range(0, 3));
        $this->assertSame($sessions[0], $sessions[1]);
        $this->assertCount(3, array_unique($sessions));
        $this->assertTrue(Str::isUuid($sessions[0]));
        $this->assertStringNotContainsString('chat:7', $this->sent()->body());
    }

    public function test_the_live_stream_carries_a_refusal_in_words(): void
    {
        $this->answers([['type' => 'response.refusal.delta', 'delta' => 'I cannot '], ['type' => 'response.refusal.delta', 'delta' => 'do that.'], $this->completed()]);

        $this->assertSame(['I cannot ', 'do that.'], iterator_to_array($this->ai()->getProvider($this->plan())->generateTextStream('Hi'), false));
    }

    public function test_an_answer_cut_off_and_a_replaced_model_are_in_the_log(): void
    {
        Log::spy();
        $this->answers([$this->message('Half'), $this->incomplete('max_output_tokens')]);

        $this->thrown(PlanRefused::class, fn () => $this->ai()->getProvider($this->plan())->generateText('Hi', 'claude-opus-4'));

        Log::shouldHaveReceived('warning')->once()
            ->with('ChatGPT plan: a request was not answered.', ['reason' => 'incomplete', 'status' => 200]);
        Log::shouldHaveReceived('debug')->once()
            ->with('ChatGPT plan: a model it does not have was replaced.', ['asked' => 'claude-opus-4', 'used' => 'gpt-5.5']);
    }

    public function test_a_turn_that_cannot_be_written_down_is_refused(): void
    {
        $call = ['role' => 'assistant', 'text' => null, 'calls' => [['id' => 'a', 'name' => 'send_mail', 'arguments' => ['to' => INF]]]];

        $this->assertSame('refused', $this->thrown(PlanRefused::class, fn () => $this->ask($this->plan(), [self::USER, $call]))->reason);
        Http::assertNothingSent();
    }

    public function test_a_conversation_keeps_its_session(): void
    {
        $call = [$this->done(self::CALL), $this->completed()];
        $done = [$this->message('Done.'), $this->completed()];
        $this->answers($call, $done, $done, $done, $done);
        $plan = $this->plan();

        $turn = $this->ask($plan);
        $this->ask($plan, [self::USER, $this->stored($turn), $this->toolResult('call_a', 'Sent')]);
        $this->ask($plan, [['role' => 'user', 'text' => 'Something else']]);
        $this->ai()->generateWithTools('Another system text', [self::USER], $this->specs(), $plan);

        $sessions = array_map(fn (int $i) => $this->sent($i)->header('session_id')[0], range(0, 3));
        $this->assertSame($sessions[0], $sessions[1]);
        $this->assertCount(3, array_unique($sessions));

        foreach ($sessions as $i => $session) {
            $this->assertTrue(Str::isUuid($session), $session);
            $this->assertSame($session, $this->body($i)->prompt_cache_key);
        }

        $other = (new AiIntegration)->forceFill(['id' => $plan->id + 1]);
        $input = ResponsesToolFormat::input([self::USER]);
        $this->assertSame($sessions[0], ResponsesToolFormat::session($plan, self::SYSTEM, $input));
        $this->assertNotSame($sessions[0], ResponsesToolFormat::session($other, self::SYSTEM, $input));
        // Text that is not UTF-8 still tells conversations apart
        $this->assertNotSame(
            ResponsesToolFormat::session($plan, '', ResponsesToolFormat::input([['role' => 'user', 'text' => "a\xff"]])),
            ResponsesToolFormat::session($plan, '', ResponsesToolFormat::input([['role' => 'user', 'text' => "b\xff"]])),
        );
    }

    public function test_the_connection_test_reads_the_model_list_only(): void
    {
        $list = ['models' => [['slug' => 'gpt-9', 'display_name' => 'GPT-9', 'visibility' => 'list', 'priority' => 1]]];
        Http::fake([self::MODELS => Http::sequence()->push($list)->push($list)->push('down', 500)->push($list)]);
        $plan = $this->plan();
        $says = fn (bool $success, string $message) => $this->assertSame(['success' => $success, 'message' => $message], $this->ai()->testConnection($plan));

        // The account no longer offers the model that was in use
        $says(true, __('ai.chatgpt_plan.test.model_replaced', ['model' => 'gpt-9']));
        $this->assertSame(['gpt-9', ['gpt-9']], [$plan->fresh()->default_model, $plan->models()->pluck('model_id')->all()]);

        $says(true, __('ai.chatgpt_plan.test.ok'));
        $says(false, __('ai.chatgpt_plan.test.failed'));
        $this->assertSame(['gpt-9'], $plan->models()->pluck('model_id')->all());
        $this->assertSame([['model_id' => 'gpt-9', 'display_name' => 'GPT-9']], $this->ai()->fetchModels($plan));

        Http::assertSentCount(4);
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/responses'));
    }

    /** The operator with the plan as its model, for an owner who reads Polish and lives in Warsaw. */
    private function operatorOnThePlan(): AiIntegration
    {
        Queue::fake();
        $this->setUpOperator();
        $this->app->instance(ToolModel::class, $this->app->make(RoutedToolModel::class));
        $this->owner->update(['locale' => 'pl', 'timezone' => 'Europe/Warsaw']);
        $plan = $this->plan();
        AiBrainSettings::getForUser($this->owner->id)->update(['preferred_integration_id' => $plan->id, 'preferred_language' => 'pl']);

        return $plan;
    }

    private function assertTold(BrainOperatorTask $task, string $sentence): void
    {
        $this->assertSame([TaskStatus::Failed, 'model_error', $sentence], [$task->status, $task->stop_reason, $task->summary]);
        $this->assertSame($sentence, $task->conversation->messages()->where('role', 'assistant')->latest('id')->first()->content);
    }

    public function test_a_task_whose_plan_is_gone_or_silent_says_what_the_plan_says(): void
    {
        $plan = $this->operatorOnThePlan();
        Http::fake([self::RESPONSES => Http::failedConnection()]);

        $this->assertTold($this->advance($this->start()), __('ai.chatgpt_plan.errors.temporary', [], 'pl'));

        $task = $this->start();
        $plan->forceFill(['plan_status' => AiIntegration::PLAN_SIGN_IN])->save();
        $this->assertTold($this->advance($task), __('ai.chatgpt_plan.errors.sign_in_again', [], 'pl'));

        // Another provider keeps the general text
        $openai = AiIntegration::create(['provider' => 'openai', 'name' => 'OpenAI', 'api_key' => 'sk-test', 'default_model' => 'gpt-4o', 'is_active' => true]);
        AiBrainSettings::getForUser($this->owner->id)->update(['preferred_integration_id' => $openai->id]);
        $task = $this->start();
        $openai->update(['is_active' => false]);
        $task = $this->advance($task);
        $this->assertNull($task->summary);
        $this->assertSame(
            __('brain.operator.ended.model_error', [], 'pl'),
            $task->conversation->messages()->where('role', 'assistant')->latest('id')->first()->content,
        );
    }

    public function test_an_operator_task_ends_when_the_plan_reaches_its_limit(): void
    {
        $plan = $this->operatorOnThePlan();
        $until = now()->addHours(2)->startOfSecond();
        Http::fake([self::RESPONSES => Http::sequence()
            ->push($this->sse(
                $this->done(['name' => "c{$this->connection->id}_list", 'arguments' => '{}'] + self::CALL),
                $this->completed(),
            ))
            ->push(['error' => ['type' => 'usage_limit_reached', 'resets_at' => $until->getTimestamp()]], 429)]);

        $task = $this->advance($this->start());

        $this->assertSame($plan->id, $task->ai_integration_id);
        $this->assertTold($task, __('ai.chatgpt_plan.errors.limit_until', [
            'time' => $until->copy()->setTimezone('Europe/Warsaw')->format('Y-m-d H:i T'),
        ], 'pl'));
        $this->assertSame(['list'], $this->made());
        $this->assertSame(AiIntegration::PLAN_LIMITED, $plan->fresh()->plan_status);

        $this->advance($task);
        $this->assertSame(['list'], $this->made());
        Http::assertSentCount(2);
        Queue::assertNothingPushed();
    }

    public function test_the_answer_of_an_operator_task_is_recorded_under_the_name_of_the_plan(): void
    {
        $plan = $this->operatorOnThePlan();
        Http::fake([self::RESPONSES => Http::sequence()
            ->push($this->sse(
                $this->done(['name' => "c{$this->connection->id}_list", 'arguments' => '{}'] + self::CALL),
                $this->completed(),
            ))
            ->push($this->sse($this->message('Three mailboxes.'), $this->completed()))]);

        $task = $this->advance($this->start());

        $this->assertSame([TaskStatus::Completed, $plan->id], [$task->status, $task->ai_integration_id]);
        $answer = $task->conversation->messages()->where('role', 'assistant')->latest('id')->first();
        $this->assertSame('Three mailboxes.', $answer->content);
        $this->assertSame($plan->usageModel($task->model), $answer->model_used);
        $this->assertStringEndsWith(AiIntegration::PLAN_MODEL_MARK, $answer->model_used);
        $this->assertGreaterThan(0, $answer->tokens_input);
        $this->assertSame(0.0, AiCostEstimator::estimate($answer->model_used, $answer->tokens_input, $answer->tokens_output));
        // The task keeps the name the provider is asked for
        $this->assertStringNotContainsString(AiIntegration::PLAN_MODEL_MARK, $task->model);
    }
}

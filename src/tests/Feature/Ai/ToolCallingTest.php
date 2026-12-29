<?php

namespace Tests\Feature\Ai;

use App\Models\AiIntegration;
use App\Services\AI\AiService;
use App\Services\AI\Tools\ToolCall;
use App\Services\AI\Tools\ToolCallingUnsupported;
use App\Services\AI\Tools\ToolSpec;
use App\Services\AI\Tools\ToolTurn;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\ActivatesGold;
use Tests\TestCase;

/**
 * Tool calling in the four wire formats: Anthropic, OpenAI chat completions (OpenAI, Grok,
 * OpenRouter), Gemini and Ollama. Requests are compared as raw JSON, because an empty object and
 * an empty array are the same thing in PHP and not at the providers.
 */
class ToolCallingTest extends TestCase
{
    use ActivatesGold;
    use RefreshDatabase;

    private const SYSTEM = 'You are the operator.';

    private const HOSTS = [
        'anthropic' => 'https://api.anthropic.com/v1/messages',
        'openai' => 'https://api.openai.com/v1/chat/completions',
        'grok' => 'https://api.x.ai/v1/chat/completions',
        'openrouter' => 'https://openrouter.ai/api/v1/chat/completions',
        'gemini' => 'https://generativelanguage.googleapis.com/v1beta/models/gemini-3-pro:generateContent',
        'ollama' => 'http://localhost:11434/api/chat',
    ];

    private const MODELS = [
        'anthropic' => 'claude-opus-4-8',
        'openai' => 'gpt-4o',
        'grok' => 'grok-4',
        'openrouter' => 'openai/gpt-5.2',
        'gemini' => 'gemini-3-pro',
        'ollama' => 'qwen3',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->activateGold();
        Http::preventStrayRequests();
    }

    private function integration(string $provider, ?string $model = null): AiIntegration
    {
        return AiIntegration::create([
            'provider' => $provider, 'name' => $provider, 'api_key' => 'secret-key',
            'default_model' => $model ?? self::MODELS[$provider], 'is_active' => true,
        ]);
    }

    /** Answers every request with the given JSON text, sent as it is. */
    private function fakeJson(string $json, int $status = 200): void
    {
        Http::fake(['*' => Http::response($json, $status, ['Content-Type' => 'application/json'])]);
    }

    private function ask(string $provider, ?array $messages = null, ?array $tools = null, array $options = [], ?string $model = null): ToolTurn
    {
        return app(AiService::class)->generateWithTools(
            self::SYSTEM,
            $messages ?? [['role' => 'user', 'text' => 'Hello']],
            $tools ?? $this->tools(),
            $this->integration($provider, $model),
            $options,
        );
    }

    /** @return ToolSpec[] */
    private function tools(): array
    {
        return [
            new ToolSpec('send_mail', 'Sends an e-mail', [
                'type' => 'object',
                'properties' => ['to' => ['type' => 'string', 'format' => 'email'], 'meta' => []],
                'required' => ['to'],
                'additionalProperties' => false,
            ]),
            new ToolSpec('list_calls', 'Lists calls', []),
        ];
    }

    /** History of a task that began at a different provider: only the common fields are usable. */
    private function history(): array
    {
        return [
            ['role' => 'user', 'text' => 'Check the calls and write to Ann'],
            ['role' => 'assistant', 'text' => 'Checking.', 'calls' => [
                ['id' => 'c1', 'name' => 'list_calls', 'arguments' => []],
                ['id' => 'c2', 'name' => 'send_mail', 'arguments' => ['to' => 'ann@example.com']],
            ], 'provider' => 'other', 'raw' => ['json' => '{"foreign":true}']],
            ['role' => 'tool', 'call_id' => 'c1', 'name' => 'list_calls', 'text' => 'two calls', 'is_error' => false],
            ['role' => 'tool', 'call_id' => 'c2', 'name' => 'send_mail', 'text' => 'mailbox is full', 'is_error' => true],
        ];
    }

    private function assistantMessage(ToolTurn $turn): array
    {
        return [
            'role' => 'assistant',
            'text' => $turn->text,
            'calls' => array_map(fn (ToolCall $c) => ['id' => $c->id, 'name' => $c->name, 'arguments' => $c->arguments], $turn->calls),
            'provider' => $turn->provider,
            'raw' => $turn->raw,
        ];
    }

    private function sentTo(string $provider): \stdClass
    {
        $request = $this->lastRequest();
        $this->assertSame(self::HOSTS[$provider], $request->url());

        return json_decode($request->body(), false, 512, JSON_THROW_ON_ERROR);
    }

    private function lastRequest(): Request
    {
        return Http::recorded()->last()[0];
    }

    private function assertJsonIs(string $expected, mixed $actual): void
    {
        $this->assertJsonStringEqualsJsonString($expected, json_encode($actual));
    }

    private const MAIL_SCHEMA = '{"type":"object","properties":{"to":{"type":"string","format":"email"},"meta":{}},"required":["to"],"additionalProperties":false}';

    private const EMPTY_SCHEMA = '{"type":"object","properties":{}}';

    private function functionTools(): string
    {
        return '[{"type":"function","function":{"name":"send_mail","description":"Sends an e-mail","parameters":'.self::MAIL_SCHEMA.'}},'
            .'{"type":"function","function":{"name":"list_calls","description":"Lists calls","parameters":'.self::EMPTY_SCHEMA.'}}]';
    }

    // ---- Anthropic

    public function test_anthropic_sends_tools_and_history(): void
    {
        $this->fakeJson('{"content":[{"type":"text","text":"ok"}],"stop_reason":"end_turn"}');
        $this->ask('anthropic', $this->history(), null, ['temperature' => 0.2]);

        $sent = $this->sentTo('anthropic');
        $this->assertSame(self::SYSTEM, $sent->system);
        $this->assertSame('claude-opus-4-8', $sent->model);
        $this->assertSame(4000, $sent->max_tokens);
        // Claude 4.7 and later answer 400 to any temperature but the default
        $this->assertObjectNotHasProperty('temperature', $sent);
        $this->assertJsonIs('[{"name":"send_mail","description":"Sends an e-mail","input_schema":'.self::MAIL_SCHEMA.'},'
            .'{"name":"list_calls","description":"Lists calls","input_schema":'.self::EMPTY_SCHEMA.'}]', $sent->tools);
        $this->assertJsonIs('[
            {"role":"user","content":"Check the calls and write to Ann"},
            {"role":"assistant","content":[
                {"type":"text","text":"Checking."},
                {"type":"tool_use","id":"c1","name":"list_calls","input":{}},
                {"type":"tool_use","id":"c2","name":"send_mail","input":{"to":"ann@example.com"}}]},
            {"role":"user","content":[
                {"type":"tool_result","tool_use_id":"c1","content":"two calls"},
                {"type":"tool_result","tool_use_id":"c2","content":"mailbox is full","is_error":true}]}]', $sent->messages);
        $this->assertTrue($this->lastRequest()->hasHeader('x-api-key', 'secret-key'));
    }

    private const ANTHROPIC_CALLS = '{"content":[{"type":"thinking","thinking":"","signature":"sig=="},{"type":"text","text":"On it."},'
        .'{"type":"tool_use","id":"toolu_1","name":"list_calls","input":{}},'
        .'{"type":"tool_use","id":"toolu_2","name":"send_mail","input":{"to":"ann@example.com","meta":{}}}],'
        .'"stop_reason":"tool_use","usage":{"input_tokens":30,"output_tokens":9}}';

    public function test_anthropic_reads_tool_calls(): void
    {
        $this->fakeJson(self::ANTHROPIC_CALLS);
        $turn = $this->ask('anthropic');

        $this->assertCount(2, $turn->calls);
        $this->assertSame('On it.', $turn->text);
        $this->assertSame(['toolu_1', 'list_calls', []], [$turn->calls[0]->id, $turn->calls[0]->name, $turn->calls[0]->arguments]);
        $this->assertSame('ann@example.com', $turn->calls[1]->arguments['to']);
        $this->assertNull($turn->calls[1]->invalid);
    }

    public function test_anthropic_reads_final_text_and_usage(): void
    {
        $this->fakeJson('{"content":[{"type":"text","text":"Done."}],"stop_reason":"end_turn","usage":{"input_tokens":12,"output_tokens":4}}');
        $this->assertFinal($this->ask('anthropic'), 'anthropic');
    }

    public function test_anthropic_does_not_run_calls_of_a_refused_turn(): void
    {
        $this->fakeJson(str_replace('"stop_reason":"tool_use"', '"stop_reason":"refusal"', self::ANTHROPIC_CALLS));

        $this->expectExceptionMessage('refusal');
        $this->ask('anthropic');
    }

    // ---- OpenAI format

    #[DataProvider('openAiFormatProviders')]
    public function test_openai_sends_tools_and_history(string $provider): void
    {
        $this->fakeJson('{"choices":[{"message":{"role":"assistant","content":"ok"},"finish_reason":"stop"}]}');
        $this->ask($provider, $this->history());

        $sent = $this->sentTo($provider);
        $this->assertSame(self::MODELS[$provider], $sent->model);
        $this->assertSame(4000, $sent->max_tokens);
        $this->assertJsonIs($this->functionTools(), $sent->tools);
        $this->assertJsonIs('[
            {"role":"system","content":"You are the operator."},
            {"role":"user","content":"Check the calls and write to Ann"},
            {"role":"assistant","content":"Checking.","tool_calls":[
                {"id":"c1","type":"function","function":{"name":"list_calls","arguments":"{}"}},
                {"id":"c2","type":"function","function":{"name":"send_mail","arguments":"{\"to\":\"ann@example.com\"}"}}]},
            {"role":"tool","tool_call_id":"c1","content":"two calls"},
            {"role":"tool","tool_call_id":"c2","content":"Error: mailbox is full"}]', $sent->messages);
        $this->assertTrue($this->lastRequest()->hasHeader('Authorization', 'Bearer secret-key'));
    }

    private const OPENAI_CALLS = '{"choices":[{"message":{"role":"assistant","content":null,"reasoning_details":[{"type":"x","data":{}}],"tool_calls":['
        .'{"id":"call_a","type":"function","function":{"name":"list_calls","arguments":"{}"}},'
        .'{"id":"call_b","type":"function","function":{"name":"send_mail","arguments":"{\"to\":\"ann@example.com\"}"}}]},'
        .'"finish_reason":"tool_calls"}],"usage":{"prompt_tokens":30,"completion_tokens":9}}';

    #[DataProvider('openAiFormatProviders')]
    public function test_openai_reads_tool_calls(string $provider): void
    {
        $this->fakeJson(self::OPENAI_CALLS);
        $turn = $this->ask($provider);

        $this->assertCount(2, $turn->calls);
        $this->assertNull($turn->text);
        $this->assertSame(['call_a', 'list_calls', []], [$turn->calls[0]->id, $turn->calls[0]->name, $turn->calls[0]->arguments]);
        $this->assertSame(['to' => 'ann@example.com'], $turn->calls[1]->arguments);
        $this->assertSame($provider, $turn->provider);
    }

    #[DataProvider('openAiFormatProviders')]
    public function test_openai_reads_final_text_and_usage(string $provider): void
    {
        $this->fakeJson('{"choices":[{"message":{"role":"assistant","content":"Done."},"finish_reason":"stop"}],"usage":{"prompt_tokens":12,"completion_tokens":4}}');
        $this->assertFinal($this->ask($provider), $provider);
    }

    public static function openAiFormatProviders(): array
    {
        return ['openai' => ['openai'], 'grok' => ['grok'], 'openrouter' => ['openrouter']];
    }

    #[DataProvider('undecodableArguments')]
    public function test_openai_marks_undecodable_arguments(string $arguments): void
    {
        $this->fakeJson(json_encode(['choices' => [['message' => ['role' => 'assistant', 'content' => null, 'tool_calls' => [
            ['id' => 'call_a', 'type' => 'function', 'function' => ['name' => 'send_mail', 'arguments' => $arguments]],
        ]], 'finish_reason' => 'tool_calls']]]));
        $turn = $this->ask('openai');

        $this->assertNotNull($turn->calls[0]->invalid);
        $this->assertSame([], $turn->calls[0]->arguments);
    }

    public static function undecodableArguments(): array
    {
        return ['cut off' => ['{"to": "ann@'], 'not an object' => ['"ann"'], 'a list' => ['["ann"]'],
            'a bare date' => ['{"d":2026-12-28}'], 'leading zeros' => ['{"a":007}'], 'a lone minus' => ['{"n":-}'], 'a thousands separator' => ['{"l":[1,000]}']];
    }

    public function test_openai_limits_and_reasoning_follow_the_model(): void
    {
        $this->fakeJson('{"choices":[{"message":{"content":"ok"},"finish_reason":"stop"}]}');

        $this->ask('openai', null, null, ['temperature' => 0.1, 'max_tokens' => 900]);
        $sent = $this->sentTo('openai');
        $this->assertSame([900, 0.1], [$sent->max_tokens, $sent->temperature]);

        // Reasoning models reject max_tokens and temperature
        $this->ask('openai', null, null, ['model' => 'gpt-5.2']);
        $sent = $this->sentTo('openai');
        $this->assertSame(['gpt-5.2', 4096], [$sent->model, $sent->max_completion_tokens]);
        $this->assertObjectNotHasProperty('max_tokens', $sent);
        $this->assertObjectNotHasProperty('reasoning_effort', $sent);

        // From GPT-5.4 chat completions takes tools only without reasoning
        foreach (['gpt-5.4', 'gpt-5.6-terra', 'gpt-6-mini'] as $model) {
            $this->ask('openai', null, null, ['model' => $model]);
            $sent = $this->sentTo('openai');
            $this->assertSame(['none', 4000], [$sent->reasoning_effort, $sent->max_completion_tokens], $model);
            $this->assertObjectNotHasProperty('temperature', $sent);
        }

        $this->ask('openai', null, []);
        $this->assertObjectNotHasProperty('tools', $this->sentTo('openai'));
    }

    // ---- Gemini

    public function test_gemini_sends_tools_and_history(): void
    {
        $this->fakeJson('{"candidates":[{"content":{"role":"model","parts":[{"text":"ok"}]},"finishReason":"STOP"}]}');
        $this->ask('gemini', $this->history());

        $sent = $this->sentTo('gemini');
        $this->assertTrue($this->lastRequest()->hasHeader('x-goog-api-key', 'secret-key'));
        $this->assertJsonIs('{"parts":[{"text":"You are the operator."}]}', $sent->systemInstruction);
        $this->assertJsonIs('[{"functionDeclarations":['
            .'{"name":"send_mail","description":"Sends an e-mail","parametersJsonSchema":'.self::MAIL_SCHEMA.'},'
            .'{"name":"list_calls","description":"Lists calls","parametersJsonSchema":'.self::EMPTY_SCHEMA.'}]}]', $sent->tools);
        // A turn from another provider has no signature: the documented placeholder goes in the first call
        $this->assertJsonIs('[
            {"role":"user","parts":[{"text":"Check the calls and write to Ann"}]},
            {"role":"model","parts":[
                {"text":"Checking."},
                {"functionCall":{"id":"c1","name":"list_calls","args":{}},"thoughtSignature":"skip_thought_signature_validator"},
                {"functionCall":{"id":"c2","name":"send_mail","args":{"to":"ann@example.com"}}}]},
            {"role":"user","parts":[
                {"functionResponse":{"id":"c1","name":"list_calls","response":{"result":"two calls"}}},
                {"functionResponse":{"id":"c2","name":"send_mail","response":{"error":"mailbox is full"}}}]}]', $sent->contents);
    }

    public function test_gemini_reads_tool_calls(): void
    {
        $this->fakeJson('{"candidates":[{"content":{"role":"model","parts":[{"text":"private","thought":true},{"text":"On it."},'
            .'{"functionCall":{"id":"g1","name":"list_calls","args":{}},"thoughtSignature":"s"},'
            .'{"functionCall":{"id":"g2","name":"send_mail","args":{"to":"ann@example.com"}}}]},"finishReason":"STOP"}]}');
        $turn = $this->ask('gemini');

        $this->assertCount(2, $turn->calls);
        $this->assertSame('On it.', $turn->text);
        $this->assertSame(['g1', 'g2'], array_column($turn->calls, 'id'));
        $this->assertSame(['to' => 'ann@example.com'], $turn->calls[1]->arguments);
    }

    public function test_gemini_reads_final_text_and_usage(): void
    {
        $this->fakeJson('{"candidates":[{"content":{"role":"model","parts":[{"text":"Done."}]},"finishReason":"STOP"}],'
            .'"usageMetadata":{"promptTokenCount":12,"candidatesTokenCount":3,"thoughtsTokenCount":1}}');
        $this->assertFinal($this->ask('gemini'), 'gemini');
    }

    public function test_gemini_gives_each_call_an_id(): void
    {
        $this->fakeJson('{"candidates":[{"content":{"role":"model","parts":['
            .'{"functionCall":{"name":"list_calls"}},{"functionCall":{"name":"list_calls","args":{"day":1}}}]},"finishReason":"STOP"}]}');
        $turn = $this->ask('gemini');
        $this->assertSame(['call_1', 'call_2'], array_column($turn->calls, 'id'));
        $this->assertNull($turn->text);

        // The API never saw these ids, so they do not go back to it
        $this->ask('gemini', [
            ['role' => 'user', 'text' => 'Hello'],
            $this->assistantMessage($turn),
            ['role' => 'tool', 'call_id' => 'call_1', 'name' => 'list_calls', 'text' => 'none', 'is_error' => false],
        ]);
        $this->assertJsonIs('{"functionResponse":{"name":"list_calls","response":{"result":"none"}}}', $this->sentTo('gemini')->contents[2]->parts[0]);
    }

    // ---- Ollama

    public function test_ollama_sends_tools_and_history(): void
    {
        $this->fakeJson('{"message":{"role":"assistant","content":"ok"},"done":true,"done_reason":"stop"}');
        $this->ask('ollama', $this->history(), null, ['max_tokens' => 700, 'temperature' => 0.3]);

        $sent = $this->sentTo('ollama');
        $this->assertFalse($sent->stream);
        $this->assertJsonIs('{"num_predict":700,"temperature":0.3}', $sent->options);
        $this->assertJsonIs($this->functionTools(), $sent->tools);
        $this->assertJsonIs('[
            {"role":"system","content":"You are the operator."},
            {"role":"user","content":"Check the calls and write to Ann"},
            {"role":"assistant","content":"Checking.","tool_calls":[
                {"function":{"name":"list_calls","arguments":{}}},
                {"function":{"name":"send_mail","arguments":{"to":"ann@example.com"}}}]},
            {"role":"tool","tool_name":"list_calls","content":"two calls"},
            {"role":"tool","tool_name":"send_mail","content":"Error: mailbox is full"}]', $sent->messages);
    }

    public function test_ollama_reads_tool_calls(): void
    {
        $this->fakeJson('{"message":{"role":"assistant","content":"","thinking":"hm","tool_calls":['
            .'{"function":{"name":"list_calls","arguments":{}}},'
            .'{"function":{"name":"send_mail","arguments":{"to":"ann@example.com"}}}]},"done":true,"done_reason":"stop"}');
        $turn = $this->ask('ollama');

        $this->assertCount(2, $turn->calls);
        $this->assertNull($turn->text);
        $this->assertSame(['call_1', 'call_2'], array_column($turn->calls, 'id'));
        $this->assertSame(['to' => 'ann@example.com'], $turn->calls[1]->arguments);
    }

    public function test_ollama_reads_final_text_and_usage(): void
    {
        $this->fakeJson('{"message":{"role":"assistant","content":"Done."},"done":true,"done_reason":"stop","prompt_eval_count":12,"eval_count":4}');
        $this->assertFinal($this->ask('ollama'), 'ollama');
    }

    // ---- All formats

    private function assertFinal(ToolTurn $turn, string $provider): void
    {
        $this->assertSame('Done.', $turn->text);
        $this->assertSame([], $turn->calls);
        $this->assertSame([12, 4], [$turn->tokensInput, $turn->tokensOutput]);
        $this->assertSame([$provider, self::MODELS[$provider]], [$turn->provider, $turn->model]);
    }

    /** @param  string  $native  the provider's own turn, as it must appear in the next request */
    #[DataProvider('nativeTurns')]
    public function test_raw_turn_is_replayed_for_the_same_provider(string $provider, string $response, string $native, string $path): void
    {
        $this->fakeJson($response);
        $turn = $this->ask($provider);

        // Tasks keep the history as JSON in the database
        $message = json_decode(json_encode($this->assistantMessage($turn)), true);
        $message['text'] = 'must not be used';

        $this->ask($provider, [
            ['role' => 'user', 'text' => 'Hello'],
            $message,
            ['role' => 'tool', 'call_id' => $turn->calls[0]->id, 'name' => 'list_calls', 'text' => 'none', 'is_error' => false],
        ]);

        $sent = $this->sentTo($provider);
        $this->assertJsonIs($native, data_get($sent, $path));

        // A turn saved without the provider's own form is built from the common fields
        $message['raw'] = [];
        $this->ask($provider, [['role' => 'user', 'text' => 'Hello'], $message]);
        $this->assertStringContainsString('must not be used', $this->lastRequest()->body());
    }

    public static function nativeTurns(): array
    {
        $openAi = '{"role":"assistant","content":null,"reasoning_details":[{"type":"x","data":{}}],"tool_calls":['
            .'{"id":"call_a","type":"function","function":{"name":"list_calls","arguments":"{}"}},'
            .'{"id":"call_b","type":"function","function":{"name":"send_mail","arguments":"{\"to\":\"ann@example.com\"}"}}]}';
        $gemini = '{"role":"model","parts":[{"functionCall":{"id":"g1","name":"list_calls","args":{"filter":{}}},"thoughtSignature":"abc=="}]}';
        $ollama = '{"role":"assistant","content":"","thinking":"hm","tool_calls":[{"function":{"name":"list_calls","arguments":{}}}]}';
        $anthropic = '[{"type":"thinking","thinking":"","signature":"sig=="},{"type":"text","text":"On it."},'
            .'{"type":"tool_use","id":"toolu_1","name":"list_calls","input":{}},'
            .'{"type":"tool_use","id":"toolu_2","name":"send_mail","input":{"to":"ann@example.com","meta":{}}}]';

        return [
            'anthropic' => ['anthropic', self::ANTHROPIC_CALLS, $anthropic, 'messages.1.content'],
            'openai' => ['openai', self::OPENAI_CALLS, $openAi, 'messages.2'],
            'openrouter' => ['openrouter', self::OPENAI_CALLS, $openAi, 'messages.2'],
            'gemini' => ['gemini', '{"candidates":[{"content":'.$gemini.',"finishReason":"STOP"}]}', $gemini, 'contents.1'],
            'ollama' => ['ollama', '{"message":'.$ollama.',"done":true}', $ollama, 'messages.2'],
        ];
    }

    #[DataProvider('unsupportedErrors')]
    public function test_model_without_tool_support_raises_ToolCallingUnsupported(string $provider, int $status, string $body): void
    {
        $this->fakeJson($body, $status);

        $this->expectException(ToolCallingUnsupported::class);
        $this->ask($provider);
    }

    public static function unsupportedErrors(): array
    {
        $error = fn (string $message) => json_encode(['error' => ['message' => $message]]);

        return [
            'ollama' => ['ollama', 400, '{"error":"registry.ollama.ai/library/gemma:2b does not support tools"}'],
            'openrouter' => ['openrouter', 404, $error('No endpoints found that support tool use. To learn more about provider routing, visit the docs')],
            'openai parameter' => ['openai', 400, $error('tools is not supported in this model.')],
            'openai needs the other api' => ['openai', 400, $error('Function tools with reasoning_effort are not supported for gpt-5.4 in /v1/chat/completions. Please use /v1/responses instead.')],
            'openai has the model in the other api only' => ['openai', 404, $error('This model is only supported in v1/responses and not in v1/chat/completions.')],
            'gemini' => ['gemini', 400, $error('Function calling is not enabled for models/gemini-x')],
        ];
    }

    #[DataProvider('failures')]
    public function test_provider_error_raises_and_never_returns_an_empty_turn(string $provider, int $status, string $body, string $message): void
    {
        $this->fakeJson($body, $status);

        try {
            $this->ask($provider);
            $this->fail('An error must not look like an answer.');
        } catch (\RuntimeException $e) {
            $this->assertNotInstanceOf(ToolCallingUnsupported::class, $e);
            $this->assertStringContainsString($message, $e->getMessage());
        }
    }

    public static function failures(): array
    {
        $error = '{"error":{"type":"invalid_request_error","message":"tools.0.name: bad name"}}';

        return [
            'anthropic error' => ['anthropic', 400, $error, 'bad name'],
            'openai error' => ['openai', 500, $error, 'bad name'],
            'grok error' => ['grok', 429, $error, 'bad name'],
            'gemini error' => ['gemini', 400, $error, 'bad name'],
            'ollama error' => ['ollama', 500, '{"error":"model crashed"}', 'model crashed'],
            'anthropic without content' => ['anthropic', 200, '{"type":"message"}', 'unreadable'],
            'openai without a choice' => ['openai', 200, '{"choices":[]}', 'unreadable'],
            'gemini without a candidate' => ['gemini', 200, '{}', 'unreadable'],
            'ollama without a message' => ['ollama', 200, '{"done":true}', 'unreadable'],
            'openai blocked' => ['openai', 200, '{"choices":[{"message":{"content":null},"finish_reason":"content_filter"}]}', 'content_filter'],
            'openrouter error in a 200' => ['openrouter', 200, '{"error":{"code":502,"message":"upstream is down"}}', 'upstream is down'],
            'openrouter error in a choice' => ['openrouter', 200, '{"choices":[{"message":{"content":"par"},"finish_reason":"error","error":{"message":"upstream broke"}}]}', 'upstream broke'],
            'gemini malformed call' => ['gemini', 200, '{"candidates":[{"finishReason":"MALFORMED_FUNCTION_CALL"}]}', 'MALFORMED_FUNCTION_CALL'],
            'gemini blocked' => ['gemini', 200, '{"promptFeedback":{"blockReason":"SAFETY"}}', 'SAFETY'],
            'anthropic malformed number' => ['anthropic', 200, '{"content":[{"type":"tool_use","id":"t","name":"n","input":{"d":2026-12-28}}]}', 'unreadable'],
            'openai malformed number' => ['openai', 200, '{"choices":[{"message":{"content":"ok"}}],"created":007}', 'unreadable'],
            'gemini malformed number' => ['gemini', 200, '{"candidates":[{"content":{"parts":[{"functionCall":{"name":"n","args":{"n":-}}}]}}]}', 'unreadable'],
            'ollama malformed number' => ['ollama', 200, '{"message":{"content":"","tool_calls":[{"function":{"name":"n","arguments":{"l":[1,000]}}}]}}', 'unreadable'],
            'not json' => ['openai', 200, '<html>proxy</html>', 'unreadable'],
        ];
    }

    public function test_connection_failure_raises_without_the_key(): void
    {
        Http::fake(fn (Request $request) => throw new ConnectionException('cURL error 28 for '.$request->url()));

        foreach (array_keys(self::HOSTS) as $provider) {
            try {
                $this->ask($provider);
                $this->fail($provider);
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('cURL error 28', $e->getMessage());
                $this->assertStringNotContainsString('secret-key', $e->getMessage());
            }
        }
    }

    #[DataProvider('truncatedTurns')]
    public function test_call_cut_off_at_the_token_limit_is_marked_invalid(string $provider, string $body): void
    {
        $this->fakeJson($body);
        $turn = $this->ask($provider);

        $this->assertTrue($turn->cutOff);
        $this->assertNull($turn->calls[0]->invalid);
        $this->assertNotNull($turn->calls[1]->invalid);
        $this->assertSame([], $turn->calls[1]->arguments);
    }

    public static function truncatedTurns(): array
    {
        return [
            'anthropic' => ['anthropic', str_replace('"stop_reason":"tool_use"', '"stop_reason":"max_tokens"', self::ANTHROPIC_CALLS)],
            'openai' => ['openai', str_replace('"finish_reason":"tool_calls"', '"finish_reason":"length"', self::OPENAI_CALLS)],
            'gemini' => ['gemini', '{"candidates":[{"content":{"role":"model","parts":[{"functionCall":{"name":"list_calls","args":{}}},'
                .'{"functionCall":{"name":"send_mail","args":{"to":"ann"}}}]},"finishReason":"MAX_TOKENS"}]}'],
            'ollama' => ['ollama', '{"message":{"role":"assistant","content":"","tool_calls":[{"function":{"name":"list_calls","arguments":{}}},'
                .'{"function":{"name":"send_mail","arguments":{"to":"ann"}}}]},"done_reason":"length"}'],
        ];
    }

    /** An answer of each format with the given text and stop reason. */
    private static function answer(string $provider, string $text, string $reason): string
    {
        return json_encode(match ($provider) {
            'anthropic' => ['content' => $text === '' ? [] : [['type' => 'text', 'text' => $text]], 'stop_reason' => $reason],
            'openai' => ['choices' => [['message' => ['role' => 'assistant', 'content' => $text], 'finish_reason' => $reason]]],
            'gemini' => ['candidates' => [($text === '' ? [] : ['content' => ['role' => 'model', 'parts' => [['text' => $text]]]]) + ['finishReason' => $reason]]],
            'ollama' => ['message' => ['role' => 'assistant', 'content' => $text], 'done' => true, 'done_reason' => $reason],
        });
    }

    public static function stopReasons(): array
    {
        return [
            'anthropic' => ['anthropic', 'end_turn', 'max_tokens'],
            'openai' => ['openai', 'stop', 'length'],
            'gemini' => ['gemini', 'STOP', 'MAX_TOKENS'],
            'ollama' => ['ollama', 'stop', 'length'],
        ];
    }

    #[DataProvider('stopReasons')]
    public function test_cut_off_answer_is_reported(string $provider, string $finished, string $cutOff): void
    {
        Http::fakeSequence()
            ->push(self::answer($provider, 'Half', $cutOff))
            ->push(self::answer($provider, '', $cutOff))
            ->push(self::answer($provider, 'Whole', $finished));

        $this->assertTrue($this->ask($provider)->cutOff);
        $this->assertTrue($this->ask($provider)->cutOff);
        $this->assertFalse($this->ask($provider)->cutOff);
    }

    #[DataProvider('stopReasons')]
    public function test_empty_answer_is_a_finished_turn(string $provider, string $finished): void
    {
        $this->fakeJson(self::answer($provider, '', $finished));
        $turn = $this->ask($provider);

        $this->assertNull($turn->text);
        $this->assertSame([], $turn->calls);
        $this->assertFalse($turn->cutOff);

        // Providers reject an empty message, so the turn is left out when the conversation goes on
        $this->ask($provider, [
            ['role' => 'user', 'text' => 'Hello'],
            $this->assistantMessage($turn),
            ['role' => 'user', 'text' => 'And now?'],
        ]);
        $sent = $this->sentTo($provider);
        $roles = array_column($sent->messages ?? $sent->contents, 'role');
        $this->assertSame(['user', 'user'], array_values(array_diff($roles, ['system'])));
    }

    /** Compared as text: once decoded, 1.0 and 1 or two long integers can look the same. */
    #[DataProvider('turnsWithNumbers')]
    public function test_numbers_of_a_stored_turn_go_back_unchanged(string $provider, string $response, string $native): void
    {
        $this->fakeJson(sprintf($response, $native));
        $turn = $this->ask($provider);

        // A number PHP would round reaches the tool as text with all its digits
        $this->assertNull($turn->calls[0]->invalid);
        $this->assertSame(
            ['price' => 1.0, 'id' => '12345678901234567890', 'round' => '12345678901234567000', 'ten' => '10000000000000000000', 'rate' => '0.12345678901234567891', 'n' => 7, 'note' => 'about 1.0 or \\"2.0'],
            $turn->calls[0]->arguments,
        );

        $message = json_decode(json_encode($this->assistantMessage($turn)), true);
        $this->ask($provider, [
            ['role' => 'user', 'text' => 'Hello'],
            $message,
            ['role' => 'tool', 'call_id' => $turn->calls[0]->id, 'name' => 'send_mail', 'text' => 'sent', 'is_error' => false],
        ]);
        $this->assertStringContainsString($native, $this->lastRequest()->body());
    }

    public static function turnsWithNumbers(): array
    {
        $arguments = '{"price":1.0,"id":12345678901234567890,"round":12345678901234567000,"ten":10000000000000000000,"rate":0.12345678901234567891,"n":7,"note":"about 1.0 or \\\\\"2.0"}';

        return [
            'anthropic' => ['anthropic', '{"content":%s,"stop_reason":"tool_use"}', '[{"type":"tool_use","id":"t1","name":"send_mail","input":'.$arguments.'}]'],
            'openai' => ['openai', '{"choices":[{"message":%s,"finish_reason":"tool_calls"}]}', '{"role":"assistant","content":null,"score":1.0,"seed":12345678901234567890,'
                .'"tool_calls":[{"id":"t1","type":"function","function":{"name":"send_mail","arguments":'.json_encode($arguments).'}}]}'],
            'gemini' => ['gemini', '{"candidates":[{"content":%s,"finishReason":"STOP"}]}', '{"role":"model","parts":[{"functionCall":{"id":"t1","name":"send_mail","args":'.$arguments.'},"thoughtSignature":"s"}]}'],
            'ollama' => ['ollama', '{"message":%s,"done":true}', '{"role":"assistant","content":"","tool_calls":[{"function":{"name":"send_mail","arguments":'.$arguments.'}}]}'],
        ];
    }

    public function test_long_answer_with_many_escapes_is_read_and_replayed(): void
    {
        $text = str_repeat("line\n\"5\" ", 400000);
        $this->fakeJson(self::answer('anthropic', $text, 'end_turn'));
        $turn = $this->ask('anthropic');
        $this->assertTrue($turn->text === $text);

        $this->ask('anthropic', [['role' => 'user', 'text' => 'Hello'], $this->assistantMessage($turn), ['role' => 'user', 'text' => 'And now?']]);
        $this->assertTrue($this->sentTo('anthropic')->messages[1]->content[0]->text === $text);
    }

    public function test_tool_requests_wait_120_seconds_unless_told_otherwise(): void
    {
        $timeouts = [];
        Http::fake(function (Request $request, array $options) use (&$timeouts) {
            $timeouts[] = $options['timeout'];

            return Http::response('{}', 500);
        });

        foreach (array_keys(self::HOSTS) as $provider) {
            foreach ([[], ['timeout' => 15]] as $options) {
                try {
                    $this->ask($provider, null, null, $options);
                } catch (\RuntimeException) {
                }
            }
        }

        $this->assertSame(array_merge(...array_fill(0, count(self::HOSTS), [120, 15])), $timeouts);
    }

    public function test_context_length_is_sent_to_ollama_only(): void
    {
        $this->fakeJson(self::answer('ollama', 'ok', 'stop'));

        $this->ask('ollama', null, null, ['num_ctx' => 32768]);
        $this->assertSame(32768, $this->sentTo('ollama')->options->num_ctx);

        foreach ([[], ['num_ctx' => 0], ['num_ctx' => null]] as $options) {
            $this->ask('ollama', null, null, $options);
            $this->assertObjectNotHasProperty('num_ctx', $this->sentTo('ollama')->options);
        }

        foreach (['anthropic', 'openai', 'gemini'] as $provider) {
            try {
                $this->ask($provider, null, null, ['num_ctx' => 32768]);
            } catch (\RuntimeException) {
                // The faked answer is Ollama's; only the request matters here
            }
            $this->assertStringNotContainsString('num_ctx', $this->lastRequest()->body());
        }
    }

    public function test_every_provider_supports_tools(): void
    {
        foreach (array_keys(self::HOSTS) as $provider) {
            $this->assertTrue(app(AiService::class)->supportsTools($this->integration($provider)), $provider);
        }

        $this->assertFalse(app(AiService::class)->supportsTools(new AiIntegration(['provider' => 'unknown'])));
    }
}

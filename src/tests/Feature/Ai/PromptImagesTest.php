<?php

namespace Tests\Feature\Ai;

use App\Models\AiIntegration;
use App\Services\AI\AiProviderInterface;
use App\Services\AI\AiService;
use App\Services\AI\ChatGptPlan\PlanLimitReached;
use App\Services\AI\ChatGptPlan\PlanRefused;
use App\Services\AI\ChatGptPlan\PlanSignInRequired;
use App\Services\AI\ImagesRefused;
use App\Services\AI\PromptImages;
use App\Services\AI\ProviderError;
use App\Services\AI\Providers\AnthropicProvider;
use App\Services\AI\Providers\GeminiProvider;
use App\Services\AI\Providers\GrokProvider;
use App\Services\AI\Providers\OllamaProvider;
use App\Services\AI\Providers\OpenAiProvider;
use App\Services\AI\Providers\OpenrouterProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Ai\ChatGptPlan\Concerns\FakesChatGptPlan;
use Tests\Feature\Concerns\ActivatesGold;
use Tests\TestCase;

/** Pictures travel with a text prompt, each provider in its own format; without them nothing changes. */
class PromptImagesTest extends TestCase
{
    use ActivatesGold;
    use FakesChatGptPlan;
    use RefreshDatabase;

    private const PROMPT = 'What is on these?';

    /** @var list<array{mime: string, data: string}> */
    private const IMAGES = [
        ['mime' => 'image/jpeg', 'data' => 'Zmlyc3Q='],
        ['mime' => 'image/png', 'data' => 'c2Vjb25k'],
    ];

    /** @var list<array{data: array<string, mixed>, timeout: int}> plain requests that went out */
    private array $sent = [];

    /** @var resource|null */
    private $server = null;

    private ?string $router = null;

    protected function setUp(): void
    {
        parent::setUp();

        // OpenRouter and Ollama are GOLD
        $this->activateGold();
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        $this->stopServer();

        parent::tearDown();
    }

    private function stopServer(): void
    {
        if ($this->server !== null) {
            proc_terminate($this->server);
            proc_close($this->server);
            unlink($this->router);
            $this->server = null;
        }
    }

    /** @return array<string, array{string}> */
    public static function providers(): array
    {
        return self::named(['openai', 'grok', 'openrouter', 'anthropic', 'gemini', 'ollama', 'openai_chatgpt']);
    }

    /** @return array<string, array{string}> the ones that talk to their API with a key or an address */
    public static function keyed(): array
    {
        return self::named(['openai', 'grok', 'openrouter', 'anthropic', 'gemini', 'ollama']);
    }

    private static function named(array $names): array
    {
        return array_combine($names, array_map(fn (string $name) => [$name], $names));
    }

    private function model(string $provider): string
    {
        return ['openai' => 'gpt-4o', 'grok' => 'grok-4', 'openrouter' => 'openai/gpt-5.2', 'anthropic' => 'claude-opus-4-8',
            'gemini' => 'gemini-2.5-pro', 'ollama' => 'llama4.1', 'openai_chatgpt' => 'gpt-5.5'][$provider];
    }

    private function integration(string $provider, ?string $baseUrl = null): AiIntegration
    {
        return $provider === AiIntegration::CHATGPT_PLAN ? $this->plan() : new AiIntegration([
            'provider' => $provider, 'name' => 'Test', 'api_key' => 'a-test', 'base_url' => $baseUrl,
            'default_model' => $this->model($provider), 'is_active' => true,
        ]);
    }

    private function provider(string $provider): AiProviderInterface
    {
        return app(AiService::class)->getProvider($this->integration($provider));
    }

    /**
     * The provider with a stream that keeps what it was asked to send instead of going to cURL.
     * The plan streams through Http, so it needs no such thing.
     */
    private function streaming(string $provider): AiProviderInterface
    {
        $fake = match ($provider) {
            'openai' => new class extends OpenAiProvider
            {
                use KeepsStreamedRequests;
            },
            'grok' => new class extends GrokProvider
            {
                use KeepsStreamedRequests;
            },
            'openrouter' => new class extends OpenrouterProvider
            {
                use KeepsStreamedRequests;
            },
            'anthropic' => new class extends AnthropicProvider
            {
                use KeepsStreamedRequests;
            },
            'gemini' => new class extends GeminiProvider
            {
                use KeepsStreamedRequests;
            },
            'ollama' => new class extends OllamaProvider
            {
                use KeepsStreamedRequests;
            },
        };

        return $fake->setIntegration($this->integration($provider));
    }

    /** Every request is answered the way the provider answers a good one. */
    private function answers(string $provider): void
    {
        $answer = match ($provider) {
            'openai', 'grok', 'openrouter' => ['choices' => [['message' => ['content' => 'ok']]]],
            'anthropic' => ['content' => [['type' => 'text', 'text' => 'ok']]],
            'gemini' => ['candidates' => [['content' => ['parts' => [['text' => 'ok']]]]]],
            'ollama' => ['response' => 'ok'],
            'openai_chatgpt' => $this->sse(
                ['type' => 'response.output_item.done', 'item' => ['type' => 'message', 'content' => [['type' => 'output_text', 'text' => 'ok']]]],
                ['type' => 'response.completed', 'response' => ['model' => 'gpt-5.5']],
            ),
        };

        Http::fake(function (Request $request, array $options) use ($answer) {
            $this->sent[] = ['data' => $request->data() ?: json_decode($request->body(), true), 'timeout' => $options['timeout']];

            return Http::response($answer);
        });
    }

    /** @return array<string, mixed> the request body as the provider documents it, or as it was before pictures */
    private function body(string $provider, array $images, bool $stream): array
    {
        $model = $this->model($provider);
        $url = fn (array $image) => "data:{$image['mime']};base64,{$image['data']}";
        $chat = $images === [] ? self::PROMPT : [
            ['type' => 'text', 'text' => self::PROMPT],
            ...array_map(fn (array $image) => ['type' => 'image_url', 'image_url' => ['url' => $url($image)]], $images),
        ];
        $streams = $stream ? ['stream' => true] : [];

        return match ($provider) {
            'openai' => ['model' => $model, 'messages' => [['role' => 'user', 'content' => $chat]]] + $streams + ['temperature' => 0.7],
            'grok', 'openrouter' => ['model' => $model, 'messages' => [['role' => 'user', 'content' => $chat]], 'max_tokens' => 65536, 'temperature' => 0.7] + $streams,
            'anthropic' => ['model' => $model, 'max_tokens' => 128000, 'messages' => [['role' => 'user', 'content' => $images === [] ? self::PROMPT : [
                ...array_map(fn (array $image) => ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $image['mime'], 'data' => $image['data']]], $images),
                ['type' => 'text', 'text' => self::PROMPT],
            ]]]] + $streams,
            'gemini' => [
                'contents' => [['parts' => [
                    ...array_map(fn (array $image) => ['inline_data' => ['mime_type' => $image['mime'], 'data' => $image['data']]], $images),
                    ['text' => self::PROMPT],
                ]]],
                'generationConfig' => ['maxOutputTokens' => 65536, 'temperature' => 0.7],
            ],
            'ollama' => ['model' => $model, 'prompt' => self::PROMPT, 'stream' => $stream, 'options' => ['num_predict' => 65536, 'temperature' => 0.7]]
                + ($images === [] ? [] : ['images' => array_column($images, 'data')]),
        };
    }

    private function assertPlanContent(array $images): void
    {
        $content = [['type' => 'input_text', 'text' => self::PROMPT]];
        foreach ($images as $image) {
            $content[] = ['type' => 'input_image', 'image_url' => "data:{$image['mime']};base64,{$image['data']}", 'detail' => 'auto'];
        }

        $this->assertSame([['type' => 'message', 'role' => 'user', 'content' => $content]], $this->sent[0]['data']['input']);
        $this->assertSame('gpt-5.5', $this->sent[0]['data']['model']);
        $this->assertTrue($this->sent[0]['data']['stream']);
    }

    #[DataProvider('keyed')]
    public function test_an_answer_says_when_the_output_limit_ended_it(string $provider): void
    {
        $answer = fn (?string $reason) => match ($provider) {
            'openai', 'grok', 'openrouter' => ['choices' => [['message' => ['content' => 'ok'], 'finish_reason' => $reason ?? 'stop']]],
            'anthropic' => ['content' => [['type' => 'text', 'text' => 'ok']], 'stop_reason' => $reason ?? 'end_turn'],
            'gemini' => ['candidates' => [['content' => ['parts' => [['text' => 'ok']]], 'finishReason' => $reason ?? 'STOP']]],
            'ollama' => ['response' => 'ok', 'done_reason' => $reason ?? 'stop'],
        };
        $limit = ['anthropic' => 'max_tokens', 'gemini' => 'MAX_TOKENS'][$provider] ?? 'length';
        Http::fakeSequence()->push($answer($limit))->push($answer(null))->push(['usage' => []]);

        $cut = fn () => $this->provider($provider)->generateTextWithUsage(self::PROMPT)['cut'] ?? false;

        $this->assertTrue($cut());
        $this->assertFalse($cut());
        $this->assertFalse($cut(), 'Nothing is said without a reason');
    }

    #[DataProvider('providers')]
    public function test_text_with_pictures_is_sent_in_the_providers_format(string $provider): void
    {
        $this->answers($provider);

        $result = $this->provider($provider)->generateTextWithUsage(self::PROMPT, null, ['images' => self::IMAGES]);
        $this->assertSame('ok', $result['text']);
        $this->assertSame('ok', $this->provider($provider)->generateText(self::PROMPT, null, ['images' => self::IMAGES]));

        $this->assertCount(2, $this->sent);
        if ($provider === AiIntegration::CHATGPT_PLAN) {
            $this->assertPlanContent(self::IMAGES);

            return;
        }

        foreach ($this->sent as $request) {
            $this->assertEquals($this->body($provider, self::IMAGES, false), $request['data']);
        }
        $this->assertSame(json_encode($this->sent[0]['data']), json_encode($this->sent[1]['data']));
    }

    #[DataProvider('providers')]
    public function test_the_stream_sends_the_same_pictures(string $provider): void
    {
        if ($provider === AiIntegration::CHATGPT_PLAN) {
            $this->answers($provider);
            iterator_to_array($this->provider($provider)->generateTextStream(self::PROMPT, null, ['images' => self::IMAGES]), false);
            $this->assertPlanContent(self::IMAGES);

            return;
        }

        $fake = $this->streaming($provider);
        iterator_to_array($fake->generateTextStream(self::PROMPT, null, ['images' => self::IMAGES]), false);

        $this->assertEquals($this->body($provider, self::IMAGES, true), $fake->data);
    }

    #[DataProvider('providers')]
    public function test_plain_text_goes_out_exactly_as_before(string $provider): void
    {
        $this->answers($provider);

        foreach ([[], ['images' => []]] as $options) {
            $this->provider($provider)->generateTextWithUsage(self::PROMPT, null, $options);
            $this->provider($provider)->generateText(self::PROMPT, null, $options);
        }

        if ($provider === AiIntegration::CHATGPT_PLAN) {
            $this->assertPlanContent([]);

            return;
        }

        $this->assertCount(4, $this->sent);
        foreach ($this->sent as $request) {
            // Key order and types too: the body must be the same bytes
            $this->assertSame(json_encode($this->body($provider, [], false)), json_encode($request['data']));
        }

        $fake = $this->streaming($provider);
        iterator_to_array($fake->generateTextStream(self::PROMPT), false);
        $this->assertSame(json_encode($this->body($provider, [], true)), json_encode($fake->data));
    }

    #[DataProvider('providers')]
    public function test_a_refused_request_carries_its_status(string $provider): void
    {
        Http::fake(['*' => Http::response(['error' => ['message' => 'bad picture']], 400)]);

        $message = ['openai' => 'OpenAI Error: bad picture', 'grok' => 'Grok Error: bad picture', 'openrouter' => 'OpenRouter Error: bad picture',
            'anthropic' => 'Anthropic Error: bad picture', 'gemini' => 'Gemini Error: Gemini Error: bad picture', 'ollama' => 'Ollama Error: bad picture'];

        foreach (['generateText', 'generateTextWithUsage'] as $method) {
            $e = $this->failure(fn () => $this->provider($provider)->{$method}(self::PROMPT, null, ['images' => self::IMAGES]));

            if ($provider === AiIntegration::CHATGPT_PLAN) {
                $this->assertInstanceOf(PlanRefused::class, $e);
            } else {
                $this->assertInstanceOf(ProviderError::class, $e);
                $this->assertSame($message[$provider], $e->getMessage());
            }
            $this->assertSame(400, $e->status);
            $this->assertTrue(ImagesRefused::matches($e));
        }
    }

    #[DataProvider('providers')]
    public function test_limits_bad_keys_and_outages_are_not_a_refusal_of_pictures(string $provider): void
    {
        foreach ([401, 402, 403, 404, 408, 429, 500, null] as $status) {
            Http::swap(new Factory);
            Http::preventStrayRequests();
            Http::fake(['*' => $status === null ? Http::failedConnection() : Http::response(['error' => ['message' => 'no']], $status)]);

            $e = $this->failure(fn () => $this->provider($provider)->generateTextWithUsage(self::PROMPT, null, ['images' => self::IMAGES]));

            $this->assertFalse(ImagesRefused::matches($e), 'status '.($status ?? 'none').': '.$e::class);
            if ($provider === AiIntegration::CHATGPT_PLAN) {
                AiIntegration::query()->delete();
            }
        }
    }

    /** A server may repeat the request in its complaint, and the pictures must not end up in logs through it. */
    #[DataProvider('keyed')]
    public function test_an_error_without_a_message_is_cut_short(string $provider): void
    {
        $echo = str_repeat('QUJD', 2000).'THE-TAIL';
        Http::fake(['*' => Http::response(['detail' => [['input' => $echo]]], 400)]);

        foreach (['generateText', 'generateTextWithUsage'] as $method) {
            $e = $this->failure(fn () => $this->provider($provider)->{$method}(self::PROMPT, null, ['images' => self::IMAGES]));

            $this->assertInstanceOf(ProviderError::class, $e);
            // The first 500 characters of the body after the name of the provider
            $this->assertLessThan(550, strlen($e->getMessage()));
            $this->assertStringContainsString('{"detail"', $e->getMessage());
            $this->assertStringNotContainsString('THE-TAIL', $e->getMessage());
        }
    }

    /** A server that does not follow the format must not end the request with an error of PHP */
    #[DataProvider('keyed')]
    public function test_an_error_message_that_is_no_text_is_read_as_a_missing_one(string $provider): void
    {
        foreach ([['reason' => 'no pictures'], 7] as $message) {
            Http::swap(new Factory);
            Http::fake(['*' => Http::response(['error' => ['message' => $message]], 400)]);

            $e = $this->failure(fn () => $this->provider($provider)->generateTextWithUsage(self::PROMPT));

            $this->assertInstanceOf(ProviderError::class, $e);
            $this->assertSame(400, $e->status);
            $this->assertStringContainsString(json_encode(['error' => ['message' => $message]]), $e->getMessage());
        }
    }

    public function test_the_key_of_gemini_is_in_no_message_and_no_log(): void
    {
        $logged = [];
        Log::listen(function ($line) use (&$logged) {
            $logged[] = $line->message.json_encode($line->context, JSON_UNESCAPED_SLASHES);
        });
        // What the HTTP client says about a connection that broke
        Http::fake(fn (Request $request) => throw new ConnectionException("cURL error 28: Operation timed out for {$request->url()}"));
        $gemini = $this->provider('gemini');

        $said = [
            $this->failure(fn () => $gemini->generateText(self::PROMPT))->getMessage(),
            $this->failure(fn () => $gemini->generateTextWithUsage(self::PROMPT, null, ['images' => self::IMAGES]))->getMessage(),
            $this->failure(fn () => $gemini->generateWithImage(self::PROMPT, 'QUJD', 'image/png'))->getMessage(),
            $gemini->testConnection()['message'],
        ];
        $this->assertSame([], $gemini->fetchAvailableModels());
        $said[] = implode("\n", $logged);

        foreach ($said as $text) {
            $this->assertStringContainsString('key=***', $text);
            $this->assertStringNotContainsString('a-test', $text);
        }
    }

    public function test_the_key_of_gemini_is_not_in_the_message_of_a_failed_stream(): void
    {
        $fake = new class extends GeminiProvider
        {
            protected function makeStreamingRequest(string $url, array $data, array $headers = [], int $timeout = 120): \Generator
            {
                yield from [];
                throw new ProviderError("Streaming request failed: no connection to {$url}", 503);
            }
        };
        $fake->setIntegration($this->integration('gemini'));

        $e = $this->failure(fn () => iterator_to_array($fake->generateTextStream(self::PROMPT), false));

        $this->assertInstanceOf(ProviderError::class, $e);
        $this->assertSame(503, $e->status);
        $this->assertStringEndsWith('alt=sse&key=***', $e->getMessage());
        $this->assertNull($e->getPrevious());
    }

    #[DataProvider('providers')]
    public function test_a_refused_stream_carries_its_status(string $provider): void
    {
        if ($provider === AiIntegration::CHATGPT_PLAN) {
            Http::fake(['*' => Http::response(['error' => ['message' => 'bad picture']], 400)]);
            $e = $this->failure(fn () => iterator_to_array($this->provider($provider)->generateTextStream(self::PROMPT, null, ['images' => self::IMAGES]), false));

            $this->assertInstanceOf(PlanRefused::class, $e);
            $this->assertSame(400, $e->status);
            $this->assertTrue(ImagesRefused::matches($e));

            return;
        }

        // Http::fake() does not reach cURL, so the real stream meets a server of our own
        $url = $this->serverAnswering(400, '{"error": {"message": "bad picture"}}');
        $this->app['env'] = 'production';

        $e = $this->failure(fn () => iterator_to_array($this->pointedAt($provider, $url)->generateTextStream(self::PROMPT, null, ['images' => self::IMAGES]), false));

        $this->assertInstanceOf(ProviderError::class, $e);
        $this->assertSame('Streaming request failed with HTTP 400: bad picture', $e->getMessage());
        $this->assertSame(400, $e->status);
        $this->assertTrue(ImagesRefused::matches($e));
    }

    public function test_the_body_of_a_refused_stream_is_cut_and_cleaned(): void
    {
        $this->app['env'] = 'production';
        $ask = fn (string $url) => iterator_to_array($this->pointedAt('openai', $url)->generateTextStream(self::PROMPT), false);
        $base64 = str_repeat('QUJD', 2000);
        $said = fn (string $body, int $status = 400) => $this->failure(fn () => $ask($this->serverAnswering($status, $body)))->getMessage();

        $this->assertSame('Streaming request failed with HTTP 500', $said('', 500));
        $this->assertSame('Streaming request failed with HTTP 404: No endpoints found', $said("No endpoints found\n", 404));
        $this->assertSame('Streaming request failed with HTTP 400: '.str_repeat('a b ', 75), $said(str_repeat('a b ', 5000)));
        // Pictures sent back, the second one cut where the reading stopped
        $first = str_repeat('QUJD', 990);
        $this->assertStringNotContainsString('QUJDQUJD', $said("url: {$first}, url: {$base64}"));

        // An answer that arrives is not an error text
        $this->assertSame(['Hi'], $ask($this->serverAnswering(200, "data: {\"choices\":[{\"delta\":{\"content\":\"Hi\"}}]}\n\n")));
    }

    public function test_a_plan_limit_is_not_a_refusal_but_a_plan_refusal_is(): void
    {
        $this->assertFalse(ImagesRefused::matches(new PlanLimitReached(status: 429)));
        $this->assertTrue(ImagesRefused::matches(new PlanRefused('refused', 400)));
        $this->assertFalse(ImagesRefused::matches(new PlanSignInRequired(401)));
        // The answer itself failed, the request was taken
        $this->assertFalse(ImagesRefused::matches(new PlanRefused('incomplete', 200)));
        // A plan that rests is no judge of pictures, whatever the code
        $this->assertFalse(ImagesRefused::matches(new PlanRefused(AiIntegration::PLAN_BLOCKED, 400)));
        $this->assertFalse(ImagesRefused::matches(new \RuntimeException('something else')));
    }

    public function test_requests_with_pictures_wait_longer(): void
    {
        $with = ['images' => [self::IMAGES[0]]];

        $this->assertSame(120, PromptImages::timeout($with, 30, 'plain'));
        $this->assertSame(30, PromptImages::timeout([], 30, 'plain'));
        $this->assertSame(300, PromptImages::timeout($with, 120, 'stream'));
        $this->assertSame(120, PromptImages::timeout([], 120, 'stream'));
        // A longer wait of the provider's own stays
        $this->assertSame(500, PromptImages::timeout($with, 500, 'plain'));
    }

    #[DataProvider('keyed')]
    public function test_each_provider_waits_longer_for_pictures(string $provider): void
    {
        $this->answers($provider);
        $usual = ['openai' => 30, 'grok' => 30, 'openrouter' => 30, 'anthropic' => 120, 'gemini' => 60, 'ollama' => 30][$provider];

        foreach (['generateText', 'generateTextWithUsage'] as $method) {
            $this->provider($provider)->{$method}(self::PROMPT);
            $this->provider($provider)->{$method}(self::PROMPT, null, ['images' => self::IMAGES]);
        }
        $this->assertSame([$usual, 120, $usual, 120], array_column($this->sent, 'timeout'));

        $fake = $this->streaming($provider);
        iterator_to_array($fake->generateTextStream(self::PROMPT), false);
        $this->assertSame(120, $fake->timeout);
        iterator_to_array($fake->generateTextStream(self::PROMPT, null, ['images' => self::IMAGES]), false);
        $this->assertSame(300, $fake->timeout);
    }

    private function failure(\Closure $call): \Throwable
    {
        try {
            $call();
        } catch (\Throwable $e) {
            return $e;
        }

        $this->fail('The request did not fail.');
    }

    private function pointedAt(string $provider, string $url): AiProviderInterface
    {
        $integration = $this->integration($provider, $url);

        // Gemini's address is fixed in the class
        if ($provider !== 'gemini') {
            return app(AiService::class)->getProvider($integration);
        }

        $gemini = new class extends GeminiProvider
        {
            public string $url;

            protected function getBaseUrl(): string
            {
                return $this->url;
            }
        };
        $gemini->url = $url;

        return $gemini->setIntegration($integration);
    }

    private function serverAnswering(int $status, string $body): string
    {
        $this->stopServer();
        $this->router = tempnam(sys_get_temp_dir(), 'router');
        file_put_contents($this->router, "<?php http_response_code({$status}); echo ".var_export($body, true).';');

        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $address = stream_socket_get_name($socket, false);
        fclose($socket);

        $quiet = ['file', '/dev/null', 'w'];
        $this->server = proc_open([PHP_BINARY, '-S', $address, $this->router], [1 => $quiet, 2 => $quiet], $pipes);

        $port = (int) substr(strrchr($address, ':'), 1);
        for ($try = 0; $try < 200; $try++) {
            if ($open = @fsockopen('127.0.0.1', $port)) {
                fclose($open);

                return "http://{$address}";
            }
            usleep(20_000);
        }

        $this->fail('The test server did not start.');
    }
}

/** For a provider of a test: the stream request is kept and nothing comes back. */
trait KeepsStreamedRequests
{
    public array $data = [];

    public int $timeout = 0;

    protected function makeStreamingRequest(string $url, array $data, array $headers = [], int $timeout = 120): \Generator
    {
        $this->data = $data;
        $this->timeout = $timeout;

        yield from [];
    }
}

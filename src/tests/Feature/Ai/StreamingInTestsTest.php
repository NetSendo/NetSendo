<?php

namespace Tests\Feature\Ai;

use App\Models\AiIntegration;
use App\Services\AI\AiService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Feature\Concerns\ActivatesGold;
use Tests\TestCase;

/** A streamed answer goes past Http::fake() to cURL, so the providers themselves keep tests off the network. */
class StreamingInTestsTest extends TestCase
{
    use ActivatesGold, RefreshDatabase;

    /** A closed port of this machine, so that nothing leaves it even without the guard */
    private const NOWHERE = 'http://127.0.0.1:1';

    protected function setUp(): void
    {
        parent::setUp();

        $this->activateGold();
    }

    /** @return list<string> */
    private function stream(string $provider): array
    {
        $integration = new AiIntegration([
            'provider' => $provider, 'name' => 'Test', 'api_key' => 'a-test', 'base_url' => self::NOWHERE, 'default_model' => 'test', 'is_active' => true,
        ]);

        return iterator_to_array(app(AiService::class)->getProvider($integration)->generateTextStream('Hello', 'test'), false);
    }

    /** @return array<string, array{string}> */
    public static function providers(): array
    {
        $names = ['openai', 'anthropic', 'gemini', 'grok', 'openrouter', 'ollama'];

        return array_combine($names, array_map(fn (string $name) => [$name], $names));
    }

    #[DataProvider('providers')]
    public function test_a_test_cannot_stream_from_a_provider(string $provider): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Attempted a streaming request to [');

        $this->stream($provider);
    }

    public function test_outside_of_tests_the_request_is_made(): void
    {
        $this->app['env'] = 'production';

        // Nobody answers at that address
        $this->assertSame([], $this->stream('ollama'));
    }
}

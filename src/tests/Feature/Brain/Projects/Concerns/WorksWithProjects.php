<?php

namespace Tests\Feature\Brain\Projects\Concerns;

use App\Models\AiBrainSettings;
use App\Models\AiConversation;
use App\Models\AiIntegration;
use App\Models\BrainProject;
use App\Models\BrainProjectResource;
use App\Models\ContactList;
use App\Models\KnowledgeEntry;
use App\Models\Mailbox;
use App\Models\Subscriber;
use App\Models\User;
use App\Services\AI\AiProviderInterface;
use App\Services\AI\AiService;
use App\Services\AI\Providers\AnthropicProvider;
use Closure;
use Generator;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;

/**
 * Shared helpers of the project tests. The test class keeps the user in $this->user.
 */
trait WorksWithProjects
{
    /** The text of every request sent to the fake model, in order. */
    protected array $prompts = [];

    /** @var ?array{0: array<string, string|Closure>, 1: string} what the fake model answers now */
    private ?array $modelReplies = null;

    protected function brainUser(): User
    {
        $user = User::factory()->create(['locale' => 'en']);

        $anthropic = AiIntegration::create([
            'provider' => 'anthropic', 'name' => 'Anthropic', 'api_key' => 'a-test',
            'default_model' => 'claude-sonnet-4-5', 'is_active' => true,
        ]);

        AiBrainSettings::getForUser($user->id)->update([
            'preferred_integration_id' => $anthropic->id,
            'preferred_model' => 'claude-opus-4-8',
        ]);

        return $user;
    }

    protected function project(string $name, array $attributes = []): BrainProject
    {
        $project = BrainProject::create(['user_id' => $this->user->id, 'name' => $name, ...$attributes]);
        $this->forgetProjectCaches();

        return $project;
    }

    protected function listIn(?BrainProject $project, string $name, int $subscribers = 0, array $attributes = []): ContactList
    {
        $list = ContactList::create(['user_id' => $this->user->id, 'name' => $name, 'type' => 'email', ...$attributes]);

        for ($i = 1; $i <= $subscribers; $i++) {
            Subscriber::factory()->create(['user_id' => $this->user->id, 'email' => "reader{$i}.list{$list->id}@example.com"])
                ->contactLists()->attach($list->id, ['status' => 'active', 'subscribed_at' => now()]);
        }

        if ($project) {
            BrainProjectResource::create([
                'brain_project_id' => $project->id, 'user_id' => $project->user_id,
                'resource_type' => 'list', 'resource_id' => $list->id,
            ]);
        }

        $this->forgetProjectCaches();

        return $list;
    }

    /**
     * A second call replaces the replies of the first.
     *
     * @param  array<string, string|Closure(): string>  $replies  a needle in the prompt => the text the model answers
     */
    protected function fakeModel(array $replies, string $default = 'Brain answer'): void
    {
        $registered = $this->modelReplies !== null;
        $this->modelReplies = [$replies, $default];

        // Of two fakes for one address the first one answers, so there is only ever one
        if ($registered) {
            return;
        }

        Http::preventStrayRequests();
        Http::fake([
            'api.anthropic.com/*' => function (Request $request) {
                [$replies, $default] = $this->modelReplies;
                $prompt = collect([$request['system'] ?? null, ...array_column($request['messages'] ?? [], 'content')])
                    ->flatMap(fn ($content) => is_array($content) ? array_column($content, 'text') : [$content])
                    ->filter()
                    ->implode("\n");
                $this->prompts[] = $prompt;

                $text = value(collect($replies)->first(fn ($reply, $needle) => str_contains($prompt, $needle), $default));

                return Http::response([
                    'content' => [['type' => 'text', 'text' => $text]],
                    'usage' => ['input_tokens' => 10, 'output_tokens' => 5],
                ]);
            },
        ]);
    }

    /** Streamed answers come from the fake model too: the real request would leave the process. */
    protected function fakeStreams(): void
    {
        $this->app->instance(AiService::class, new class extends AiService
        {
            public function getProvider(AiIntegration $integration): AiProviderInterface
            {
                return (new class extends AnthropicProvider
                {
                    protected function makeStreamingRequest(string $url, array $data, array $headers = [], int $timeout = 120): Generator
                    {
                        foreach (str_split(Http::post($url, $data)->json('content.0.text'), 6) as $part) {
                            yield 'data: '.json_encode(['type' => 'content_block_delta', 'delta' => ['text' => $part]]);
                        }
                    }
                })->setIntegration($integration);
            }
        });
    }

    /**
     * Send a message over the stream and read the answer to its end.
     *
     * @return list<array<string, mixed>> what the browser receives
     */
    protected function streamed(string $message, array $extra = []): array
    {
        // The route ends the innermost output buffer, which has to be ours
        $sent = '';
        ob_start(function (string $chunk) use (&$sent) {
            $sent .= $chunk;

            return '';
        });
        ob_start();
        $this->actingAs($this->user)->postJson(route('brain.api.chat.stream'), ['message' => $message, ...$extra])
            ->assertOk()->baseResponse->sendContent();
        ob_end_clean();

        return array_map(fn (string $line) => json_decode(substr($line, 6), true), array_values(array_filter(explode("\n\n", $sent))));
    }

    protected function promptWith(string $needle): ?string
    {
        return collect($this->prompts)->first(fn (string $prompt) => str_contains($prompt, $needle));
    }

    protected function conversation(array $attributes = []): AiConversation
    {
        return AiConversation::create([
            'user_id' => $this->user->id, 'channel' => 'web', 'status' => 'active', ...$attributes,
        ]);
    }

    protected function entry(string $title, ?BrainProject $project, string $category = 'company'): KnowledgeEntry
    {
        return KnowledgeEntry::create([
            'user_id' => $this->user->id, 'category' => $category, 'title' => $title, 'content' => $title,
            'brain_project_id' => $project?->id,
        ]);
    }

    protected function mailbox(string $address, array $attributes = []): Mailbox
    {
        return Mailbox::factory()->create([
            'user_id' => $this->user->id, 'from_email' => $address, 'is_active' => true,
            'allowed_types' => [Mailbox::TYPE_BROADCAST], ...$attributes,
        ]);
    }

    /** The fields AiGoal::create needs. */
    protected function goalFields(): array
    {
        return ['user_id' => $this->user->id, 'title' => 'Grow the newsletter'];
    }

    protected function chat(string $message, array $extra = []): TestResponse
    {
        return $this->actingAs($this->user)->postJson(route('brain.api.chat'), ['message' => $message, ...$extra]);
    }

    /** A project of another account. */
    protected function foreignProject(): BrainProject
    {
        return BrainProject::create(['user_id' => User::factory()->create()->id, 'name' => 'Foreign']);
    }

    /** This request cache appears with the class of a later task. The directory clears itself. */
    private function forgetProjectCaches(): void
    {
        $class = 'App\\Services\\Brain\\Projects\\ProjectResources';

        if (class_exists($class)) {
            app()->forgetInstance($class);
        }
    }
}

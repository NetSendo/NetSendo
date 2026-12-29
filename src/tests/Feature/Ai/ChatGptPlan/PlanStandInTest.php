<?php

namespace Tests\Feature\Ai\ChatGptPlan;

use App\Models\AiBrainSettings;
use App\Models\AiConversation;
use App\Models\AiConversationMessage;
use App\Models\AiExecutionLog;
use App\Models\AiIntegration;
use App\Models\ApiKey;
use App\Models\Notification;
use App\Models\User;
use App\Services\AI\AiProviderInterface;
use App\Services\AI\AiService;
use App\Services\AI\ChatGptPlan\PlanException;
use App\Services\AI\ChatGptPlan\PlanLimitReached;
use App\Services\AI\ChatGptPlan\PlanRefused;
use App\Services\AI\ChatGptPlan\PlanSignInRequired;
use App\Services\AI\ChatGptPlan\PlanState;
use App\Services\AI\Providers\OpenAiProvider;
use App\Services\AI\Tools\ResponsesToolFormat;
use App\Services\Brain\Operator\OperatorRefused;
use App\Services\Brain\Operator\OperatorRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Ai\ChatGptPlan\Concerns\FakesChatGptPlan;
use Tests\Feature\Brain\Operator\Concerns\RunsOperatorTasks;
use Tests\TestCase;

/** A plan that stops in the middle of a request: who answers instead, and what is said when nobody can. */
class PlanStandInTest extends TestCase
{
    use FakesChatGptPlan;
    use RefreshDatabase;
    use RunsOperatorTasks;

    private const PLAN_API = 'https://chatgpt.com/backend-api/codex/responses';

    private const RENEWAL = 'https://auth.openai.com/oauth/token';

    private const OPENAI = 'https://api.openai.com/v1/chat/completions';

    private const TALK = '{"requires_agent": false, "agent": null, "intent": "conversation", "task_type": "general"}';

    private const CAMPAIGN = '{"requires_agent": true, "agent": "campaign", "intent": "create a campaign", "task_type": "campaign"}';

    private const LIMIT = ['error' => ['type' => 'usage_limit_reached']];

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeSecond();
        Http::preventStrayRequests();
        $this->withoutVite();
        $this->user = User::factory()->create(['locale' => 'en', 'timezone' => 'Europe/Warsaw']);
        $this->actingAs($this->user);
        // Without this a chat message about a campaign first asks how to work
        AiBrainSettings::getForUser($this->user->id)->update(['work_mode' => 'manual']);
    }

    private function openAi(): AiIntegration
    {
        return AiIntegration::create([
            'provider' => 'openai', 'name' => 'OpenAI', 'api_key' => 'sk-test', 'default_model' => 'gpt-4o', 'is_active' => true,
        ]);
    }

    /**
     * The plan reads what a message is about and then refuses everything else; OpenAI answers.
     *
     * @param  array{array<string, mixed>|string, int}  $refusal  body and status
     */
    private function planStops(array $refusal = [self::LIMIT, 429], string $intent = self::TALK): void
    {
        $answer = fn (string $text) => $this->sse(
            ['type' => 'response.output_text.delta', 'delta' => $text],
            ['type' => 'response.completed', 'response' => ['model' => 'gpt-5.5']],
        );

        Http::fake([
            self::PLAN_API => fn (Request $request) => $this->asksForIntent($request)
                ? Http::response($answer($intent))
                : Http::response(...$refusal),
            self::RENEWAL => Http::response(['error' => 'invalid_grant'], 400),
            self::OPENAI => fn (Request $request) => Http::response([
                'choices' => [['message' => ['content' => $this->asksForIntent($request) ? $intent : 'From OpenAI']]],
                'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5],
            ]),
        ]);
        $this->streamsFromOpenAi();
    }

    private function asksForIntent(Request $request): bool
    {
        return str_contains($request->body(), "Classify the user's intent");
    }

    public function test_a_chat_keeps_one_session_on_both_of_its_paths(): void
    {
        $plan = $this->plan();
        $this->planStops([$this->sse(
            ['type' => 'response.output_text.delta', 'delta' => 'Hi'],
            ['type' => 'response.output_item.done', 'item' => ['type' => 'message', 'content' => [['type' => 'output_text', 'text' => 'Hi']]]],
            ['type' => 'response.completed', 'response' => ['model' => 'gpt-5.5']],
        ), 200]);

        $this->postJson('/brain/api/chat', ['message' => 'Hello there'])->assertOk()->assertJsonPath('message', 'Hi');
        $this->stream();

        $chat = ResponsesToolFormat::session($plan, '', [], 'chat:'.AiConversation::sole()->id);
        $this->assertCount(2, Http::recorded(fn (Request $request) => $request->hasHeader('session_id', $chat)));
    }

    /** OpenAI's own provider with a stream that does not go to cURL, which Http::fake() cannot reach */
    private function streamsFromOpenAi(): void
    {
        $this->app->bind(AiService::class, fn () => new class extends AiService
        {
            public function getProvider(AiIntegration $integration): AiProviderInterface
            {
                return $integration->provider !== 'openai' ? parent::getProvider($integration) : (new class extends OpenAiProvider
                {
                    protected function makeStreamingRequest(string $url, array $data, array $headers = [], int $timeout = 120): \Generator
                    {
                        yield 'data: '.json_encode(['choices' => [['delta' => ['content' => "Streamed by {$data['model']}"]]]]);
                        yield 'data: [DONE]';
                    }
                })->setIntegration($integration);
            }
        });
    }

    private function answer(): AiConversationMessage
    {
        return AiConversation::where('user_id', $this->user->id)->sole()->messages()->where('role', 'assistant')->latest('id')->first();
    }

    /** @return array<string, array{array{array<string, mixed>|string, int}, string}> */
    public static function stops(): array
    {
        return [
            'limit' => [[self::LIMIT, 429], AiIntegration::PLAN_LIMITED],
            'sign in again' => [[[], 401], AiIntegration::PLAN_SIGN_IN],
            'no such access' => [[['error' => ['type' => 'usage_not_included']], 429], AiIntegration::PLAN_SIGN_IN],
            'server not accepted' => [['<html>wall</html>', 403], AiIntegration::PLAN_LIMITED],
        ];
    }

    #[DataProvider('stops')]
    public function test_the_same_message_is_answered_by_the_other_provider(array $refusal, string $status): void
    {
        $this->openAi();
        $plan = $this->plan(['connected_by' => $this->user->id]);
        $this->planStops($refusal);

        $this->postJson('/brain/api/chat', ['message' => 'Hello there'])
            ->assertOk()->assertJsonPath('message', 'From OpenAI')->assertJsonPath('model', 'gpt-4o');

        $this->assertSame(['From OpenAI', 'gpt-4o'], [$this->answer()->content, $this->answer()->model_used]);
        $this->assertSame('gpt-4o', AiExecutionLog::where('action', 'process_message')->sole()->model_used);
        $this->assertSame($status, $plan->fresh()->plan_status);
        $this->assertSame(1, Notification::count());
        // The model of the plan stays with the plan
        Http::assertNotSent(fn (Request $request) => $request->url() === self::OPENAI && $request['model'] !== 'gpt-4o');
    }

    #[DataProvider('stops')]
    public function test_a_stream_that_has_not_begun_comes_from_the_other_provider(array $refusal, string $status): void
    {
        $this->openAi();
        $plan = $this->plan();
        $this->planStops($refusal);

        $sent = $this->stream();

        $this->assertSame('Streamed by gpt-4o', implode('', array_column($sent, 'delta')));
        $this->assertSame(['Streamed by gpt-4o', 'gpt-4o'], [$this->answer()->content, $this->answer()->model_used]);
        $this->assertSame('gpt-4o', AiExecutionLog::where('action', 'stream_message')->sole()->model_used);
        $this->assertSame('gpt-4o', end($sent)['model']);
        $this->assertSame($status, $plan->fresh()->plan_status);
    }

    #[DataProvider('stops')]
    public function test_without_another_provider_the_plan_says_what_happened(array $refusal): void
    {
        $this->plan();
        $this->planStops($refusal);

        $this->postJson('/brain/api/chat', ['message' => 'Hello there'])->assertOk()->assertJsonPath('type', 'error');

        // The limit had no time, and the next try is not the end of it
        $said = $refusal === [self::LIMIT, 429] ? new PlanLimitReached : PlanState::obstacle();
        $this->assertSame($said->getMessage(), $this->answer()->content);
    }

    public function test_a_refusal_that_is_not_about_the_state_of_the_plan_does_not_move_the_request(): void
    {
        $this->openAi();
        $this->plan();
        $this->planStops([[], 503]);

        $this->postJson('/brain/api/chat', ['message' => 'Hello there'])->assertOk()->assertJsonPath('type', 'error');

        $this->assertSame((new PlanRefused('temporary', 503))->getMessage(), $this->answer()->content);
    }

    public function test_a_retry_that_meets_the_limit_again_costs_nobody_an_answer(): void
    {
        $this->openAi();
        $plan = $this->plan(['connected_by' => $this->user->id]);
        $this->planStops();
        $ask = fn () => app(AiService::class)->generateContentWithUsage('Hello', app(AiService::class)->getDefaultIntegration());

        $this->assertSame(['From OpenAI', 'gpt-4o'], [$ask()['text'], $ask()['model']]);
        $this->assertSame(1, Notification::count());

        $this->travel(16)->minutes();
        $this->assertSame($plan->id, app(AiService::class)->getDefaultIntegration()->id);

        $this->assertSame('From OpenAI', $ask()['text']);
        $this->assertSame(1, Notification::count());
        Http::assertSentCount(2 + 1 + 2);
    }

    public function test_plain_text_is_answered_by_the_other_provider_too(): void
    {
        $this->openAi();
        $plan = $this->plan();
        $this->planStops();

        $this->assertSame('From OpenAI', app(AiService::class)->generateContent('Hello', $plan, ['model' => 'gpt-5.5']));
        Http::assertSent(fn (Request $request) => $request->url() === self::OPENAI && $request['model'] === 'gpt-4o');
    }

    public function test_the_brain_model_of_the_user_stands_in_before_the_default(): void
    {
        $this->openAi();
        $chosen = AiIntegration::create([
            'provider' => 'openai', 'name' => 'Second', 'api_key' => 'sk-test-2', 'default_model' => 'gpt-4o', 'is_active' => true,
        ]);
        AiBrainSettings::getForUser($this->user->id)->update([
            'preferred_integration_id' => $chosen->id, 'preferred_model' => 'gpt-4o-mini',
            'model_routing' => ['conversation' => ['integration_id' => $this->plan()->id, 'model' => 'gpt-5.5']],
        ]);
        $this->planStops();

        $this->postJson('/brain/api/chat', ['message' => 'Hello there'])->assertOk()->assertJsonPath('model', 'gpt-4o-mini');
    }

    public function test_an_agent_records_the_model_that_answered(): void
    {
        $this->openAi();
        $this->plan();
        $this->planStops(intent: self::CAMPAIGN);

        $this->postJson('/brain/api/chat', ['message' => 'Create a campaign for this list'])->assertOk();

        $this->assertSame('gpt-4o', $this->answer()->model_used);
        $this->assertSame([], AiExecutionLog::where('action', 'process_message')
            ->where('model_used', 'like', '%'.AiIntegration::PLAN_MODEL_MARK)->pluck('model_used')->all());
    }

    public function test_the_next_message_goes_on_after_the_plan_explained_itself(): void
    {
        $this->plan();
        $this->planStops();

        $sent = $this->stream();

        $conversation = AiConversation::where('user_id', $this->user->id)->sole();
        $this->assertSame((new PlanLimitReached)->getMessage(), implode('', array_column($sent, 'delta')));
        $this->assertSame($conversation->id, end($sent)['conversation_id']);
        $this->assertArrayHasKey('title', end($sent));
        $this->assertArrayNotHasKey('model', end($sent));
    }

    /** @return array<string, array{string, ?string, class-string<PlanException>}> */
    public static function restingPlans(): array
    {
        return [
            'limited' => [AiIntegration::PLAN_LIMITED, null, PlanLimitReached::class],
            'signed out' => [AiIntegration::PLAN_SIGN_IN, null, PlanSignInRequired::class],
            'no such access' => [AiIntegration::PLAN_SIGN_IN, 'not_included', PlanRefused::class],
            'server not accepted' => [AiIntegration::PLAN_LIMITED, 'blocked', PlanRefused::class],
        ];
    }

    #[DataProvider('restingPlans')]
    public function test_a_resting_plan_explains_why_nobody_answers(string $status, ?string $reason, string $class): void
    {
        $this->plan(['plan_status' => $status, 'plan_reason' => $reason, 'plan_limited_until' => now()->addHours(2)]);
        $said = PlanState::obstacle();
        $this->assertInstanceOf($class, $said);

        $this->postJson('/brain/api/chat', ['message' => 'Hello there'])->assertOk()->assertJsonPath('message', $said->getMessage());
        $this->assertStringContainsString(json_encode($said->getMessage()), json_encode($this->stream()));
    }

    public function test_a_plan_that_is_not_meant_to_work_explains_nothing(): void
    {
        $plan = $this->plan(['plan_status' => AiIntegration::PLAN_SIGN_IN]);
        $ask = fn () => $this->postJson('/brain/api/chat', ['message' => 'Hello there'])->assertOk()->json('message');

        config(['netsendo.ai.chatgpt_plan.enabled' => false]);
        $this->assertSame(__('brain.no_ai_integration'), $ask());

        config(['netsendo.ai.chatgpt_plan.enabled' => true]);
        $plan->update(['is_active' => false]);
        $this->assertSame(__('brain.no_ai_integration'), $ask());

        $plan->delete();
        $this->assertSame(__('brain.no_ai_integration'), $ask());
    }

    public function test_the_editors_use_the_default_when_the_chosen_plan_rests(): void
    {
        $plan = $this->plan(['plan_status' => AiIntegration::PLAN_LIMITED, 'plan_limited_until' => now()->addHours(2)]);
        $write = fn () => $this->postJson('/api/templates/ai/generate-content', [
            'prompt' => 'Spring sale', 'block_type' => 'text', 'integration_id' => $plan->id, 'model_id' => 'gpt-5.5',
        ]);
        $this->planStops();

        $write()->assertStatus(422)->assertJsonPath('error', (new PlanLimitReached(now()->addHours(2)))->getMessage());

        $this->openAi();
        $write()->assertOk()->assertJsonPath('content', 'From OpenAI');
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request['model'] === 'gpt-4o');
    }

    public function test_the_editors_offer_a_working_plan_first(): void
    {
        $first = $this->openAi();
        $second = AiIntegration::create(['provider' => 'anthropic', 'name' => 'Anthropic', 'api_key' => 'a-test', 'is_active' => true]);
        $plan = $this->plan();
        $listed = fn () => array_column($this->getJson('/api/ai/active-models')->assertOk()->json('integrations') ?? [], 'id');

        $this->assertSame([$plan->id, $first->id, $second->id], $listed());

        $plan->forceFill(['plan_status' => AiIntegration::PLAN_SIGN_IN])->save();
        $this->assertSame([$first->id, $second->id], $listed());
    }

    public function test_a_task_with_tools_that_cannot_start_says_what_is_wrong_with_the_plan(): void
    {
        Queue::fake();
        $this->setUpOperator();
        AiIntegration::query()->delete();
        $this->plan(['plan_status' => AiIntegration::PLAN_SIGN_IN]);

        try {
            app(OperatorRunner::class)->start($this->owner, $this->conversation, 'Read my mail');
            $this->fail('The task started.');
        } catch (OperatorRefused $e) {
            $this->assertSame('no_model', $e->reason);
            $this->assertInstanceOf(PlanSignInRequired::class, $e->getPrevious());
        }
    }

    public function test_outside_the_panel_the_plan_speaks_to_the_owner(): void
    {
        $owner = User::factory()->create(['locale' => 'pl', 'timezone' => 'America/New_York']);
        AiBrainSettings::getForUser($owner->id)->update(['preferred_language' => 'de']);
        $until = now()->addHours(2);
        $said = fn (string $language, string $zone) => __('ai.chatgpt_plan.errors.limit_until', [
            'time' => $until->copy()->setTimezone($zone)->format('Y-m-d H:i T'),
        ], $language);

        // The panel keeps the language and the zone of the person in front of it
        $this->assertSame($said('en', 'Europe/Warsaw'), (new PlanLimitReached($until))->speakTo($owner)->getMessage());

        auth()->logout();
        $this->assertSame($said('de', 'America/New_York'), (new PlanLimitReached($until))->speakTo($owner)->getMessage());
        $this->assertSame($said('es', 'America/New_York'), (new PlanLimitReached($until))->speakTo($owner, 'es')->getMessage());
    }

    public function test_an_api_key_gets_the_answer_in_the_language_of_its_owner(): void
    {
        auth()->logout();
        $owner = User::factory()->create(['locale' => 'pl', 'timezone' => 'America/New_York']);
        AiBrainSettings::getForUser($owner->id)->update(['preferred_language' => 'de']);
        $until = now()->addHours(2);
        $this->plan(['plan_status' => AiIntegration::PLAN_LIMITED, 'plan_limited_until' => $until]);
        $key = ApiKey::generate($owner->id, 'Agent', ['brain:read', 'brain:write'])['key'];

        $body = $this->withToken($key)->postJson('/api/v1/brain/chat', ['message' => 'Hello there'])->getContent();

        $this->assertStringContainsString(json_encode(__('ai.chatgpt_plan.errors.limit_until', [
            'time' => $until->copy()->setTimezone('America/New_York')->format('Y-m-d H:i T'),
        ], 'de')), $body);
    }
}

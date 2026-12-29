<?php

namespace Tests\Feature\Ai\ChatGptPlan;

use App\Models\AiBrainSettings;
use App\Models\AiConversation;
use App\Models\AiConversationMessage;
use App\Models\AiExecutionLog;
use App\Models\AiIntegration;
use App\Models\AiModel;
use App\Models\User;
use App\Services\AI\AiProviderInterface;
use App\Services\AI\AiService;
use App\Services\AI\ChatGptPlan\PlanLimitReached;
use App\Services\AI\Providers\OpenAiProvider;
use Closure;
use Generator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Feature\Ai\ChatGptPlan\Concerns\FakesChatGptPlan;
use Tests\TestCase;
use Throwable;

/** The ChatGPT plan in the panel: its routes, the general AI routes, the pages and the chat. */
class PlanSettingsTest extends TestCase
{
    use FakesChatGptPlan;
    use RefreshDatabase;

    private const LOGIN = '/settings/chatgpt-plan/login';

    private const PLAN = '/settings/chatgpt-plan';

    private const REVOKE = 'https://auth.openai.com/oauth/revoke';

    private User $admin;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeSecond();
        Http::preventStrayRequests();
        $this->withoutVite();
        $this->admin = User::factory()->create();
        $this->member = User::factory()->create(['admin_user_id' => $this->admin->id]);
        $this->actingAs($this->admin);
    }

    private function fakeOpenAi(array $more = []): void
    {
        Http::fake($more + [
            'https://auth.openai.com/api/accounts/deviceauth/usercode' => Http::response([
                'device_auth_id' => 'device-secret',
                'user_code' => 'ABCD-EFGHI',
                'interval' => 5,
                'expires_at' => now()->addMinutes(15)->toIso8601String(),
            ]),
            'https://auth.openai.com/api/accounts/deviceauth/token' => Http::response([
                'authorization_code' => 'auth-code-secret',
                'code_verifier' => 'verifier-secret',
            ]),
            'https://auth.openai.com/oauth/token' => Http::response([
                'access_token' => $this->jwt(),
                'refresh_token' => 'refresh-test',
            ]),
            'https://chatgpt.com/backend-api/codex/models*' => Http::response([], 500),
            self::REVOKE => Http::response([]),
        ]);
    }

    private function openAi(): AiIntegration
    {
        return AiIntegration::create([
            'provider' => 'openai', 'name' => 'OpenAI', 'api_key' => 'sk-test', 'default_model' => 'gpt-5.2', 'is_active' => true,
        ]);
    }

    /** @return array<string, array{string, string}> */
    public static function planRoutes(): array
    {
        return [
            'start' => ['POST', self::LOGIN],
            'poll' => ['GET', self::LOGIN],
            'cancel' => ['DELETE', self::LOGIN],
            'disconnect' => ['DELETE', self::PLAN],
        ];
    }

    /** @return array<string, array{Closure(AiIntegration): string}> */
    public static function disconnectRoutes(): array
    {
        return [
            'the plan route' => [fn (AiIntegration $plan) => self::PLAN],
            'the general route' => [fn (AiIntegration $plan) => "/settings/ai-integrations/{$plan->id}"],
        ];
    }

    #[DataProvider('planRoutes')]
    public function test_only_an_administrator_uses_the_plan_routes(string $method, string $path): void
    {
        $plan = $this->plan();

        $this->actingAs($this->member)->json($method, $path)->assertForbidden();

        $this->assertModelExists($plan);
        Http::assertNothingSent();
    }

    #[DataProvider('planRoutes')]
    public function test_the_plan_routes_are_gone_with_the_switch_off(string $method, string $path): void
    {
        $plan = $this->plan();
        config(['netsendo.ai.chatgpt_plan.enabled' => false]);

        $this->json($method, $path)->assertNotFound();
        $this->actingAs($this->member)->json($method, $path)->assertNotFound();

        $this->assertModelExists($plan);
        Http::assertNothingSent();
    }

    public function test_a_sign_in_starts_with_a_code(): void
    {
        $this->fakeOpenAi();

        $this->postJson(self::LOGIN)->assertOk()->assertExactJson([
            'user_code' => 'ABCD-EFGHI',
            'page' => config('netsendo.ai.chatgpt_plan.device_page'),
            'interval' => 5,
            'expires_at' => now()->addMinutes(15)->toIso8601String(),
        ]);
    }

    public function test_a_refused_start_says_why(): void
    {
        $this->fakeOpenAi(['https://auth.openai.com/api/accounts/deviceauth/usercode' => Http::response([], 429)]);

        $this->postJson(self::LOGIN)
            ->assertUnprocessable()
            ->assertExactJson(['message' => __('ai.chatgpt_plan.errors.throttled')]);
    }

    public function test_a_finished_sign_in_connects_the_plan_with_its_models(): void
    {
        $this->fakeOpenAi(['https://chatgpt.com/backend-api/codex/models*' => Http::response(['models' => [
            ['slug' => 'gpt-9', 'display_name' => 'GPT-9', 'visibility' => 'list', 'priority' => 1],
        ]])]);
        $this->postJson(self::LOGIN)->assertOk();
        $this->getJson(self::LOGIN)->assertOk()->assertExactJson(['status' => 'pending']);
        $this->assertNull(AiIntegration::chatGptPlan());

        $this->travel(6)->seconds();

        $this->getJson(self::LOGIN)->assertOk()->assertExactJson(['status' => 'connected']);
        $this->assertSame(['gpt-9'], AiIntegration::chatGptPlan()->models()->pluck('model_id')->all());
    }

    public function test_a_model_list_that_cannot_be_stored_does_not_hide_the_connection(): void
    {
        $this->fakeOpenAi(['https://chatgpt.com/backend-api/codex/models*' => Http::response(['models' => [
            ['slug' => 'gpt-9', 'visibility' => 'list'],
        ]])]);
        AiModel::creating(fn () => throw new RuntimeException('internal detail'));
        $this->postJson(self::LOGIN)->assertOk();
        $this->travel(6)->seconds();

        $this->getJson(self::LOGIN)->assertOk()->assertExactJson(['status' => 'connected']);
        $this->assertTrue(AiIntegration::chatGptPlan()->isUsable());
    }

    public function test_a_plan_turned_off_says_who_answers_instead(): void
    {
        $this->openAi();
        $this->plan(['is_active' => false]);

        $this->get('/settings/ai-integrations')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('chatgptPlan.in_use', 'OpenAI'));
    }

    public function test_a_cancelled_sign_in_is_over(): void
    {
        $this->fakeOpenAi();
        $this->postJson(self::LOGIN)->assertOk();

        $this->deleteJson(self::LOGIN)->assertOk()->assertExactJson(['ok' => true]);

        $this->getJson(self::LOGIN)->assertOk()->assertExactJson(['status' => 'expired']);
    }

    /** Without counters of their own the questions about one code would use up the starts. */
    public function test_waiting_for_a_code_does_not_use_up_the_starts(): void
    {
        $this->fakeOpenAi();

        for ($i = 0; $i < 10; $i++) {
            $this->getJson(self::LOGIN)->assertOk();
        }
        for ($i = 0; $i < 6; $i++) {
            $this->postJson(self::LOGIN)->assertOk();
        }

        $this->postJson(self::LOGIN)->assertTooManyRequests();
        $this->getJson(self::LOGIN)->assertOk();
    }

    #[DataProvider('disconnectRoutes')]
    public function test_disconnecting_revokes_the_sign_in_and_leaves_nothing_behind(Closure $path): void
    {
        $plan = $this->plan();
        $plan->models()->create(['model_id' => 'gpt-5.5', 'display_name' => 'GPT-5.5', 'is_custom' => false]);
        $other = $this->openAi();
        foreach ([$this->admin, $this->member] as $user) {
            AiBrainSettings::getForUser($user->id)
                ->update(['preferred_integration_id' => $plan->id, 'preferred_model' => 'gpt-5.5']);
        }
        $stranger = User::factory()->create();
        AiBrainSettings::getForUser($stranger->id)
            ->update(['preferred_integration_id' => $other->id, 'preferred_model' => 'gpt-5.2']);

        $duringRevoke = null;
        $this->fakeOpenAi([self::REVOKE => function () use ($plan, &$duringRevoke) {
            $duringRevoke = [
                'lock free' => Cache::lock("chatgpt-plan-renew:{$plan->id}", 5)->get(),
                'row there' => AiIntegration::whereKey($plan->id)->exists(),
            ];

            return Http::response([]);
        }]);

        $this->assertTrue($this->deleteJson($path($plan))->baseResponse->getStatusCode() < 400);

        $this->assertSame(['lock free' => false, 'row there' => true], $duringRevoke);
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request->url() === self::REVOKE && $request['token'] === 'refresh-test');
        $this->assertModelMissing($plan);
        $this->assertSame(0, AiModel::where('ai_integration_id', $plan->id)->count());
        foreach ([$this->admin, $this->member] as $user) {
            $settings = AiBrainSettings::getForUser($user->id);
            $this->assertNull($settings->preferred_integration_id);
            $this->assertNull($settings->preferred_model);
        }
        $this->assertSame($other->id, AiBrainSettings::getForUser($stranger->id)->preferred_integration_id);
        $this->assertSame('gpt-5.2', AiBrainSettings::getForUser($stranger->id)->preferred_model);
        $this->assertTrue(Cache::lock("chatgpt-plan-renew:{$plan->id}", 5)->get(), 'The lock was not given back.');
    }

    #[DataProvider('disconnectRoutes')]
    public function test_a_failed_revoke_does_not_keep_the_plan(Closure $path): void
    {
        $plan = $this->plan();
        $this->fakeOpenAi([self::REVOKE => Http::response([], 500)]);

        $this->assertTrue($this->deleteJson($path($plan))->baseResponse->getStatusCode() < 400);

        $this->assertModelMissing($plan);
    }

    #[DataProvider('disconnectRoutes')]
    public function test_a_lock_that_is_never_free_does_not_keep_the_plan(Closure $path): void
    {
        Sleep::fake(syncWithCarbon: true);
        $plan = $this->plan();
        $this->fakeOpenAi();
        $this->assertTrue(Cache::lock("chatgpt-plan-renew:{$plan->id}", 3600)->get());

        $this->assertTrue($this->deleteJson($path($plan))->baseResponse->getStatusCode() < 400);

        $this->assertModelMissing($plan);
        Http::assertSentCount(1);
    }

    public function test_disconnecting_without_a_plan_is_fine(): void
    {
        $this->deleteJson(self::PLAN)->assertOk()->assertExactJson(['ok' => true]);
    }

    /** Every general route that touches a row, as method, the end of its path and what it takes */
    public static function generalRoutes(): array
    {
        return [
            'update' => ['PUT', '', ['name' => 'Mine']],
            'destroy' => ['DELETE', '', []],
            'test' => ['POST', '/test', []],
            'models' => ['GET', '/models', []],
            'add a model' => ['POST', '/models', ['model_id' => 'gpt-mine', 'display_name' => 'Mine']],
            'remove a model' => ['DELETE', '/models/{model}', []],
        ];
    }

    #[DataProvider('generalRoutes')]
    public function test_the_general_routes_leave_the_plan_to_an_administrator_and_the_switch(string $method, string $end, array $data): void
    {
        $plan = $this->plan();
        $model = $plan->models()->create(['model_id' => 'gpt-own', 'display_name' => 'Own', 'is_custom' => true]);
        $before = $plan->refresh()->getRawOriginal();
        $path = "/settings/ai-integrations/{$plan->id}".str_replace('{model}', (string) $model->id, $end);

        $this->actingAs($this->member)->json($method, $path, $data)->assertForbidden();
        config(['netsendo.ai.chatgpt_plan.enabled' => false]);
        $this->actingAs($this->admin)->json($method, $path, $data)->assertNotFound();

        $this->assertSame($before, $plan->refresh()->getRawOriginal());
        $this->assertSame(['gpt-own'], $plan->models()->pluck('model_id')->all());
        Http::assertNothingSent();
    }

    public function test_an_administrator_reads_the_models_of_the_account_again(): void
    {
        $plan = $this->plan();
        $plan->models()->create(['model_id' => 'gpt-5.5', 'display_name' => 'GPT-5.5', 'is_custom' => false]);
        Http::fake(['https://chatgpt.com/backend-api/codex/models*' => Http::sequence()
            ->push('', 500)
            ->push(['models' => [['slug' => 'gpt-9', 'display_name' => 'GPT-9', 'visibility' => 'list']]])]);
        $fetch = fn () => $this->getJson("/settings/ai-integrations/{$plan->id}/models")->assertOk();

        // The configured list does not take the place of what the account offered
        $fetch()->assertExactJson(['success' => false, 'models' => [['model_id' => 'gpt-5.5', 'display_name' => 'GPT-5.5', 'is_custom' => false]]]);
        $this->assertSame(['gpt-5.5'], $plan->models()->pluck('model_id')->all());

        $fetch()->assertExactJson(['success' => true, 'models' => [['model_id' => 'gpt-9', 'display_name' => 'GPT-9', 'is_custom' => false]]]);
        $this->assertSame('gpt-9', $plan->fresh()->default_model);
    }

    public function test_a_member_changes_the_other_providers_as_before(): void
    {
        $this->actingAs($this->member);
        $other = $this->openAi();
        $this->put("/settings/ai-integrations/{$other->id}", ['name' => 'Ours', 'base_url' => 'https://ai.example.com'])->assertRedirect();
        $this->assertSame(['Ours', 'https://ai.example.com'], [$other->refresh()->name, $other->base_url]);
        $this->delete("/settings/ai-integrations/{$other->id}")->assertRedirect();
        $this->assertModelMissing($other);
    }

    public function test_the_general_update_gives_the_plan_no_key_and_no_address(): void
    {
        $plan = $this->plan();

        $this->put("/settings/ai-integrations/{$plan->id}", [
            'name' => 'Our plan',
            'api_key' => 'sk-test',
            'base_url' => 'https://ai.example.com',
            'default_model' => 'gpt-6-luna',
            'max_tokens_small' => 1000,
            'max_tokens_large' => 9000,
            'is_active' => false,
            'plan_status' => AiIntegration::PLAN_SIGN_IN,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $plan->refresh();
        $this->assertNull($plan->getRawOriginal('api_key'));
        $this->assertNull($plan->base_url);
        $this->assertSame(
            ['Our plan', 'gpt-6-luna', 1000, 9000, false, AiIntegration::PLAN_CONNECTED],
            [$plan->name, $plan->default_model, $plan->max_tokens_small, $plan->max_tokens_large, $plan->is_active, $plan->plan_status],
        );
    }

    public function test_the_settings_page_describes_the_plan_without_its_secrets(): void
    {
        $this->openAi();
        $plan = $this->plan([
            'plan_status' => AiIntegration::PLAN_LIMITED,
            'plan_limited_until' => now()->addHour(),
        ]);

        foreach ([[$this->admin, true], [$this->member, false]] as [$user, $canConnect]) {
            $page = $this->actingAs($user)->get('/settings/ai-integrations')->assertOk()
                ->assertInertia(fn (AssertableInertia $page) => $page
                    ->where('chatgptPlan', [
                        'enabled' => true,
                        'can_connect' => $canConnect,
                        'page' => config('netsendo.ai.chatgpt_plan.device_page'),
                        'in_use' => 'OpenAI',
                    ])
                    ->where('integrationsMap.openai_chatgpt.plan_status', AiIntegration::PLAN_LIMITED));

            $this->assertNoSecrets($plan, $page->getContent());
        }
    }

    public function test_nothing_stands_in_for_a_plan_that_works_or_is_not_there(): void
    {
        $this->openAi();
        $inUse = fn () => $this->get('/settings/ai-integrations')->assertOk()->inertiaProps('chatgptPlan.in_use');

        $this->assertNull($inUse());

        $this->plan();
        $this->assertNull($inUse());
    }

    public function test_the_settings_page_opens_with_the_switch_off_and_a_plan_in_the_database(): void
    {
        $plan = $this->plan();
        config(['netsendo.ai.chatgpt_plan.enabled' => false]);

        $page = $this->get('/settings/ai-integrations')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('chatgptPlan.enabled', false)
                ->missing('providers.openai_chatgpt'));

        $this->assertNoSecrets($plan, $page->getContent());
    }

    public function test_brain_offers_the_plan_in_every_state_but_not_with_the_switch_off(): void
    {
        $other = $this->openAi();
        $plan = $this->plan();
        $listed = fn () => array_column($this->get('/brain/settings')->assertOk()->inertiaProps('aiIntegrations'), 'id');

        foreach ([AiIntegration::PLAN_LIMITED, AiIntegration::PLAN_SIGN_IN] as $status) {
            $plan->forceFill(['plan_status' => $status, 'plan_limited_until' => now()->addHour()])->save();
            $this->assertEqualsCanonicalizing([$other->id, $plan->id], $listed());
        }

        config(['netsendo.ai.chatgpt_plan.enabled' => false]);
        $this->assertSame([$other->id], $listed());
    }

    public function test_the_chat_shows_what_the_plan_says_when_it_refuses(): void
    {
        $this->plan();
        $refusal = new PlanLimitReached(now()->addHour());
        $this->answerWith(function () use ($refusal) {
            throw $refusal;
            yield;
        });

        $sent = $this->stream();

        $answer = $this->answer();
        $this->assertSame($refusal->getMessage(), $answer->content);
        $this->assertSame('gpt-5.5 (ChatGPT plan)', $answer->model_used);
        // The person who waits sees it too, not only the one who opens the conversation again
        $this->assertSame($refusal->getMessage(), implode('', array_column($sent, 'delta')));
    }

    public function test_a_refusal_in_the_middle_of_an_answer_keeps_what_was_said(): void
    {
        $this->plan();
        $this->answerWith(function () {
            yield 'The first half';
            throw new PlanLimitReached;
        });

        $sent = $this->stream();

        $this->assertSame('The first half', $this->answer()->content);
        $this->assertSame('The first half', implode('', array_column($sent, 'delta')));
    }

    public function test_any_other_failure_of_the_stream_stays_the_general_message(): void
    {
        $this->plan();
        $this->answerWith(function () {
            throw new RuntimeException('internal detail');
            yield;
        });

        $sent = $this->stream();

        $this->assertSame(__('brain.processing_error'), $this->answer()->content);
        $this->assertSame([], array_column($sent, 'delta'));
    }

    public function test_a_streamed_answer_is_recorded_under_the_name_of_the_plan(): void
    {
        $this->plan();
        $this->answerWith(fn () => yield 'Hello');

        $this->stream();

        $this->assertSame('gpt-5.5 (ChatGPT plan)', $this->answer()->model_used);
        $this->assertSame('gpt-5.5 (ChatGPT plan)', AiExecutionLog::where('action', 'stream_message')->sole()->model_used);
    }

    public function test_an_answer_in_one_piece_is_recorded_under_the_model_the_provider_used(): void
    {
        $this->plan();
        $this->answerWith(fn () => yield 'Hello');

        $this->postJson('/brain/api/chat', ['message' => 'Hello there'])->assertOk();

        $this->assertSame('gpt-6-luna (ChatGPT plan)', $this->answer()->model_used);
        $this->assertSame('gpt-6-luna (ChatGPT plan)', AiExecutionLog::where('action', 'process_message')->sole()->model_used);
    }

    public function test_an_agents_answer_is_recorded_under_the_name_of_the_plan(): void
    {
        $this->plan();
        AiBrainSettings::getForUser($this->admin->id)->update(['work_mode' => 'manual']);
        $this->answerWith(
            fn () => yield 'Hello',
            '{"requires_agent": true, "agent": "campaign", "intent": "create a campaign", "task_type": "campaign"}',
        );

        $this->postJson('/brain/api/chat', ['message' => 'Create a campaign for this list'])->assertOk();

        $this->assertStringEndsWith(AiIntegration::PLAN_MODEL_MARK, $this->answer()->model_used);
        $this->assertSame([], AiExecutionLog::where('tokens_input', '>', 0)
            ->where('model_used', 'not like', '%'.AiIntegration::PLAN_MODEL_MARK)->pluck('action')->all());
    }

    public function test_an_answer_in_one_piece_shows_what_the_plan_says_when_it_refuses(): void
    {
        $this->plan();
        $refusal = new PlanLimitReached(now()->addHour());
        $this->answerWith(fn () => yield 'Hello', failure: $refusal);

        $this->postJson('/brain/api/chat', ['message' => 'Hello there'])
            ->assertOk()
            ->assertJsonPath('type', 'error')
            ->assertJsonPath('message', $refusal->getMessage());

        $this->assertSame($refusal->getMessage(), $this->answer()->content);
    }

    public function test_any_other_failure_of_an_answer_in_one_piece_stays_the_general_message(): void
    {
        $this->plan();
        $this->answerWith(fn () => yield 'Hello', failure: new RuntimeException('internal detail'));

        $this->postJson('/brain/api/chat', ['message' => 'Hello there'])
            ->assertOk()
            ->assertJsonPath('message', __('brain.processing_error'));

        $this->assertSame(__('brain.processing_error'), $this->answer()->content);
    }

    public function test_a_model_of_the_plan_does_not_go_to_the_provider_that_stands_in(): void
    {
        $other = $this->openAi();
        $plan = $this->plan();
        $settings = AiBrainSettings::getForUser($this->admin->id);
        $settings->update(['model_routing' => ['campaign' => ['integration_id' => $plan->id, 'model' => 'gpt-6-luna']]]);
        $chosen = function () use ($settings): array {
            [$integration, $model] = $settings->refresh()->aiFor('campaign');

            return [$integration?->id, $model];
        };

        $this->assertSame([$plan->id, 'gpt-6-luna'], $chosen());

        $plan->forceFill(['plan_status' => AiIntegration::PLAN_LIMITED, 'plan_limited_until' => now()->addHour()])->save();
        $this->assertSame([$other->id, null], $chosen());

        // The Brain integration comes with the model chosen for it
        $settings->update(['preferred_integration_id' => $other->id, 'preferred_model' => 'gpt-5-mini']);
        $this->assertSame([$other->id, 'gpt-5-mini'], $chosen());

        $plan->delete();
        $this->assertSame([$other->id, 'gpt-5-mini'], $chosen());
    }

    public function test_a_model_without_an_integration_is_used_on_the_brain_integration(): void
    {
        $other = $this->openAi();
        $settings = AiBrainSettings::getForUser($this->admin->id);
        $settings->update([
            'preferred_integration_id' => $other->id,
            'preferred_model' => 'gpt-5-mini',
            'model_routing' => ['campaign' => ['integration_id' => null, 'model' => 'o3-mini']],
        ]);

        [$integration, $model] = $settings->aiFor('campaign');

        $this->assertSame([$other->id, 'o3-mini'], [$integration->id, $model]);
    }

    /** Another provider in place of the plan's: $stream answers a stream, "Hello" (or $failure) everything else. */
    private function answerWith(
        Closure $stream,
        string $classification = '{"requires_agent": false, "agent": null, "intent": "conversation", "task_type": "general"}',
        ?Throwable $failure = null,
    ): void {
        $provider = new class($stream, $classification, $failure) extends OpenAiProvider
        {
            public function __construct(private readonly Closure $stream, private readonly string $classification, private readonly ?Throwable $failure)
            {
            }

            public function generateTextWithUsage(string $prompt, ?string $model = null, array $options = []): array
            {
                if ($this->failure !== null) {
                    throw $this->failure;
                }

                return [
                    'text' => str_contains($prompt, "Classify the user's intent") ? $this->classification : 'Hello',
                    'tokens_input' => 10,
                    'tokens_output' => 5,
                    'model' => 'gpt-6-luna (ChatGPT plan)',
                ];
            }

            public function generateTextStream(string $prompt, ?string $model = null, array $options = []): Generator
            {
                return ($this->stream)();
            }
        };

        $this->app->instance(AiService::class, new class($provider) extends AiService
        {
            public function __construct(private readonly OpenAiProvider $provider)
            {
            }

            public function getProvider(AiIntegration $integration): AiProviderInterface
            {
                return $this->provider->setIntegration($integration);
            }
        });
    }

    private function answer(): AiConversationMessage
    {
        return AiConversation::where('user_id', $this->admin->id)->sole()->messages()->where('role', 'assistant')->sole();
    }

    private function assertNoSecrets(AiIntegration $plan, string $body): void
    {
        foreach ([$plan->oauth_access_token, $plan->oauth_refresh_token, 'acc-test'] as $secret) {
            $this->assertStringNotContainsString($secret, $body);
        }
        // Nor the encrypted values
        foreach (['oauth_access_token', 'oauth_refresh_token', 'oauth_account_id', 'oauth_residency'] as $column) {
            $this->assertStringNotContainsString($column, $body);
        }
    }
}

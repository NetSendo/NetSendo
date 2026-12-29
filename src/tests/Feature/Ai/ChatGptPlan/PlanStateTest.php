<?php

namespace Tests\Feature\Ai\ChatGptPlan;

use App\Models\AiIntegration;
use App\Models\User;
use App\Services\AI\AiCostEstimator;
use App\Services\AI\AiService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;
use Tests\Feature\Ai\ChatGptPlan\Concerns\FakesChatGptPlan;
use Tests\TestCase;

/**
 * The ChatGPT plan as a state on an AI integration: when it counts as usable and which
 * integration is picked by default.
 */
class PlanStateTest extends TestCase
{
    use FakesChatGptPlan;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
    }

    private function openAi(): AiIntegration
    {
        return AiIntegration::create(['provider' => 'openai', 'name' => 'OpenAI', 'api_key' => 'sk-test', 'is_active' => true]);
    }

    private function defaultProvider(): ?string
    {
        return app(AiService::class)->getDefaultIntegration()?->provider;
    }

    public function test_a_working_plan_is_the_default_before_an_older_api_key(): void
    {
        $openai = $this->openAi();
        $plan = $this->plan();

        $this->assertLessThan($plan->id, $openai->id);
        $this->assertTrue($plan->isUsable());
        $this->assertSame(AiIntegration::CHATGPT_PLAN, $this->defaultProvider());
        $this->assertSame($plan->id, AiIntegration::chatGptPlan()?->id);
    }

    public function test_a_plan_that_needs_a_new_sign_in_is_not_used(): void
    {
        $this->openAi();
        $plan = $this->plan(['plan_status' => AiIntegration::PLAN_SIGN_IN]);

        $this->assertSame('openai', $this->defaultProvider());
        $this->assertFalse($plan->isUsable());
        $this->assertSame(['openai'], AiIntegration::usable()->pluck('provider')->all());
    }

    public function test_a_plan_without_a_refresh_token_is_neither_usable_nor_configured(): void
    {
        $plan = $this->plan(['oauth_refresh_token' => null]);

        $this->assertFalse($plan->isUsable());
        $this->assertSame(0, AiIntegration::usable()->count());
        $this->assertSame(0, AiIntegration::configured()->count());
        $this->assertNull($this->defaultProvider());
    }

    public function test_a_limited_plan_comes_back_after_the_limit(): void
    {
        $this->openAi();
        $plan = $this->plan([
            'plan_status' => AiIntegration::PLAN_LIMITED,
            'plan_limited_until' => now()->addMinutes(10),
        ]);

        $this->assertFalse($plan->isUsable());
        $this->assertSame(['openai'], AiIntegration::usable()->pluck('provider')->all());
        $this->assertSame('openai', $this->defaultProvider());

        // The very second the limit ends counts as after it, in the model and in the query alike
        $this->travelTo($plan->plan_limited_until);

        $this->assertTrue($plan->isUsable());
        $this->assertContains(AiIntegration::CHATGPT_PLAN, AiIntegration::usable()->pluck('provider')->all());
        $this->assertSame(AiIntegration::CHATGPT_PLAN, $this->defaultProvider());
    }

    public function test_a_limit_without_a_time_is_not_over(): void
    {
        $plan = $this->plan(['plan_status' => AiIntegration::PLAN_LIMITED]);

        $this->assertFalse($plan->isUsable());
        $this->assertSame(0, AiIntegration::usable()->count());
    }

    public function test_the_switch_hides_the_provider_and_keeps_the_row(): void
    {
        $this->openAi();
        $plan = $this->plan();
        $this->assertArrayHasKey(AiIntegration::CHATGPT_PLAN, AiIntegration::getProviders());

        config(['netsendo.ai.chatgpt_plan.enabled' => false]);

        $this->assertArrayNotHasKey(AiIntegration::CHATGPT_PLAN, AiIntegration::getProviders());
        $this->assertFalse($plan->isUsable());
        $this->assertSame(['openai'], AiIntegration::usable()->pluck('provider')->all());
        $this->assertSame('openai', $this->defaultProvider());
        $this->assertSame('refresh-test', $plan->refresh()->oauth_refresh_token);
    }

    public function test_the_pages_that_list_models_still_open_with_the_switch_off(): void
    {
        $this->plan();
        config(['netsendo.ai.chatgpt_plan.enabled' => false]);
        $this->withoutVite()->actingAs(User::factory()->create());

        $this->get(route('brain.settings'))->assertOk();
        $this->get(route('settings.ai-integrations.index'))->assertOk();
        $this->getJson(route('api.ai.active-models'))->assertOk()->assertJsonCount(0, 'integrations');
    }

    public function test_the_tokens_never_leave_the_model_and_are_encrypted_at_rest(): void
    {
        $plan = $this->plan(['oauth_residency' => 'no_constraint']);
        $access = $plan->oauth_access_token;

        foreach (['oauth_access_token', 'oauth_refresh_token', 'oauth_account_id', 'oauth_residency'] as $field) {
            $this->assertArrayNotHasKey($field, $plan->toArray());
            $this->assertStringNotContainsString($field, $plan->toJson());
        }
        foreach ([$access, 'refresh-test', 'acc-test'] as $value) {
            $this->assertStringNotContainsString($value, $plan->toJson());
        }

        // The page tells why the plan rests
        $this->assertArrayHasKey('plan_reason', $plan->toArray());

        $row = DB::table('ai_integrations')->where('id', $plan->id)->first();
        $this->assertNotSame($access, $row->oauth_access_token);
        $this->assertNotSame('refresh-test', $row->oauth_refresh_token);
        $this->assertSame('refresh-test', $plan->oauth_refresh_token);
    }

    public function test_the_tokens_cannot_be_mass_assigned(): void
    {
        $plan = $this->plan();

        $plan->update(['oauth_refresh_token' => 'other', 'plan_status' => AiIntegration::PLAN_SIGN_IN, 'plan_reason' => 'blocked']);

        $this->assertSame('refresh-test', $plan->refresh()->oauth_refresh_token);
        $this->assertNull($plan->plan_reason);
        $this->assertSame(AiIntegration::PLAN_CONNECTED, $plan->plan_status);
    }

    public function test_usage_on_the_plan_costs_nothing(): void
    {
        $plan = $this->plan();
        $openai = $this->openAi();

        $this->assertSame('gpt-5.5 (ChatGPT plan)', $plan->usageModel('gpt-5.5'));
        $this->assertSame(0.0, AiCostEstimator::estimate($plan->usageModel('gpt-5.5'), 1_000_000, 1_000_000));
        $this->assertSame('gpt-5.5', $openai->usageModel('gpt-5.5'));
        $this->assertNull($plan->usageModel(null));
    }

    public function test_the_key_form_does_not_accept_the_plan(): void
    {
        $this->actingAs(User::factory()->create())
            ->post(route('settings.ai-integrations.store'), [
                'provider' => AiIntegration::CHATGPT_PLAN,
                'name' => 'ChatGPT',
            ])
            ->assertSessionHasErrors('provider');

        $this->assertSame(0, AiIntegration::count());
    }

    public function test_the_provider_entry_and_its_models_come_from_the_configuration(): void
    {
        $provider = AiIntegration::getProviders()[AiIntegration::CHATGPT_PLAN];

        $this->assertSame('ChatGPT', $provider['name']);
        $this->assertFalse($provider['requires_api_key']);
        $this->assertSame('device_code', $provider['auth']);
        $this->assertSame(config('netsendo.ai.chatgpt_plan.api_url'), $provider['default_base_url']);
        $this->assertNull(AiIntegration::featureForProvider(AiIntegration::CHATGPT_PLAN));
        $this->assertSame(
            ['gpt-6.3-astra', 'gpt-6.2-sol', 'gpt-6.1-terra', 'gpt-6-luna', 'gpt-5.6-luna'],
            array_column(AiIntegration::getDefaultModels(AiIntegration::CHATGPT_PLAN), 'model_id')
        );
    }

    public function test_the_model_picker_lists_the_signed_in_plan(): void
    {
        $plan = $this->plan();

        $this->actingAs(User::factory()->create())
            ->getJson(route('api.ai.active-models'))
            ->assertOk()
            ->assertJsonPath('integrations.0.id', $plan->id)
            ->assertJsonPath('integrations.0.provider', AiIntegration::CHATGPT_PLAN);
    }

    public function test_the_brain_settings_list_the_plan_and_no_inactive_ollama(): void
    {
        $plan = $this->plan();
        AiIntegration::create(['provider' => 'ollama', 'name' => 'Local', 'is_active' => false]);

        $this->withoutVite()->actingAs(User::factory()->create())
            ->get(route('brain.settings'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('aiIntegrations', 1)
                ->where('aiIntegrations.0.id', $plan->id));
    }
}

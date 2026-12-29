<?php

namespace App\Http\Controllers;

use App\Models\AiIntegration;
use App\Models\AiModel;
use App\Services\AI\AiService;
use App\Services\AI\ChatGptPlan\PlanModels;
use App\Services\AI\ChatGptPlan\PlanTokens;
use App\Services\LicenseService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class AiIntegrationController extends Controller
{
    public function __construct(
        protected AiService $aiService
    ) {}

    /**
     * Display the AI integrations settings page.
     */
    public function index(Request $request)
    {
        $integrations = AiIntegration::with('models')->get();
        $providers = AiIntegration::getProviders();

        // Attach the curated default model list to each provider so the page
        // renders the same catalog as the backend (single source of truth).
        foreach ($providers as $key => &$provider) {
            $provider['default_models'] = AiIntegration::getDefaultModels($key);
            // GOLD feature the provider needs (OpenRouter, Ollama), null when SILVER has it
            $provider['required_feature'] = AiIntegration::featureForProvider($key)?->value;
        }
        unset($provider);

        // Group integrations by provider
        $integrationsMap = $integrations->keyBy('provider');
        $plan = $integrationsMap->get(AiIntegration::CHATGPT_PLAN);

        return Inertia::render('Settings/AiIntegrations/Index', [
            'integrations' => $integrations,
            'integrationsMap' => $integrationsMap,
            'providers' => $providers,
            'chatgptPlan' => [
                'enabled' => AiIntegration::chatGptPlanEnabled(),
                'can_connect' => $request->user()->isAdmin(),
                'page' => config('netsendo.ai.chatgpt_plan.device_page'),
                // Who answers while the connected plan cannot
                'in_use' => $plan && !$plan->planWorks() ? $this->aiService->getDefaultIntegration()?->name : null,
            ],
        ]);
    }

    /**
     * Get list of all providers with their configurations.
     */
    public function providers()
    {
        $providers = AiIntegration::getProviders();

        // Add default models to each provider
        foreach ($providers as $key => &$provider) {
            $provider['default_models'] = AiIntegration::getDefaultModels($key);
            $provider['required_feature'] = AiIntegration::featureForProvider($key)?->value;
        }
        unset($provider);

        return response()->json($providers);
    }

    /**
     * Store a new AI integration.
     */
    public function store(Request $request)
    {
        // The ChatGPT plan is connected by signing in, never through this form
        $providers = array_values(array_diff(
            array_keys(AiIntegration::getProviders()),
            [AiIntegration::CHATGPT_PLAN]
        ));

        $validated = $request->validate([
            'provider' => ['required', 'string', Rule::in($providers)],
            'name' => ['required', 'string', 'max:255'],
            'api_key' => ['nullable', 'string'],
            'base_url' => ['nullable', 'url', 'max:500'],
            'default_model' => ['nullable', 'string', 'max:255'],
            'max_tokens_small' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'max_tokens_large' => ['nullable', 'integer', 'min:1', 'max:1000000'],
        ]);

        // OpenRouter and Ollama are GOLD ("advanced AI")
        if ($feature = AiIntegration::featureForProvider($validated['provider'])) {
            app(LicenseService::class)->ensureAllows($feature);
        }

        // Check if integration for this provider already exists
        $existing = AiIntegration::where('provider', $validated['provider'])->first();
        if ($existing) {
            return back()->withErrors([
                'provider' => 'Integracja z tym dostawcą już istnieje. Edytuj istniejącą zamiast tworzyć nową.',
            ]);
        }

        $integration = AiIntegration::create([
            'provider' => $validated['provider'],
            'name' => $validated['name'],
            'api_key' => $validated['api_key'] ?? null,
            'base_url' => $validated['base_url'] ?? null,
            'default_model' => $validated['default_model'] ?? null,
            'max_tokens_small' => $validated['max_tokens_small'] ?? 2000,
            'max_tokens_large' => $validated['max_tokens_large'] ?? 50000,
            'is_active' => true,
        ]);

        // Default models are injected at read time by AiIntegration::availableModels(),
        // so there's no need to persist a copy here — doing so only created stale
        // rows that outlived catalog updates. The ai_models table now holds just
        // custom models and any list fetched on demand from the provider API.

        return back()->with('success', 'Integracja AI została dodana.');
    }

    /**
     * Update an existing AI integration.
     */
    public function update(Request $request, AiIntegration $integration)
    {
        $this->authorizePlan($request, $integration);

        $rules = [
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'api_key' => ['nullable', 'string'],
            'base_url' => ['nullable', 'url', 'max:500'],
            'default_model' => ['nullable', 'string', 'max:255'],
            'max_tokens_small' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'max_tokens_large' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'is_active' => ['sometimes', 'boolean'],
        ];

        // The ChatGPT plan has a sign-in instead of a key, and its address is fixed
        if ($integration->isChatGptPlan()) {
            unset($rules['api_key'], $rules['base_url']);
        }

        $validated = $request->validate($rules);

        // Only update api_key if provided (don't clear it if empty)
        if (array_key_exists('api_key', $validated) && empty($validated['api_key'])) {
            unset($validated['api_key']);
        }

        $integration->update($validated);

        return back()->with('success', 'Integracja AI została zaktualizowana.');
    }

    /**
     * Delete an AI integration.
     */
    public function destroy(Request $request, AiIntegration $integration, PlanTokens $tokens)
    {
        $this->authorizePlan($request, $integration);

        if ($integration->isChatGptPlan()) {
            $tokens->disconnect($integration);
        } else {
            $integration->delete();
        }

        return back()->with('success', 'Integracja AI została usunięta.');
    }

    /**
     * Test the connection for an integration.
     */
    public function testConnection(Request $request, AiIntegration $integration)
    {
        $this->authorizePlan($request, $integration);

        \Illuminate\Support\Facades\Log::info("Controller: Testing connection for integration ID: " . $integration->id . " provider: " . $integration->provider);
        $result = $this->aiService->testConnection($integration);

        return response()->json($result);
    }

    /**
     * Fetch available models from the provider API.
     */
    public function fetchModels(Request $request, AiIntegration $integration, PlanModels $planModels)
    {
        $this->authorizePlan($request, $integration);

        // The configured list the service falls back on must not replace what the account offers
        if ($integration->isChatGptPlan()) {
            return response()->json([
                'success' => $planModels->sync($integration),
                'models' => $integration->availableModels(),
            ]);
        }

        $models = $this->aiService->fetchModels($integration);

        // Update stored models if we got new ones from API
        if (!empty($models)) {
            // Get existing custom models
            $customModels = $integration->models()->where('is_custom', true)->get();

            // Clear non-custom models and add new ones
            $integration->models()->where('is_custom', false)->delete();

            foreach ($models as $model) {
                $integration->models()->updateOrCreate(
                    ['model_id' => $model['model_id']],
                    [
                        'display_name' => $model['display_name'],
                        'is_custom' => false,
                    ]
                );
            }
        }

        return response()->json([
            'success' => true,
            'models' => $models,
        ]);
    }

    /**
     * Add a custom model to an integration.
     */
    public function addModel(Request $request, AiIntegration $integration)
    {
        $this->authorizePlan($request, $integration);

        $validated = $request->validate([
            'model_id' => ['required', 'string', 'max:255'],
            'display_name' => ['required', 'string', 'max:255'],
        ]);

        $model = $integration->models()->create([
            'model_id' => $validated['model_id'],
            'display_name' => $validated['display_name'],
            'is_custom' => true,
        ]);

        return response()->json([
            'success' => true,
            'model' => $model,
        ]);
    }

    /**
     * Remove a custom model from an integration.
     */
    public function removeModel(Request $request, AiIntegration $integration, AiModel $model)
    {
        $this->authorizePlan($request, $integration);

        if ($model->ai_integration_id !== $integration->id) {
            abort(403);
        }

        $model->delete();

        return response()->json(['success' => true]);
    }

    /**
     * The ChatGPT plan is the installation's, so only an administrator does anything with it, and
     * with the switch off nobody does.
     */
    private function authorizePlan(Request $request, AiIntegration $integration): void
    {
        if ($integration->isChatGptPlan()) {
            abort_unless(AiIntegration::chatGptPlanEnabled(), 404);
            abort_unless($request->user()->isAdmin(), 403);
        }
    }
}

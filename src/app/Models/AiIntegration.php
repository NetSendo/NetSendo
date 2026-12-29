<?php

namespace App\Models;

use App\Licensing\Feature;
use App\Services\LicenseService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AiIntegration extends Model
{
    /**
     * Providers sold with GOLD as "advanced AI": OpenRouter and local Ollama models.
     */
    public const GOLD_PROVIDERS = ['openrouter', 'ollama'];

    /**
     * The ChatGPT plan provider: connected by signing in with a code instead of an API key.
     * There is at most one such integration per installation.
     */
    public const CHATGPT_PLAN = 'openai_chatgpt';

    /** Values of plan_status. */
    public const PLAN_CONNECTED = 'connected';

    public const PLAN_SIGN_IN = 'sign_in_required';

    public const PLAN_LIMITED = 'limited';

    /** plan_reason: the account has no such access, so the plan rests until another sign-in */
    public const PLAN_NOT_INCLUDED = 'not_included';

    /** plan_reason: OpenAI does not accept connections from this server; tried again like a limit */
    public const PLAN_BLOCKED = 'blocked';

    /** Added to model names in usage records, so that usage on the plan is priced at zero. */
    public const PLAN_MODEL_MARK = ' (ChatGPT plan)';

    protected $fillable = [
        'provider',
        'name',
        'api_key',
        'base_url',
        'default_model',
        'max_tokens_small',
        'max_tokens_large',
        'is_active',
        'last_tested_at',
        'last_test_status',
        'last_test_message',
    ];

    protected $casts = [
        'api_key' => 'encrypted',
        'is_active' => 'boolean',
        'last_tested_at' => 'datetime',
        'oauth_access_token' => 'encrypted',
        'oauth_refresh_token' => 'encrypted',
        'oauth_expires_at' => 'datetime',
        'plan_limited_until' => 'datetime',
    ];

    protected $hidden = [
        'api_key',
        'oauth_access_token',
        'oauth_refresh_token',
        'oauth_account_id',
        'oauth_residency',
    ];

    protected $appends = [
        'has_api_key',
    ];

    /**
     * Check if the integration has an API key set.
     */
    public function getHasApiKeyAttribute(): bool
    {
        return !empty($this->api_key);
    }

    /**
     * Get the models associated with this integration.
     */
    public function models(): HasMany
    {
        return $this->hasMany(AiModel::class);
    }

    /** Whether the installation offers the ChatGPT plan at all. */
    public static function chatGptPlanEnabled(): bool
    {
        return (bool) config('netsendo.ai.chatgpt_plan.enabled');
    }

    /** The installation's ChatGPT plan integration, in whatever state it is. */
    public static function chatGptPlan(): ?self
    {
        return self::where('provider', self::CHATGPT_PLAN)->first();
    }

    public function isChatGptPlan(): bool
    {
        return $this->provider === self::CHATGPT_PLAN;
    }

    /**
     * Whether the plan can answer a request now: offered, signed in and not waiting out a
     * usage limit. scopeUsable() states the same condition in SQL.
     */
    public function planWorks(): bool
    {
        // The raw value: knowing that a token is there needs no decryption
        if (!self::chatGptPlanEnabled() || empty($this->attributes['oauth_refresh_token'])) {
            return false;
        }

        return $this->plan_status === self::PLAN_CONNECTED
            || ($this->plan_status === self::PLAN_LIMITED && $this->plan_limited_until !== null && !$this->plan_limited_until->isFuture());
    }

    /** The model name to record usage under. Never send it to the provider. */
    public function usageModel(?string $model): ?string
    {
        if ($model === null || !$this->isChatGptPlan()) {
            return $model;
        }

        return $model . self::PLAN_MODEL_MARK;
    }

    /**
     * Get all available providers with their configurations.
     */
    public static function getProviders(): array
    {
        return [
            'openai' => [
                'name' => 'OpenAI',
                'description' => 'GPT-5.2, GPT-5, o3 i inne modele OpenAI',
                'requires_api_key' => true,
                'supports_base_url' => true,
                'default_base_url' => 'https://api.openai.com/v1',
                'logo' => 'openai',
                'color' => '#10A37F',
            ],
            ...(self::chatGptPlanEnabled() ? [self::CHATGPT_PLAN => [
                'name' => 'ChatGPT',
                'description' => 'Modele z Twojego planu ChatGPT, logowanie kodem, bez klucza API',
                'requires_api_key' => false,
                'supports_base_url' => false,
                'default_base_url' => config('netsendo.ai.chatgpt_plan.api_url'),
                'logo' => 'openai',
                'color' => '#10A37F',
                'auth' => 'device_code',
                'experimental' => true,
            ]] : []),
            'anthropic' => [
                'name' => 'Anthropic',
                'description' => 'Claude Opus 4.8, Sonnet 5, Haiku 4.5 i starsze modele',
                'requires_api_key' => true,
                'supports_base_url' => false,
                'default_base_url' => 'https://api.anthropic.com',
                'logo' => 'anthropic',
                'color' => '#D4A574',
            ],
            'grok' => [
                'name' => 'Grok (xAI)',
                'description' => 'Grok 4, Grok 3 i starsze modele od xAI',
                'requires_api_key' => true,
                'supports_base_url' => false,
                'default_base_url' => 'https://api.x.ai/v1',
                'logo' => 'grok',
                'color' => '#1DA1F2',
            ],
            'openrouter' => [
                'name' => 'OpenRouter',
                'description' => 'Dostęp do wielu modeli przez jeden API',
                'requires_api_key' => true,
                'supports_base_url' => false,
                'default_base_url' => 'https://openrouter.ai/api/v1',
                'logo' => 'openrouter',
                'color' => '#6366F1',
            ],
            'ollama' => [
                'name' => 'Ollama',
                'description' => 'Lokalne modele AI (Llama, Mistral, etc.)',
                'requires_api_key' => false,
                'supports_optional_api_key' => true,
                'optional_api_key_hint' => 'Opcjonalnie: Bearer token lub klucz dla serwerów za proxy',
                'supports_base_url' => true,
                'default_base_url' => 'http://localhost:11434',
                'logo' => 'ollama',
                'color' => '#FFFFFF',
            ],
            'gemini' => [
                'name' => 'Google Gemini',
                'description' => 'Gemini 2.5 Pro/Flash i inne modele Google',
                'requires_api_key' => true,
                'supports_base_url' => false,
                'default_base_url' => 'https://generativelanguage.googleapis.com/v1beta',
                'logo' => 'gemini',
                'color' => '#4285F4',
            ],
        ];
    }

    /**
     * Curated fallback catalog of models per provider (refreshed July 2026).
     *
     * This is a static safety net used when a provider has no live models
     * endpoint (or the API call fails). Providers that support it can refresh
     * their list on demand from the API via {@see AiService::fetchModels()};
     * fetched models are stored and merged in by {@see self::availableModels()},
     * so the selectors stay current without editing this list every month.
     */
    public static function getDefaultModels(string $provider): array
    {
        if ($provider === self::CHATGPT_PLAN) {
            return config('netsendo.ai.chatgpt_plan.models', []);
        }

        $models = [
            'openai' => [
                ['model_id' => 'gpt-5.2', 'display_name' => 'GPT-5.2'],
                ['model_id' => 'gpt-5-pro', 'display_name' => 'GPT-5 Pro'],
                ['model_id' => 'gpt-5-mini', 'display_name' => 'GPT-5 Mini'],
                ['model_id' => 'o3-full', 'display_name' => 'o3 (Reasoning)'],
                ['model_id' => 'o3-mini', 'display_name' => 'o3 Mini'],
                ['model_id' => 'o1-pro', 'display_name' => 'o1 Pro (Legacy)'],
                ['model_id' => 'gpt-4.5', 'display_name' => 'GPT-4.5 (Legacy)'],
            ],
            'anthropic' => [
                ['model_id' => 'claude-opus-4-8', 'display_name' => 'Claude Opus 4.8'],
                ['model_id' => 'claude-sonnet-5', 'display_name' => 'Claude Sonnet 5'],
                ['model_id' => 'claude-haiku-4-5', 'display_name' => 'Claude Haiku 4.5 (Szybki)'],
                ['model_id' => 'claude-fable-5', 'display_name' => 'Claude Fable 5'],
                ['model_id' => 'claude-opus-4-6', 'display_name' => 'Claude Opus 4.6 (Legacy)'],
                ['model_id' => 'claude-sonnet-4-6', 'display_name' => 'Claude Sonnet 4.6 (Legacy)'],
                ['model_id' => 'claude-4-5-sonnet', 'display_name' => 'Claude 4.5 Sonnet (Legacy)'],
                ['model_id' => 'claude-4-haiku', 'display_name' => 'Claude 4 Haiku (Legacy)'],
            ],
            'grok' => [
                ['model_id' => 'grok-4', 'display_name' => 'Grok 4'],
                ['model_id' => 'grok-3-ultra', 'display_name' => 'Grok 3 Ultra'],
                ['model_id' => 'grok-3', 'display_name' => 'Grok 3'],
                ['model_id' => 'grok-2', 'display_name' => 'Grok 2 (Legacy)'],
            ],
            'openrouter' => [
                ['model_id' => 'openai/gpt-5.2', 'display_name' => 'OpenAI GPT-5.2'],
                ['model_id' => 'openai/o3', 'display_name' => 'OpenAI o3'],
                ['model_id' => 'anthropic/claude-opus-4-8', 'display_name' => 'Claude Opus 4.8'],
                ['model_id' => 'anthropic/claude-sonnet-5', 'display_name' => 'Claude Sonnet 5'],
                ['model_id' => 'google/gemini-2.5-pro', 'display_name' => 'Gemini 2.5 Pro'],
                ['model_id' => 'meta-llama/llama-4-405b', 'display_name' => 'Llama 4 (Full)'],
                ['model_id' => 'x-ai/grok-4', 'display_name' => 'Grok 4'],
                ['model_id' => 'mistralai/mistral-large-3', 'display_name' => 'Mistral Large 3'],
                ['model_id' => 'moonshotai/kimi-k2.5', 'display_name' => 'MoonshotAI Kimi K2.5'],
            ],
            'ollama' => [
                ['model_id' => 'llama4.1', 'display_name' => 'Llama 4.1'],
                ['model_id' => 'llama4', 'display_name' => 'Llama 4'],
                ['model_id' => 'qwen3', 'display_name' => 'Qwen 3'],
                ['model_id' => 'mistral4', 'display_name' => 'Mistral 4'],
                ['model_id' => 'phi5', 'display_name' => 'Phi-5'],
                ['model_id' => 'deepseek-v4', 'display_name' => 'DeepSeek V4'],
                ['model_id' => 'kimi-k2.5:cloud', 'display_name' => 'Kimi K2.5 Cloud (Multimodal Agentic)'],
            ],
            'gemini' => [
                ['model_id' => 'gemini-2.5-pro', 'display_name' => 'Gemini 2.5 Pro'],
                ['model_id' => 'gemini-2.5-flash', 'display_name' => 'Gemini 2.5 Flash'],
                ['model_id' => 'gemini-2.5-flash-lite', 'display_name' => 'Gemini 2.5 Flash-Lite'],
                ['model_id' => 'gemini-2.0-pro', 'display_name' => 'Gemini 2.0 Pro (Legacy)'],
                ['model_id' => 'gemini-2.0-flash', 'display_name' => 'Gemini 2.0 Flash (Legacy)'],
            ],
        ];

        return $models[$provider] ?? [];
    }

    /**
     * Resolve the full model list shown in selectors: the current curated
     * catalog plus any stored models that aren't already in it (custom entries
     * or models fetched from the provider API). The curated catalog is the
     * source of truth for names and ordering — it is listed first and always
     * wins on the display name, so a stored row can never resurface an outdated
     * label. Stored-only models (custom or newly fetched) are appended after.
     *
     * @return array<int, array{model_id: string, display_name: string, is_custom: bool}>
     */
    public function availableModels(): array
    {
        // What the account of a ChatGPT plan offers replaces the catalog, which may name others
        $reported = $this->isChatGptPlan() && $this->models->contains('is_custom', false);
        $models = collect($reported ? [] : self::getDefaultModels($this->provider))
            ->keyBy('model_id')
            ->map(fn (array $m) => [
                'model_id' => $m['model_id'],
                'display_name' => $m['display_name'],
                'is_custom' => false,
            ]);

        foreach ($this->models as $model) {
            if ($models->has($model->model_id)) {
                continue; // curated catalog wins on name/position
            }

            $models[$model->model_id] = [
                'model_id' => $model->model_id,
                'display_name' => $model->display_name,
                'is_custom' => (bool) $model->is_custom,
            ];
        }

        return $models->values()->all();
    }

    /**
     * Check if the integration has a valid API key.
     */
    public function hasApiKey(): bool
    {
        return !empty($this->api_key);
    }

    /**
     * Get the effective base URL.
     */
    public function getEffectiveBaseUrl(): string
    {
        if (!empty($this->base_url)) {
            return $this->base_url;
        }

        $providers = self::getProviders();
        return $providers[$this->provider]['default_base_url'] ?? '';
    }

    /**
     * Scope to only active integrations.
     */
    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    /**
     * Active integrations the licence in effect lets the app call: without GOLD this
     * leaves out OpenRouter and Ollama. The ChatGPT plan is in only while it works (see
     * planWorks()). Use it wherever an integration is picked for a call.
     */
    public function scopeUsable($query)
    {
        $query->where('is_active', true);

        if (!app(LicenseService::class)->allows(Feature::AdvancedAi)) {
            $query->whereNotIn('provider', self::GOLD_PROVIDERS);
        }

        return $query->where(function ($query) {
            $query->where('provider', '!=', self::CHATGPT_PLAN);

            if (!self::chatGptPlanEnabled()) {
                return;
            }

            $query->orWhere(fn ($plan) => $plan
                ->whereNotNull('oauth_refresh_token')
                ->where(fn ($state) => $state
                    ->where('plan_status', self::PLAN_CONNECTED)
                    ->orWhere(fn ($limited) => $limited
                        ->where('plan_status', self::PLAN_LIMITED)
                        ->where('plan_limited_until', '<=', now()))));
        });
    }

    /** A working ChatGPT plan before the API keys, the rest in the order they were added. */
    public function scopePlanFirst($query)
    {
        return $query
            ->orderByRaw('CASE WHEN provider = ? THEN 0 ELSE 1 END', [self::CHATGPT_PLAN])
            ->orderBy('id');
    }

    /**
     * Integrations that have something to identify themselves with: an API key, a ChatGPT
     * plan sign-in, or nothing needed (Ollama).
     */
    public function scopeConfigured($query)
    {
        return $query->where(fn ($query) => $query
            ->whereNotNull('api_key')
            ->orWhere('provider', 'ollama')
            ->orWhere(fn ($plan) => $plan
                ->where('provider', self::CHATGPT_PLAN)
                ->whereNotNull('oauth_refresh_token')));
    }

    /**
     * The GOLD feature a provider needs (null for the providers SILVER includes).
     */
    public static function featureForProvider(?string $provider): ?Feature
    {
        return in_array($provider, self::GOLD_PROVIDERS, true) ? Feature::AdvancedAi : null;
    }

    /**
     * Active, covered by the licence in effect and, for the ChatGPT plan, working
     * (see scopeUsable()).
     */
    public function isUsable(): bool
    {
        $feature = self::featureForProvider($this->provider);

        return $this->is_active
            && (!$feature || app(LicenseService::class)->allows($feature))
            && (!$this->isChatGptPlan() || $this->planWorks());
    }
}

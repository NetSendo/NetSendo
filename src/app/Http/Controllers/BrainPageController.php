<?php

namespace App\Http\Controllers;

use App\Models\AiBrainSettings;
use App\Models\AiConversation;
use App\Models\AiIntegration;
use App\Models\KnowledgeEntry;
use App\Services\Brain\Attachments\AttachmentStore;
use App\Services\Brain\ModeController;
use App\Services\Brain\Projects\ProjectDirectory;
use App\Services\Brain\Projects\ProjectLabels;
use App\Services\Brain\Telegram\TelegramAuthService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class BrainPageController extends Controller
{
    public function __construct(
        protected ModeController $modeController,
        protected TelegramAuthService $telegramAuth,
    ) {}

    /**
     * Brain Chat — main page.
     * GET /brain
     */
    public function index(Request $request): Response
    {
        $user = $request->user();
        $settings = AiBrainSettings::getForUser($user->id);

        // Conversations without a single message are not listed
        $conversations = AiConversation::forUser($user->id)
            ->whereHas('messages')
            ->orderByDesc('last_activity_at')
            ->with(['messages' => function ($q) {
                $q->reorder()->orderByDesc('created_at')->orderByDesc('id')->limit(1)->withCount('attachments');
            }])
            ->limit(30)
            ->get();
        app(ProjectLabels::class)->presentConversations($user->id, $conversations);

        return Inertia::render('Brain/Index', [
            'conversations' => $conversations,
            // Where a conversation can work; none means the chat shows nothing about projects
            'projects' => app(ProjectDirectory::class)->active($user->id)->map->only(['id', 'name'])->values(),
            'settings' => [
                'work_mode' => $settings->work_mode ?? 'semi_auto',
                // What the agents really do: per-agent modes win over the global one
                'effective_mode' => $settings->effectiveMode(),
            ],
            // What the page checks before it sends a file
            'attachments' => app(AttachmentStore::class)->limits(),
        ]);
    }

    /**
     * Brain Settings page.
     * GET /brain/settings
     */
    public function settings(Request $request): Response
    {
        $user = $request->user();
        $settings = AiBrainSettings::getForUser($user->id);

        $knowledgeEntries = KnowledgeEntry::where('user_id', $user->id)
            ->orderByDesc('created_at')
            ->get();
        app(ProjectLabels::class)->add($user->id, $knowledgeEntries);

        // Get available AI integrations with their models. availableModels()
        // merges the current default catalog with any models fetched from the
        // provider API, so newly released models show up in the dropdown.
        $integrations = AiIntegration::with('models')
            ->active()
            ->configured()
            // A plan that waits for its limit or a sign-in stays in the list, a switched-off one does not
            ->when(!AiIntegration::chatGptPlanEnabled(), fn ($query) => $query->where('provider', '!=', AiIntegration::CHATGPT_PLAN))
            ->get()
            ->map(function ($integration) {
                return [
                    'id' => $integration->id,
                    'provider' => $integration->provider,
                    'name' => $integration->name,
                    'default_model' => $integration->default_model,
                    'models' => $integration->availableModels(),
                ];
            });

        // Build agent modes for frontend
        $agents = array_keys(AiBrainSettings::AGENT_TYPES);
        $agentModes = [];
        foreach ($agents as $agent) {
            $agentModes[$agent] = $settings->getAgentMode($agent);
        }

        return Inertia::render('Brain/Settings', [
            'settings' => $settings,
            'modes' => [
                [
                    'value' => 'autonomous',
                    'label' => $this->modeController->getModeLabel('autonomous'),
                    'description' => $this->modeController->getModeDescription('autonomous'),
                ],
                [
                    'value' => 'semi_auto',
                    'label' => $this->modeController->getModeLabel('semi_auto'),
                    'description' => $this->modeController->getModeDescription('semi_auto'),
                ],
                [
                    'value' => 'manual',
                    'label' => $this->modeController->getModeLabel('manual'),
                    'description' => $this->modeController->getModeDescription('manual'),
                ],
            ],
            'telegramConnected' => $settings->isTelegramConnected(),
            'knowledgeEntries' => $knowledgeEntries,
            'knowledgeCategories' => KnowledgeEntry::CATEGORIES,
            // Where an entry can go; none means the knowledge base shows nothing about projects
            'projects' => app(ProjectDirectory::class)->active($user->id)->map->only(['id', 'name'])->values(),
            'aiIntegrations' => $integrations,
            'modelRoutingTasks' => collect(AiBrainSettings::MODEL_ROUTING_TASKS)
                ->when(! config('netsendo.brain_tools.enabled'), fn ($tasks) => $tasks->except('tools'))
                ->map(fn($v, $k) => 'brain.task.' . $k),
            'agents' => $agents,
            'agent_modes' => $agentModes,
            'strategy_settings' => $settings->strategy_settings ?? AiBrainSettings::DEFAULT_STRATEGY,
            // Tokens one task may use (0 = no limit) and today's usage, shown next to it
            'taskTokenLimit' => $settings->taskTokenLimit(),
            'tokensUsedToday' => $settings->tokensUsedToday(),
        ]);
    }

    /**
     * Brain Guide — how the whole system works (user-facing knowledge base).
     * GET /brain/guide
     */
    public function guide(): Response
    {
        return Inertia::render('Brain/Guide');
    }

    /**
     * Brain Orchestration Monitor page.
     * GET /brain/monitor
     */
    public function monitor(Request $request): Response
    {
        $user = $request->user();
        $settings = AiBrainSettings::getForUser($user->id);

        return Inertia::render('Brain/Monitor', [
            // What the page can be narrowed to; none means it shows nothing about projects
            'projects' => app(ProjectDirectory::class)->active($user->id)->map->only(['id', 'name'])->values(),
            'settings' => [
                'work_mode' => $settings->work_mode ?? 'semi_auto',
                'cron_enabled' => (bool) $settings->cron_enabled,
                'cron_interval_minutes' => (int) ($settings->cron_interval_minutes ?? 60),
                'general_work_enabled' => $settings->general_work_enabled,
                'is_active' => (bool) $settings->is_active,
                'task_token_limit' => $settings->taskTokenLimit(),
                'tokens_used_today' => $settings->tokensUsedToday(),
            ],
        ]);
    }
}

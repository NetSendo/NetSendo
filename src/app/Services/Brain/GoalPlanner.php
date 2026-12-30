<?php

namespace App\Services\Brain;

use App\Models\AiActionPlan;
use App\Models\AiBrainSettings;
use App\Models\AiGoal;
use App\Models\User;
use App\Services\AI\AiService;
use App\Services\Brain\Agents\BaseAgent;
use App\Services\Brain\Projects\CurrentProject;
use App\Services\Brain\Projects\ProjectContext;
use App\Services\Brain\Projects\ProjectDirectory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Log;

/**
 * GoalPlanner — Adds goal-aware planning layer on top of agent orchestration.
 *
 * Responsibilities:
 *  - Create persistent goals from user descriptions
 *  - Decompose complex goals into ordered sub-plans
 *  - Track progress across sessions
 *  - Handle plan failures with retry/adjustment logic
 *  - Suggest proactive goals
 */
class GoalPlanner
{
    public function __construct(
        protected AiService $aiService,
        protected KnowledgeBaseService $knowledgeBase,
    ) {}

    /**
     * Determine if a user message describes a high-level goal (vs. a simple action).
     * Uses AI to distinguish between "create a campaign" (action) and
     * "re-engage 500 inactive users over the next 2 weeks" (goal).
     *
     * @param  string  $projectBlock  asks for the project of the message in the same answer (ProjectRecognition::promptBlock())
     */
    public function isGoalRequest(string $message, User $user, string $projectBlock = ''): ?array
    {
        // The model assigned to this task in the Brain settings, else the Brain model
        [$integration, $brainModel] = \App\Models\AiBrainSettings::getForUser($user->id)->aiFor('orchestration');
        if (!$integration) {
            return null;
        }

        $settings = AiBrainSettings::getForUser($user->id);
        $langCode = $settings->resolveLanguage($user);
        $langName = AiBrainSettings::getLanguageName($langCode);

        $prompt = <<<PROMPT
Analyze this user message and determine if it's a HIGH-LEVEL GOAL or a SIMPLE ACTION.

A GOAL is a multi-step objective that requires planning, multiple actions over time,
and has clear success criteria. Examples:
- "Re-engage inactive subscribers from the last 6 months"
- "Build an automated welcome series for new subscribers"
- "Increase open rates by 20% in the next month"

A SIMPLE ACTION is a single, immediate task. Examples:
- "Create a new subscriber list"
- "Send me subscriber statistics"
- "Write an email about a product launch"

USER MESSAGE: {$message}

Respond in VALID JSON ONLY:
{
  "is_goal": true/false,
  "title": "short goal title (max 8 words)",
  "description": "1-2 sentence description of the goal",
  "priority": "low|medium|high|urgent",
  "success_criteria": ["criterion 1", "criterion 2"],
  "estimated_plans": 2-8,
  "confidence": 0.0-1.0
}

IMPORTANT: Respond in {$langName}.
PROMPT;

        if ($projectBlock !== '') {
            $prompt .= "\n\n" . $projectBlock;
        }

        try {
            $response = BrainAi::generate($user, 'goal_detection', $prompt, $integration, [
                'model' => $brainModel,
                'max_tokens' => 1000,
                'temperature' => 0.2,
            ]);

            $data = $this->parseJson($response);

            if ($data && ($data['is_goal'] ?? false) && ($data['confidence'] ?? 0) >= 0.6) {
                return $data + ['project_id' => null];
            }
        } catch (\Exception $e) {
            Log::warning('GoalPlanner: goal detection failed', ['error' => $e->getMessage()]);
        }

        return null;
    }

    /**
     * Create a persistent goal from user description.
     */
    public function createGoal(
        User $user,
        string $title,
        ?string $description = null,
        string $priority = 'medium',
        ?array $successCriteria = null,
        ?int $conversationId = null,
    ): AiGoal {
        return AiGoal::create([
            'user_id' => $user->id,
            'ai_conversation_id' => $conversationId,
            'title' => $title,
            'description' => $description,
            'priority' => $priority,
            'success_criteria' => $successCriteria,
            'status' => 'active',
        ]);
    }

    /**
     * Decompose a goal into ordered sub-plans that agents can execute.
     * Returns structured plan descriptions for the orchestrator to feed to agents.
     */
    public function decomposeGoal(AiGoal $goal, User $user): array
    {
        // The model assigned to this task in the Brain settings, else the Brain model
        [$integration, $brainModel] = \App\Models\AiBrainSettings::getForUser($user->id)->aiFor('orchestration');
        if (!$integration) {
            return [];
        }

        $settings = AiBrainSettings::getForUser($user->id);
        $langCode = $settings->resolveLanguage($user);
        $langName = AiBrainSettings::getLanguageName($langCode);

        $knowledgeContext = $this->knowledgeBase->getContext($user, 'general', query: trim($goal->title . "\n" . $goal->description));

        // Include completed plan context
        $completedContext = '';
        $completedPlans = $goal->plans()->where('status', 'completed')->get();
        if ($completedPlans->isNotEmpty()) {
            $completedContext = "\n\nALREADY COMPLETED PLANS:\n";
            foreach ($completedPlans as $plan) {
                $summary = is_array($plan->execution_summary)
                    ? json_encode($plan->execution_summary)
                    : ($plan->execution_summary ?? 'completed');
                $completedContext .= "- {$plan->title}: {$summary}\n";
            }
        }

        $criteriaStr = '';
        if (!empty($goal->success_criteria)) {
            $criteriaStr = "\nSUCCESS CRITERIA:\n" . implode("\n", array_map(
                fn($c) => "- {$c}",
                $goal->success_criteria
            ));
        }

        // What the user attached is in none of the fields above
        $request = $goal->requestWithFiles();
        $requestStr = $request ? "\nUSER'S REQUEST:\n{$request}" : '';

        // Metric target (outcome-driven goals, Brain 2.0 Phase 4)
        $metricStr = '';
        if ($goal->target_metric && $goal->target_value !== null) {
            $baseline = $goal->baseline_value !== null ? " (baseline: {$goal->baseline_value})" : '';
            $metricStr = "\nMEASURABLE TARGET: {$goal->target_metric} must reach {$goal->target_value}{$baseline}. "
                . "The goal completes ONLY when the metric reaches the target — plan actions that actually move this metric.";
        }

        // Failure feedback loop: past failures inform the next decomposition
        // (previously recorded to goal context but never read back)
        $failuresStr = '';
        $failures = array_slice((array) ($goal->context['failures'] ?? []), -3);
        if (!empty($failures)) {
            $failuresStr = "\nPREVIOUS FAILED ATTEMPTS (avoid repeating these mistakes):\n";
            foreach ($failures as $failure) {
                $title = $failure['plan_title'] ?? 'plan';
                $reason = $failure['reason'] ?? 'unknown';
                $failuresStr .= "- {$title}: {$reason}\n";
            }
        }

        $prompt = <<<PROMPT
You are an expert marketing strategist. Decompose this goal into sequential plans.

GOAL: {$goal->title}
DESCRIPTION: {$goal->description}{$requestStr}
{$criteriaStr}
{$metricStr}
{$failuresStr}
{$completedContext}

{$knowledgeContext}

Create 2-6 sequential plans. Each plan should be executable by one of these agents:
- campaign: email/SMS campaigns, drip series, automation
- list: subscriber lists, cleanup, import
- message: content creation, A/B testing
- crm: contacts, deals, pipelines, tasks
- analytics: reports, trends, comparisons
- segmentation: tags, segments, scoring
- research: web research, competitor analysis
- funnel: revenue playbooks (welcome, cart abandonment, win-back, post-purchase)
- revenue: revenue and RPM analysis
- deliverability: sender health checks

Respond in VALID JSON ONLY:
{
  "plans": [
    {
      "order": 1,
      "agent": "agent_name",
      "intent": "what this plan should achieve",
      "title": "short plan title",
      "depends_on": null,
      "description": "detailed description of what to do"
    }
  ]
}

IMPORTANT: Only include plans NOT yet completed. Respond in {$langName}.
PROMPT;

        try {
            $response = BrainAi::generate($user, 'goal_decomposition', $prompt, $integration, [
                'model' => $brainModel,
                'max_tokens' => 4000,
                'temperature' => 0.3,
            ]);

            $data = $this->parseJson($response);

            if ($data && !empty($data['plans'])) {
                // Store decomposition in goal context
                $goal->addContext('decomposition', $data['plans']);
                return $data['plans'];
            }
        } catch (\Exception $e) {
            Log::error('GoalPlanner: decomposition failed', ['error' => $e->getMessage()]);
        }

        return [];
    }

    /**
     * Get the next plan to execute for a goal.
     * Considers dependencies and what's already completed.
     */
    public function getNextAction(AiGoal $goal): ?array
    {
        $decomposition = array_values((array) (($goal->context ?? [])['decomposition'] ?? []));

        if (empty($decomposition) || $goal->status !== 'active') {
            return null;
        }

        $plans = $goal->plans()->get();

        // One step at a time: while a plan of this goal waits for approval or runs, nothing new
        // starts (the chat, the queue and the cron would otherwise each open the same step)
        if ($plans->whereIn('status', ['draft', 'pending_approval', 'approved', 'executing'])->isNotEmpty()) {
            return null;
        }

        $completedPlans = $plans->where('status', 'completed');
        $failedPlans = $plans->where('status', 'failed');
        $doneOrders = [];
        foreach ($decomposition as $index => $step) {
            if ($completedPlans->contains(fn ($plan) => AiGoal::planCoversStep($plan, (array) $step))) {
                $doneOrders[] = (int) ($step['order'] ?? $index + 1);
            }
        }

        foreach ($decomposition as $index => $step) {
            $step = (array) $step;
            $order = (int) ($step['order'] ?? $index + 1);
            $step['order'] = $order;

            if (in_array($order, $doneOrders, true)) {
                continue;
            }

            // depends_on holds step numbers (one or a list); comparing them with intent texts
            // matched "1" anywhere in a sentence
            $dependsOn = array_filter(array_map('intval', (array) ($step['depends_on'] ?? [])));
            if (array_diff($dependsOn, $doneOrders)) {
                continue;
            }

            // A step that failed twice needs the user, not a third automatic attempt
            if ($failedPlans->filter(fn ($plan) => AiGoal::planCoversStep($plan, $step))->count() >= 2) {
                return null;
            }

            return $step;
        }

        return null; // All plans completed
    }

    /**
     * Handle a plan failure — decide whether to retry, adjust, or abort.
     */
    public function handlePlanFailure(AiActionPlan $plan, string $reason, User $user): array
    {
        $goal = $plan->goal;

        if (!$goal) {
            return ['action' => 'abort', 'message' => $reason];
        }

        // Count failures for this goal
        $failedCount = $goal->plans()->where('status', 'failed')->count();

        if ($failedCount >= 3) {
            // Too many failures — pause the goal and alert user
            $goal->pause();
            return [
                'action' => 'pause_goal',
                'message' => __('brain.goals.too_many_failures', ['title' => $goal->title]),
            ];
        }

        // Log the failure into the goal's failures array — read back by
        // decomposeGoal so the planner learns from failed attempts
        $failures = (array) (($goal->context ?? [])['failures'] ?? []);
        $failures[] = [
            'plan_id' => $plan->id,
            'plan_title' => $plan->title,
            'reason' => mb_substr($reason, 0, 300),
            'failed_at' => now()->toIso8601String(),
        ];
        $goal->addContext('failures', array_slice($failures, -10));

        // Suggest retry with adjusted approach
        return [
            'action' => 'retry',
            'message' => __('brain.goals.plan_failed_retrying', [
                'plan' => $plan->title,
                'goal' => $goal->title,
            ]),
        ];
    }

    /**
     * Get active goals for a user (for context injection).
     */
    public function getActiveGoalsContext(User $user): string
    {
        try {
            // Goals nobody touched for a month are not context any more: a July goal with no
            // plans kept turning up in November answers ("hot leads are waiting")
            $goals = $this->withProjects(AiGoal::forUser($user->id)->ofCurrentProject()->active()
                ->where('updated_at', '>=', now()->subDays(30))
                ->get(), $user);
        } catch (\Exception $e) {
            // Table may not exist yet if migration hasn't been run
            return '';
        }

        if ($goals->isEmpty()) {
            return '';
        }

        // Background only: the user's own request comes first, so an old goal never replaces it
        $context = "\n\nUSER'S ACTIVE GOALS (background — mention them only when they relate to the current request):\n";
        foreach ($goals as $goal) {
            $project = $this->projectName($goal);
            $context .= "- [{$goal->priority}] {$goal->title}" . ($project !== null ? " [project: {$project}]" : '') . " ({$goal->progress_percent}% complete)\n";
            if ($goal->description) {
                $context .= "  Description: {$goal->description}\n";
            }
        }

        return $context;
    }

    /**
     * Format a goal status message for display in chat.
     */
    public function formatGoalStatus(AiGoal $goal): string
    {
        $statusEmoji = match ($goal->status) {
            'active' => '🎯',
            'paused' => '⏸️',
            'completed' => '✅',
            'failed' => '❌',
            'cancelled' => '🚫',
            default => '📋',
        };

        $text = "{$statusEmoji} **{$goal->title}**\n";
        $text .= __('brain.goals.progress_bar', [
            'percent' => $goal->progress_percent,
            'completed' => $goal->completed_plans,
            'total' => $goal->total_plans,
        ]) . "\n";

        if ($goal->description) {
            $text .= "{$goal->description}\n";
        }

        // Show linked plans
        $plans = $goal->plans()->orderBy('created_at')->get();
        if ($plans->isNotEmpty()) {
            $text .= "\n" . __('brain.goals.linked_plans') . "\n";
            foreach ($plans as $plan) {
                $planEmoji = match ($plan->status) {
                    'completed' => '✅',
                    'executing' => '⏳',
                    'failed' => '❌',
                    default => '⬜',
                };
                $text .= "  {$planEmoji} {$plan->title}\n";
            }
        }

        return $text;
    }

    /**
     * Get a compact goals summary for situation analysis.
     * Returns structured data about all goals and their progress.
     */
    public function getGoalsSummary(User $user): array
    {
        try {
            $goals = $this->withProjects(AiGoal::forUser($user->id)->ofCurrentProject()->get(), $user);
        } catch (\Exception $e) {
            return ['total' => 0, 'goals' => []];
        }

        if ($goals->isEmpty()) {
            return ['total' => 0, 'goals' => []];
        }

        $summary = [
            'total' => $goals->count(),
            'active' => $goals->where('status', 'active')->count(),
            'paused' => $goals->where('status', 'paused')->count(),
            'completed' => $goals->where('status', 'completed')->count(),
            'goals' => [],
        ];

        foreach ($goals->whereIn('status', ['active', 'paused'])->take(5) as $goal) {
            $summary['goals'][] = [
                'title' => $goal->title,
                // No key at all for a goal without a project
                ...array_filter(['project' => $this->projectName($goal)], fn ($name) => $name !== null),
                'status' => $goal->status,
                'priority' => $goal->priority,
                'progress_percent' => $goal->progress_percent,
                'completed_plans' => $goal->completed_plans,
                'total_plans' => $goal->total_plans,
            ];
        }

        return $summary;
    }

    /**
     * The goals of several businesses stand side by side when the task has no project, so each
     * says whose it is. In a project all are its own.
     */
    private function withProjects(Collection $goals, User $user): Collection
    {
        return CurrentProject::get() === null && app(ProjectDirectory::class)->hasAny($user->id)
            ? $goals->load('project')
            : $goals;
    }

    private function projectName(AiGoal $goal): ?string
    {
        // Loaded only when goals are to be named
        $project = $goal->relationLoaded('project') ? $goal->project : null;

        return $project ? ProjectContext::printedName($project) : null;
    }

    /**
     * Suggest proactive goals based on user's data (CRM, campaigns, lists).
     */
    public function suggestGoals(User $user): array
    {
        $suggestions = [];

        // Delegate to MarketingSalesSkill for domain-specific suggestions
        $skillTasks = Skills\MarketingSalesSkill::getSuggestedTasks($user);

        foreach ($skillTasks as $task) {
            $suggestions[] = [
                'title' => $task['title'] ?? $task['description'] ?? 'Suggested goal',
                'description' => $task['description'] ?? '',
                'priority' => $task['priority'] ?? 'medium',
                'category' => $task['category'] ?? 'general',
            ];
        }

        return array_slice($suggestions, 0, 5); // Limit to 5 suggestions
    }

    /**
     * Parse JSON from AI response (handles markdown code blocks).
     */
    protected function parseJson(string $response): ?array
    {
        // Strip markdown code blocks
        $response = preg_replace('/```(?:json)?\s*/', '', $response);
        $response = preg_replace('/```\s*$/', '', $response);
        $response = trim($response);

        $data = json_decode($response, true);
        return $data ?: null;
    }
}

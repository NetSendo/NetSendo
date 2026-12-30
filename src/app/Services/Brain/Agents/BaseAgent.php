<?php

namespace App\Services\Brain\Agents;

use App\Models\AiActionPlan;
use App\Models\AiActionPlanStep;
use App\Models\AiBrainSettings;
use App\Models\AiExecutionLog;
use App\Models\Funnel;
use App\Models\Mailbox;
use App\Models\User;
use App\Services\AI\AiService;
use App\Services\AI\ChatGptPlan\PlanException;
use App\Services\AI\ChatGptPlan\PlanState;
use App\Services\Brain\KnowledgeBaseService;
use App\Services\Brain\PlaybookService;
use App\Services\Brain\Projects\CurrentProject;
use App\Services\Brain\Projects\ProjectDirectory;
use App\Services\Brain\Projects\ProjectLists;
use App\Services\Brain\Projects\ProjectSender;
use App\Services\Brain\WebResearchService;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;

abstract class BaseAgent
{
    public function __construct(
        protected AiService $aiService,
        protected KnowledgeBaseService $knowledgeBase,
    ) {}

    /**
     * Get the agent name identifier.
     */
    abstract public function getName(): string;

    /**
     * Get list of capabilities this agent handles.
     */
    abstract public function getCapabilities(): array;

    /**
     * Get display label.
     */
    abstract public function getLabel(): string;

    /**
     * Create an action plan for the given intent.
     */
    abstract public function plan(array $intent, User $user, string $knowledgeContext = ''): ?AiActionPlan;

    /**
     * Execute an action plan.
     */
    abstract public function execute(AiActionPlan $plan, User $user): array;

    /**
     * Provide advice without executing (for manual mode).
     */
    abstract public function advise(array $intent, User $user, string $knowledgeContext = ''): array;

    /**
     * Check if this agent needs more information before creating a plan.
     * Override in subclasses for agent-specific logic.
     *
     * Default is false — the user's message (captured in the intent description)
     * provides enough context for most agents. Override in subclasses that
     * truly need specific inputs (e.g. CampaignAgent, ResearchAgent).
     *
     * IMPORTANT: Always returns false for cron channel — autonomous tasks
     * must never block waiting for user input.
     */
    public function needsMoreInfo(array $intent, User $user, string $knowledgeContext = ''): bool
    {
        // Cron tasks have auto-filled context — never ask for more info
        if (($intent['channel'] ?? '') === 'cron' || !empty($intent['parameters']['cron_task'])) {
            return false;
        }

        return false;
    }

    /**
     * Generate questions to ask the user for missing information.
     * Override in subclasses for agent-specific questions.
     */
    public function getInfoQuestions(array $intent, User $user, string $knowledgeContext = ''): string
    {
        return __('brain.info_request');
    }

    /**
     * Whether Brain dry-run (simulation) mode is enabled for this user.
     * In dry-run mode, send/destructive actions report what they WOULD do
     * instead of doing it.
     */
    protected function isDryRun(User $user): bool
    {
        $settings = AiBrainSettings::getForUser($user->id);

        return (bool) (($settings->preferences ?? [])['dry_run_mode'] ?? false);
    }

    /**
     * Get a language instruction string for AI prompts, based on user's preferred language.
     * Returns e.g. "IMPORTANT: Respond in English."
     */
    protected function getLanguageInstruction(?User $user): string
    {
        if (!$user) {
            return 'IMPORTANT: Respond in English.';
        }

        $settings = AiBrainSettings::getForUser($user->id);
        $langCode = $settings->resolveLanguage($user);
        $languageName = AiBrainSettings::getLanguageName($langCode);

        return "IMPORTANT: Respond in {$languageName}. All user-facing text, titles, descriptions, and step names MUST be in {$languageName}.";
    }

    /**
     * Get research context from the web for enriching agent prompts.
     * Only works if user has research APIs configured.
     *
     * @param User $user The user to check research availability for
     * @param string $query The research query
     * @return string Research context to include in prompts, or empty string
     */
    protected function getResearchContext(User $user, string $query): string
    {
        try {
            $webResearch = app(WebResearchService::class);
            $availability = $webResearch->isAvailable($user);

            if (!$availability['any']) {
                return '';
            }

            // Use Perplexity for deep research if available, otherwise SerpAPI
            if ($availability['perplexity']) {
                $result = $webResearch->deepResearch($query, $user);
                if (!empty($result['answer'])) {
                    $context = "--- WEB RESEARCH CONTEXT ---\n{$result['answer']}\n";
                    if (!empty($result['citations'])) {
                        $context .= "Sources: " . implode(', ', array_slice($result['citations'], 0, 3)) . "\n";
                    }
                    $context .= "---\n";
                    return $context;
                }
            } elseif ($availability['serpapi']) {
                $results = $webResearch->searchWeb($query, $user, 'general', 3);
                if (!empty($results['results'])) {
                    return $webResearch->formatAsContext(['web_results' => $results['results']]);
                }
            }
        } catch (\Exception $e) {
            Log::warning('Research context fetch failed', ['query' => $query, 'error' => $e->getMessage()]);
        }

        return '';
    }

    /**
     * Token usage accumulated by callAi() during the current step execution.
     * Reset in executeStep(), flushed into the AiExecutionLog entry.
     */
    protected int $stepTokensInput = 0;
    protected int $stepTokensOutput = 0;
    protected ?string $stepModelUsed = null;

    /** Whether callAi() runs inside executeStep() (tokens logged with the step). */
    protected bool $inStepExecution = false;

    /** Tokens of all callAi() calls since the last takeUsage() (advice, info questions, planning). */
    protected int $usageTokensInput = 0;
    protected int $usageTokensOutput = 0;

    /** The model that answered the last of those calls, as usage records name it. */
    protected ?string $usageModel = null;

    /**
     * Tokens the agent used since the last call, which resets the count, and the model that
     * answered last. The chat records them with the answer (advice and plans showed 0 tokens);
     * the tokens are already charged.
     *
     * @return array{tokens_input: int, tokens_output: int, model: ?string}
     */
    public function takeUsage(): array
    {
        $usage = [
            'tokens_input' => $this->usageTokensInput,
            'tokens_output' => $this->usageTokensOutput,
            'model' => $this->usageModel,
        ];
        $this->usageTokensInput = 0;
        $this->usageTokensOutput = 0;
        $this->usageModel = null;

        return $usage;
    }

    /**
     * Call AI provider with prompt.
     * Supports per-task model routing via AiBrainSettings.
     * Records REAL token usage: accumulates per-step counters and charges today's statistics
     * and the running task's token budget (Brain 2.0, D5; TaskTokenBudget).
     */
    protected function callAi(string $prompt, array $options = [], ?User $user = null, ?string $task = null): string
    {
        // A task that used its token limit makes no further AI call (TaskTokenBudget)
        \App\Services\Brain\TaskTokenBudget::ensureAvailable($user?->id);

        // The model assigned to the task in the advanced settings, else the Brain model, else the
        // first usable integration (AiBrainSettings::aiFor)
        if ($user) {
            [$integration, $model] = AiBrainSettings::getForUser($user->id)->aiFor($task ?? 'conversation');
            if ($model) {
                $options['model'] = $model;
            }
        } else {
            $integration = $this->aiService->getDefaultIntegration();
        }

        if (!$integration) {
            $obstacle = PlanState::obstacle();

            throw ($user ? $obstacle?->speakTo($user) : $obstacle) ?? new \RuntimeException('No AI integration configured');
        }

        $startTime = microtime(true);
        $prompt = AiService::prependDateContext($prompt, $user?->timezone);

        try {
            // With a user the fallback below chooses who answers instead of a ChatGPT plan that stops
            $result = $this->aiService->generateContentWithUsage($prompt, $integration, $options, standIn: $user === null);
        } catch (\Exception $e) {
            // The model assigned to the task failed (a free Gemini key has no quota for 2.5 Pro,
            // a key was revoked...): retry once on the Brain model instead of failing the step
            $fallback = $user ? AiBrainSettings::getForUser($user->id)->fallbackAi($integration, $options['model'] ?? null) : null;
            if (!$fallback) {
                throw $user && $e instanceof PlanException ? $e->speakTo($user) : $e;
            }

            Log::warning('Brain task model failed, retrying on the Brain model', [
                'task' => $task,
                'integration_id' => $integration->id,
                'model' => $options['model'] ?? $integration->default_model,
                'error' => mb_substr($e->getMessage(), 0, 300),
            ]);

            [$integration, $fallbackModel] = $fallback;
            unset($options['model']);
            if ($fallbackModel) {
                $options['model'] = $fallbackModel;
            }

            $result = $this->aiService->generateContentWithUsage($prompt, $integration, $options);
        }

        $tokensIn = $result['tokens_input'];
        $tokensOut = $result['tokens_output'];

        $this->stepTokensInput += $tokensIn;
        $this->stepTokensOutput += $tokensOut;
        $this->usageTokensInput += $tokensIn;
        $this->usageTokensOutput += $tokensOut;
        $this->stepModelUsed = $result['model'] ?? $this->stepModelUsed;
        $this->usageModel = $result['model'] ?? $this->usageModel;

        if ($user && ($tokensIn + $tokensOut) > 0) {
            try {
                AiBrainSettings::getForUser($user->id)->addTokensUsed($tokensIn + $tokensOut);
            } catch (\Exception $e) {
                Log::warning('Failed to record Brain token usage', ['error' => $e->getMessage()]);
            }

            // Plan/advise-time calls (outside executeStep) get their own log row,
            // so the Monitor's token/cost aggregation sees ALL spend exactly once
            if (!$this->inStepExecution) {
                try {
                    AiExecutionLog::logSuccess(
                        $user->id,
                        $this->getName(),
                        'ai_call:' . ($task ?? 'general'),
                        [],
                        [],
                        $tokensIn,
                        $tokensOut,
                        $this->stepModelUsed,
                        (int) ((microtime(true) - $startTime) * 1000)
                    );
                } catch (\Exception $e) {
                    // Logging must never break the agent
                }
            }
        }

        return $result['text'];
    }

    /**
     * Create an action plan with steps.
     */
    protected function createPlan(
        User $user,
        string $intent,
        string $title,
        ?string $description,
        array $steps,
        ?int $conversationId = null,
    ): AiActionPlan {
        $settings = AiBrainSettings::getForUser($user->id);

        // Validate steps against the ToolRegistry at plan-creation time:
        // invalid action types are rejected HERE (with a clear log), not at
        // execution time. A plan with zero valid steps is a planning failure.
        $agentName = $this->getName();
        $validSteps = [];
        foreach ($steps as $step) {
            $actionType = $step['action_type'] ?? '';
            if (\App\Services\Brain\Tools\ToolRegistry::isValidAction($agentName, $actionType)) {
                $validSteps[] = $step;
            } else {
                Log::warning('Plan step rejected: unknown action for agent', [
                    'agent' => $agentName,
                    'action_type' => $actionType,
                    'step_title' => $step['title'] ?? '',
                ]);
            }
        }

        if (empty($validSteps)) {
            throw new \RuntimeException(
                "Plan for agent '{$agentName}' contains no valid steps (all action types unknown)"
            );
        }

        $steps = array_values($validSteps);

        $plan = AiActionPlan::create([
            'user_id' => $user->id,
            'ai_conversation_id' => $conversationId,
            'agent_type' => $this->getName(),
            // With the text of files it can be longer than the 64 KB of a TEXT column
            'intent' => mb_strcut($intent, 0, 60_000, 'UTF-8'),
            'title' => $title,
            'description' => $description,
            'plan_data' => [
                'steps' => $steps,
                ...$this->aboutProjects($user, $steps),
                ...CurrentProject::inBackground() && app(ProjectDirectory::class)->hasAny($user->id) ? [AiActionPlan::BACKGROUND => true] : [],
            ],
            'work_mode' => $settings->work_mode,
            'status' => 'draft',
            'total_steps' => count($steps),
        ]);

        foreach ($steps as $i => $step) {
            AiActionPlanStep::create([
                'ai_action_plan_id' => $plan->id,
                'step_order' => $i + 1,
                'action_type' => $step['action_type'],
                'title' => $step['title'],
                'description' => $step['description'] ?? null,
                'config' => $step['config'] ?? [],
            ]);
        }

        return $plan;
    }

    /**
     * What the owner should know about the lists a plan names: which are not of its project, and
     * whose mailbox Brain is going to write on the message. Nothing is decided by it.
     *
     * @return array{outside_project?: list<string>, sender?: string}
     */
    private function aboutProjects(User $user, array $steps): array
    {
        // The configs come from a model, so they can hold anything
        $configs = array_filter(array_column($steps, 'config'), is_array(...));
        $listIds = collect($configs)
            ->flatMap(fn (array $config) => [...array_values(Arr::wrap($config['list_ids'] ?? [])), $config['list_id'] ?? null])
            ->filter(fn ($id) => is_numeric($id))
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        if ($listIds === []) {
            return [];
        }

        $mailboxId = $this->senderIsKnownBeforeTheRun($steps) ? app(ProjectSender::class)->mailboxId($user, $listIds) : null;

        return array_filter([
            'outside_project' => app(ProjectLists::class)->outside($user, $listIds),
            'sender' => $mailboxId ? Mailbox::find($mailboxId)->from_email : null,
        ]);
    }

    /** Whether the plan will write the mailbox of the lists' project on a message of its own. */
    private function senderIsKnownBeforeTheRun(array $steps): bool
    {
        $writes = $createsMessage = false;

        foreach ($steps as $step) {
            $config = is_array($step['config'] ?? null) ? $step['config'] : [];

            // A text message has no mailbox
            if (($config['type'] ?? null) === 'sms') {
                return false;
            }

            // An existing message may carry a mailbox of its own. One the plan has created before
            // wins over the id: planners put the number of that step there
            if ($step['action_type'] === 'schedule_send' && ! empty($config['message_id']) && ! $createsMessage) {
                return false;
            }

            $createsMessage = $createsMessage || $step['action_type'] === 'create_message';
            $writes = $writes || self::writesMailbox($step['action_type'], $config);
        }

        return $writes;
    }

    /** Whether a step writes the mailbox of the lists' project on a message. */
    public static function writesMailbox(string $actionType, mixed $config): bool
    {
        $playbook = $config['playbook'] ?? null;

        return match ($actionType) {
            'schedule_send' => true,
            // A playbook that starts from a tag has no list to follow
            'create_funnel_from_playbook' => is_string($playbook)
                && (PlaybookService::PLAYBOOKS[$playbook]['trigger_type'] ?? null) === Funnel::TRIGGER_LIST_SIGNUP,
            default => false,
        };
    }

    /**
     * Execute a single step with retry logic.
     */
    protected function executeStep(AiActionPlanStep $step, User $user): array
    {
        $step->markExecuting();
        $startTime = microtime(true);
        $maxRetries = 2;
        $lastException = null;

        // Nothing is sent once an earlier step of the plan failed: the send would go out with
        // missing content or the wrong audience
        if (\App\Services\Brain\Tools\ToolRegistry::tierOf($step->action_type) === \App\Services\Brain\Tools\ToolRegistry::TIER_SEND
            && $step->plan->steps()->where('step_order', '<', $step->step_order)->where('status', 'failed')->exists()) {
            return $this->failStep($step, $user, __('brain.step_skipped_after_failure'));
        }

        // Reset per-step token accounting (accumulated by callAi)
        $this->stepTokensInput = 0;
        $this->stepTokensOutput = 0;
        $this->stepModelUsed = null;
        $this->inStepExecution = true;

        for ($attempt = 0; $attempt <= $maxRetries; $attempt++) {
            try {
                if ($attempt > 0) {
                    Log::info("Retrying step (attempt {$attempt})", [
                        'step_id' => $step->id,
                        'action_type' => $step->action_type,
                    ]);
                    usleep(500000); // 500ms delay between retries
                }

                $result = $this->executeStepAction($step, $user);

                // A step that reports failure is a failed step, not a completed one: "message not
                // found" or a send blocked by the safety checks used to count as done, and the plan
                // was reported as a success although nothing was sent
                if (($result['status'] ?? null) === 'failed') {
                    $failedResult = $result;
                    break;
                }

                $step->markCompleted($result);

                $durationMs = (int) ((microtime(true) - $startTime) * 1000);
                AiExecutionLog::logSuccess(
                    $user->id,
                    $this->getName(),
                    "execute_step:{$step->action_type}",
                    $step->config,
                    array_merge($result, ['attempts' => $attempt + 1]),
                    $this->stepTokensInput,
                    $this->stepTokensOutput,
                    $this->stepModelUsed,
                    $durationMs,
                    $step->ai_action_plan_id,
                    $step->id
                );

                $this->inStepExecution = false;

                return $result;

            } catch (\Exception $e) {
                $lastException = $e;

                // Only retry on transient/recoverable errors
                if ($attempt < $maxRetries && $this->isRetryableError($e)) {
                    Log::warning("Step execution failed, will retry", [
                        'step_id' => $step->id,
                        'attempt' => $attempt + 1,
                        'error' => $e->getMessage(),
                    ]);
                    continue;
                }

                break;
            }
        }

        $this->inStepExecution = false;

        if (isset($failedResult)) {
            $this->failStep($step, $user, (string) ($failedResult['message'] ?? __('brain.step_failed')), $failedResult);
        }

        // All retries exhausted — mark as failed
        $step->markFailed($lastException->getMessage());

        AiExecutionLog::logError(
            $user->id,
            $this->getName(),
            "execute_step:{$step->action_type}",
            $lastException->getMessage(),
            $step->config,
            $step->ai_action_plan_id,
            $step->id
        );

        throw $lastException;
    }

    /**
     * Record a step that did not succeed and stop the plan's step loop for it.
     *
     * @throws \RuntimeException always — the agents' loops report a thrown step as failed
     */
    protected function failStep(AiActionPlanStep $step, User $user, string $reason, array $result = []): never
    {
        $step->markFailed($reason);
        if (!empty($result)) {
            $step->update(['result' => $result]);
        }

        AiExecutionLog::logError(
            $user->id,
            $this->getName(),
            "execute_step:{$step->action_type}",
            $reason,
            $step->config,
            $step->ai_action_plan_id,
            $step->id
        );

        throw new \RuntimeException($reason);
    }

    /**
     * Check if an error is retryable (transient/recoverable).
     */
    protected function isRetryableError(\Exception $e): bool
    {
        // Retrying cannot help a task that used its token limit
        if ($e instanceof \App\Services\Brain\TaskTokenLimitExceeded) {
            return false;
        }

        $message = strtolower($e->getMessage());

        // Retry on timeout, rate limit, or temporary network errors
        return str_contains($message, 'timeout')
            || str_contains($message, 'rate limit')
            || str_contains($message, '429')
            || str_contains($message, '503')
            || str_contains($message, 'temporarily')
            || str_contains($message, 'connection');
    }

    /**
     * Execute a specific step action. Override in subclasses.
     */
    protected function executeStepAction(AiActionPlanStep $step, User $user): array
    {
        $this->failUnknownAction($step);
    }

    /**
     * Fail loudly on an action type the agent cannot execute.
     * Silent "noted" no-ops made plans look successful while doing nothing —
     * an unknown action is a planning error and must surface as a failed step.
     */
    protected function failUnknownAction(AiActionPlanStep $step): never
    {
        throw new \RuntimeException(
            "Unknown action type '{$step->action_type}' for agent '{$this->getName()}' — no executor implemented"
        );
    }

    /**
     * Parse JSON from AI response.
     */
    protected function parseJson(string $response): ?array
    {
        $response = trim($response);

        if (preg_match('/```(?:json)?\s*\n?(.*?)\n?```/s', $response, $matches)) {
            $response = $matches[1];
        }

        $data = json_decode($response, true);
        return is_array($data) ? $data : null;
    }
}

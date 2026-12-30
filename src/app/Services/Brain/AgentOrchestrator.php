<?php

namespace App\Services\Brain;

use App\Models\AiActionPlan;
use App\Models\AiActionPlanStep;
use App\Models\AiBrainActivityLog;
use App\Models\AiBrainSettings;
use App\Models\AiConversation;
use App\Models\AiConversationMessage;
use App\Models\AiExecutionLog;
use App\Models\AiGoal;
use App\Models\AiIntegration;
use App\Models\BrainOperatorTask;
use App\Models\BrainProject;
use App\Models\Subscriber;
use App\Models\User;
use App\Services\AI\AiService;
use App\Services\AI\ChatGptPlan\PlanException;
use App\Services\AI\ChatGptPlan\PlanState;
use App\Services\Brain\Agents\BaseAgent;
use App\Services\Brain\Agents\AnalyticsAgent;
use App\Services\Brain\Agents\CampaignAgent;
use App\Services\Brain\Agents\CrmAgent;
use App\Services\Brain\Agents\ListAgent;
use App\Services\Brain\Agents\MessageAgent;
use App\Services\Brain\Agents\ResearchAgent;
use App\Services\Brain\Agents\SegmentationAgent;
use App\Services\Brain\Attachments\AttachmentPayload;
use App\Services\Brain\Attachments\AttachmentRejected;
use App\Services\Brain\Attachments\AttachmentStore;
use App\Services\Brain\Attachments\ConversationFiles;
use App\Services\Brain\Attachments\FileDescriber;
use App\Services\Brain\Attachments\PictureAnswer;
use App\Services\Brain\Attachments\PictureRoute;
use App\Services\Brain\Attachments\PictureWalk;
use App\Services\Brain\Operator\CallPresenter;
use App\Services\Brain\Operator\Enums\CallOutcome;
use App\Services\Brain\Operator\Enums\TaskStatus;
use App\Services\Brain\Operator\OperatorAvailability;
use App\Services\Brain\Operator\OperatorRefused;
use App\Services\Brain\Operator\OperatorRunner;
use App\Services\Brain\Projects\CurrentProject;
use App\Services\Brain\Projects\ProjectContext;
use App\Services\Brain\Projects\ProjectDecision;
use App\Services\Brain\Projects\ProjectDirectory;
use App\Services\Brain\Projects\ProjectLists;
use App\Services\Brain\Projects\ProjectRecognition;
use App\Services\Brain\Skills\MarketingSalesSkill;
use App\Services\Brain\Skills\ResearchSkill;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use App\Services\Brain\SituationAnalyzer;
use InvalidArgumentException;

class AgentOrchestrator
{
    /** Not one of the agents: Brain works on such a request itself, with the connected tools. */
    protected const OPERATOR = 'operator';

    /** A message that is only one of these ends the task it answers, in the languages of the panel. */
    protected const STOP_WORDS = [
        'stop', 'cancel', 'abort',
        'anuluj', 'zatrzymaj', 'przerwij',
        'stopp', 'abbrechen', 'anhalten',
        'para', 'parar', 'cancelar', 'detener',
    ];

    protected array $agents = [];

    /** Intents classified in this request, by conversation and message. */
    protected array $intentCache = [];

    /** The conversation the last streamConversation() call resolved or opened. */
    public ?int $streamConversationId = null;

    /** Whether that call has applied the project of the request, so that nobody applies it again. */
    public bool $streamProjectEntered = false;

    public function __construct(
        protected AiService $aiService,
        protected ConversationManager $conversationManager,
        protected ModeController $modeController,
        protected KnowledgeBaseService $knowledgeBase,
        protected GoalPlanner $goalPlanner,
        protected SituationAnalyzer $situationAnalyzer,
        protected OperatorAvailability $operatorAvailability,
        protected AttachmentStore $attachmentStore,
        protected AttachmentPayload $attachmentPayload,
        protected PictureRoute $pictureRoute,
        protected FileDescriber $fileDescriber,
    ) {
        $this->registerAgents();
    }

    /**
     * Register all available specialist agents.
     */
    protected function registerAgents(): void
    {
        $this->agents = [
            'campaign' => app(CampaignAgent::class),
            'list' => app(ListAgent::class),
            'message' => app(MessageAgent::class),
            'crm' => app(CrmAgent::class),
            'analytics' => app(AnalyticsAgent::class),
            'segmentation' => app(SegmentationAgent::class),
            'research' => app(ResearchAgent::class),
            'revenue' => app(\App\Services\Brain\Agents\RevenueAgent::class),
            'funnel' => app(\App\Services\Brain\Agents\FunnelAgent::class),
            'deliverability' => app(\App\Services\Brain\Agents\DeliverabilityAgent::class),
        ];
    }

    /**
     * Get all registered agents.
     */
    public function getAgents(): array
    {
        return $this->agents;
    }

    /**
     * Process an incoming message from any channel.
     * This is the main entry point for the Brain.
     *
     * @param  array<int, int|string>  $attachmentIds  files of the user to send with the message
     * @param  int|string|null  $project  the owner's choice for the conversation, as ProjectRecognition::choose()
     *                                    takes it; null when nothing was chosen
     *
     * @throws AttachmentRejected when one of them cannot be sent; nothing is stored then
     */
    public function processMessage(
        string $message,
        User $user,
        string $channel = 'web',
        ?int $conversationId = null,
        bool $forceNew = false,
        array $attachmentIds = [],
        int|string|null $project = null,
    ): array {
        // One message is one task, with its own token limit (TaskTokenBudget). It learns its project
        // from the conversation, never from what the process did before
        return CurrentProject::run(null, fn () => TaskTokenBudget::run(
            $user,
            fn () => $this->runMessage($message, $user, $channel, $conversationId, $forceNew, $attachmentIds, $project),
        ));
    }

    /**
     * The work of processMessage(), run as one task.
     */
    protected function runMessage(
        string $message,
        User $user,
        string $channel,
        ?int $conversationId,
        bool $forceNew,
        array $attachmentIds,
        int|string|null $project,
    ): array {
        $startTime = microtime(true);
        [$files, $resent] = $this->attachmentStore->forMessage($user, $message, $attachmentIds);

        // Only the way back to the panel was lost
        if ($resent && $answer = $this->storedAnswer($resent)) {
            return $answer;
        }

        $filesOnly = $files->isNotEmpty() && trim($message) === '';
        $fileLine = $this->attachmentPayload->listLine($files);
        $settings = AiBrainSettings::getForUser($user->id);

        // Log brain activity start event for the activity bar
        AiBrainActivityLog::logEvent($user->id, 'brain_start', 'started', null, [
            'channel' => $channel,
        ]);

        [$integration, $conversationModel] = $this->brainModel($settings, 'conversation');

        // Stopping a task asks no model, so it works without one
        if (!$integration && !$this->isStopForOpenConversation($message, $user, $channel, $conversationId, $forceNew)) {
            return ['type' => 'error', 'message' => $this->noModelText($user)];
        }

        // Resolve conversation: the one of a message sent again, specific ID, force new, or auto-find
        if ($resent) {
            $conversation = $resent->conversation;
        } elseif ($conversationId) {
            $conversation = $this->conversationManager->getConversationById($conversationId, $user->id);
            if (!$conversation) {
                $conversation = $this->conversationManager->createNewConversation($user, $channel);
            }
        } elseif ($forceNew) {
            $conversation = $this->conversationManager->createNewConversation($user, $channel);
        } else {
            $conversation = $this->conversationManager->getConversation($user, $channel);
        }

        $this->enterProject($conversation, $user, $project);

        // Save user message
        $userMessage = $resent ?? $this->saveUserMessage($conversation, $message, $files);
        // Every path settles the project once, before it reads knowledge or starts any work
        $decision = null;

        try {
            // Step 0: Check if there's a pending agent awaiting user details
            $context = $conversation->context ?? [];
            $pendingAgent = $context['pending_agent'] ?? null;
            $repliesToOperator = $this->operatorSpokeLast($conversation, $user, $channel);
            $stopped = $this->isStopForOperator($message, $conversation, $user, $channel)
                ? $this->stopOperatorTasks($conversation, $user)
                : null;

            if ($stopped !== null) {
                $decision = $this->settleProject($conversation, $user, $message);
                $intent = ['intent' => 'operator_stop', 'agent' => self::OPERATOR];
                $result = $stopped;
            } elseif (!$integration) {
                // The task has ended by itself in the meantime
                return ['type' => 'error', 'message' => $this->noModelText($user)];
            } elseif ($pendingAgent && isset($this->agents[$pendingAgent])) {
                // User is replying to an info request — route directly to the agent
                $decision = $this->settleProject($conversation, $user, $message);
                $pendingIntent = $context['pending_intent'] ?? [];
                // The files of an earlier message are described in the pending intent already
                $bringsFiles = $userMessage->attachments()->exists();
                $pendingIntent['parameters'] = array_merge(
                    $pendingIntent['parameters'] ?? [],
                    ['user_details' => $bringsFiles ? $this->fileDescriber->withFiles($message, $userMessage, $conversation, $user) : $message]
                );

                // Clear pending state
                $conversation->update(['context' => array_diff_key($conversation->context ?? [], ['pending_agent' => '', 'pending_intent' => ''])]);

                $knowledgeContext = $this->knowledgeBase->getContext($user, $pendingIntent['task_type'] ?? 'general', query: trim(($pendingIntent['intent'] ?? '') . "\n" . $message));
                $intent = $pendingIntent;
                $intent['requires_agent'] = true;
                $intent['has_user_details'] = true;
                $result = $this->handleAgentRequest($intent, $user, $conversation, $channel, $knowledgeContext);
                $result = $bringsFiles ? $this->withFileNotices($result, $userMessage) : $result;
            } elseif ($repliesToOperator && $this->isBoundForOperator($message, $conversation, $user, $channel, $fileLine)) {
                $decision = $this->settleProject($conversation, $user, $message, $this->classified($message, $conversation, $channel, $fileLine));
                $intent = ['intent' => 'operator_reply', 'agent' => self::OPERATOR];
                $result = $this->handleOperatorRequest($message, $userMessage, $user, $conversation);
            } elseif ($filesOnly) {
                // There are no words to classify
                $decision = $this->settleProject($conversation, $user, $message);
                $knowledgeContext = $this->knowledgeBase->getContext($user, 'general')
                    . $this->goalPlanner->getActiveGoalsContext($user);
                $result = $this->handleConversation($message, $user, $conversation, $knowledgeContext, $integration, $conversationModel);
            } else {
                // Step 0.4: Deterministic follow-up detection
                // Short messages that look like replies to bot questions/proposals
                // should ALWAYS go to handleConversation with full history.
                // This prevents the AI classifier from misrouting them as new requests.
                $isFollowUp = !$repliesToOperator && $this->isFollowUpMessage($message, $conversation);

                if ($isFollowUp) {
                    Log::debug('Deterministic follow-up detected, routing to conversation handler', [
                        'message' => mb_substr($message, 0, 50),
                        'conversation_id' => $conversation->id,
                    ]);

                    // Clear awaiting_continuation flag
                    $ctx = $conversation->context ?? [];
                    if (!empty($ctx['awaiting_continuation'])) {
                        unset($ctx['awaiting_continuation']);
                        $conversation->update(['context' => $ctx]);
                    }

                    $decision = $this->settleProject($conversation, $user, $message);
                    $knowledgeContext = $this->knowledgeBase->getContext($user, 'general', query: $message);
                    $goalsContext = $this->goalPlanner->getActiveGoalsContext($user);
                    if ($goalsContext) {
                        $knowledgeContext .= $goalsContext;
                    }

                    $result = $this->handleConversation($message, $user, $conversation, $knowledgeContext, $integration, $conversationModel);
                } else {
                    // Step 0.5: Pre-check for situation_analysis keywords (deterministic, bypasses AI classification)
                    // This ensures well-known analysis requests always go to SituationAnalyzer
                    // instead of being misclassified by AI as general conversation.
                    $isSituationAnalysis = $this->isSituationRequest(mb_strtolower($message));

                    if ($isSituationAnalysis) {
                        // The stream, or a reply to the operator, may have classified it already
                        $decision = $this->settleProject($conversation, $user, $message, $this->classified($message, $conversation, $channel, $fileLine));
                        $result = $this->handleSituationAnalysis($user, $conversation, $settings);
                    } else {
                        // A request for the connected tools is no goal: the agents that work on
                        // goals cannot use them. Without the operator nothing is classified here
                        $forOperator = false;
                        if ($this->operatorAvailability->available($user, $channel)) {
                            $classified = $this->classifyIntent($message, $conversation, $user, $channel, $fileLine);
                            $decision = $this->settleProject($conversation, $user, $message, $classified);
                            $forOperator = $this->isForOperator($classified);
                        }

                        // Step 1: Check if this is a high-level goal
                        // Wrapped in try-catch: ai_goals table may not exist if migration hasn't been run
                        $goalData = null;
                        try {
                            // Goals are part of Brain autonomy (GOLD); without it the chat goes
                            // straight to intent classification. In advisory mode Brain only
                            // advises, so no goal (with plans to approve) is opened either
                            $goalData = !$forOperator && $settings->autonomyLicensed()
                                && $settings->effectiveMode() !== ModeController::MODE_MANUAL
                                ? $this->goalPlanner->isGoalRequest($message, $user, app(ProjectRecognition::class)->promptBlock($user, $conversation))
                                : null;
                        } catch (\Exception $e) {
                            Log::debug('Goal detection skipped (table may not exist)', ['error' => $e->getMessage()]);
                        }

                        if ($goalData) {
                            $decision ??= $this->settleProject($conversation, $user, $message, $goalData);

                            try {
                                // Create persistent goal and decompose
                                $result = $this->withFileNotices(
                                    $this->handleGoalRequest($goalData, $message, $userMessage, $user, $conversation),
                                    $userMessage,
                                );
                            } catch (\Exception $e) {
                                Log::warning('Goal handling failed, falling back to intent classification', ['error' => $e->getMessage()]);
                                $goalData = null; // Fall through to normal flow
                            }
                        }

                        if (!$goalData) {
                            // Step 2: Classify intent
                            $intent = $this->classifyIntent($message, $conversation, $user, $channel, $fileLine);
                            $decision ??= $this->settleProject($conversation, $user, $message, $intent);
                            // Used up: agents and the conversation keep the intent as it was without projects
                            unset($intent['project_id']);

                            if ($this->isForOperator($intent)) {
                                $result = $this->handleOperatorRequest($message, $userMessage, $user, $conversation);
                            // Step 2.5: Handle situation_analysis intent via SituationAnalyzer
                            } elseif (($intent['task_type'] ?? '') === 'situation_analysis') {
                                $result = $this->handleSituationAnalysis($user, $conversation, $settings);
                            } else {
                                // Step 3: Get knowledge context for this intent
                                $knowledgeContext = $this->knowledgeBase->getContext($user, $intent['task_type'] ?? 'general', query: $message);

                                // Inject active goal context
                                $goalsContext = $this->goalPlanner->getActiveGoalsContext($user);
                                if ($goalsContext) {
                                    $knowledgeContext .= $goalsContext;
                                }

                                // Step 4: Route to appropriate agent or handle as conversation
                                if ($intent['requires_agent']) {
                                    $request = $this->fileDescriber->withFiles($message, $userMessage, $conversation, $user);
                                    $intent['brief'] = $this->withUserRequest($intent, $message . "\n" . $this->fileDescriber->ownDescription())['intent'];
                                    $result = $this->withFileNotices(
                                        $this->handleAgentRequest($this->withUserRequest($intent, $request), $user, $conversation, $channel, $knowledgeContext),
                                        $userMessage,
                                    );
                                } else {
                                    $result = $this->handleConversation($message, $user, $conversation, $knowledgeContext, $integration, $conversationModel);
                                }
                            }
                        }
                    }
                }
            }

            // What is said about a task of the operator is in the conversation already
            $stored = $result['answer_stored'] ?? false;
            unset($result['answer_stored']);

            // A task stopped by its token limit says so, whichever of its steps hit the limit
            $result = $this->withTaskLimitNotice($result);

            // The plan may have stopped while the request was worked on: then another provider has
            // answered, and it names the conversation too
            if ($integration?->isChatGptPlan() && !$integration->fresh()?->isUsable()) {
                [$next, $nextModel] = $this->brainModel($settings, 'conversation');
                if ($next) {
                    [$integration, $conversationModel] = [$next, $nextModel];
                }
            }

            // Step 4: Ensure model label is present for display
            $modelUsed = $result['model'] ?? null;
            if (!$modelUsed && ($result['type'] ?? '') !== 'info_request') {
                // Without a model of its own the answer has the preferred model or integration default
                $modelUsed = $integration?->usageModel($conversationModel ?: ($integration->default_model ?: null));
            }
            if (!$modelUsed) {
                $modelUsed = ($result['type'] ?? '') === 'info_request' ? 'Brain' : 'unknown';
            }

            if (!$stored) {
                $this->conversationManager->addAssistantMessage(
                    $conversation,
                    $result['message'],
                    array_filter([
                        'intent' => $intent['intent'] ?? 'conversation',
                        'agent' => $intent['agent'] ?? null,
                        'work_mode' => $settings->work_mode,
                        'plan_id' => $result['plan_id'] ?? null,
                        'file_notices' => ($result['notices'] ?? []) ?: null,
                    ], fn ($value) => $value !== null),
                    $result['tokens_input'] ?? 0,
                    $result['tokens_output'] ?? 0,
                    $modelUsed,
                );
            }

            // Step 4.5: Auto-set continuation flag when bot proposes actions
            // This ensures follow-up replies route to handleConversation with full history
            // What follows an answer of the operator goes to the operator, so no flag is left for it
            // Files without a word are always answered with a question, and what is said next is a new request
            $this->maybeSetContinuationFlag($conversation, $filesOnly || isset($result['operator_task']) ? '' : $result['message']);

            // Step 5: Track token usage
            $totalTokens = ($result['tokens_input'] ?? 0) + ($result['tokens_output'] ?? 0);
            if (empty($result['tokens_charged'])) {
                $settings->addTokensUsed($totalTokens);
            }

            // Step 6: Auto-generate title for new conversations
            if ($integration && !$conversation->title && $conversation->message_count <= 3) {
                $this->generateConversationTitle($conversation, $filesOnly ? $fileLine : $message, $result['message'], $integration);
            }

            // Step 7: Auto-enrich knowledge base (async-friendly, but done inline for now)
            if ($conversation->message_count % 5 === 0) {
                // Disabled: AI auto-enrichment removed — only users can add KB entries
                // $this->tryAutoEnrich($user, $conversation);
            }

            // Log execution: a request the agent could not plan or carry out is a failure,
            // so it does not count towards the agent's success rate in the Monitor
            $durationMs = (int) ((microtime(true) - $startTime) * 1000);
            $failed = !empty($result['failed']) || ($result['type'] ?? '') === 'error';
            if ($failed) {
                AiExecutionLog::logError(
                    $user->id,
                    $intent['agent'] ?? 'orchestrator',
                    'process_message',
                    mb_substr((string) $result['message'], 0, 500),
                    ['message' => mb_substr($message, 0, 200)]
                );
            } else {
                AiExecutionLog::logSuccess(
                    $user->id,
                    $intent['agent'] ?? 'orchestrator',
                    'process_message',
                    ['message' => mb_substr($message, 0, 200)],
                    ['response_length' => strlen($result['message'])],
                    $result['tokens_input'] ?? 0,
                    $result['tokens_output'] ?? 0,
                    $modelUsed,
                    $durationMs
                );
            }

            // Log brain activity stop event
            AiBrainActivityLog::logEvent($user->id, 'brain_stop', $failed ? 'failed' : 'completed', $intent['agent'] ?? null, [
                'duration_ms' => $durationMs,
            ], $durationMs);

            // Add conversation metadata to result
            $result['conversation_id'] = $conversation->id;
            $result['model'] = $modelUsed;
            $result['notices'] ??= [];
            $result['title'] = $conversation->fresh()->title;

            return $this->withProject($result, $decision);

        } catch (\Exception $e) {
            Log::error('AgentOrchestrator error', [
                'user_id' => $user->id,
                'message' => $message,
                'error' => $e->getMessage(),
            ]);

            AiExecutionLog::logError(
                $user->id,
                'orchestrator',
                'process_message',
                $e->getMessage(),
                ['message' => mb_substr($message, 0, 200)]
            );

            // A message stopped by its token limit explains the limit (not "skipped"), and a
            // refusal of the ChatGPT plan says what is wrong with the plan
            $errorMsg = match (true) {
                $e instanceof TaskTokenLimitExceeded => TaskTokenBudget::exceededMessage() ?? $e->getMessage(),
                $e instanceof PlanException => $e->speakTo($user)->getMessage(),
                default => __('brain.processing_error'),
            };
            $this->conversationManager->addAssistantMessage($conversation, $errorMsg);

            return $this->withProject([
                'type' => 'error',
                'message' => $errorMsg,
                'conversation_id' => $conversation->id,
            ], $decision);
        }
    }

    /** What the request chose comes first; then the task works in the project the conversation has. */
    protected function enterProject(AiConversation $conversation, User $user, int|string|null $project): void
    {
        if ($project !== null) {
            try {
                app(ProjectRecognition::class)->choose($conversation, $user, $project);
            } catch (InvalidArgumentException) {
                // Archived or deleted since the request was checked: as if nothing was chosen,
                // because the message still has to be answered
            }
        }

        CurrentProject::swap(app(ProjectDirectory::class)->find($user->id, $conversation->brain_project_id));
    }

    /**
     * Settle the project of the message and go on in it.
     *
     * @param  ?array  $answer  what classifyIntent() or isGoalRequest() returned; only an answer of a model has a project_id
     */
    protected function settleProject(AiConversation $conversation, User $user, string $message, ?array $answer = null): ?ProjectDecision
    {
        $recognition = app(ProjectRecognition::class);
        $asked = $answer !== null && array_key_exists('project_id', $answer);

        $decision = $recognition->settle(
            $conversation,
            $user,
            $asked ? $recognition->fromAnswer($user, $answer['project_id']) : null,
            $asked,
            $message,
        );
        CurrentProject::swap($decision?->project);

        return $decision;
    }

    protected function withProject(array $result, ?ProjectDecision $decision): array
    {
        return $decision === null ? $result : [...$result, 'project' => $decision->toArray()];
    }

    /**
     * Saves the message together with its files, or neither.
     *
     * @param  Collection<int, \App\Models\BrainAttachment>  $files
     *
     * @throws AttachmentRejected when a file was sent or deleted in the meantime
     */
    protected function saveUserMessage(AiConversation $conversation, string $message, Collection $files): AiConversationMessage
    {
        if ($files->isEmpty()) {
            return $this->conversationManager->addUserMessage($conversation, $message);
        }

        return DB::transaction(function () use ($conversation, $message, $files) {
            $userMessage = $this->conversationManager->addUserMessage($conversation, $message);
            $this->attachmentStore->attach($files, $userMessage);

            return $userMessage;
        });
    }

    /** The answer a message already got, in the shape processMessage() returns; null when it has none. */
    protected function storedAnswer(AiConversationMessage $question): ?array
    {
        $conversation = $question->conversation;
        $answer = $this->answerTo($question);

        if (!$answer) {
            return null;
        }

        $planId = $answer->metadata['plan_id'] ?? null;
        $plan = $planId
            ? AiActionPlan::forUser($conversation->user_id)->where('status', 'pending_approval')->whereHas('pendingApproval')->find($planId)
            : null;
        $taskId = $answer->metadata['operator_task_id'] ?? null;
        $task = $taskId ? BrainOperatorTask::where('user_id', $conversation->user_id)->find($taskId) : null;

        return [
            'type' => $plan ? 'approval_request' : 'message',
            'message' => $answer->content,
            'model' => $answer->model_used,
            'tokens_input' => $answer->tokens_input ?? 0,
            'tokens_output' => $answer->tokens_output ?? 0,
            'notices' => $answer->metadata['file_notices'] ?? [],
            'conversation_id' => $conversation->id,
            'title' => $conversation->title,
            ...$planId ? ['plan_id' => $planId] : [],
            ...$plan ? ['plan' => self::planCard($plan)] : [],
            ...$task ? ['operator_task' => app(CallPresenter::class)->task($task)] : [],
        ];
    }

    protected function answerTo(AiConversationMessage $question): ?AiConversationMessage
    {
        return $question->conversation->messages()->where('role', 'assistant')->where('id', '>', $question->id)->reorder('id')->first();
    }

    /**
     * Adds what there is to say about the files read for an agent or the operator, also to an
     * answer that is in the conversation already.
     */
    protected function withFileNotices(array $result, AiConversationMessage $userMessage): array
    {
        $notices = array_values(array_unique([...$this->fileDescriber->notices(), ...$result['notices'] ?? []]));

        if ($notices === []) {
            return $result;
        }

        if (!empty($result['answer_stored']) && $answer = $this->answerTo($userMessage)) {
            $answer->update(['metadata' => [...$answer->metadata ?? [], 'file_notices' => $notices]]);
        }

        return ['notices' => $notices] + $result;
    }

    /**
     * Classify the user's intent using AI. The operator is offered only when it may work for this
     * user in this channel; without a channel it is not.
     *
     * @param  string  $fileLine  names the files of the message; only the model reads it, so that a
     *                            file name is never taken for the user's words
     * @return array the intent; with a key project_id, as the model gave it, only when a model has answered
     */
    public function classifyIntent(string $message, AiConversation $conversation, User $user, string $channel = '', string $fileLine = ''): array
    {
        // The web chat asks once while deciding whether to stream and again in processMessage();
        // the same message in the same conversation gets the same answer without a second AI call
        return $this->classified($message, $conversation, $channel, $fileLine)
            ?? $this->intentCache[$this->intentKey($message, $conversation, $channel, $fileLine)] = $this->classifyIntentWithAi($message, $conversation, $user, $this->operatorAvailability->available($user, $channel), $fileLine);
    }

    /** The intent of a message that was classified before in this request, or null. */
    protected function classified(string $message, AiConversation $conversation, string $channel, string $fileLine): ?array
    {
        return $this->intentCache[$this->intentKey($message, $conversation, $channel, $fileLine)] ?? null;
    }

    protected function intentKey(string $message, AiConversation $conversation, string $channel, string $fileLine): string
    {
        return $conversation->id . ':' . $channel . ':' . sha1($message . "\n" . $fileLine);
    }

    protected function classifyIntentWithAi(string $message, AiConversation $conversation, User $user, bool $withOperator, string $fileLine = ''): array
    {
        $settings = AiBrainSettings::getForUser($user->id);

        // The model assigned to "Orchestration (intent classification)" in the advanced settings,
        // else the Brain model — not whichever integration happens to come first
        [$integration, $model] = $this->brainModel($settings, 'orchestration');

        if (!$integration) {
            return [
                'requires_agent' => false,
                'intent' => 'conversation',
                'task_type' => 'general',
            ];
        }

        // Build intent classification prompt
        $recentContext = $conversation->getRecentMessages(10)
            ->load('attachments')
            ->map(fn($m) => "{$m->role}: {$m->textWithFiles()}")
            ->join("\n");
        $newMessage = $fileLine === '' ? $message : ltrim("{$message}\n{$fileLine}");

        $availableAgents = collect($this->agents)->map(fn(BaseAgent $agent) => [
            'name' => $agent->getName(),
            'capabilities' => $agent->getCapabilities(),
        ])->toArray();

        $agentDescriptions = collect($availableAgents)->map(function ($agent) {
            $caps = implode(', ', $agent['capabilities']);
            return "- {$agent['name']}: {$caps}";
        })->join("\n");

        // Every registered agent can be chosen (the revenue, funnel and deliverability agents
        // were missing from a hard-coded list, so the chat never reached them)
        $agentNames = implode('|', array_keys($this->agents));

        if ($withOperator) {
            $agentDescriptions .= "\n" . $this->operatorDescription($user);
            $agentNames .= '|' . self::OPERATOR;
        }

        // Get marketing/sales skill context for richer intent classification
        $langCode = $settings->resolveLanguage($user);
        $skillContext = MarketingSalesSkill::getSystemPrompt($langCode);

        // Add research skill context if research APIs are configured
        $researchContext = '';
        if ($settings->isResearchEnabled()) {
            $researchContext = "\n\n" . ResearchSkill::getSystemPrompt($langCode);
        }

        $prompt = <<<PROMPT
{$skillContext}
{$researchContext}

---

Classify the user's intent. Respond with VALID JSON ONLY.

AVAILABLE AGENTS:
{$agentDescriptions}

RECENT CONVERSATION CONTEXT:
{$recentContext}

NEW USER MESSAGE:
{$newMessage}

Respond in JSON:
{
  "requires_agent": true/false,
  "agent": "{$agentNames}|null",
  "intent": "short description of intent",
  "task_type": "{$agentNames}|situation_analysis|general",
  "confidence": 0.0-1.0,
  "parameters": {}
}

Set requires_agent=false for general questions, conversations, greetings, and questions about facts in the knowledge base (e.g. "how do we handle returns?", "what does plan X cost?") — those are answered in the conversation.
Questions about the user's OWN company, products, plans, prices, offer or processes are knowledge-base questions (requires_agent=false), even when research tools are available. Choose the research agent only when the user asks to search the web or to research competitors, markets, trends, news or other companies.
Set requires_agent=true when the user wants to PERFORM a specific action (e.g. create a campaign, research a topic, analyze competitors, etc.)
Set task_type="situation_analysis" (and requires_agent=false) when user asks for a holistic situation review, current state analysis, or overall assessment of their marketing/CRM situation (e.g. "przeanalizuj obecną sytuację", "analyze current situation", "co jest nie tak", "what should I do", "podsumuj stan", "give me an overview").

CRITICAL — CONTINUATION DETECTION:
If the recent conversation context shows the assistant just asked the user questions (like choices, preferences, details, or numbered options),
and the user message appears to be an ANSWER to those questions (e.g. numbered responses, short answers, selections like "1", "B", "yes", "poniedziałek", etc.),
then set requires_agent=false, intent="follow_up_answer" and task_type="general". This is a follow-up reply, NOT a new action request.
Examples of follow-up answers: "1 Biznesowy 2 B 3 poniedziałek", "business tone", "yes", "the second option", "lista B", "tak, wyślij", etc.
NEVER re-classify a follow-up answer as requiring an agent — the conversation handler will use the full history to generate a contextual response.
PROMPT;

        $projectBlock = app(ProjectRecognition::class)->promptBlock($user, $conversation);
        if ($projectBlock !== '') {
            $prompt .= "\n\n" . $projectBlock;
        }

        try {
            $options = ['max_tokens' => 500, 'temperature' => 0.1];
            if ($model) {
                $options['model'] = $model;
            }

            $response = BrainAi::generate($user, 'classify_intent', $prompt, $integration, $options);

            $parsed = $this->parseJson($response);

            if ($parsed) {
                $intent = array_merge([
                    'requires_agent' => false,
                    'agent' => null,
                    'intent' => 'conversation',
                    'task_type' => 'general',
                    'confidence' => 0.5,
                    'parameters' => [],
                    'project_id' => null,
                ], $parsed);

                if ($withOperator && $intent['agent'] === self::OPERATOR) {
                    // Also a question: only the tools can answer it
                    $intent['requires_agent'] = true;
                // An agent name the registry does not know cannot take the request
                } elseif (!empty($intent['requires_agent']) && !isset($this->agents[$intent['agent'] ?? ''])) {
                    $intent['requires_agent'] = false;
                    $intent['agent'] = null;
                }

                // A plain question sent to the research agent is answered in the conversation
                // (with the knowledge base) unless it asks for a web search: "what plans do we
                // have and what does the cheapest cost?" went to research, which in semi-automatic
                // mode means a research plan to approve for a question
                if (!empty($intent['requires_agent']) && ($intent['agent'] ?? null) === 'research'
                    && $this->isPlainQuestion($message) && !$this->asksForWebResearch($message)) {
                    $intent['requires_agent'] = false;
                    $intent['agent'] = null;
                    $intent['task_type'] = 'general';
                }
                if (!is_array($intent['parameters'])) {
                    $intent['parameters'] = [];
                }

                return $intent;
            }

            Log::warning('Intent classification returned no JSON', [
                'integration_id' => $integration->id,
                'model' => $model ?? $integration->default_model,
                'response' => mb_substr($response, 0, 300),
            ]);
        } catch (\Exception $e) {
            Log::warning('Intent classification failed', [
                'integration_id' => $integration->id,
                'model' => $model ?? $integration->default_model,
                'error' => $e->getMessage(),
            ]);
        }

        // Fallback: simple keyword matching
        return $this->fallbackIntentClassification($message);
    }

    /**
     * One line for the classification. The names come from the owner or the servers, so they are
     * quoted and kept on that line.
     */
    protected function operatorDescription(User $user): string
    {
        $names = array_map(
            fn (string $name) => json_encode(Str::limit(Str::squish($name), 60, ''), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            $this->operatorAvailability->connectionNames($user),
        );

        return '- ' . self::OPERATOR . ': works with the outside tools the user has connected (' . implode(', ', $names) . ');'
            . ' choose it, with requires_agent=true, for every request that needs one of them, also for a question that only they can answer';
    }

    protected function isForOperator(array $intent): bool
    {
        return !empty($intent['requires_agent']) && ($intent['agent'] ?? null) === self::OPERATOR;
    }

    /**
     * Let Brain work on the request with the connected tools, for as long as a chat request may
     * take. The operator has a mode of its own: the work mode of Brain does not matter here.
     */
    protected function handleOperatorRequest(
        string $message,
        AiConversationMessage $userMessage,
        User $user,
        AiConversation $conversation,
    ): array {
        $settings = AiBrainSettings::getForUser($user->id);
        $language = $settings->resolveLanguage($user);

        // One task at a time: a message never approves a call, and never starts work beside it
        foreach ($this->unfinishedOperatorTasks($conversation, $user)->orderByDesc('id')->get() as $task) {
            $unfinished = $this->tellUnfinished($task, $conversation, $settings, $language);

            if ($unfinished !== null) {
                return $unfinished;
            }
        }

        // Only now: a task that is still open takes no new request
        $instruction = $this->fileDescriber->withFiles($message, $userMessage, $conversation, $user);
        $history = $conversation->getRecentMessages(10)
            ->load('attachments')
            ->reject(fn (AiConversationMessage $said) => $said->is($userMessage))
            ->map(fn (AiConversationMessage $said) => ['role' => $said->role, 'content' => $said->textWithFiles()])
            ->values()->all();

        $runner = app(OperatorRunner::class);

        try {
            $task = $runner->start($user, $conversation, $instruction, $history);
        } catch (OperatorRefused $e) {
            $plan = $e->getPrevious();

            return $this->withFileNotices([
                'type' => 'message',
                'message' => $plan instanceof PlanException
                    ? $plan->speakTo($user, $language)->getMessage()
                    : $this->operatorText("refused.{$e->reason}", 'refused.other', $language),
                'model' => 'Brain',
            ], $userMessage);
        }

        $task = $runner->advance($task, (int) config('netsendo.brain_tools.operator.sync_seconds'));

        return $this->withFileNotices(
            $this->tellUnfinished($task, $conversation, $settings, $language)
                ?? $this->tellEnded($task->refresh(), $conversation, $language),
            $userMessage,
        );
    }

    /** What the runner has said in the conversation about a task that is over. */
    protected function tellEnded(BrainOperatorTask $task, AiConversation $conversation, string $language): array
    {
        // The runner has counted its message on a model of its own
        $conversation->refresh();

        return $this->operatorResult($task, $task->summary ?? $this->operatorText("ended.{$task->stop_reason}", 'ended.other', $language));
    }

    /**
     * Whether a message is the owner's word to stop the task the operator has just spoken about.
     * It counts also while the tools are stopped, without a licence or without a usable model, like
     * the button does.
     */
    protected function isStopForOperator(string $message, AiConversation $conversation, User $user, string $channel): bool
    {
        return config('netsendo.brain_tools.enabled')
            && $channel === OperatorAvailability::PANEL_CHANNEL
            && preg_match('/^(' . implode('|', self::STOP_WORDS) . ')[.!]?$/iu', trim($message)) === 1
            && $this->lastOperatorTaskId($conversation) !== null
            && $this->unfinishedOperatorTasks($conversation, $user)->exists();
    }

    /** The same for a message whose conversation is not opened yet; none is created to find out. */
    protected function isStopForOpenConversation(string $message, User $user, string $channel, ?int $conversationId, bool $forceNew): bool
    {
        $conversation = match (true) {
            (bool) $conversationId => $this->conversationManager->getConversationById($conversationId, $user->id),
            $forceNew => null,
            default => AiConversation::findActive($user->id, $channel),
        };

        return $conversation !== null && $this->isStopForOperator($message, $conversation, $user, $channel);
    }

    /** Ends every unfinished task of the conversation. Null when there is none any more. */
    protected function stopOperatorTasks(AiConversation $conversation, User $user): ?array
    {
        $ended = null;

        foreach ($this->unfinishedOperatorTasks($conversation, $user)->orderBy('id')->get() as $task) {
            $ended = app(OperatorRunner::class)->end($task, TaskStatus::Stopped, 'by_owner', CallOutcome::Rejected);
        }

        return $ended === null ? null : $this->tellEnded(
            $ended, $conversation, AiBrainSettings::getForUser($user->id)->resolveLanguage($user),
        );
    }

    /**
     * Says in the conversation that a task still works or waits, or returns null when it is over.
     * The runner ends a task under the lock of its row, so this is never said after its answer.
     */
    protected function tellUnfinished(
        BrainOperatorTask $task,
        AiConversation $conversation,
        AiBrainSettings $settings,
        string $language,
    ): ?array {
        return DB::transaction(function () use ($task, $conversation, $settings, $language) {
            $task = BrainOperatorTask::whereKey($task->id)->lockForUpdate()->first();

            if (!in_array($task?->status, [TaskStatus::Running, TaskStatus::Waiting], true)) {
                return null;
            }

            $text = __("brain.operator.progress.{$task->status->value}", [], $language);

            $this->conversationManager->addAssistantMessage($conversation, $text, [
                'agent' => self::OPERATOR,
                'work_mode' => $settings->work_mode,
                'operator_task_id' => $task->id,
            ], model: $task->usageModel());

            return $this->operatorResult($task, $text);
        });
    }

    /** The answer of the chat about a task, whose message is in the conversation already. */
    protected function operatorResult(BrainOperatorTask $task, string $text): array
    {
        return [
            'type' => 'message',
            'message' => $text,
            'model' => $task->usageModel(),
            'operator_task' => app(CallPresenter::class)->task($task),
            // The tokens of a task are charged while it works
            'tokens_charged' => true,
            'answer_stored' => true,
            'failed' => $task->status === TaskStatus::Failed,
        ];
    }

    protected function operatorText(string $key, string $otherwise, string $language): string
    {
        $key = Lang::has("brain.operator.{$key}", $language) ? $key : $otherwise;

        return __("brain.operator.{$key}", [], $language);
    }

    /** Whether the operator has spoken last in this conversation, so that a reply is one to it. */
    protected function operatorSpokeLast(AiConversation $conversation, User $user, string $channel): bool
    {
        return $this->operatorAvailability->available($user, $channel)
            && $this->lastOperatorTaskId($conversation) !== null;
    }

    /**
     * Whether a message after one of the operator belongs to it as well. A fixed reply is not
     * classified; what the plain chat would answer stays here, because that has no tools.
     */
    protected function isBoundForOperator(string $message, AiConversation $conversation, User $user, string $channel, string $fileLine = ''): bool
    {
        if ($this->isFixedReply($message)) {
            return true;
        }

        $intent = $this->classifyIntent($message, $conversation, $user, $channel, $fileLine);

        return $this->isForOperator($intent)
            || (empty($intent['requires_agent']) && ($intent['task_type'] ?? '') !== 'situation_analysis');
    }

    /** @return Builder<BrainOperatorTask> */
    protected function unfinishedOperatorTasks(AiConversation $conversation, User $user): Builder
    {
        return BrainOperatorTask::where('user_id', $user->id)
            ->where('ai_conversation_id', $conversation->id)
            ->whereIn('status', [TaskStatus::Running, TaskStatus::Waiting]);
    }

    /** The task of the last assistant message. Read each time: the queue writes messages as well. */
    protected function lastOperatorTaskId(AiConversation $conversation): ?int
    {
        return $conversation->messages()->where('role', 'assistant')
            ->reorder()->orderByDesc('created_at')->orderByDesc('id')
            ->first()?->metadata['operator_task_id'] ?? null;
    }

    /**
     * The integration and model Brain uses for a kind of work (see AiBrainSettings::aiFor()).
     *
     * @return array{0: ?AiIntegration, 1: ?string}
     */
    public function brainModel(AiBrainSettings $settings, string $task): array
    {
        return $settings->aiFor($task);
    }

    /** Why there is nobody to answer: what is wrong with the connected ChatGPT plan, or that nothing is connected. */
    protected function noModelText(User $user): string
    {
        return PlanState::obstacle()?->speakTo($user)->getMessage() ?? __('brain.no_ai_integration');
    }

    /**
     * Give the agent the user's own words next to the classified intent, so a short or generic
     * intent never replaces what the user actually asked for.
     */
    protected function withUserRequest(array $intent, string $message): array
    {
        $description = trim((string) ($intent['intent'] ?? ''));
        $message = trim($message);

        if ($message !== '' && !str_contains($description, $message)) {
            $intent['intent'] = $description === ''
                ? $message
                : $description . "\nUser's request: " . $message;
        }

        return $intent;
    }

    /**
     * Handle a request that requires a specialist agent.
     */
    protected function handleAgentRequest(
        array $intent,
        User $user,
        AiConversation $conversation,
        string $channel,
        string $knowledgeContext,
    ): array {
        $agentName = $intent['agent'] ?? null;
        $agent = $this->agents[$agentName] ?? null;

        if (!$agent) {
            return $this->handleConversation(
                __('brain.user_wants', ['intent' => $intent['intent']]),
                $user,
                $conversation,
                $knowledgeContext
            );
        }

        $settings = AiBrainSettings::getForUser($user->id);
        $agent->takeUsage(); // count this request's tokens only

        // In manual (advisory) mode, just provide advice without creating an action plan. The
        // agent's own mode decides, like it does for approvals: an agent set to "Advisory"
        // advises even when the global mode is semi-automatic
        if ($settings->getAgentMode($agentName) === ModeController::MODE_MANUAL) {
            return $this->withAgentUsage($agent->advise($intent, $user, $knowledgeContext), $agent);
        }

        // Check if conversation already has rich campaign/agent context
        // (prevents re-asking questions when the Brain already discussed a plan)
        $recentMsgs = $conversation->getRecentMessages(10);
        $hasRichContext = $recentMsgs->contains(function ($msg) {
            return $msg->role === 'assistant'
                && (str_contains($msg->content, 'kampani')
                    || str_contains($msg->content, 'campaign')
                    || str_contains($msg->content, 'E-mail 1')
                    || str_contains($msg->content, '📧')
                    || str_contains($msg->content, 'Struktura kampanii')
                    || str_contains($msg->content, 'Projekt kampanii'));
        });
        if ($hasRichContext) {
            $intent['parameters']['conversation_has_campaign_context'] = true;
        }

        // Info-gathering phase: ask for details before creating a plan
        // Skip if user already provided details via a prior info request
        if (empty($intent['has_user_details']) && $agent->needsMoreInfo($intent, $user, $knowledgeContext)) {
            // Save pending state in conversation context
            $context = $conversation->context ?? [];
            $context['pending_agent'] = $agentName;
            $context['pending_intent'] = $intent;
            $conversation->update(['context' => $context]);

            $questions = $agent->getInfoQuestions($intent, $user, $knowledgeContext);
            return $this->withAgentUsage([
                'type' => 'info_request',
                'message' => $questions,
            ], $agent);
        }

        // Create an action plan (with retry on failure)
        $plan = $agent->plan($intent, $user, $knowledgeContext);

        if (!$plan && TaskTokenBudget::exceeded()) {
            return $this->withAgentUsage([
                'type' => 'error',
                'message' => TaskTokenBudget::exceededMessage(),
                'failed' => true,
            ], $agent);
        }

        if (!$plan) {
            // Retry once with a simplified prompt approach
            Log::info('First plan attempt failed, retrying with simplified prompt', [
                'agent' => $agentName,
                // Never what was read in files: that is personal data
                'intent' => Str::limit(FileDescriber::withoutDescription($intent['intent'] ?? 'unknown'), 200),
            ]);

            // Add more context from the intent description
            $enrichedIntent = $intent;
            $enrichedIntent['parameters']['retry'] = true;
            $enrichedIntent['parameters']['original_message'] = $intent['intent'] ?? '';

            $plan = $agent->plan($enrichedIntent, $user, $knowledgeContext);
        }

        if (!$plan) {
            // Provide a more helpful error message instead of generic failure
            $intentDesc = $intent['intent'] ?? __('brain.user_wants', ['intent' => 'unknown']);
            return [
                'type' => 'message',
                'message' => __('brain.plan_failed_detail', [
                    'agent' => $agent->getLabel(),
                    'intent' => mb_substr(FileDescriber::withoutDescription($intentDesc), 0, 100),
                ]),
                'model' => $agent->takeUsage()['model'],
                'failed' => true,
            ];
        }

        // The plan belongs to the conversation that asked for it: its result is posted there
        // after an approval, and the chat can show its approve/reject buttons again
        if (!$plan->ai_conversation_id && $conversation->exists) {
            $plan->update(['ai_conversation_id' => $conversation->id]);
        }

        // A plan made for a goal counts towards that goal. Other requests from the chat belong to
        // no goal: linking them to whichever goal was active moved its progress with unrelated work
        $goalId = $intent['parameters']['goal_id'] ?? null;
        if ($goalId && !$plan->ai_goal_id) {
            try {
                $goal = AiGoal::forUser($user->id)->find($goalId);
                if ($goal) {
                    $goalStep = $intent['parameters']['goal_step'] ?? null;
                    $plan->update(array_filter([
                        'ai_goal_id' => $goal->id,
                        'plan_data' => $goalStep !== null
                            ? array_merge($plan->plan_data ?? [], ['goal_step' => (int) $goalStep])
                            : null,
                    ]));
                    $goal->updateProgress();
                }
            } catch (\Exception $e) {
                // ai_goals table may not exist yet if migration hasn't been run
            }
        }

        // Check if approval is needed (per-agent mode + destructive-step gate)
        if ($this->modeController->planRequiresApproval($plan, $user)) {
            $approval = $this->modeController->requestApproval($plan, $user, $channel);

            return $this->withAgentUsage([
                'type' => 'approval_request',
                'message' => $this->formatPlanForApproval($plan),
                'plan_id' => $plan->id,
                'approval_id' => $approval->id,
                'plan' => self::planCard($plan),
            ], $agent);
        }

        // Autonomous mode: execute immediately
        $result = $this->executePlan($plan, $user);

        return $result + ['model' => $agent->takeUsage()['model']];
    }

    /**
     * Execute an approved action plan.
     */
    public function executePlan(AiActionPlan $plan, User $user): array
    {
        // A plan run is one task with its own token limit (inside a chat message: part of it)
        return CurrentProject::runId($plan->brain_project_id, fn () => TaskTokenBudget::run(
            $user,
            fn () => $this->runPlan($plan, $user),
        ));
    }

    /**
     * The work of executePlan(), run as one task.
     */
    protected function runPlan(AiActionPlan $plan, User $user): array
    {
        $agentName = $plan->agent_type;
        $agent = $this->agents[$agentName] ?? null;

        if (!$agent) {
            $plan->markFailed(['error' => "Agent '{$agentName}' not found"]);
            return [
                'type' => 'error',
                'message' => __('brain.agent_not_found', ['agent' => $agentName]),
            ];
        }

        $plan->markStarted();

        // Log agent dispatch event
        AiBrainActivityLog::logEvent($user->id, 'agent_dispatch', 'started', $agentName, [
            'plan_id' => $plan->id,
        ]);

        try {
            // A run stopped by the task's token limit is a failed run and says why
            $result = $this->withTaskLimitNotice($agent->execute($plan, $user));

            // A plan whose change or send failed is a failed plan: it used to be "completed"
            // (and counted as a success) although nothing was sent
            $plan->refresh();
            $planFailed = ($result['type'] ?? '') === 'error' || !empty($result['failed']) || $this->planOutcomeFailed($plan);
            $summary = [
                'result' => $result['message'] ?? 'Completed',
                'completed_steps' => $plan->completed_steps,
                'failed_steps' => $plan->failed_steps,
            ];

            if ($planFailed) {
                $plan->markFailed($summary);
            } else {
                $plan->markCompleted($summary);
            }

            $aboutProject = $this->reportAboutProject($plan, $user);

            // Log agent completion event
            AiBrainActivityLog::logEvent($user->id, 'agent_complete', $planFailed ? 'failed' : 'completed', $agentName, [
                'plan_id' => $plan->id,
            ]);

            if ($planFailed) {
                // A goal records the failure (and pauses after repeated ones) like a crashed run
                $failureMessage = '';
                if ($plan->ai_goal_id) {
                    try {
                        $failureResult = $this->goalPlanner->handlePlanFailure($plan, mb_substr((string) ($result['message'] ?? ''), 0, 300), $user);
                        $failureMessage = "\n\n" . ($failureResult['message'] ?? '');

                        // "Retrying with another approach" — once: a step that fails twice
                        // waits for the user (GoalPlanner::getNextAction). A step stopped by the
                        // token limit is not retried: it would use the same tokens again
                        if (($failureResult['action'] ?? null) === 'retry' && !TaskTokenBudget::exceeded()) {
                            \App\Jobs\ContinueBrainGoalJob::dispatch($plan->ai_goal_id, $user->id)->afterCommit();
                        }
                    } catch (\Exception $e) {
                        Log::debug('Goal failure handling skipped', ['error' => $e->getMessage()]);
                    }
                }

                return [
                    'type' => 'execution_result',
                    'message' => ($result['message'] ?? __('brain.plan_execution_error', ['error' => ''])) . $aboutProject . $failureMessage,
                    'plan_id' => $plan->id,
                    'failed' => true,
                ];
            }

            // Disabled: AI style extraction to KB removed — only users can add KB entries
            // try {
            //     $this->knowledgeBase->extractStylePreferences($user, $plan);
            // } catch (\Exception $e) {
            //     Log::debug('Style extraction skipped', ['error' => $e->getMessage()]);
            // }

            // Post-execution: evaluate goal continuation
            $continuationMessage = '';
            try {
                $continuation = $this->evaluatePostExecution($plan, $user);
                if ($continuation) {
                    $continuationMessage = "\n\n" . ($continuation['message'] ?? '');
                }
            } catch (\Exception $e) {
                Log::debug('Post-execution evaluation skipped', ['error' => $e->getMessage()]);
            }

            return [
                'type' => 'execution_result',
                'message' => ($result['message'] ?? __('brain.plan_executed')) . $aboutProject . $continuationMessage,
                'plan_id' => $plan->id,
                'tokens_input' => $result['tokens_input'] ?? 0,
                'tokens_output' => $result['tokens_output'] ?? 0,
            ];

        } catch (\Exception $e) {
            $plan->markFailed(['error' => $e->getMessage()]);

            // Handle goal-aware failure recovery
            $failureMessage = '';
            try {
                $failureResult = $this->goalPlanner->handlePlanFailure($plan, $e->getMessage(), $user);
                AiBrainActivityLog::logEvent($user->id, 'plan_failure_handled', $failureResult['action'], $agentName, [
                    'plan_id' => $plan->id,
                    'action' => $failureResult['action'],
                ]);
                $failureMessage = "\n\n" . ($failureResult['message'] ?? '');
            } catch (\Exception $goalEx) {
                Log::debug('Goal failure handling skipped', ['error' => $goalEx->getMessage()]);
            }

            return [
                'type' => 'error',
                'message' => __('brain.plan_execution_error', ['error' => $e->getMessage()]) . $failureMessage,
                'plan_id' => $plan->id,
            ];
        }
    }

    /**
     * Tell the user when the running task was stopped by its token limit (TaskTokenBudget):
     * the explanation is added once, and the result counts as failed.
     */
    protected function withTaskLimitNotice(array $result): array
    {
        $limitMessage = TaskTokenBudget::exceededMessage();
        if ($limitMessage === null) {
            return $result;
        }

        $message = trim((string) ($result['message'] ?? ''));
        if (!str_contains($message, $limitMessage)) {
            $result['message'] = trim($message . "\n\n" . $limitMessage);
        }
        $result['failed'] = true;

        return $result;
    }

    /**
     * Attach the tokens the agent used to its answer. They are charged already
     * (BaseAgent::callAi), so processMessage must not charge them again. The answer is recorded
     * under the model the agent used; its questions stay under the name of Brain.
     */
    protected function withAgentUsage(array $result, BaseAgent $agent): array
    {
        $usage = $agent->takeUsage();
        if (!isset($result['tokens_input']) && !isset($result['tokens_output'])) {
            $result['tokens_input'] = $usage['tokens_input'];
            $result['tokens_output'] = $usage['tokens_output'];
            $result['tokens_charged'] = true;
        }

        return ($result['type'] ?? '') === 'info_request' ? $result : $result + ['model' => $usage['model']];
    }

    /** Words that ask for a web search or outside research (PL, EN, DE, ES stems). */
    protected const WEB_RESEARCH_KEYWORDS = [
        'zbadaj', 'wyszukaj', 'poszukaj', 'internet', 'w sieci', 'google', 'konkurenc', 'rynk', 'trend', 'branż',
        'news', 'wiadomości z', 'research', 'search', 'look up', 'competitor', 'industry',
        'recherch', 'wettbewerb', 'konkurrenz', 'markt', 'investiga', 'busca', 'competencia', 'mercado', 'tendencia',
    ];

    protected function isPlainQuestion(string $message): bool
    {
        $lower = mb_strtolower(trim($message));

        return str_ends_with($lower, '?')
            || (bool) preg_match('/^(jak|jaki|jaka|jakie|ile|czy|co|kiedy|gdzie|dlaczego|what|how|which|when|where|why|is|are|do|does|wie|was|welche|wann|qué|cómo|cuál|cuánto)\b/u', $lower);
    }

    protected function asksForWebResearch(string $message): bool
    {
        $lower = mb_strtolower($message);
        foreach (self::WEB_RESEARCH_KEYWORDS as $keyword) {
            if (str_contains($lower, $keyword)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The plan as the chat shows it with approve/reject buttons. Every answer that carries the card
     * gets it here, so the public API of an account without projects never sees their fields.
     */
    public static function planCard(AiActionPlan $plan): array
    {
        $steps = $plan->steps()->orderBy('step_order')->get();

        return [
            'id' => $plan->id,
            'title' => $plan->title,
            ...app(ProjectDirectory::class)->shownIn(request(), $plan->user_id) ? self::planProject($plan, $steps) : [],
            'steps' => $steps->map(fn ($step) => [
                'action' => $step->action_type,
                'description' => $step->title,
                'tier' => \App\Services\Brain\Tools\ToolRegistry::tierOf($step->action_type),
            ])->values()->all(),
        ];
    }

    /**
     * What a plan shows about projects: its own, also an archived one, the mailbox its mail goes
     * out from when Brain chose it, and the lists beyond the project.
     *
     * @param  iterable<AiActionPlanStep>  $steps  the plan's steps; a caller with many plans has them loaded
     * @return array{project: ?string, sender: ?string, outside_project: list<string>}
     */
    public static function planProject(AiActionPlan $plan, iterable $steps): array
    {
        return [
            'project' => $plan->project?->name,
            // The plan's expectation counts only until a step could write the real one
            'sender' => self::senderDecided($steps) ? self::writtenSender($steps) : $plan->plan_data['sender'] ?? null,
            'outside_project' => array_map(fn (string $label) => ProjectLists::ownerLabel($label), self::outsideLabels($plan, $steps)),
        ];
    }

    /**
     * Whether a step that writes the mailbox has run to its end, also to a failure.
     *
     * @param  iterable<AiActionPlanStep>  $steps
     */
    private static function senderDecided(iterable $steps): bool
    {
        $steps = collect($steps);
        $firstFailed = $steps->where('status', 'failed')->min('step_order');

        return $steps->contains(fn ($step) => BaseAgent::writesMailbox($step->action_type, $step->config) && match ($step->status) {
            'completed' => true,
            // A send after a failed step is skipped (BaseAgent::executeStep) and stored as failed too
            'failed' => $step->step_order === $firstFailed
                || \App\Services\Brain\Tools\ToolRegistry::tierOf($step->action_type) !== \App\Services\Brain\Tools\ToolRegistry::TIER_SEND,
            default => false,
        });
    }

    /** @param  iterable<AiActionPlanStep>  $steps */
    private static function writtenSender(iterable $steps): ?string
    {
        return collect($steps)->map(fn ($step) => $step->result['sender'] ?? null)->filter()->unique()->implode(', ') ?: null;
    }

    /**
     * @param  iterable<AiActionPlanStep>  $steps
     * @return list<string> as stored
     */
    private static function outsideLabels(AiActionPlan $plan, iterable $steps): array
    {
        return collect($plan->plan_data['outside_project'] ?? [])
            ->concat(collect($steps)->flatMap(fn ($step) => $step->result['outside_project'] ?? []))
            ->unique()
            ->values()
            ->all();
    }

    /** What the approval and the report say about it; empty when there is nothing to say. */
    private static function projectLines(?string $sender, array $outside, ?string $locale = null): string
    {
        return implode("\n", array_filter([
            $sender ? __('brain.projects.sender', ['address' => $sender], $locale) : null,
            $outside ? __('brain.projects.outside', ['lists' => implode(', ', $outside)], $locale) : null,
        ]));
    }

    /**
     * The lines an approval outside the chat has about projects: the plan's own, its sender and the
     * lists beyond it. Empty when there is nothing to say, and always for an account without projects.
     */
    public static function approvalLines(AiActionPlan $plan): string
    {
        if (!app(ProjectDirectory::class)->hasAny($plan->user_id)) {
            return '';
        }

        $about = self::planProject($plan, $plan->steps()->get());

        return implode("\n", array_filter([
            $plan->project ? self::projectLine($plan->project) : null,
            self::projectLines($about['sender'], $about['outside_project']),
        ]));
    }

    public static function projectLine(BrainProject $project): string
    {
        return __('brain.projects.telegram.listed', ['name' => ProjectContext::printedName($project)]);
    }

    /** The end of the report of a plan that has run, in the owner's language also on the queue. */
    private function reportAboutProject(AiActionPlan $plan, User $user): string
    {
        $steps = $plan->steps()->get();
        $sender = self::writtenSender($steps);
        $labels = self::outsideLabels($plan, $steps);

        if (!$sender && !$labels) {
            return '';
        }

        $language = AiBrainSettings::getForUser($user->id)->resolveLanguage($user);

        return "\n\n" . self::projectLines($sender, array_map(fn (string $label) => ProjectLists::ownerLabel($label, $language), $labels), $language);
    }

    /**
     * Whether a finished plan failed: a failed step that changes or sends something, or every
     * step failed. A failed read-only step (one statistic missing from a report) does not fail
     * a plan whose other steps worked.
     */
    protected function planOutcomeFailed(AiActionPlan $plan): bool
    {
        $steps = $plan->steps()->get();
        $failed = $steps->where('status', 'failed');

        if ($failed->isEmpty()) {
            return false;
        }

        return $failed->count() === $steps->count()
            || $failed->contains(fn ($step) => \App\Services\Brain\Tools\ToolRegistry::tierOf($step->action_type) !== \App\Services\Brain\Tools\ToolRegistry::TIER_READ);
    }

    /**
     * Evaluate post-execution: check goal progress and determine continuation.
     *
     * After an agent completes a plan, this method:
     *  1. Updates the related goal's progress
     *  2. If goal is fully completed — returns a completion report
     *  3. If goal has remaining sub-plans — reports what's next (CRON will pick it up)
     *  4. For standalone plans (no goal) — returns null
     */
    protected function evaluatePostExecution(AiActionPlan $plan, User $user): ?array
    {
        // Only process plans linked to a goal
        if (!$plan->ai_goal_id) {
            return null;
        }

        try {
            $goal = AiGoal::find($plan->ai_goal_id);
            if (!$goal) {
                return null;
            }

            // Refresh goal progress based on all linked plans
            $goal->updateProgress();
            $goal->refresh();

            // Log goal progress event
            AiBrainActivityLog::logEvent($user->id, 'goal_progress', 'completed', null, [
                'goal_id' => $goal->id,
                'goal_title' => $goal->title,
                'progress' => $goal->progress_percent,
                'completed_plans' => $goal->completed_plans,
                'total_plans' => $goal->total_plans,
            ]);

            // Goal completed — generate completion report
            if ($goal->status === 'completed') {
                AiBrainActivityLog::logEvent($user->id, 'goal_completed', 'completed', null, [
                    'goal_id' => $goal->id,
                    'title' => $goal->title,
                ]);

                return [
                    'type' => 'goal_completed',
                    'message' => __('brain.goals.completed_report', [
                        'title' => $goal->title,
                        'count' => $goal->completed_plans,
                    ]),
                    'goal_id' => $goal->id,
                ];
            }

            // Goal still in progress — check what's next
            $nextAction = $this->goalPlanner->getNextAction($goal);

            if ($nextAction) {
                // The next step starts on the queue once this plan is done (the message used
                // to promise it while only an enabled hourly cron ever did)
                \App\Jobs\ContinueBrainGoalJob::dispatch($goal->id, $user->id)->afterCommit();

                return [
                    'type' => 'goal_continuation',
                    'message' => __('brain.goals.continued_next_plan', [
                        'plan' => $nextAction['title'] ?? $nextAction['intent'] ?? '',
                    ]),
                    'goal_id' => $goal->id,
                    'next_action' => $nextAction,
                    'progress' => $goal->progress_percent,
                ];
            }

            // No next action available (all decomposed, but maybe needs re-decomposition)
            return null;
        } catch (\Exception $e) {
            Log::debug('evaluatePostExecution failed', [
                'plan_id' => $plan->id,
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }

    /**
     * Handle a high-level goal request.
     * Creates persistent goal, decomposes it, and starts first plan.
     */
    protected function handleGoalRequest(
        array $goalData,
        string $message,
        AiConversationMessage $userMessage,
        User $user,
        AiConversation $conversation,
    ): array {
        $settings = AiBrainSettings::getForUser($user->id);
        // Before the goal is there, because the token limit can stop the read
        $request = $this->fileDescriber->withFiles($message, $userMessage, $conversation, $user);

        // Create persistent goal
        $goal = $this->goalPlanner->createGoal(
            $user,
            $goalData['title'] ?? 'New Goal',
            $goalData['description'] ?? null,
            $goalData['priority'] ?? 'medium',
            $goalData['success_criteria'] ?? null,
            $conversation->id,
        );

        // The title and the description say nothing of the files. The goal keeps what was read in
        // them for its planning and for the agents of its steps, which may start days later
        if ($request !== $message) {
            $goal->addContext(AiGoal::REQUEST, $request);
        }

        // Log goal creation
        AiBrainActivityLog::logEvent($user->id, 'goal_created', 'started', null, [
            'goal_id' => $goal->id,
            'title' => $goal->title,
        ]);

        // Decompose into sub-plans
        $subPlans = $this->goalPlanner->decomposeGoal($goal, $user);

        if (empty($subPlans)) {
            // Fallback: create a single plan via the appropriate agent
            $intent = [
                'requires_agent' => true,
                'agent' => $goalData['agent'] ?? 'campaign',
                'intent' => $goalData['description'] ?? $goalData['title'],
                'task_type' => $goalData['agent'] ?? 'campaign',
                'confidence' => 0.8,
                'parameters' => ['goal_id' => $goal->id],
            ];
            $intent['brief'] = $intent['intent'] . "\n" . $this->fileDescriber->ownDescription();

            $knowledgeContext = $this->knowledgeBase->getContext($user, $intent['task_type'], query: $intent['intent'] ?? null);
            return $this->handleAgentRequest($this->withGoalRequest($intent, $goal), $user, $conversation, 'web', $knowledgeContext);
        }

        // Format the goal overview for the user
        $message = "🎯 **" . __('brain.goals.created', ['title' => $goal->title]) . "**\n\n";

        if ($goal->description) {
            $message .= "{$goal->description}\n\n";
        }

        $message .= "📋 **" . __('brain.goals.plan_overview') . "** ({$goal->priority})\n";
        foreach ($subPlans as $plan) {
            $order = $plan['order'] ?? '•';
            $agentEmoji = match ($plan['agent'] ?? '') {
                'campaign' => '📧',
                'list' => '📋',
                'message' => '✉️',
                'crm' => '👥',
                'analytics' => '📊',
                'segmentation' => '🎯',
                'research' => '🔍',
                default => '📌',
            };
            $message .= "  {$order}. {$agentEmoji} {$plan['title']}\n";
            if (!empty($plan['description'])) {
                $message .= "     ↳ {$plan['description']}\n";
            }
        }

        // The first step starts now in every mode: semi-automatic gets its plan to approve (the
        // chat used to say "approve each step" with nothing to approve), autonomous runs it.
        // The next steps follow as each plan finishes (ContinueBrainGoalJob)
        $firstStep = $this->goalPlanner->getNextAction($goal->fresh());
        $result = [
            'type' => 'goal_created',
            'goal_id' => $goal->id,
        ];

        if ($firstStep) {
            $message .= "\n⚡ " . __('brain.goals.starting_first_plan', ['plan' => $firstStep['title'] ?? '']) . "\n";
            $stepResult = $this->startGoalStep($goal, $firstStep, $user, $conversation, 'web');
            $message .= "\n" . ($stepResult['message'] ?? '');

            foreach (['type', 'plan_id', 'approval_id', 'plan', 'failed'] as $key) {
                if (array_key_exists($key, $stepResult)) {
                    $result[$key] = $stepResult[$key];
                }
            }
        }

        $result['message'] = $message;

        return $result;
    }

    /** Gives the agent the request behind the goal when it came with files, which no step repeats. */
    protected function withGoalRequest(array $intent, AiGoal $goal): array
    {
        if ($request = $goal->requestWithFiles()) {
            $intent['intent'] .= "\nThis is part of a goal the user asked for with these words and files:\n" . $request;
        }

        return $intent;
    }

    /**
     * Start one step of a goal's decomposition: the agent plans it, and the agent's mode decides
     * what happens next (advice, a plan waiting for approval, or an immediate run).
     */
    public function startGoalStep(
        AiGoal $goal,
        array $step,
        User $user,
        ?AiConversation $conversation = null,
        string $channel = 'web',
    ): array {
        // A goal step is one task with its own token limit
        return CurrentProject::runId($goal->brain_project_id, fn () => TaskTokenBudget::run(
            $user,
            fn () => $this->runGoalStep($goal, $step, $user, $conversation, $channel),
        ));
    }

    /**
     * The work of startGoalStep(), run as one task.
     */
    protected function runGoalStep(
        AiGoal $goal,
        array $step,
        User $user,
        ?AiConversation $conversation,
        string $channel,
    ): array {
        $agentName = $step['agent'] ?? 'campaign';
        $intentText = $step['intent'] ?? $step['title'] ?? $goal->title;
        if (!empty($step['description']) && $step['description'] !== $intentText) {
            $intentText .= "\n" . $step['description'];
        }

        $intent = [
            'requires_agent' => true,
            'agent' => $agentName,
            'intent' => $intentText,
            'task_type' => $agentName,
            'confidence' => 0.9,
            'channel' => $channel,
            // The step brief comes from the goal: no "tell me more" round trip
            'has_user_details' => true,
            'parameters' => [
                'goal_id' => $goal->id,
                'goal_step' => $step['order'] ?? null,
            ],
        ];

        $intent = $this->withGoalRequest($intent, $goal);
        $conversation ??= $goal->conversation ?? new AiConversation(['user_id' => $user->id]);

        $knowledgeContext = $this->knowledgeBase->getContext($user, $agentName, query: $intentText);
        return $this->withTaskLimitNotice(
            $this->handleAgentRequest($intent, $user, $conversation, $channel, $knowledgeContext),
        );
    }

    /**
     * Handle as regular conversation (no agent needed).
     */
    protected function handleConversation(
        string $message,
        User $user,
        AiConversation $conversation,
        string $knowledgeContext,
        ?AiIntegration $integration = null,
        ?string $preferredModel = null,
    ): array {
        if (!$integration) {
            [$integration, $routedModel] = $this->brainModel(AiBrainSettings::getForUser($user->id), 'conversation');
            $preferredModel ??= $routedModel;
        }

        if (!$integration) {
            return [
                'type' => 'message',
                'message' => $this->noModelText($user),
            ];
        }

        [$messages, $files] = $this->conversationManager->buildAiPayloadWithFiles(
            $conversation,
            $user,
            $knowledgeContext,
        );

        TaskTokenBudget::ensureAvailable($user->id);

        $settings = AiBrainSettings::getForUser($user->id);
        $answer = PictureAnswer::start($this->pictureRoute, $integration, $preferredModel ?: null, $settings, $files);
        $result = (new PictureWalk($this->aiService, $settings, $answer))->ask(
            fn () => json_encode($this->messagesFor($answer, $messages)),
            $this->chatOptions($conversation),
        );

        if ($result === null) {
            return [
                'type' => 'message',
                'message' => __('brain.attachments.no_model_reads_pictures'),
                'model' => 'Brain',
                'notices' => $answer->notices(),
            ];
        }

        return [
            'type' => 'message',
            'message' => $result['text'],
            'model' => $result['model'],
            'tokens_input' => $result['tokens_input'],
            'tokens_output' => $result['tokens_output'],
            'notices' => $answer->notices(),
        ];
    }

    /** What the chat asks a model with, on both of its paths, next to the pictures. */
    protected function chatOptions(AiConversation $conversation): array
    {
        return [
            'max_tokens' => 8000,
            'temperature' => 0.7,
            'session' => "chat:{$conversation->id}",
        ];
    }

    /**
     * The messages as they go out: when the pictures stay behind, the model is told so, because the
     * labels still name them.
     */
    protected function messagesFor(PictureAnswer $answer, array $messages): array
    {
        if ($answer->picturesDropped()) {
            $last = array_key_last(array_filter($messages, fn (array $message) => $message['role'] === 'user'));

            if ($last !== null) {
                $messages[$last]['content'] .= "\n" . ConversationFiles::PICTURES_NOT_SENT;
            }
        }

        return $messages;
    }

    /**
     * Stream a conversation response, yielding text chunks.
     *
     * Handles the same pre-flight logic as processMessage() but streams the AI response.
     * Non-streamable requests (agent actions) return null — caller should fallback to processMessage().
     *
     * @param callable $onComplete Called with (fullText, metadata) when streaming finishes
     * @param  array<int, int|string>  $attachmentIds  files of the user to send with the message
     * @param  int|string|null  $project  as in processMessage()
     * @return \Generator<string>|null Yields text chunks, or null if not streamable
     *
     * @throws AttachmentRejected when one of them cannot be sent; no message is stored then
     */
    public function streamConversation(
        string $message,
        User $user,
        string $channel = 'web',
        ?int $conversationId = null,
        bool $forceNew = false,
        ?callable $onComplete = null,
        array $attachmentIds = [],
        int|string|null $project = null,
    ): ?\Generator {
        return CurrentProject::run(null, fn () => $this->openStream(
            $message, $user, $channel, $conversationId, $forceNew, $onComplete, $attachmentIds, $project,
        ));
    }

    /**
     * The work of streamConversation(), run in the project of the conversation.
     */
    protected function openStream(
        string $message,
        User $user,
        string $channel,
        ?int $conversationId,
        bool $forceNew,
        ?callable $onComplete,
        array $attachmentIds,
        int|string|null $project,
    ): ?\Generator {
        $startTime = microtime(true);
        $this->streamConversationId = null;
        $this->streamProjectEntered = false;
        [$files, $resent] = $this->attachmentStore->forMessage($user, $message, $attachmentIds);

        if ($resent) {
            // Sent before: processMessage() finds its answer or makes it
            $this->streamConversationId = $resent->ai_conversation_id;

            return null;
        }

        $filesOnly = $files->isNotEmpty() && trim($message) === '';
        $fileLine = $this->attachmentPayload->listLine($files);
        $settings = AiBrainSettings::getForUser($user->id);
        [$integration, $conversationModel] = $this->brainModel($settings, 'conversation');

        if (!$integration) {
            return null; // Fallback to synchronous
        }

        // Resolve conversation
        if ($conversationId) {
            $conversation = $this->conversationManager->getConversationById($conversationId, $user->id);
            if (!$conversation) {
                $conversation = $this->conversationManager->createNewConversation($user, $channel);
            }
        } elseif ($forceNew) {
            $conversation = $this->conversationManager->createNewConversation($user, $channel);
        } else {
            $conversation = $this->conversationManager->getConversation($user, $channel);
        }

        // When this method returns null the caller continues in this same conversation
        $this->streamConversationId = $conversation->id;
        $this->enterProject($conversation, $user, $project);
        $this->streamProjectEntered = true;

        // DO NOT save user message here!
        // If this method returns null (non-streamable), the caller falls back to processMessage()
        // which saves the message itself. Saving here would create DUPLICATES.

        // Check for pending agent or classify intent
        $context = $conversation->context ?? [];
        $pendingAgent = $context['pending_agent'] ?? null;

        if ($pendingAgent && isset($this->agents[$pendingAgent])) {
            return null; // Agent flow — not streamable, processMessage will handle
        }

        if ($this->operatorSpokeLast($conversation, $user, $channel)
            || $this->isStopForOperator($message, $conversation, $user, $channel)) {
            return null; // Never plain chat, so not streamable — processMessage will choose who answers
        }

        // Check for deterministic follow-up BEFORE calling AI classifier
        // (same logic as processMessage Step 0.4)
        $isFollowUp = !$filesOnly && $this->isFollowUpMessage($message, $conversation);

        if ($filesOnly) {
            // There are no words to classify
            $intent = ['requires_agent' => false, 'intent' => 'conversation', 'task_type' => 'general'];
        } elseif ($isFollowUp) {
            Log::debug('Stream: follow-up detected, streaming with full history', [
                'message' => mb_substr($message, 0, 50),
            ]);

            // Clear awaiting_continuation flag
            $ctx = $conversation->context ?? [];
            if (!empty($ctx['awaiting_continuation'])) {
                unset($ctx['awaiting_continuation']);
                $conversation->update(['context' => $ctx]);
            }

            // Set intent as follow-up conversation (skip AI classification)
            $intent = [
                'requires_agent' => false,
                'intent' => 'follow_up_answer',
                'task_type' => 'general',
                'confidence' => 1.0,
                'parameters' => [],
            ];
        } else {
            // Classify intent using message text
            $intent = $this->classifyIntent($message, $conversation, $user, $channel, $fileLine);

            // Check for situation_analysis keywords (same pre-check as processMessage)
            if ($this->isSituationRequest(mb_strtolower($message))) {
                return null; // Situation analysis — not streamable, processMessage will handle
            }

            if ($intent['requires_agent']) {
                return null; // Agent flow — not streamable, processMessage will handle
            }
        }

        // Only now: processMessage() settles the project of every request handed over to it
        $decision = $this->settleProject($conversation, $user, $message, $intent);

        // Conversation mode — stream it!
        // NOW save the user message (only for successful streaming path)
        $this->saveUserMessage($conversation, $message, $files);

        $knowledgeContext = $this->knowledgeBase->getContext($user, $intent['task_type'] ?? 'general', query: $message);
        [$messages, $conversationFiles] = $this->conversationManager->buildAiPayloadWithFiles($conversation, $user, $knowledgeContext);
        $answer = PictureAnswer::start($this->pictureRoute, $integration, $conversationModel, $settings, $conversationFiles);
        $walk = new PictureWalk($this->aiService, $settings, $answer);
        // For the title: files without a message are named instead
        $said = $filesOnly ? $fileLine : $message;

        // A generator that yields chunks and persists on completion
        $stream = function () use (
            $messages, $answer, $walk, $said, $filesOnly,
            $conversation, $user, $message, $settings,
            $intent, $startTime, $onComplete, $decision
        ) {
            $fullText = '';
            $streamCompleted = false;
            // The answer is what the ChatGPT plan says about itself
            $planExplained = false;
            // No model has said anything, so the text is only about the failure
            $unanswered = false;
            $notices = [];
            $sent = $messages;

            try {
                while (!$streamCompleted) {
                    [$integration, $modelToUse] = [$answer->integration(), $answer->model()];
                    $sent = $this->messagesFor($answer, $messages);
                    // Before the text goes out, because the reader may leave at any chunk
                    $notices = $answer->notices();
                    $actualModel = $integration->usageModel($modelToUse ?: ($integration->default_model ?: null)) ?? 'unknown';

                    try {
                        foreach ($this->aiService->getProvider($integration)->generateTextStream(
                            json_encode($sent),
                            $modelToUse,
                            [...$this->chatOptions($conversation), 'images' => $answer->images()],
                        ) as $chunk) {
                            $fullText .= $chunk;
                            yield $chunk;
                        }

                        // A connection that times out ends the stream without an error
                        if (trim($fullText) === '') {
                            throw new \RuntimeException('The stream ended without any text');
                        }

                        $answer->answered();
                        $streamCompleted = true;
                    } catch (\Exception $e) {
                        // Another provider can begin the answer, but not go on with one half said
                        if ($fullText === '' && $walk->asksAgain($e)) {
                            continue;
                        }

                        if (!$answer->nothingReadsPictures()) {
                            throw $answer->failure($e);
                        }

                        $fullText = __('brain.attachments.no_model_reads_pictures');
                        $actualModel = 'Brain';
                        $notices = $answer->notices();
                        $streamCompleted = true;
                        yield $fullText;
                    }
                }
            } catch (\Exception $e) {
                Log::warning('Streaming interrupted or errored', [
                    'error' => $e->getMessage(),
                    'text_length' => strlen($fullText),
                ]);
                if (trim($fullText) === '') {
                    $notices = [];
                    $unanswered = true;
                    $planExplained = $e instanceof PlanException;
                    $fullText = $planExplained ? $e->speakTo($user)->getMessage() : __('brain.processing_error');

                    // What the plan says is for the person waiting, not only for the history
                    if ($planExplained) {
                        yield $fullText;
                    }
                }
            } finally {
                // Estimate tokens for streaming (APIs don't return usage during stream)
                // A picture is counted by itself, its base64 says nothing about its tokens, and only
                // when somebody answered. A request every model turned down has used none
                $refused = $answer->nothingReadsPictures();
                $pictures = $unanswered || $fullText === '' ? 0 : count($answer->images());
                $estimatedInputTokens = $refused ? 0 : (int) (strlen(json_encode($sent)) / 4)
                    + $pictures * (int) config('netsendo.brain_attachments.tokens_per_image');
                $estimatedOutputTokens = $refused ? 0 : (int) (strlen($fullText) / 4);

                // Always persist — even on disconnect, save what we have
                if ($fullText !== '') {
                    $this->conversationManager->addAssistantMessage(
                        $conversation,
                        $fullText,
                        [
                            'intent' => $intent['intent'] ?? 'conversation',
                            'agent' => null,
                            'work_mode' => $settings->work_mode,
                            'streamed' => true,
                            'completed' => $streamCompleted,
                            ...$notices ? ['file_notices' => $notices] : [],
                        ],
                        $estimatedInputTokens, $estimatedOutputTokens, $actualModel
                    );

                    // Track tokens
                    $estimatedTokens = $estimatedInputTokens + $estimatedOutputTokens;
                    $settings->addTokensUsed($estimatedTokens);

                    // Auto-generate title (only on full completion)
                    if ($streamCompleted && !$conversation->title && $conversation->message_count <= 3) {
                        $this->generateConversationTitle($conversation, $said, $fullText, $integration);
                    }

                    // Auto-enrich knowledge
                    if ($streamCompleted && $conversation->message_count % 5 === 0) {
                        // Disabled: AI auto-enrichment removed — only users can add KB entries
                        // $this->tryAutoEnrich($user, $conversation);
                    }

                    // Set continuation flag for follow-up detection
                    if ($streamCompleted) {
                        $this->maybeSetContinuationFlag($conversation, $filesOnly ? '' : $fullText);
                    }
                }

                // Log execution
                $durationMs = (int) ((microtime(true) - $startTime) * 1000);
                AiExecutionLog::logSuccess(
                    $user->id,
                    'orchestrator',
                    $streamCompleted ? 'stream_message' : 'stream_message_partial',
                    ['message' => mb_substr($message, 0, 200)],
                    ['response_length' => strlen($fullText), 'completed' => $streamCompleted],
                    $estimatedInputTokens, $estimatedOutputTokens, $actualModel, $durationMs
                );

                // Notify caller with metadata: after a whole answer, and when nobody answered, so that
                // the next message goes on in this conversation. What the plan says about itself has
                // gone out as text; the other sentence about a failure has not
                if (($streamCompleted || $unanswered) && $onComplete) {
                    $onComplete($this->withProject([
                        'conversation_id' => $conversation->id,
                        ...$streamCompleted ? ['model' => $actualModel] : [],
                        'title' => $conversation->fresh()->title,
                        'notices' => $notices,
                        ...$unanswered && !$planExplained ? ['message' => $fullText] : [],
                    ], $decision));
                }
            }
        };

        // It is read after this method has returned, when the project set above is gone again
        $current = CurrentProject::get();

        return (function () use ($stream, $current) {
            $outer = CurrentProject::swap($current);

            try {
                // Not kept in a variable: when the reader leaves, the stream has to end, and write
                // what was said, before the line below
                yield from $stream();
            } finally {
                CurrentProject::swap($outer);
            }
        })();
    }

    /**
     * Auto-generate a short conversation title using AI.
     */
    protected function generateConversationTitle(
        AiConversation $conversation,
        string $userMessage,
        string $aiResponse,
        AiIntegration $integration,
    ): void {
        try {
            // Resolve language for the title
            $userId = $conversation->user_id;
            $settings = AiBrainSettings::getForUser($userId);
            $user = User::find($userId);
            $langCode = $settings->resolveLanguage($user);
            $languageName = AiBrainSettings::getLanguageName($langCode);

            $prompt = <<<PROMPT
Generate a SHORT title (max 5 words) summarizing this conversation topic. Write the title in {$languageName}. Respond with ONLY the title, no quotes, no punctuation at the end.

User message: {$userMessage}
Response: {$aiResponse}

Title:
PROMPT;

            $title = $user
                ? BrainAi::generate($user, 'conversation_title', $prompt, $integration, [
                    'max_tokens' => 30,
                    'temperature' => 0.3,
                ])
                : $this->aiService->generateContent($prompt, $integration, [
                    'max_tokens' => 30,
                    'temperature' => 0.3,
                ]);

            $title = trim($title, " \n\r\t\"'.");
            if (mb_strlen($title) > 80) {
                $title = mb_substr($title, 0, 77) . '...';
            }

            if (!empty($title)) {
                $conversation->update(['title' => $title]);
            }
        } catch (\Exception $e) {
            Log::warning('Failed to generate conversation title', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Format plan for approval display.
     */
    protected function formatPlanForApproval(AiActionPlan $plan): string
    {
        $steps = $plan->steps()->orderBy('step_order')->get();

        $text = __('brain.plan_header', ['title' => $plan->title]) . "\n\n";

        if ($plan->description) {
            $text .= "{$plan->description}\n\n";
        }

        $text .= __('brain.steps_to_execute') . "\n";
        foreach ($steps as $step) {
            $text .= "  {$step->step_order}. {$step->title}\n";
            if ($step->description) {
                $text .= "     ↳ {$step->description}\n";
            }
        }

        $about = self::planProject($plan, $steps);
        if ($lines = self::projectLines($about['sender'], $about['outside_project'])) {
            $text .= "\n{$lines}\n";
        }

        $text .= "\n" . __('brain.mode_label', ['mode' => __($this->modeController->getModeLabel($plan->work_mode))]);
        $text .= "\n\n" . __('brain.approve_reject');

        return $text;
    }

    /**
     * Try to auto-enrich knowledge base from conversation.
     */
    protected function tryAutoEnrich(User $user, AiConversation $conversation): void
    {
        try {
            $recentMessages = $conversation->getRecentMessages(10)
                ->map(fn($m) => "{$m->role}: {$m->content}")
                ->join("\n");

            $this->knowledgeBase->autoEnrich($user, $recentMessages, "conversation:{$conversation->id}");
        } catch (\Exception $e) {
            Log::debug('Auto-enrichment skipped', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Phrases that ask for a review of the whole situation (handled by SituationAnalyzer).
     */
    protected const SITUATION_KEYWORDS = [
        'przeanalizuj sytuacj', 'przeanalizuj obecn', 'analiza sytuacji',
        'obecną sytuacj', 'obecny stan', 'podsumuj stan', 'co jest nie tak',
        'analyze situation', 'current state', 'analyze current',
        'situation analysis', 'give me an overview', 'marketing audit',
        'co poprawi', 'jak wyglada sytuacja', 'jak wygląda sytuacja',
        'jaki jest stan', 'podsumuj sytuacj', 'ocen sytuacj', 'oceń sytuacj',
    ];

    /**
     * Fallback intent classification using keyword matching, used only when the AI classifier
     * fails. A message goes to an agent only when it asks for something to be done (an action
     * verb) and names that agent's area; questions stay in the conversation, where the knowledge
     * base answers them. The agent always gets the user's own words as the intent.
     */
    protected function fallbackIntentClassification(string $message): array
    {
        $lower = mb_strtolower($message);

        if ($this->isSituationRequest($lower)) {
            return [
                'requires_agent' => false,
                'agent' => null,
                'intent' => 'situation_analysis',
                'task_type' => 'situation_analysis',
                'confidence' => 0.7,
                'parameters' => [],
            ];
        }

        $conversation = [
            'requires_agent' => false,
            'agent' => null,
            'intent' => 'conversation',
            'task_type' => 'general',
            'confidence' => 0.5,
            'parameters' => [],
        ];

        $actionVerbs = '(?:przygotuj|utw[oó]rz|stw[oó]rz|wy[sś]lij|zaplanuj|dodaj|usu[nń]|zbuduj|napisz|wygeneruj|uruchom|zaprojektuj|przeanalizuj|wyczy[sś][cć]|oczy[sś][cć]|otaguj|zbadaj|wyszukaj|poszukaj|zr[oó]b|ustaw|aktywuj|wstrzymaj|create|send|schedule|build|write|generate|add|remove|delete|run|launch|analy[sz]e|clean|research|find|set up)';
        if (!preg_match('/(?<!\p{L})' . $actionVerbs . '(?!\p{L})/u', $lower)) {
            return $conversation;
        }

        // Stems matched at the start of a word ("list" no longer matches "listopad")
        $patterns = [
            'funnel' => ['lejek', 'lejk', 'funnel', 'porzucon', 'win-back', 'winback', 'playbook'],
            'campaign' => ['kampani', 'newsletter', 'mailing', 'wysyłk', 'campaign', 'test a/b', 'a/b test'],
            'message' => ['treść', 'treści', 'temat', 'tematy', 'szablon', 'template', 'wiadomoś', 'sms', 'subject'],
            'list' => ['listę', 'listy', 'lista', 'list ', 'subskryben', 'subscriber', 'kontakty'],
            'crm' => ['crm', 'deal', 'lead', 'pipeline', 'zadani', 'prospekt', 'kontrahent'],
            'segmentation' => ['segment', 'tag', 'automatyzacj', 'automation', 'reguł'],
            'analytics' => ['statystyk', 'raport', 'report', 'open rate', 'wynik', 'trend'],
            'revenue' => ['przychód', 'przychod', 'revenue', 'rpm', 'ltv', 'zarobi'],
            'deliverability' => ['dostarczaln', 'deliverab', 'spf', 'dkim', 'dmarc', 'odbić', 'bounce', 'spam'],
            'research' => ['internet', 'konkuren', 'competitor', 'google', 'online', 'rynk', 'market'],
        ];

        foreach ($patterns as $agent => $stems) {
            if (!isset($this->agents[$agent])) {
                continue;
            }
            foreach ($stems as $stem) {
                if (preg_match('/(?<!\p{L})' . preg_quote($stem, '/') . '/u', $lower)) {
                    return [
                        'requires_agent' => true,
                        'agent' => $agent,
                        'intent' => trim($message),
                        'task_type' => $agent,
                        'confidence' => 0.4,
                        'parameters' => [],
                    ];
                }
            }
        }

        return $conversation;
    }

    /**
     * Whether a (lower-case) message asks for a review of the whole situation.
     */
    protected function isSituationRequest(string $lowerMessage): bool
    {
        foreach (self::SITUATION_KEYWORDS as $keyword) {
            if (mb_strpos($lowerMessage, $keyword) !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * Handle a situation analysis request from chat.
     * Uses SituationAnalyzer to gather real data + AI analysis,
     * then creates action plans from identified priorities.
     */
    protected function handleSituationAnalysis(
        User $user,
        AiConversation $conversation,
        AiBrainSettings $settings,
    ): array {
        AiBrainActivityLog::logEvent($user->id, 'situation_analysis', 'started');

        try {
            $result = $this->situationAnalyzer->analyzeAndCreateTasks($user);
        } catch (\Exception $e) {
            Log::error('Situation analysis failed', ['error' => $e->getMessage()]);
            return [
                'type' => 'message',
                'message' => __('brain.situation_analysis_error'),
            ];
        }

        if (!$result) {
            return [
                'type' => 'message',
                'message' => __('brain.situation_analysis_no_data'),
            ];
        }

        // Build compact report
        $langCode = $settings->resolveLanguage($user);
        $langName = AiBrainSettings::getLanguageName($langCode);

        $message = "🧠 **" . __('brain.situation_analysis_title') . "**\n\n";
        $message .= $result['summary'] . "\n";

        // Show priorities with created tasks
        if (!empty($result['priorities'])) {
            $message .= "\n📋 **" . __('brain.situation_analysis_priorities') . "**\n";
            foreach ($result['priorities'] as $i => $priority) {
                $num = $i + 1;
                $priorityEmoji = match ($priority['priority'] ?? 'medium') {
                    'high' => '🔴',
                    'medium' => '🟡',
                    'low' => '🟢',
                    default => '⚪',
                };
                $agentEmoji = match ($priority['agent'] ?? '') {
                    'campaign' => '📧',
                    'list' => '📋',
                    'message' => '✉️',
                    'crm' => '👥',
                    'analytics' => '📊',
                    'segmentation' => '🎯',
                    'research' => '🔍',
                    default => '📌',
                };
                $message .= "{$priorityEmoji} {$num}. {$agentEmoji} **{$priority['title']}**\n";
                if (!empty($priority['reasoning'])) {
                    $message .= "   ↳ {$priority['reasoning']}\n";
                }
            }
        }

        // Show created tasks
        $createdTasks = $result['created_tasks'] ?? [];
        if (!empty($createdTasks)) {
            $message .= "\n⚡ **" . __('brain.situation_analysis_tasks_created', ['count' => count($createdTasks)]) . "**\n";
            foreach ($createdTasks as $task) {
                $statusIcon = ($task['status'] ?? '') === 'completed' ? '✅' : '📝';
                $message .= "  {$statusIcon} {$task['title']}\n";
            }
        }

        // In autonomous mode, execute high-priority tasks immediately via direct dispatch
        if ($settings->work_mode === ModeController::MODE_AUTONOMOUS && !empty($createdTasks)) {
            $executed = 0;
            foreach ($createdTasks as $task) {
                if (($task['priority'] ?? 'medium') === 'high' && !empty($task['action']) && !empty($task['agent'])) {
                    try {
                        $taskResult = $this->executeCronTask($task, $user);
                        $executed++;
                    } catch (\Exception $e) {
                        Log::warning('Auto-executing situation task failed', [
                            'task' => $task['title'] ?? '',
                            'error' => $e->getMessage(),
                        ]);
                    }
                }
            }
            if ($executed > 0) {
                $message .= "\n🚀 " . __('brain.situation_analysis_auto_executed', ['count' => $executed]);
            }
        }

        return [
            'type' => 'situation_analysis',
            'message' => $message,
        ];
    }

    /**
     * Execute a task directly from CRON — bypasses intent classification.
     * The task already has agent, action, and priority defined.
     * Auto-fills context from CRM data so agents don't need to ask for info.
     */
    public function executeCronTask(array $task, User $user): array
    {
        // Each cron task is one task with its own token limit
        return TaskTokenBudget::run($user, fn () => $this->runCronTask($task, $user));
    }

    /**
     * The work of executeCronTask(), run as one task.
     */
    protected function runCronTask(array $task, User $user): array
    {
        $startTime = microtime(true);
        $agentName = $task['agent'] ?? null;
        $agent = $this->agents[$agentName] ?? null;

        if (!$agent) {
            Log::warning('executeCronTask: agent not found', ['agent' => $agentName]);
            return [
                'type' => 'error',
                'message' => "Agent '{$agentName}' not found for cron task.",
            ];
        }

        $settings = AiBrainSettings::getForUser($user->id);

        // Log cron task dispatch
        AiBrainActivityLog::logEvent($user->id, 'cron_task_dispatch', 'started', $agentName, [
            'task_title' => $task['title'] ?? '',
            'task_action' => $task['action'] ?? '',
        ]);

        // Auto-fill context from CRM data — replace the info-gathering step
        $autoContext = $this->gatherAutoContext($user, $agentName);

        // Build enriched intent — no classification needed, task already specifies everything
        $intent = [
            'requires_agent' => true,
            'agent' => $agentName,
            'intent' => $task['action'] ?? $task['title'] ?? '',
            'task_type' => $agentName,
            'confidence' => 1.0,
            'channel' => 'cron',
            'has_user_details' => true, // Skip needsMoreInfo()
            'parameters' => array_merge(
                $task['parameters'] ?? [],
                ['auto_context' => $autoContext],
                ['cron_task' => true],
            ),
        ];

        // Get knowledge context
        $knowledgeContext = $this->knowledgeBase->getContext($user, $agentName, query: $intent['intent'] ?? null);

        // Enrich knowledge context with auto-gathered data
        if (!empty($autoContext)) {
            $autoContextStr = "\n\n--- AUTO-CONTEXT (from CRM/lists) ---\n";
            if (!empty($autoContext['lists'])) {
                $autoContextStr .= "Available lists:\n";
                foreach ($autoContext['lists'] as $list) {
                    $autoContextStr .= "  - {$list['name']} (ID: {$list['id']}, {$list['subscribers_count']} subscribers)" . ($list['suffix'] ?? '') . "\n";
                }
            }
            if (!empty($autoContext['recent_topics'])) {
                $autoContextStr .= "Recent campaign topics (avoid repeating): " . implode(', ', $autoContext['recent_topics']) . "\n";
            }
            if (!empty($autoContext['business_context'])) {
                $autoContextStr .= "Business context: {$autoContext['business_context']}\n";
            }
            $autoContextStr .= "---\n";
            $knowledgeContext .= $autoContextStr;
        }

        try {
            // Create plan directly — agent already has all needed context
            $plan = $agent->plan($intent, $user, $knowledgeContext);

            if (!$plan) {
                Log::warning('executeCronTask: plan creation failed', [
                    'agent' => $agentName,
                    'task' => $task['title'] ?? '',
                ]);
                return [
                    'type' => 'error',
                    'message' => "Failed to create plan for cron task: {$task['title']}",
                ];
            }

            // Destructive-tier steps must never auto-execute — even in
            // autonomous cron mode they go through the approval queue
            if ($this->modeController->planHasDestructiveSteps($plan)) {
                $approval = $this->modeController->requestApproval($plan, $user, 'telegram');

                AiBrainActivityLog::logEvent($user->id, 'cron_task_approval_required', 'pending', $agentName, [
                    'task_title' => $task['title'] ?? '',
                    'plan_id' => $plan->id,
                    'approval_id' => $approval->id,
                    'reason' => 'destructive_steps',
                ]);

                return [
                    'type' => 'approval_request',
                    'message' => "Plan '{$plan->title}' contains destructive actions and awaits approval.",
                    'plan_id' => $plan->id,
                    'approval_id' => $approval->id,
                ];
            }

            // Execute immediately — cron is autonomous for non-destructive plans
            $result = $this->executePlan($plan, $user);
            $result['plan_id'] = $plan->id;

            $durationMs = (int) ((microtime(true) - $startTime) * 1000);

            AiBrainActivityLog::logEvent($user->id, 'cron_task_complete', 'completed', $agentName, [
                'task_title' => $task['title'] ?? '',
                'plan_id' => $plan->id,
                'duration_ms' => $durationMs,
            ], $durationMs);

            return $result;

        } catch (\Exception $e) {
            Log::error('executeCronTask: execution failed', [
                'agent' => $agentName,
                'task' => $task['title'] ?? '',
                'error' => $e->getMessage(),
            ]);

            AiBrainActivityLog::logEvent($user->id, 'cron_task_error', 'error', $agentName, [
                'task_title' => $task['title'] ?? '',
                'error' => $e->getMessage(),
            ]);

            return [
                'type' => 'error',
                'message' => "Cron task failed: {$e->getMessage()}",
            ];
        }
    }

    /**
     * Gather auto-context from CRM/lists for autonomous task execution.
     * Provides agents with the data they'd normally ask the user for.
     */
    public function gatherAutoContext(User $user, string $agentName): array
    {
        $context = [];

        try {
            // Contact lists with subscriber counts
            $lists = \App\Models\ContactList::where('user_id', $user->id)
                ->withCount('subscribers')
                ->orderByDesc('subscribers_count')
                ->get();

            // Every list is read here, so none of a project's is ever left out
            $projectLists = app(ProjectLists::class);
            $lists = $projectLists->arrange($lists, $user);

            $context['lists'] = $lists->map(fn($l) => [
                'id' => $l->id,
                'name' => $l->name,
                'subscribers_count' => $l->subscribers_count,
                // No key at all without projects: agents print these arrays into prompts as JSON
                ...array_filter(['suffix' => $projectLists->suffix($l)]),
            ])->toArray();

            // The sum counts a person once per list, also after they left it
            $context['total_subscribers'] = $projectLists->pickingFor($user)
                ? $projectLists->onProjectLists(Subscriber::where('user_id', $user->id))->count()
                : $lists->sum('subscribers_count');
        } catch (\Exception $e) {
            $context['lists'] = [];
            $context['total_subscribers'] = 0;
        }

        // Recent campaign topics to avoid repetition
        try {
            $recentPlans = AiActionPlan::forUser($user->id)
                ->ofCurrentProject()
                ->where('agent_type', 'campaign')
                ->where('created_at', '>=', now()->subDays(14))
                ->pluck('title')
                ->toArray();

            $context['recent_topics'] = $recentPlans;
        } catch (\Exception $e) {
            $context['recent_topics'] = [];
        }

        // CRM data for CRM/segmentation agents
        if (in_array($agentName, ['crm', 'segmentation', 'analytics'])) {
            try {
                $context['hot_leads'] = \App\Models\CrmContact::where('user_id', $user->id)
                    ->where('score', '>=', AiBrainSettings::hotLeadScore($user->id))
                    ->count();
                $context['open_deals'] = \App\Models\CrmDeal::where('user_id', $user->id)
                    ->whereNull('closed_at')
                    ->count();
                $context['total_contacts'] = \App\Models\CrmContact::where('user_id', $user->id)
                    ->count();

                // The CRM belongs to no project. A key of its own, so the names of the counts stay
                if ($ofCrm = ProjectContext::wholeAccount($user)) {
                    $context['crm_note'] = "hot_leads, open_deals and total_contacts are CRM numbers{$ofCrm}";
                }
            } catch (\Exception $e) {
                // CRM tables may not exist
            }
        }

        // Business context from knowledge base
        try {
            $kbContext = $this->knowledgeBase->getContext($user, 'business');
            if ($kbContext) {
                $context['business_context'] = mb_substr($kbContext, 0, 500);
            }
        } catch (\Exception $e) {
            // ignore
        }

        // Automation rules context
        if (in_array($agentName, ['segmentation', 'campaign', 'analytics'])) {
            try {
                $totalRules = \App\Models\AutomationRule::forUser($user->id)->count();
                $activeRules = \App\Models\AutomationRule::forUser($user->id)->active()->count();
                $context['automations'] = [
                    'total' => $totalRules,
                    'active' => $activeRules,
                ];

                // Top 5 automations for context
                $topRules = \App\Models\AutomationRule::forUser($user->id)
                    ->select('id', 'name', 'trigger_event', 'is_active')
                    ->orderByDesc('is_active')
                    ->orderByDesc('last_executed_at')
                    ->limit(5)
                    ->get();

                $context['automations']['rules'] = $topRules->map(fn($r) => [
                    'id' => $r->id,
                    'name' => $r->name,
                    'trigger' => $r->trigger_event,
                    'active' => $r->is_active,
                ])->toArray();
            } catch (\Exception $e) {
                // AutomationRule table may not exist
            }
        }

        // A/B test context
        if (in_array($agentName, ['campaign', 'message', 'analytics'])) {
            try {
                // As the campaign agent lists them
                $projectLists = app(ProjectLists::class);
                $tests = \App\Models\AbTest::forUser($user->id)->when(
                    $projectLists->pickingFor($user),
                    fn ($query) => $query->whereHas('message', fn ($message) => $projectLists->onProjectListsOrNone($message)),
                );
                $runningTests = (clone $tests)->running()->count();
                $completedTests = (clone $tests)->completed()->count();
                $context['ab_tests'] = [
                    'running' => $runningTests,
                    'completed' => $completedTests,
                ];
            } catch (\Exception $e) {
                // AbTest table may not exist
            }
        }

        return $context;
    }

    /**
     * Parse JSON from AI response (handles markdown code blocks).
     */
    protected function parseJson(string $response): ?array
    {
        $response = trim($response);

        if (preg_match('/```(?:json)?\s*\n?(.*?)\n?```/s', $response, $matches)) {
            $response = $matches[1];
        }

        $data = json_decode($response, true);
        if (!is_array($data)) {
            // Some models put a sentence before or after the JSON object
            $start = strpos($response, '{');
            $end = strrpos($response, '}');
            if ($start !== false && $end > $start) {
                $data = json_decode(substr($response, $start, $end - $start + 1), true);
            }
        }

        return is_array($data) ? $data : null;
    }

    /**
     * Detect if a message is a short follow-up reply to a bot question/proposal.
     *
     * Uses two signals:
     * 1. The conversation has an 'awaiting_continuation' flag (set after bot proposed action)
     * 2. The message is short and matches common reply patterns
     *
     * This prevents the AI classifier from misrouting "Tak. Zrób" as a new campaign/agent request.
     */
    protected function isFollowUpMessage(string $message, AiConversation $conversation): bool
    {
        $trimmed = trim($message);
        $length = mb_strlen($trimmed);

        // Only consider short messages (< 60 chars) — longer messages are likely new requests
        if ($length > 60) {
            return false;
        }

        // Signal 1: Conversation flagged as awaiting continuation
        $context = $conversation->context ?? [];
        $awaitingContinuation = !empty($context['awaiting_continuation']);

        // Signal 2: Message matches common follow-up patterns
        $isPatternMatch = $this->isFixedReply($message);

        // If the conversation is flagged AND pattern matches → definite follow-up
        if ($awaitingContinuation && $isPatternMatch) {
            return true;
        }

        // If pattern matches, check if the previous bot message contained questions or proposals
        if ($isPatternMatch) {
            $lastAssistantMsg = $conversation->messages()
                ->where('role', 'assistant')
                ->reorder()
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->first();

            if ($lastAssistantMsg) {
                $content = $lastAssistantMsg->content;
                // Check for question marks, numbered options, or action proposals
                $hasQuestion = str_contains($content, '?');
                $hasOptions = (bool) preg_match('/\d+[\.\)]\s/', $content);
                $hasActionProposal = str_contains($content, 'Chcesz')
                    || str_contains($content, 'chcesz')
                    || str_contains($content, 'Want')
                    || str_contains($content, 'want')
                    || str_contains($content, 'Shall')
                    || str_contains($content, 'shall')
                    || str_contains($content, 'wykorzystał')
                    || str_contains($content, 'Wykorzystał');

                if ($hasQuestion || $hasOptions || $hasActionProposal) {
                    return true;
                }
            }
        }

        // If conversation has awaiting flag, even slightly longer messages could be follow-ups
        // but only if they're still relatively short (< 40 chars)
        if ($awaitingContinuation && $length < 40) {
            return true;
        }

        return false;
    }

    /** Whether a message is one of the common short replies: "yes", "no", "send it", "2", "B". */
    protected function isFixedReply(string $message): bool
    {
        $lower = mb_strtolower(trim($message));

        $followUpPatterns = [
            // Polish affirmations
            'tak', 'ok', 'okej', 'dobrze', 'jasne', 'pewnie', 'zgoda', 'super', 'git',
            'zrób', 'zrob', 'rób', 'rob', 'dalej', 'lecimy', 'jazda', 'dawaj', 'wio',
            'tak, zrób', 'tak zrób', 'tak. zrób', 'tak zrob', 'tak. zrob',
            'zrób to', 'zrob to', 'rób to', 'rob to',
            'no to lecimy', 'no to jazda', 'no to dawaj',
            'wyślij', 'wyslij', 'zaplanuj', 'wykonaj', 'uruchom', 'startuj',
            'dobra', 'spoko', 'luzik', 'w porządku', 'w porzadku',
            // English affirmations
            'yes', 'yep', 'yeah', 'sure', 'do it', 'go ahead', 'proceed',
            'go for it', 'let\'s go', 'start', 'execute', 'send it', 'send',
            'fine', 'perfect', 'great', 'awesome', 'sounds good', 'lgtm',
            // Negations (also follow-ups)
            'nie', 'no', 'nope', 'nie, dziękuję', 'anuluj', 'cancel', 'stop',
            'nie chcę', 'nie chce', 'rezygnuję', 'rezygnuje',
        ];

        $isPatternMatch = in_array($lower, $followUpPatterns, true);

        // Also match numbered responses: "1", "2", "A", "B", "opcja 1", "option 2", etc.
        if (!$isPatternMatch) {
            $isPatternMatch = (bool) preg_match('/^(opcja\s+)?\d{1,2}\.?$/iu', $lower)
                || (bool) preg_match('/^[a-d]\.?$/i', $lower)
                || (bool) preg_match('/^(tak|yes|ok)[\.\!\,]?\s*(zrób|zrob|dalej|wyślij|wyslij|proceed|send|go)?[\.\!]?$/iu', $lower);
        }

        return $isPatternMatch;
    }

    /**
     * After bot sends a response, check if it contains action proposals or questions.
     * If so, flag the conversation so the next message gets full-context treatment.
     */
    protected function maybeSetContinuationFlag(AiConversation $conversation, string $botResponse): void
    {
        // Detect if bot response expects a follow-up
        $expectsFollowUp = str_contains($botResponse, '?')
            || (bool) preg_match('/\d+[\.\)]\s/', $botResponse)
            || str_contains($botResponse, 'Chcesz')
            || str_contains($botResponse, 'chcesz')
            || str_contains($botResponse, 'Want')
            || str_contains($botResponse, 'Shall')
            || str_contains($botResponse, 'wybierz')
            || str_contains($botResponse, 'Wybierz')
            || str_contains($botResponse, 'wykorzystał')
            || str_contains($botResponse, '🚀')  // action proposal emoji
            || str_contains($botResponse, 'gotowe do')
            || str_contains($botResponse, 'ready to');

        $context = $conversation->context ?? [];

        if ($expectsFollowUp) {
            $context['awaiting_continuation'] = true;
        } else {
            unset($context['awaiting_continuation']);
        }

        $conversation->update(['context' => $context]);
    }
}

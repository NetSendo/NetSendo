<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\FiltersByBrainProject;
use App\Licensing\Feature;
use App\Models\AiActionPlan;
use App\Models\AiBrainActivityLog;
use App\Models\AiBrainSettings;
use App\Models\AiConversation;
use App\Models\AiExecutionLog;
use App\Models\AiGoal;
use App\Models\AiPendingApproval;
use App\Models\AiPerformanceSnapshot;
use App\Models\BrainProject;
use App\Models\KnowledgeEntry;
use App\Models\User;
use App\Rules\BrainProjectChoice;
use App\Services\Brain\AgentOrchestrator;
use App\Services\Brain\Attachments\AttachmentRejected;
use App\Services\Brain\Attachments\AttachmentStore;
use App\Services\Brain\KnowledgeBaseService;
use App\Services\Brain\ModeController;
use App\Services\Brain\Projects\CurrentProject;
use App\Services\Brain\Projects\ProjectDirectory;
use App\Services\Brain\Projects\ProjectLabels;
use App\Services\Brain\Projects\ProjectLists;
use App\Services\Brain\Projects\ProjectRecognition;
use App\Services\Brain\VoiceTranscriptionService;
use App\Services\Brain\WebResearchService;
use App\Services\Brain\Telegram\TelegramAuthService;
use App\Services\Brain\Telegram\TelegramBotService;
use App\Services\Brain\WeeklyDigestService;
use App\Services\Brain\Skills\MarketingSalesSkill;
use App\Services\Brain\Skills\ResearchSkill;
use App\Services\LicenseService;
use Closure;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class BrainController extends Controller
{
    use FiltersByBrainProject;

    public function __construct(
        protected AgentOrchestrator $orchestrator,
        protected KnowledgeBaseService $knowledgeBase,
        protected ModeController $modeController,
        protected TelegramAuthService $telegramAuth,
        protected TelegramBotService $telegramBot,
        protected VoiceTranscriptionService $voiceTranscription,
        protected AttachmentStore $attachments,
    ) {}

    /**
     * Send a chat message to the Brain.
     * POST /api/brain/chat
     */
    public function chat(Request $request): JsonResponse
    {
        $request->validate($this->chatRules());

        $user = $request->user();
        $message = (string) $request->input('message', '');
        $attachmentIds = $request->input('attachments') ?? [];
        $conversationId = $request->input('conversation_id');
        $channel = $this->chatChannel($request);

        if ($attachmentIds && $channel === 'api') {
            return response()->json(['message' => __('brain.attachments.not_over_api'), 'reason' => 'not_over_api'], 422);
        }

        // An API client that names a conversation means that one: a deleted or foreign
        // conversation is an error, not a silent new one (the panel keeps the fallback,
        // e.g. for a conversation deleted in another tab)
        if ($conversationId && $channel === 'api'
            && !AiConversation::forUser($user->id)->whereKey($conversationId)->exists()) {
            return response()->json(['message' => __('brain.conversation_not_found')], 404);
        }

        try {
            $this->attachments->forMessage($user, $message, $attachmentIds);

            $result = $this->orchestrator->processMessage(
                $message,
                $user,
                $channel,
                $conversationId,
                $request->boolean('force_new', false),
                $attachmentIds,
                $request->input('project'),
            );
        } catch (AttachmentRejected $e) {
            return $this->attachmentsRefused($e);
        }

        return response()->json($result);
    }

    /** What a chat message may hold: a text, files, or both. */
    protected function chatRules(): array
    {
        return [
            'message' => 'nullable|string|max:5000|required_without:attachments',
            'attachments' => 'nullable|array|max:' . (int) config('netsendo.brain_attachments.max_files'),
            'attachments.*' => 'integer|distinct',
            'conversation_id' => 'nullable|integer',
            'force_new' => 'nullable|boolean',
            'project' => ['nullable', new BrainProjectChoice],
        ];
    }

    protected function attachmentsRefused(AttachmentRejected $e): JsonResponse
    {
        return response()->json(['message' => $e->getMessage(), 'reason' => $e->reason], 422);
    }

    /**
     * Conversations started over the API key routes (agents, MCP) are marked 'api', so
     * they do not mix with the panel's active web conversation.
     */
    protected function chatChannel(Request $request): string
    {
        return $request->routeIs('api.v1.*') ? 'api' : 'web';
    }

    /**
     * Send a voice message to the Brain (audio file → transcription → AI response).
     * POST /brain/api/chat/voice
     */
    public function chatVoice(Request $request): JsonResponse
    {
        $request->validate([
            'audio' => 'required|file|max:25600|mimes:webm,ogg,mp3,mp4,m4a,wav,mpeg',
            'conversation_id' => 'nullable|integer',
            'force_new' => 'nullable|boolean',
            'project' => ['nullable', new BrainProjectChoice],
        ]);

        $user = $request->user();

        try {
            // Determine language hint from user's Brain preferences
            $settings = AiBrainSettings::getForUser($user->id);
            $language = $settings->preferred_language ?? null;

            // Transcribe the audio file
            $audioFile = $request->file('audio');
            $audioPath = $audioFile->getRealPath();
            $originalFilename = $audioFile->getClientOriginalName();
            $transcribedText = $this->voiceTranscription->transcribe($audioPath, $language, $originalFilename);

            // Process through the Brain (same as text chat)
            $result = $this->orchestrator->processMessage(
                $transcribedText,
                $user,
                'web',
                $request->input('conversation_id'),
                $request->boolean('force_new', false),
                project: $request->input('project'),
            );

            // Append transcribed text for frontend display
            $result['transcribed_text'] = $transcribedText;
            $result['input_type'] = 'voice';

            return response()->json($result);
        } catch (\Exception $e) {
            Log::error('Voice chat failed', [
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'error' => $e->getMessage(),
                'type' => 'voice_error',
            ], 422);
        }
    }

    /**
     * Stream a chat response via Server-Sent Events.
     * POST /api/brain/chat/stream
     */
    public function chatStream(Request $request)
    {
        $request->validate($this->chatRules());

        $user = $request->user();
        $message = (string) $request->input('message', '');
        $attachmentIds = $request->input('attachments') ?? [];
        $conversationId = $request->input('conversation_id');
        $forceNew = $request->boolean('force_new', false);
        $project = $request->input('project');

        try {
            // While the answer can still be an error status
            $this->attachments->forMessage($user, $message, $attachmentIds);
        } catch (AttachmentRejected $e) {
            return $this->attachmentsRefused($e);
        }

        return response()->stream(function () use ($user, $message, $conversationId, $forceNew, $attachmentIds, $project) {
            // Disable output buffering for real-time streaming
            if (ob_get_level()) ob_end_clean();

            $metadata = [];
            $result = null;

            try {
                $stream = $this->orchestrator->streamConversation(
                    $message,
                    $user,
                    'web',
                    $conversationId,
                    $forceNew,
                    function (array $meta) use (&$metadata) {
                        $metadata = $meta;
                    },
                    $attachmentIds,
                    $project,
                );

                if ($stream === null) {
                    // Not streamable (agent request) — fall back to synchronous, in the conversation
                    // the stream attempt already opened (a second new one was left empty in the list)
                    $openedId = $this->orchestrator->streamConversationId;
                    $result = $this->orchestrator->processMessage(
                        $message,
                        $user,
                        'web',
                        $openedId ?? $conversationId,
                        $openedId ? false : $forceNew,
                        $attachmentIds,
                        $this->orchestrator->streamProjectEntered ? null : $project,
                    );
                }
            } catch (AttachmentRejected $e) {
                // A file was sent or deleted elsewhere after the check above
                $result = ['type' => 'error', 'message' => $e->getMessage()];
            }

            if ($result !== null) {
                echo "data: " . json_encode([
                    'delta' => $result['message'] ?? $result['response'] ?? '',
                ]) . "\n\n";
                flush();

                echo "data: " . json_encode([
                    'done' => true,
                    'conversation_id' => $result['conversation_id'] ?? null,
                    'model' => $result['model'] ?? null,
                    'title' => $result['title'] ?? null,
                    'type' => $result['type'] ?? 'message',
                    'plan' => $result['plan'] ?? null,
                    'notices' => $result['notices'] ?? [],
                    // Only when Brain worked on it with the connected tools
                    ...isset($result['operator_task']) ? ['operator_task' => $result['operator_task']] : [],
                    ...isset($result['project']) ? ['project' => $result['project']] : [],
                ]) . "\n\n";
                flush();

                return;
            }

            // Stream token by token
            foreach ($stream as $chunk) {
                echo "data: " . json_encode(['delta' => $chunk]) . "\n\n";
                flush();
            }

            // Send completion event with metadata
            echo "data: " . json_encode(array_merge(
                ['done' => true],
                $metadata
            )) . "\n\n";
            flush();

        }, 200, [
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'no-cache',
            'Connection' => 'keep-alive',
            'X-Accel-Buffering' => 'no', // Disable Nginx buffering
        ]);
    }

    /**
     * Get conversation history.
     * GET /api/brain/conversations?project=<id>|none
     */
    public function conversations(Request $request, ProjectDirectory $projects): JsonResponse
    {
        $request->validate([
            'channel' => 'nullable|string|in:web,telegram,api',
            'search' => 'nullable|string|max:120',
        ]);

        $user = $request->user();
        $projectId = $this->showsProjects($request, $projects) ? $this->projectFilter($request) : null;

        // Conversations without a single message are not listed
        $conversations = AiConversation::forUser($user->id)
            ->whereHas('messages')
            ->when($request->query('channel'), fn ($q, $channel) => $q->forChannel($channel))
            ->when($request->query('search'), fn ($q, $search) => $q->where('title', 'like', '%' . addcslashes($search, '%_\\') . '%'))
            ->when($projectId !== null, fn ($q) => $q->inProject($projectId === KnowledgeBaseService::NO_PROJECT ? null : $projectId))
            ->orderByDesc('last_activity_at')
            ->with(['messages' => function ($q) {
                $q->reorder()->orderByDesc('created_at')->orderByDesc('id')->limit(1)->withCount('attachments');
            }])
            ->paginate(20);
        $this->presentConversations($request, $projects, $conversations->items());

        return response()->json($conversations);
    }

    /**
     * Get a specific conversation with messages.
     * GET /api/brain/conversations/{id}
     */
    public function conversation(Request $request, ProjectDirectory $projects, int $id): JsonResponse
    {
        $conversation = AiConversation::forUser($request->user()->id)
            ->with('messages.attachments')
            ->findOrFail($id);

        // Plans still waiting for a decision keep their approve/reject buttons after a reload
        $planIds = $conversation->messages
            ->map(fn ($message) => $message->metadata['plan_id'] ?? null)
            ->filter()
            ->unique();
        $pendingPlans = $planIds->isEmpty() ? collect() : AiActionPlan::forUser($request->user()->id)
            ->whereIn('id', $planIds)
            ->where('status', 'pending_approval')
            ->whereHas('pendingApproval')
            ->get()
            ->keyBy('id');

        $conversation->messages->each(function ($message) use ($pendingPlans) {
            $plan = $pendingPlans->get($message->metadata['plan_id'] ?? null);
            $message->setAttribute('plan', $plan ? \App\Services\Brain\AgentOrchestrator::planCard($plan) : null);

            // The rows would say where the files are kept; the loaded relation also wins over an attribute
            $files = $message->attachments->map->forPanel()->all();
            $message->unsetRelation('attachments')->setAttribute('attachments', $files);
        });
        $this->presentConversations($request, $projects, [$conversation]);

        return response()->json($conversation);
    }

    /**
     * Rename a conversation, choose its project, or both.
     * PUT /api/brain/conversations/{id}
     */
    public function updateConversation(Request $request, ProjectDirectory $projects, ProjectRecognition $recognition, int $id): JsonResponse
    {
        $request->validate([
            // Only a request that chooses a project may leave the title out
            'title' => [...$request->filled('project') ? ['sometimes'] : [], 'required', 'string', 'max:120'],
            'project' => ['nullable', new BrainProjectChoice],
        ]);

        $conversation = AiConversation::forUser($request->user()->id)->findOrFail($id);

        if ($request->has('title')) {
            $conversation->update(['title' => $request->input('title')]);
        }
        if ($request->filled('project')) {
            $recognition->choose($conversation, $request->user(), $request->input('project'));
        }

        $this->presentConversations($request, $projects, [$conversation]);

        return response()->json($conversation);
    }

    /**
     * Start an empty conversation, optionally with a title and a project. The first message goes
     * through the chat endpoint with the returned id.
     * POST /api/v1/brain/conversations
     */
    public function storeConversation(Request $request, ProjectDirectory $projects, ProjectRecognition $recognition): JsonResponse
    {
        $request->validate([
            'title' => 'nullable|string|max:120',
            'project' => ['nullable', new BrainProjectChoice],
        ]);

        $conversation = AiConversation::create([
            'user_id' => $request->user()->id,
            'channel' => $this->chatChannel($request),
            'title' => $request->input('title'),
            'status' => 'active',
            'last_activity_at' => now(),
        ]);

        if ($request->filled('project')) {
            $recognition->choose($conversation, $request->user(), $request->input('project'));
        }

        $conversation = $conversation->fresh();
        $this->presentConversations($request, $projects, [$conversation]);

        return response()->json($conversation, 201);
    }

    /**
     * Delete a conversation with its messages. Plans and goals started in it stay;
     * they only lose the link to the conversation.
     * DELETE /api/brain/conversations/{id}
     */
    public function destroyConversation(Request $request, int $id): JsonResponse
    {
        $conversation = AiConversation::forUser($request->user()->id)->findOrFail($id);

        DB::transaction(function () use ($conversation) {
            // The foreign keys do the same on MySQL; done here too so it does not depend
            // on the database enforcing them
            AiActionPlan::where('ai_conversation_id', $conversation->id)->update(['ai_conversation_id' => null]);
            AiGoal::where('ai_conversation_id', $conversation->id)->update(['ai_conversation_id' => null]);
            // Before the messages, whose removal would take the rows and leave the folders
            app(AttachmentStore::class)->deleteForConversation($conversation);
            $conversation->messages()->delete();
            $conversation->delete();
        });

        return response()->json([
            'deleted' => true,
            'id' => $id,
            'message' => __('brain.conversation_deleted'),
        ]);
    }

    /**
     * Get knowledge base entries.
     * GET /api/brain/knowledge?project=<id>|none
     *
     * The list of the panel also takes include_inactive=1; the public API ignores it.
     */
    public function knowledge(Request $request, ProjectDirectory $projects): JsonResponse
    {
        $user = $request->user();
        $category = $request->query('category');
        $search = $request->query('search');
        $projectId = $this->projectFilter($request);

        if ($search) {
            $entries = $this->knowledgeBase->search($user, $search, $category, projectId: $projectId);
            $this->showProjects($request, $projects, $entries);

            return response()->json($entries);
        }

        $includeInactive = $request->routeIs('brain.api.knowledge.index') && $request->boolean('include_inactive');
        $grouped = $this->knowledgeBase->getAllGrouped($user, $projectId, $includeInactive);
        $this->showProjects($request, $projects, $grouped->flatten(1));

        return response()->json([
            'entries' => $grouped,
            'summary' => $this->knowledgeBase->getSummary($user, $projectId),
            'categories' => KnowledgeEntry::CATEGORIES,
        ]);
    }

    /**
     * Store a knowledge entry.
     * POST /api/brain/knowledge
     */
    public function storeKnowledge(Request $request, ProjectDirectory $projects): JsonResponse
    {
        $request->validate([
            'category' => 'required|string|in:' . implode(',', array_keys(KnowledgeEntry::CATEGORIES)),
            'title' => 'required|string|max:255',
            // Longer entries come with the semantic knowledge base (GOLD), which sends only matching chunks
            'content' => 'required|string|max:' . KnowledgeEntry::contentLimit(),
            'tags' => 'nullable|array',
            'project_id' => ['nullable', $this->activeProject($request, $projects)],
        ]);

        $entry = $this->knowledgeBase->addEntry(
            $request->user(),
            $request->input('category'),
            $request->input('title'),
            $request->input('content'),
            'user',
            null,
            $request->input('tags', []),
            $request->filled('project_id') ? (int) $request->input('project_id') : null,
        );
        $this->showProjects($request, $projects, [$entry]);

        return response()->json($entry, 201);
    }

    /**
     * Update a knowledge entry.
     * PUT /api/brain/knowledge/{id}
     */
    public function updateKnowledge(Request $request, ProjectDirectory $projects, int $id): JsonResponse
    {
        $entry = KnowledgeEntry::where('user_id', $request->user()->id)->findOrFail($id);

        $request->validate([
            'category' => 'nullable|string|in:' . implode(',', array_keys(KnowledgeEntry::CATEGORIES)),
            'title' => 'nullable|string|max:255',
            'content' => 'nullable|string|max:' . KnowledgeEntry::contentLimit(),
            'is_active' => 'nullable|boolean',
            'is_verified' => 'nullable|boolean',
            'project_id' => ['nullable', $this->activeProject($request, $projects, $entry->brain_project_id)],
        ]);

        $changes = $request->only(['category', 'title', 'content', 'is_active', 'is_verified']);

        // Not sent: the project stays. Sent as null: the entry becomes shared
        if ($request->has('project_id')) {
            $changes['brain_project_id'] = $request->input('project_id');
        }

        $entry->update($changes);
        $this->showProjects($request, $projects, [$entry]);

        return response()->json($entry);
    }

    /**
     * Move knowledge entries to a project, or make them shared.
     * POST /brain/api/knowledge/bulk-move
     */
    public function bulkMoveKnowledge(Request $request, ProjectDirectory $projects): JsonResponse
    {
        $request->validate([
            // One query takes them all, and MySQL limits the values of a query
            'ids' => 'required|array|min:1|max:1000',
            'ids.*' => 'integer',
            'project_id' => ['present', 'nullable', $this->activeProject($request, $projects)],
        ]);

        $own = KnowledgeEntry::where('user_id', $request->user()->id)->whereIn('id', $request->input('ids'));

        // Counted first: MySQL reports only the rows an update changed
        $moved = (clone $own)->count();
        $own->update(['brain_project_id' => $request->input('project_id')]);

        return response()->json(['moved' => $moved]);
    }

    /** The `project` parameter of a list: what belongs to an archived project must stay reachable. */
    private function projectFilter(Request $request): ?int
    {
        $request->validate(['project' => ['nullable', function (string $attribute, mixed $value, Closure $fail) use ($request) {
            $isOwnId = is_string($value) && preg_match('/^\d+$/D', $value)
                && BrainProject::forUser($request->user()->id)->whereKey((int) $value)->exists();

            if ($value !== 'none' && ! $isOwnId) {
                $fail('validation.exists')->translate();
            }
        }]]);

        return match ($project = $request->query('project')) {
            null => null,
            'none' => KnowledgeBaseService::NO_PROJECT,
            default => (int) $project,
        };
    }

    /**
     * Adds each entry's project by id and name. The public API of an account without projects
     * stays as it was.
     *
     * @param  iterable<KnowledgeEntry>  $entries
     */
    private function showProjects(Request $request, ProjectDirectory $projects, iterable $entries): void
    {
        if ($this->showsProjects($request, $projects)) {
            app(ProjectLabels::class)->add($request->user()->id, $entries);
        }
    }

    private function showsProjects(Request $request, ProjectDirectory $projects): bool
    {
        return $projects->shownIn($request, $request->user()->id);
    }

    /**
     * Lets the rows of the Monitor name their project. For an account without active projects
     * nothing is added.
     *
     * @param  iterable<Model>  $rows  not saved afterwards
     * @return bool whether the rows have a `project` now
     */
    private function nameProjects(Request $request, ProjectDirectory $projects, iterable $rows): bool
    {
        if (! $projects->hasAny($request->user()->id)) {
            return false;
        }

        app(ProjectLabels::class)->name($request->user()->id, $rows);

        return true;
    }

    /**
     * What an answer shows of conversations. They are not saved afterwards.
     *
     * @param  iterable<AiConversation>  $conversations
     */
    private function presentConversations(Request $request, ProjectDirectory $projects, iterable $conversations): void
    {
        app(ProjectLabels::class)->presentConversations(
            $request->user()->id,
            $conversations,
            $this->showsProjects($request, $projects),
        );
    }

    /**
     * Delete a knowledge entry.
     * DELETE /api/brain/knowledge/{id}
     */
    public function deleteKnowledge(Request $request, int $id): JsonResponse
    {
        $entry = KnowledgeEntry::where('user_id', $request->user()->id)->findOrFail($id);
        $entry->delete();

        return response()->json(['success' => true]);
    }

    /**
     * Bulk delete knowledge entries.
     * POST /brain/api/knowledge/bulk-delete
     */
    public function bulkDeleteKnowledge(Request $request): JsonResponse
    {
        $request->validate([
            'ids' => 'required|array|min:1',
            'ids.*' => 'integer',
        ]);

        $deleted = KnowledgeEntry::where('user_id', $request->user()->id)
            ->whereIn('id', $request->input('ids'))
            ->delete();

        return response()->json([
            'success' => true,
            'deleted' => $deleted,
        ]);
    }

    /**
     * Get action plans.
     * GET /api/brain/plans?project=<id>|none
     *
     * In the public API of an account without projects the parameter means nothing, as before.
     */
    public function plans(Request $request, ProjectDirectory $projects): JsonResponse
    {
        $user = $request->user();
        $status = $request->query('status');
        $chosen = $this->showsProjects($request, $projects) ? $this->chosenProject($request, $projects) : null;

        $query = $this->ofChosenProject(AiActionPlan::forUser($user->id), $chosen)
            ->with(['steps', 'pendingApproval'])
            ->orderByDesc('created_at');

        if ($status) {
            $query->withStatus($status);
        }

        $plans = $query->paginate(20);
        $this->showPlanProjects($request, $projects, $plans->getCollection());

        return response()->json($plans);
    }

    /**
     * Get a specific action plan.
     * GET /api/brain/plans/{id}
     */
    public function plan(Request $request, ProjectDirectory $projects, int $id): JsonResponse
    {
        $plan = AiActionPlan::forUser($request->user()->id)
            ->with(['steps', 'pendingApproval', 'executionLogs'])
            ->findOrFail($id);
        $this->showPlanProjects($request, $projects, $plan->newCollection([$plan]));

        return response()->json($plan);
    }

    /**
     * Adds each plan's project, sender and lists outside the project. The public API of an account
     * without projects stays as it was. The plans are not saved afterwards.
     *
     * @param  EloquentCollection<int, AiActionPlan>  $plans  with their steps
     */
    private function showPlanProjects(Request $request, ProjectDirectory $projects, EloquentCollection $plans): void
    {
        if (! $this->showsProjects($request, $projects)) {
            return;
        }

        foreach ($plans->load('project') as $plan) {
            $about = AgentOrchestrator::planProject($plan, $plan->steps);
            // The loaded relation would win over the name
            $plan->unsetRelation('project')->forceFill($about);
        }
    }

    /**
     * Approve an action plan.
     * POST /api/brain/plans/{id}/approve
     */
    public function approvePlan(Request $request, int $id): JsonResponse
    {
        $plan = AiActionPlan::forUser($request->user()->id)->findOrFail($id);
        $approval = $plan->pendingApproval;

        if (!$approval) {
            return response()->json(['error' => 'No pending approval found'], 404);
        }

        $approved = $request->boolean('approved', true);
        $reason = $request->input('reason');

        $this->modeController->processApproval($approval->id, $approved, $reason);

        if ($approved) {
            // Queue the execution (Brain 2.0 Phase 1) — progress is visible
            // in the Monitor; result lands in the activity feed
            \App\Jobs\ExecuteBrainPlanJob::dispatch($plan->id, $request->user()->id);

            return response()->json([
                'type' => 'queued',
                'status' => 'queued',
                'plan_id' => $plan->id,
                'message' => __('brain.plan_queued'),
            ]);
        }

        return response()->json(['status' => 'rejected']);
    }

    /**
     * Approval Center: list pending approvals (plans + goal proposals).
     * GET /brain/api/approvals?project=<id>|none
     */
    public function approvals(Request $request, ProjectDirectory $projects): JsonResponse
    {
        $userId = $request->user()->id;

        $waiting = $this->ofChosenProject(AiPendingApproval::where('user_id', $userId), $this->chosenProject($request, $projects))
            ->where('status', 'pending')
            ->where('expires_at', '>', now())
            ->with(['plan.steps', 'plan.project'])
            ->orderByDesc('created_at')
            ->get();
        $named = $this->nameProjects($request, $projects, $waiting);

        $approvals = $waiting
            ->map(function (AiPendingApproval $approval) use ($named) {
                // Goal proposals store a JSON payload in `summary` and have no plan
                $goalData = null;
                if (!$approval->ai_action_plan_id) {
                    $decoded = json_decode($approval->summary, true);
                    if (($decoded['type'] ?? '') === 'goal_proposal') {
                        $goalData = $decoded;
                    }
                }

                $plan = $approval->plan;

                return [
                    'id' => $approval->id,
                    'type' => $goalData ? 'goal_proposal' : 'plan',
                    'channel' => $approval->channel,
                    'created_at' => $approval->created_at,
                    'expires_at' => $approval->expires_at,
                    ...$named ? ['project' => $approval->project] : [],
                    'summary' => $goalData ? null : $approval->summary,
                    'goal' => $goalData,
                    'plan' => $plan ? [
                        'id' => $plan->id,
                        'title' => $plan->title,
                        'description' => $plan->description,
                        'agent_type' => $plan->agent_type,
                        ...AgentOrchestrator::planProject($plan, $plan->steps),
                        'steps' => $plan->steps->sortBy('step_order')->values()->map(fn ($step) => [
                            'order' => $step->step_order,
                            'title' => $step->title,
                            'description' => $step->description,
                            'action_type' => $step->action_type,
                            'tier' => $this->modeController->getActionTier($step->action_type),
                            'config' => $step->config,
                        ]),
                    ] : null,
                ];
            });

        return response()->json(['approvals' => $approvals]);
    }

    /**
     * Approval Center: decide a pending approval (plan or goal proposal).
     * POST /brain/api/approvals/{id}/decide  { approved: bool, reason?: string }
     */
    public function decideApproval(Request $request, int $id): JsonResponse
    {
        $request->validate([
            'approved' => 'required|boolean',
            'reason' => 'nullable|string|max:1000',
        ]);

        $user = $request->user();
        $approved = $request->boolean('approved');
        $reason = $request->input('reason');

        $approval = AiPendingApproval::where('user_id', $user->id)
            ->where('status', 'pending')
            ->findOrFail($id);

        if ($approval->isExpired()) {
            return response()->json(['error' => __('brain.goal_expired')], 410);
        }

        // Goal proposal (no plan attached)
        if (!$approval->ai_action_plan_id) {
            $goalData = json_decode($approval->summary, true);

            if (($goalData['type'] ?? '') !== 'goal_proposal') {
                return response()->json(['error' => __('brain.goal_invalid')], 422);
            }

            if ($approved) {
                // Goals are part of Brain autonomy (GOLD): a proposal left from GOLD days
                // can still be rejected, but not turned into a goal without it
                app(LicenseService::class)->ensureAllows(Feature::BrainAutonomy);

                $goalPlanner = app(\App\Services\Brain\GoalPlanner::class);
                $goal = CurrentProject::runId($approval->brain_project_id, fn () => $goalPlanner->createGoal(
                    $user,
                    $goalData['title'],
                    $goalData['description'] ?? null,
                    $goalData['priority'] ?? 'medium',
                ));
                $approval->update(['status' => 'approved', 'decided_at' => now()]);

                return response()->json([
                    'status' => 'approved',
                    'goal_id' => $goal->id,
                    'message' => __('brain.goal_approved', ['title' => $goal->title, 'id' => $goal->id]),
                ]);
            }

            $approval->update(['status' => 'rejected', 'decided_at' => now(), 'rejection_reason' => $reason]);

            return response()->json(['status' => 'rejected']);
        }

        // Plan approval — queue execution on approve
        $this->modeController->processApproval($approval->id, $approved, $reason);

        if ($approved) {
            \App\Jobs\ExecuteBrainPlanJob::dispatch($approval->ai_action_plan_id, $user->id);

            return response()->json([
                'status' => 'queued',
                'plan_id' => $approval->ai_action_plan_id,
                'message' => __('brain.plan_queued'),
            ]);
        }

        return response()->json(['status' => 'rejected']);
    }

    /**
     * Get user's goals.
     * GET /brain/api/goals?project=<id>|none
     */
    public function goals(Request $request, ProjectDirectory $projects): JsonResponse
    {
        $user = $request->user();
        $status = $request->query('status');
        $chosen = $this->chosenProject($request, $projects);

        try {
            $query = $this->ofChosenProject(AiGoal::forUser($user->id), $chosen)
                ->withCount('plans')
                ->orderByDesc('created_at');

            if ($status) {
                $query->where('status', $status);
            }

            $goals = $query->paginate(20);
            $this->nameProjects($request, $projects, $goals->items());

            return response()->json($goals);
        } catch (\Exception $e) {
            // ai_goals table may not exist if migration hasn't been run
            return response()->json([
                'data' => [],
                'total' => 0,
            ]);
        }
    }

    /**
     * Create a new goal manually.
     * POST /brain/api/goals
     */
    public function createGoal(Request $request, ProjectDirectory $projects): JsonResponse
    {
        $project = null;

        $request->validate([
            'title' => 'required|string|max:255',
            'description' => 'nullable|string|max:2000',
            'priority' => 'nullable|string|in:low,medium,high,urgent',
            'success_criteria' => 'nullable|array',
            'target_metric' => 'nullable|string|in:open_rate,click_rate,subscribers,revenue_30d',
            'target_value' => 'nullable|numeric|min:0|required_with:target_metric',
            'project_id' => ['nullable', function (string $attribute, mixed $value, Closure $fail) use ($request, $projects, &$project) {
                $project = $projects->find($request->user()->id, $value);

                if ($project === null) {
                    $fail('validation.exists')->translate();
                }
            }],
        ], attributes: ['project_id' => __('brain.projects.fields.project_id')]); // The dialog shows the refusal

        try {
            $goal = AiGoal::create([
                'user_id' => $request->user()->id,
                'title' => $request->input('title'),
                'description' => $request->input('description'),
                'priority' => $request->input('priority', 'medium'),
                'success_criteria' => $request->input('success_criteria'),
                'target_metric' => $request->input('target_metric'),
                'target_value' => $request->input('target_value'),
                'status' => 'active',
                'brain_project_id' => $project?->id,
            ]);

            return response()->json($goal, 201);
        } catch (\Exception $e) {
            return response()->json(['error' => 'Goals feature requires database migration. Please run: php artisan migrate'], 500);
        }
    }

    /**
     * Update a goal (status, priority, etc.).
     * PATCH /brain/api/goals/{id}
     */
    public function updateGoal(Request $request, int $id): JsonResponse
    {
        try {
            $goal = AiGoal::forUser($request->user()->id)->findOrFail($id);
        } catch (\Exception $e) {
            return response()->json(['error' => 'Goals feature requires database migration. Please run: php artisan migrate'], 500);
        }

        $request->validate([
            'status' => 'nullable|string|in:active,paused,completed,failed,cancelled',
            'priority' => 'nullable|string|in:low,medium,high,urgent',
            'title' => 'nullable|string|max:255',
            'description' => 'nullable|string|max:2000',
        ]);

        // Handle status transitions
        $newStatus = $request->input('status');
        if ($newStatus && $newStatus !== $goal->status) {
            match ($newStatus) {
                'paused' => $goal->pause(),
                'active' => $goal->resume(),
                'completed' => $goal->complete(),
                'failed' => $goal->fail('Manual failure'),
                'cancelled' => $goal->cancel(),
            };
        }

        $goal->update($request->only(['priority', 'title', 'description']));

        return response()->json($goal->fresh());
    }

    /**
     * Get plans linked to a specific goal.
     * GET /brain/api/goals/{id}/plans
     */
    public function goalPlans(Request $request, int $id): JsonResponse
    {
        try {
            $goal = AiGoal::forUser($request->user()->id)->findOrFail($id);
        } catch (\Exception $e) {
            return response()->json(['error' => 'Goals feature requires database migration. Please run: php artisan migrate'], 500);
        }

        $plans = $goal->plans()
            ->with('steps')
            ->orderBy('created_at')
            ->get();

        return response()->json([
            'goal' => $goal,
            'plans' => $plans,
        ]);
    }

    /**
     * Get Brain settings.
     * GET /api/brain/settings
     */
    public function settings(Request $request): JsonResponse
    {
        $user = $request->user();
        $settings = AiBrainSettings::getForUser($user->id);

        // Build agent modes for frontend grid
        $agents = ['campaign', 'list', 'message', 'crm', 'analytics', 'segmentation', 'research', 'revenue', 'funnel', 'deliverability'];
        $agentModes = [];
        foreach ($agents as $agent) {
            $agentModes[$agent] = $settings->getAgentMode($agent);
        }

        return response()->json([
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
            'agents' => $agents,
            'agent_modes' => $agentModes,
            'strategy_settings' => $settings->strategy_settings ?? AiBrainSettings::DEFAULT_STRATEGY,
            'telegram_connected' => $settings->isTelegramConnected(),
        ]);
    }

    /**
     * Update Brain settings.
     * PUT /api/brain/settings
     */
    public function updateSettings(Request $request): JsonResponse
    {
        $request->validate([
            'work_mode' => 'nullable|string|in:autonomous,semi_auto,manual',
            'preferred_language' => 'nullable|string|max:5',
            // Tokens one task may use (TaskTokenBudget); 0 = no limit
            'task_token_limit' => [
                'nullable', 'integer', 'min:0', 'max:100000000',
                function (string $attribute, mixed $value, \Closure $fail) {
                    if ($value > 0 && $value < 1000) {
                        $fail(__('brain.task_token_limit_too_low'));
                    }
                },
            ],
            'preferences' => 'nullable|array',
            'telegram_bot_token' => 'nullable|string|max:255',
            'perplexity_api_key' => 'nullable|string|max:255',
            'serpapi_api_key' => 'nullable|string|max:255',
            'preferred_model' => 'nullable|string|max:100',
            'preferred_integration_id' => 'nullable|integer|exists:ai_integrations,id',
            'model_routing' => 'nullable|array',
            'strategy_settings' => 'nullable|array',
            'strategy_settings.campaign' => 'nullable|array',
            'strategy_settings.campaign.tone' => 'nullable|string|in:professional,casual,friendly,formal,humorous',
            'strategy_settings.campaign.max_sends_per_week' => 'nullable|integer|min:1|max:20',
            'strategy_settings.campaign.excluded_days' => 'nullable|array',
            'strategy_settings.campaign.preferred_send_hours' => 'nullable|array',
            'strategy_settings.campaign.goal_focus' => 'nullable|string|in:engagement,conversion,retention,growth',
            'strategy_settings.campaign.preferred_topics' => 'nullable|array',
            'agent_modes' => 'nullable|array',
        ]);

        // Brain working on its own is GOLD: the automatic modes, the Telegram bot and the
        // research keys answer 402 without it; manual mode, language, model and strategy stay open
        $wantsAutonomy = in_array($request->input('work_mode'), ['autonomous', 'semi_auto'], true)
            || collect($request->input('agent_modes', []))->contains(fn ($mode) => $mode !== 'manual')
            || filled($request->input('telegram_bot_token'))
            || filled($request->input('perplexity_api_key'))
            || filled($request->input('serpapi_api_key'));
        if ($wantsAutonomy) {
            app(LicenseService::class)->ensureAllows(Feature::BrainAutonomy);
        }

        $settings = AiBrainSettings::getForUser($request->user()->id);

        // Choosing a global mode applies it to every agent (per-agent modes are cleared), unless
        // the same request sets agent modes too
        if ($request->filled('work_mode')) {
            if ($request->has('agent_modes')) {
                $settings->update(['work_mode' => $request->input('work_mode')]);
            } else {
                $settings->setWorkMode($request->input('work_mode'));
            }
        }

        // Standard fields
        $settings->update($request->only([
            'preferred_language', 'task_token_limit',
            'telegram_bot_token',
            'perplexity_api_key', 'serpapi_api_key',
            'preferred_model', 'preferred_integration_id',
            'model_routing',
        ]));

        // Preferences — shallow merge so partial updates (e.g. dry_run_mode)
        // don't wipe unrelated preference keys
        if ($request->has('preferences')) {
            $settings->update([
                'preferences' => array_merge($settings->preferences ?? [], $request->input('preferences')),
            ]);
        }

        // Strategy settings — deep merge
        if ($request->has('strategy_settings')) {
            $current = $settings->strategy_settings ?? AiBrainSettings::DEFAULT_STRATEGY;
            $incoming = $request->input('strategy_settings');
            $merged = array_replace_recursive($current, $incoming);
            $settings->update(['strategy_settings' => $merged]);
        }

        // Agent modes — update individual agents
        if ($request->has('agent_modes')) {
            $validModes = ['autonomous', 'semi_auto', 'manual'];
            foreach ($request->input('agent_modes') as $agent => $mode) {
                if (in_array($mode, $validModes)) {
                    $settings->setAgentMode($agent, $mode);
                }
            }
        }

        // Auto-register webhook when bot token is saved
        if ($request->has('telegram_bot_token') && !empty($request->input('telegram_bot_token'))) {
            try {
                $webhookUrl = rtrim(config('app.url'), '/') . '/api/telegram/webhook';
                $result = $this->telegramBot->setWebhook($webhookUrl, $request->user());

                Log::info('Telegram webhook auto-registration', [
                    'url' => $webhookUrl,
                    'result' => $result,
                ]);

                $settings->webhook_setup_result = $result['ok'] ?? false
                    ? 'success'
                    : ($result['description'] ?? 'failed');
            } catch (\Exception $e) {
                Log::warning('Telegram webhook auto-registration failed', [
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return response()->json($settings);
    }

    /**
     * Generate a Telegram link code.
     * POST /api/brain/telegram/link-code
     */
    public function generateTelegramLinkCode(Request $request): JsonResponse
    {
        $code = $this->telegramAuth->generateLinkCode($request->user());

        return response()->json([
            'code' => $code,
            'instructions' => __('brain.telegram_link_instructions', ['code' => $code]),
        ]);
    }

    /**
     * Disconnect Telegram.
     * POST /api/brain/telegram/disconnect
     */
    public function disconnectTelegram(Request $request): JsonResponse
    {
        $this->telegramAuth->unlinkAccount($request->user());

        return response()->json(['success' => true]);
    }

    /**
     * Test Telegram bot connection.
     * POST /api/brain/telegram/test
     */
    public function testTelegramBot(Request $request): JsonResponse
    {
        $settings = AiBrainSettings::getForUser($request->user()->id);
        $token = $settings->getBotToken();

        if (empty($token)) {
            return response()->json([
                'success' => false,
                'error' => 'Telegram bot token is not configured. Add it in Brain settings.',
            ], 422);
        }

        try {
            $response = \Illuminate\Support\Facades\Http::timeout(10)
                ->get("https://api.telegram.org/bot{$token}/getMe");

            if ($response->successful() && ($response->json('ok') === true)) {
                $bot = $response->json('result');

                return response()->json([
                    'success' => true,
                    'bot' => [
                        'id' => $bot['id'] ?? null,
                        'name' => $bot['first_name'] ?? null,
                        'username' => $bot['username'] ?? null,
                        'can_join_groups' => $bot['can_join_groups'] ?? false,
                        'can_read_all_group_messages' => $bot['can_read_all_group_messages'] ?? false,
                    ],
                ]);
            }

            return response()->json([
                'success' => false,
                'error' => $response->json('description') ?? 'Invalid bot token',
            ], 401);
        } catch (\Exception $e) {
            // The message holds the address, and the address holds the token
            Log::warning('Telegram bot test failed', ['exception' => $e::class]);

            return response()->json([
                'success' => false,
                'error' => __('brain.telegram_test_failed'),
            ], 500);
        }
    }

    /**
     * Test research API connection (Perplexity or SerpAPI).
     * POST /brain/api/research/test
     */
    public function testResearchApi(Request $request): JsonResponse
    {
        $request->validate([
            'provider' => 'required|string|in:perplexity,serpapi',
            // Without a key the saved one is tested: the panel no longer receives saved keys
            'api_key' => 'nullable|string|max:255',
        ]);

        $provider = $request->input('provider');
        $apiKey = $request->input('api_key')
            ?: AiBrainSettings::getForUser($request->user()->id)->{$provider === 'perplexity' ? 'perplexity_api_key' : 'serpapi_api_key'};

        if (blank($apiKey)) {
            return response()->json(['success' => false, 'message' => __('brain.research_key_missing')], 422);
        }

        $webResearch = app(WebResearchService::class);

        $result = match ($provider) {
            'perplexity' => $webResearch->testPerplexity($apiKey),
            'serpapi' => $webResearch->testSerpApi($apiKey),
        };

        return response()->json($result);
    }

    /**
     * Get Brain status for the Dashboard widget.
     * GET /brain/api/status
     */
    public function dashboardStatus(Request $request): JsonResponse
    {
        $user = $request->user();
        $settings = AiBrainSettings::getForUser($user->id);

        $knowledgeCount = KnowledgeEntry::where('user_id', $user->id)
            ->where('is_active', true)
            ->count();

        return response()->json([
            'work_mode' => $settings->work_mode ?? 'semi_auto',
            'mode_label' => $this->effectiveModeLabel($settings),
            'knowledge_count' => $knowledgeCount,
            'telegram_connected' => $settings->isTelegramConnected(),
        ]);
    }

    /** Label key of the mode the agents really work in ("mixed" when per-agent modes differ). */
    private function effectiveModeLabel(AiBrainSettings $settings): string
    {
        $mode = $settings->effectiveMode();

        return $mode === 'mixed' ? 'brain.mode.mixed_label' : $this->modeController->getModeLabel($mode);
    }

    /**
     * Get Orchestration Monitor data — live status of Brain and agents.
     * GET /brain/api/monitor?project=<id>|none
     *
     * The lists show the rows of the project, or those of none. The numbers are the project's; with
     * `none`, as without the parameter, they are the account's, like those of kpi().
     */
    public function orchestrationMonitor(Request $request, ProjectDirectory $projects): JsonResponse
    {
        $chosen = $this->chosenProject($request, $projects);

        // NO_PROJECT is no id, so it finds none
        return CurrentProject::run(
            $projects->find($request->user()->id, $chosen),
            fn () => $this->monitorData($request, $projects, $chosen),
        );
    }

    /** @param  ?int  $chosen  as chosenProject() gives it, for the lists; the numbers follow the current project */
    private function monitorData(Request $request, ProjectDirectory $projects, ?int $chosen): JsonResponse
    {
        $user = $request->user();
        $settings = AiBrainSettings::getForUser($user->id);

        // Agent registry info
        $agents = collect($this->orchestrator->getAgents())->map(function ($agent, $name) use ($user) {
            $lastLog = AiExecutionLog::forUser($user->id)->ofCurrentProject()
                ->forAgent($name)
                ->orderByDesc('created_at')
                ->first();

            $todayLogs = AiExecutionLog::forUser($user->id)->ofCurrentProject()
                ->forAgent($name)
                ->whereDate('created_at', today())
                ->get();

            $totalToday = $todayLogs->count();
            $successToday = $todayLogs->where('status', 'success')->count();

            return [
                'name' => $name,
                'label' => $agent->getLabel(),
                'capabilities' => $agent->getCapabilities(),
                'last_activity_at' => $lastLog?->created_at,
                'last_action' => $lastLog?->action,
                'last_status' => $lastLog?->status,
                'tasks_today' => $totalToday,
                'success_rate' => $totalToday > 0 ? round(($successToday / $totalToday) * 100, 1) : null,
            ];
        })->values();

        // Plan stats
        $planStats = [
            'total' => AiActionPlan::forUser($user->id)->ofCurrentProject()->count(),
            'today' => AiActionPlan::forUser($user->id)->ofCurrentProject()->whereDate('created_at', today())->count(),
            'active' => AiActionPlan::forUser($user->id)->ofCurrentProject()->active()->count(),
            'completed' => AiActionPlan::forUser($user->id)->ofCurrentProject()->withStatus('completed')->count(),
            'failed' => AiActionPlan::forUser($user->id)->ofCurrentProject()->withStatus('failed')->count(),
            'pending' => AiActionPlan::forUser($user->id)->ofCurrentProject()->pending()->count(),
            // The "Plans today" card shows today's split, not the all-time totals under today's count
            'completed_today' => AiActionPlan::forUser($user->id)->ofCurrentProject()->withStatus('completed')->whereDate('created_at', today())->count(),
            'failed_today' => AiActionPlan::forUser($user->id)->ofCurrentProject()->withStatus('failed')->whereDate('created_at', today())->count(),
        ];

        // Today's token usage — real values with cost estimation
        $tokensToday = AiExecutionLog::forUser($user->id)->ofCurrentProject()
            ->whereDate('created_at', today())
            ->selectRaw('COALESCE(SUM(tokens_input), 0) as input, COALESCE(SUM(tokens_output), 0) as output')
            ->first();

        // Per-model token breakdown with cost estimation
        $tokensByModel = AiExecutionLog::forUser($user->id)->ofCurrentProject()
            ->whereDate('created_at', today())
            ->whereNotNull('model_used')
            ->selectRaw('model_used, COALESCE(SUM(tokens_input), 0) as input, COALESCE(SUM(tokens_output), 0) as output')
            ->groupBy('model_used')
            ->get()
            ->map(function ($row) {
                $input = (int) $row->input;
                $output = (int) $row->output;
                $costUsd = self::estimateTokenCost($row->model_used, $input, $output);
                return [
                    'model' => $row->model_used,
                    'input' => $input,
                    'output' => $output,
                    'total' => $input + $output,
                    'cost_usd' => $costUsd,
                ];
            });

        $totalInput = (int) ($tokensToday->input ?? 0);
        $totalOutput = (int) ($tokensToday->output ?? 0);
        $totalCostUsd = $tokensByModel->sum('cost_usd');

        // Recent activity logs (last 20)
        $recentActivity = $this->ofChosenProject(AiBrainActivityLog::forUser($user->id), $chosen)
            // Brain logs the start of an answer before it knows the project, and its end with the
            // project: under a filter a start would stand there as work that never ended
            ->when($chosen !== null, fn ($query) => $query->where('event_type', '!=', 'brain_start'))
            ->orderByDesc('created_at')
            ->limit(20)
            ->get();
        $named = $this->nameProjects($request, $projects, $recentActivity);

        // Last Brain activity
        $lastActivity = AiExecutionLog::forUser($user->id)->ofCurrentProject()
            ->orderByDesc('created_at')
            ->first();

        // Determine if Brain is "active" (had activity in the last 5 minutes)
        $isActive = $lastActivity && $lastActivity->created_at->diffInMinutes(now()) < 5;

        // Determine if Brain had very recent activity (within last 30 seconds)
        // This ensures the activity bar remains visible even after synchronous plan execution
        $isRecentlyActive = $lastActivity && $lastActivity->created_at->diffInSeconds(now()) < 30;

        // Currently executing plan? One that stopped moving hours ago is no current work
        // (brain:close-stale-plans marks it failed)
        $executingPlan = AiActionPlan::forUser($user->id)->ofCurrentProject()
            ->running()
            ->with('steps')
            ->latest('started_at')
            ->first();

        $isRunning = $executingPlan !== null || $isRecentlyActive;
        $currentTask = null;
        if ($executingPlan) {
            $completedSteps = $executingPlan->steps->where('status', 'completed')->count();
            $totalSteps = $executingPlan->steps->count();
            $currentTask = [
                'plan_id'     => $executingPlan->id,
                'description' => $executingPlan->description ?? $executingPlan->intent,
                'agent'       => $executingPlan->agent_type,
                'started_at'  => $executingPlan->updated_at,
                'progress'    => $totalSteps > 0 ? round(($completedSteps / $totalSteps) * 100) : 0,
                'steps_done'  => $completedSteps,
                'steps_total' => $totalSteps,
            ];
        }

        // Recent execution logs for dashboard feed (last 5)
        $recentLogs = $this->ofChosenProject(AiExecutionLog::forUser($user->id), $chosen)
            ->with('plan')
            ->orderByDesc('created_at')
            ->limit(5)
            ->get();
        $this->nameProjects($request, $projects, $recentLogs);
        $recentLogs = $recentLogs
            ->map(fn($log) => [
                'id'         => $log->id,
                'agent'      => $log->agent_type,
                'action'     => $log->action,
                'status'     => $log->status,
                'created_at' => $log->created_at,
                'plan_desc'  => $log->plan?->description ?? $log->plan?->intent,
                ...$named ? ['project' => $log->project] : [],
            ]);

        // Last situation analysis
        $lastAnalysis = $this->ofChosenProject(AiBrainActivityLog::forUser($user->id), $chosen)
            ->where('event_type', 'situation_analysis')
            ->where('status', 'completed')
            ->orderByDesc('created_at')
            ->first();

        $snapshots = $this->ofChosenProject(AiPerformanceSnapshot::forUser($user->id), $chosen)
            ->orderByDesc('captured_at')
            ->limit(10)
            ->get();
        $this->nameProjects($request, $projects, $snapshots);

        return response()->json([
            'brain' => [
                'is_active' => $isActive,
                'is_running' => $isRunning,
                'work_mode' => $settings->work_mode ?? 'semi_auto',
                // The mode the agents really work in: per-agent modes win over the global one
                'mode_label' => $this->effectiveModeLabel($settings),
                'effective_mode' => $settings->effectiveMode(),
                'dry_run_mode' => (bool) (($settings->preferences ?? [])['dry_run_mode'] ?? false),
                // The latest of the stored timestamp (cron runs) and the latest logged AI work
                // (the chat does not update the stored one). The stored one is the account's
                'last_activity_at' => collect([CurrentProject::get() ? null : $settings->last_activity_at, $lastActivity?->created_at])->filter()->max(),
                'is_active_flag' => $settings->is_active,
            ],
            'current_task' => $currentTask,
            'agents' => $agents,
            'plan_stats' => $planStats,
            'tokens_today' => [
                'input' => $totalInput,
                'output' => $totalOutput,
                'total' => $totalInput + $totalOutput,
                'cost_usd' => round($totalCostUsd, 4),
                'by_model' => $tokensByModel->values(),
            ],
            'cron' => [
                'enabled' => (bool) $settings->cron_enabled,
                'interval_minutes' => (int) ($settings->cron_interval_minutes ?? 60),
                'last_run_at' => $settings->last_cron_run_at,
                'general_work_enabled' => $settings->general_work_enabled,
            ],
            'situation_analysis' => [
                'last_report' => $lastAnalysis?->metadata ?? null,
                'last_run_at' => $lastAnalysis?->created_at,
            ],
            'recent_activity' => $recentActivity,
            'recent_logs' => $recentLogs,
            'suggested_tasks' => array_merge(
                MarketingSalesSkill::getSuggestedTasks($user),
                ResearchSkill::getSuggestedTasks($user),
            ),
            'task_categories' => MarketingSalesSkill::getTaskCategories(),
            'performance_snapshots' => $snapshots
                ->map(fn($s) => [
                    'id' => $s->id,
                    'campaign_title' => $s->campaign_title,
                    'sent_count' => $s->sent_count,
                    'open_rate' => $s->open_rate,
                    'click_rate' => $s->click_rate,
                    'unsubscribe_rate' => $s->unsubscribe_rate,
                    'above_average' => $s->isAboveAverage(),
                    'benchmark_comparison' => $s->benchmark_comparison,
                    'lessons_learned' => $s->lessons_learned,
                    'what_worked' => $s->what_worked,
                    'what_to_improve' => $s->what_to_improve,
                    'campaign_sent_at' => $s->campaign_sent_at,
                    'captured_at' => $s->captured_at,
                    ...$named ? ['project' => $s->project] : [],
                ]),
            'timestamp' => now()->toISOString(),
        ]);
    }

    /**
     * Get paginated execution logs for the Orchestration Monitor.
     * GET /brain/api/monitor/logs?project=<id>|none
     */
    public function orchestrationLogs(Request $request, ProjectDirectory $projects): JsonResponse
    {
        $user = $request->user();

        $query = $this->ofChosenProject(AiExecutionLog::forUser($user->id), $this->chosenProject($request, $projects))
            ->with(['plan:id,title,agent_type,status', 'step:id,title,action_type,status'])
            ->orderByDesc('created_at');

        // Filters
        if ($agent = $request->query('agent')) {
            $query->forAgent($agent);
        }
        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }
        if ($from = $request->query('from')) {
            $query->where('created_at', '>=', $from);
        }
        if ($to = $request->query('to')) {
            $query->where('created_at', '<=', $to);
        }

        $logs = $query->paginate(30);
        $this->nameProjects($request, $projects, $logs->items());

        return response()->json($logs);
    }

    /**
     * Update CRON settings for the Brain.
     * PUT /brain/api/monitor/cron
     */
    public function updateCronSettings(Request $request): JsonResponse
    {
        $request->validate([
            'cron_enabled' => 'required|boolean',
            'cron_interval_minutes' => 'required|integer|in:5,15,30,60,120,240,360,720,1440',
            'general_work_enabled' => 'sometimes|boolean',
        ]);

        // The autonomous cron is GOLD; turning it off stays open
        if ($request->boolean('cron_enabled')) {
            app(LicenseService::class)->ensureAllows(Feature::BrainAutonomy);
        }

        $settings = AiBrainSettings::getForUser($request->user()->id);
        $settings->update([
            'cron_enabled' => $request->boolean('cron_enabled'),
            'cron_interval_minutes' => $request->input('cron_interval_minutes'),
            ...$request->has('general_work_enabled') ? ['general_work_enabled' => $request->boolean('general_work_enabled')] : [],
        ]);

        return response()->json([
            'success' => true,
            'cron_enabled' => (bool) $settings->cron_enabled,
            'cron_interval_minutes' => (int) $settings->cron_interval_minutes,
            'general_work_enabled' => $settings->general_work_enabled,
        ]);
    }

    /**
     * Get the latest weekly digest or generate a new one.
     * GET /brain/api/digest
     */
    public function digest(Request $request): JsonResponse
    {
        $user = $request->user();
        $digestService = app(WeeklyDigestService::class);

        $forceGenerate = $request->boolean('generate', false);
        $period = $request->query('period', 'week');

        if ($forceGenerate) {
            $digest = $digestService->generateDigest($user, $period);
            return response()->json($digest);
        }

        // Return last digest
        $lastDigest = $digestService->getLastDigest($user);
        return response()->json($lastDigest ?: ['empty' => true]);
    }

    /**
     * Generate and send a digest via Telegram.
     * POST /brain/api/digest/send
     */
    public function sendDigest(Request $request): JsonResponse
    {
        $user = $request->user();
        $period = $request->input('period', 'week');

        $digestService = app(WeeklyDigestService::class);
        $digest = $digestService->generateDigest($user, $period);
        $sent = $digestService->sendViaTelegram($user, $digest);

        return response()->json([
            'success' => true,
            'telegram_sent' => $sent,
            'digest' => $digest,
        ]);
    }

    /**
     * Get marketing/sales KPIs for the Brain Monitor dashboard.
     * GET /brain/api/kpi?project=<id>|none
     *
     * With `none`, as without the parameter, the numbers are the account's.
     */
    public function kpi(Request $request, ProjectDirectory $projects): JsonResponse
    {
        // NO_PROJECT is no id, so it finds none
        return CurrentProject::run(
            $projects->find($request->user()->id, $this->chosenProject($request, $projects)),
            fn () => $this->kpiFigures($request->user()),
        );
    }

    /** The numbers of the current project; those of the CRM stay the account's. */
    private function kpiFigures(User $user): JsonResponse
    {
        $lists = app(ProjectLists::class);
        $now = now();
        $weekAgo = $now->copy()->subWeek();
        $twoWeeksAgo = $now->copy()->subWeeks(2);
        $monthAgo = $now->copy()->subMonth();

        try {
            // 1. Subscriber growth
            $subsThisWeek = $lists->onProjectLists(\App\Models\Subscriber::where('user_id', $user->id))
                ->where('created_at', '>=', $weekAgo)->count();
            $subsLastWeek = $lists->onProjectLists(\App\Models\Subscriber::where('user_id', $user->id))
                ->whereBetween('created_at', [$twoWeeksAgo, $weekAgo])->count();
            $totalSubscribers = $lists->onProjectLists(\App\Models\Subscriber::where('user_id', $user->id))->count();

            // 2. Campaign metrics (last 30 days)
            $snapshots = \App\Models\AiPerformanceSnapshot::forUser($user->id)
                ->ofCurrentProject()
                ->where('captured_at', '>=', $monthAgo)->get();
            $avgOpenRate = $snapshots->count() > 0 ? round($snapshots->avg('open_rate'), 2) : null;
            $avgClickRate = $snapshots->count() > 0 ? round($snapshots->avg('click_rate'), 2) : null;
            $campaignCount = $snapshots->count();

            // Previous month for trend
            $prevSnapshots = \App\Models\AiPerformanceSnapshot::forUser($user->id)
                ->ofCurrentProject()
                ->whereBetween('captured_at', [$now->copy()->subMonths(2), $monthAgo])->get();
            $prevAvgOR = $prevSnapshots->count() > 0 ? round($prevSnapshots->avg('open_rate'), 2) : null;
            $prevAvgCTR = $prevSnapshots->count() > 0 ? round($prevSnapshots->avg('click_rate'), 2) : null;

            // 3. CRM pipeline
            $pipelineValue = 0;
            $dealsWon = 0;
            $dealsTotal = 0;
            try {
                $pipelineValue = \App\Models\CrmDeal::where('user_id', $user->id)
                    ->whereIn('status', ['open', 'negotiation', 'proposal'])
                    ->sum('value');
                $dealsWon = \App\Models\CrmDeal::where('user_id', $user->id)
                    ->where('status', 'won')
                    ->where('updated_at', '>=', $monthAgo)
                    ->count();
                $dealsTotal = \App\Models\CrmDeal::where('user_id', $user->id)
                    ->where('updated_at', '>=', $monthAgo)
                    ->whereIn('status', ['won', 'lost'])
                    ->count();
            } catch (\Exception $e) {
                // CRM tables may not exist
            }
            $conversionRate = $dealsTotal > 0 ? round(($dealsWon / $dealsTotal) * 100, 1) : null;

            // 3.5 Revenue (Brain 2.0 Phase 2 — unified revenue ledger)
            $revenue30d = null;
            $revenue7d = null;
            $revenuePrev30d = null;
            $attributedShare = null;
            $rpm30d = null;
            try {
                $revenue30d = (int) \App\Models\RevenueEvent::visibleTo($user)->money()->ofCurrentProject()->recent(30)->sum('amount');
                $revenue7d = (int) \App\Models\RevenueEvent::visibleTo($user)->money()->ofCurrentProject()->recent(7)->sum('amount');
                $revenuePrev30d = (int) \App\Models\RevenueEvent::visibleTo($user)->money()->ofCurrentProject()
                    ->whereBetween('occurred_at', [$now->copy()->subDays(60), $now->copy()->subDays(30)])
                    ->sum('amount');
                $attributed30d = (int) \App\Models\RevenueEvent::visibleTo($user)->money()->ofCurrentProject()->recent(30)->attributed()->sum('amount');
                // The refund of a sale from before these 30 days can push the share outside 0–100
                $attributedShare = $revenue30d > 0 ? round(max(0, min(100, $attributed30d / $revenue30d * 100)), 1) : null;

                // Sends of the same people whose revenue is divided by them
                $senderIds = $user->isAdmin() ? $user->accountUserIds() : [$user->id];
                $delivered30d = \App\Models\MessageQueueEntry::whereHas('message', fn ($q) => $lists->toProjectLists($q->whereIn('user_id', $senderIds)))
                    ->where('status', \App\Models\MessageQueueEntry::STATUS_SENT)
                    ->withoutOneOffSms()
                    ->where('sent_at', '>=', $monthAgo)
                    ->count();
                $rpm30d = $delivered30d > 0 ? round(($attributed30d / 100) / $delivered30d * 1000, 2) : null;
            } catch (\Exception $e) {
                // revenue_events table may not exist yet
            }

            // 4. Brain efficiency (successful plans / total plans, last 30 days)
            $completedPlans = \App\Models\AiActionPlan::forUser($user->id)
                ->ofCurrentProject()
                ->where('status', 'completed')
                ->where('completed_at', '>=', $monthAgo)->count();
            $totalPlans = \App\Models\AiActionPlan::forUser($user->id)
                ->ofCurrentProject()
                ->whereIn('status', ['completed', 'failed'])
                ->where('created_at', '>=', $monthAgo)->count();
            $brainEfficiency = $totalPlans > 0 ? round(($completedPlans / $totalPlans) * 100, 1) : null;

            return response()->json([
                'success' => true,
                'data' => [
                    'subscribers' => [
                        'total' => $totalSubscribers,
                        'growth_this_week' => $subsThisWeek,
                        'growth_last_week' => $subsLastWeek,
                        'trend' => $subsThisWeek > $subsLastWeek ? 'up' : ($subsThisWeek < $subsLastWeek ? 'down' : 'flat'),
                    ],
                    'campaigns' => [
                        'count_30d' => $campaignCount,
                        'avg_open_rate' => $avgOpenRate,
                        'avg_click_rate' => $avgClickRate,
                        'prev_avg_open_rate' => $prevAvgOR,
                        'prev_avg_click_rate' => $prevAvgCTR,
                        'or_trend' => ($avgOpenRate !== null && $prevAvgOR !== null)
                            ? ($avgOpenRate > $prevAvgOR ? 'up' : ($avgOpenRate < $prevAvgOR ? 'down' : 'flat'))
                            : null,
                        'ctr_trend' => ($avgClickRate !== null && $prevAvgCTR !== null)
                            ? ($avgClickRate > $prevAvgCTR ? 'up' : ($avgClickRate < $prevAvgCTR ? 'down' : 'flat'))
                            : null,
                    ],
                    'crm' => [
                        'pipeline_value' => round($pipelineValue, 2),
                        'deals_won_30d' => $dealsWon,
                        'conversion_rate' => $conversionRate,
                    ],
                    'revenue' => [
                        'total_30d' => $revenue30d !== null ? round($revenue30d / 100, 2) : null,
                        'total_7d' => $revenue7d !== null ? round($revenue7d / 100, 2) : null,
                        'prev_30d' => $revenuePrev30d !== null ? round($revenuePrev30d / 100, 2) : null,
                        'trend' => ($revenue30d !== null && $revenuePrev30d !== null)
                            ? ($revenue30d > $revenuePrev30d ? 'up' : ($revenue30d < $revenuePrev30d ? 'down' : 'flat'))
                            : null,
                        'attributed_share' => $attributedShare,
                        'rpm_30d' => $rpm30d,
                    ],
                    'brain' => [
                        'plans_completed_30d' => $completedPlans,
                        'plans_total_30d' => $totalPlans,
                        'efficiency' => $brainEfficiency,
                    ],
                ],
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Estimate token cost in USD based on model name.
     * Pricing lives in config/ai_pricing.php (single source of truth).
     */
    private static function estimateTokenCost(string $model, int $inputTokens, int $outputTokens): float
    {
        return \App\Services\AI\AiCostEstimator::estimate($model, $inputTokens, $outputTokens);
    }
}


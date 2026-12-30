<?php

namespace App\Console\Commands;

use App\Licensing\Feature;
use App\Models\AiActionPlan;
use App\Models\AiActionPlanStep;
use App\Models\AiBrainActivityLog;
use App\Models\AiBrainSettings;
use App\Models\AiCampaignCalendar;
use App\Models\AiGoal;
use App\Models\AiPendingApproval;
use App\Models\BrainProject;
use App\Models\User;
use App\Services\Brain\AgentOrchestrator;
use App\Services\Brain\GoalPlanner;
use App\Services\Brain\KnowledgeBaseService;
use App\Services\Brain\ModeController;
use App\Services\Brain\SituationAnalyzer;
use App\Services\Brain\PerformanceTracker;
use App\Services\Brain\Projects\CurrentProject;
use App\Services\Brain\Projects\ProjectContext;
use App\Services\Brain\Projects\ProjectDirectory;
use App\Services\Brain\Projects\ProjectRuns;
use App\Services\Brain\TaskScorer;
use App\Services\Brain\TaskTokenBudget;
use App\Services\Brain\CampaignCalendarService;
use App\Services\Brain\WeeklyDigestService;
use App\Services\Brain\Skills\MarketingSalesSkill;
use App\Services\Brain\Telegram\TelegramBotService;
use App\Services\LicenseService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class RunBrainCronCommand extends Command
{
    protected $signature = 'brain:run-cron';

    protected $description = 'Run Brain AI orchestration for users with active cron scheduling';

    public function handle(AgentOrchestrator $orchestrator): int
    {
        // Brain working on its own is GOLD (the schedule skips it too; this covers a manual run)
        if (!app(LicenseService::class)->allows(Feature::BrainAutonomy)) {
            $this->info('[Brain CRON] Skipped: autonomous Brain needs the GOLD licence.');
            return self::SUCCESS;
        }

        $this->info('[Brain CRON] Starting orchestration cycle...');

        // Find all users with cron enabled
        $settings = AiBrainSettings::where('cron_enabled', true)
            ->whereNotNull('cron_interval_minutes')
            ->get();

        if ($settings->isEmpty()) {
            $this->info('[Brain CRON] No users with active cron. Skipping.');
            return self::SUCCESS;
        }

        $processed = 0;
        $skipped = 0;

        foreach ($settings as $setting) {
            $user = User::find($setting->user_id);
            if (!$user) {
                $this->warn("[Brain CRON] User #{$setting->user_id} not found. Skipping.");
                continue;
            }

            // Check if enough time has passed since last cron run
            $intervalMinutes = (int) $setting->cron_interval_minutes;
            if ($setting->last_cron_run_at) {
                $minutesSinceLastRun = $setting->last_cron_run_at->diffInMinutes(now());
                if ($minutesSinceLastRun < $intervalMinutes) {
                    $remaining = $intervalMinutes - $minutesSinceLastRun;
                    $this->line("[Brain CRON] User #{$user->id} ({$user->name}): next run in {$remaining}min. Skipping.");
                    $skipped++;
                    continue;
                }
            }

            $this->info("[Brain CRON] Processing user #{$user->id} ({$user->name})...");

            try {
                if ($this->processUserCron($orchestrator, $user, $setting)) {
                    $processed++;
                }
            } catch (\Throwable $e) {
                // An Error as well: it must not end the command for the accounts after this one
                $this->logFailure($user, $e);
            }
        }

        $this->info("[Brain CRON] Cycle complete. Processed: {$processed}, Skipped: {$skipped}");
        return self::SUCCESS;
    }

    /** @param  ?BrainProject  $project  whose run failed */
    private function logFailure(User $user, \Throwable $e, ?BrainProject $project = null): void
    {
        $whose = "user #{$user->id}" . ($project ? ", project {$project->name}" : '');
        $this->error("[Brain CRON] Error for {$whose}: {$e->getMessage()}");
        Log::error('Brain CRON error', [
            'user_id' => $user->id,
            ...$project ? ['project_id' => $project->id] : [],
            'error' => $e->getMessage(),
            'trace' => $e->getTraceAsString(),
        ]);

        CurrentProject::run($project, fn () => AiBrainActivityLog::logEvent(
            $user->id,
            'cron_error',
            'error',
            null,
            ['error' => $e->getMessage()],
        ));
    }

    /**
     * One cycle of a user: a general run and one for each project that works by itself, then one
     * report and one digest for all of them.
     *
     * @return bool false when no run came to its end; the user is then due again at once
     */
    private function processUserCron(AgentOrchestrator $orchestrator, User $user, AiBrainSettings $settings): bool
    {
        // Step -0.5: Revenue sync — import new payments into the unified
        // ledger and attribute them to campaigns (Brain 2.0 Phase 2)
        try {
            $revenueSync = app(\App\Services\Brain\RevenueEventService::class)->syncForUser($user);
            if ($revenueSync['imported'] > 0) {
                $this->info("[Brain CRON] User #{$user->id}: Imported {$revenueSync['imported']} revenue events ({$revenueSync['attributed']} attributed).");
            }
        } catch (\Exception $e) {
            $this->warn("[Brain CRON] User #{$user->id}: Revenue sync failed: {$e->getMessage()}");
        }

        $finished = false;
        $parts = [];

        foreach (app(ProjectRuns::class)->for($user, $settings) as ['project' => $project, 'initiative' => $initiative]) {
            try {
                $part = CurrentProject::run(
                    $project,
                    fn () => $this->processRun($orchestrator, $user, $settings, $project, $initiative),
                    background: true,
                );

                // At once, and only here: whatever ends the command in a later run must not make
                // this one due again, it may have sent mail
                if (!$finished) {
                    $settings->update(['last_cron_run_at' => now()]);
                    $finished = true;
                }

                if ($part !== null) {
                    $parts[] = ['project' => $project, 'text' => $part];
                }
            } catch (\Throwable $e) {
                // The other runs go on, also after an Error, and what they did is still reported
                $this->logFailure($user, $e, $project);
            }
        }

        if (!$finished) {
            return false;
        }

        $this->sendTelegramReport($settings, $user, $parts);
        $this->sendWeeklyDigestIfDue($user);

        return true;
    }

    /**
     * One run of the cycle, inside its project (or in none).
     *
     * @param  bool  $initiative  false when Brain should only look after what is there already
     * @return ?string its part of the report; null when it has nothing to say
     */
    private function processRun(
        AgentOrchestrator $orchestrator,
        User $user,
        AiBrainSettings $settings,
        ?BrainProject $project,
        bool $initiative,
    ): ?string {
        $lookedAfter = app(ProjectRuns::class)->looksAfter($user, $project);
        $cronResults = [
            'analysis' => null,
            'performance_review' => null,
            'goals_created' => [],
            'tasks_executed' => [],
            'tasks_pending_approval' => [],
            'knowledge_saved' => false,
        ];

        if ($initiative) {
            $tasks = $this->takeInitiative($orchestrator, $user, $settings, $project, $lookedAfter, $cronResults);
        } else {
            // A goal the owner set is measured too, else it could never reach its end
            $cronResults['performance_review'] = $this->reviewCampaigns($user, $lookedAfter);
            $this->measureGoals($user, $lookedAfter);
            $cronResults = [...$cronResults, ...$this->continueOwnersPlans($orchestrator, $user, $settings, $project)];
            $tasks = null;
        }

        return $this->reportPart($user, $settings, $project, $tasks, $cronResults['tasks_executed'], $cronResults);
    }

    /**
     * All steps of a run. It ends before the next step once its project is archived or deleted: going
     * on would be general work, which the cycle has done already.
     *
     * @param  list<?int>  $lookedAfter
     * @param  array<string, mixed>  $cronResults  what the report says, filled step by step
     * @return ?\Illuminate\Support\Collection the tasks found; null when the run ended before it looked for any
     */
    private function takeInitiative(
        AgentOrchestrator $orchestrator,
        User $user,
        AiBrainSettings $settings,
        ?BrainProject $project,
        array $lookedAfter,
        array &$cronResults,
    ): ?\Illuminate\Support\Collection {
        $workMode = $settings->work_mode;

        if ($this->isGone($project)) {
            return null;
        }

        // Step 0: AI-powered situation analysis
        $analysisReport = null;
        try {
            $analyzer = app(SituationAnalyzer::class);
            $analysisReport = $analyzer->analyze($user);

            if ($analysisReport) {
                $this->info("[Brain CRON] User #{$user->id}: Situation analysis complete.");
                $this->line("[Brain CRON]   Summary: " . mb_substr($analysisReport['summary'] ?? '', 0, 200));
                $cronResults['analysis'] = $analysisReport;
            } else {
                $this->line("[Brain CRON] User #{$user->id}: Situation analysis returned no results.");
            }
        } catch (\Exception $e) {
            $this->warn("[Brain CRON] User #{$user->id}: Situation analysis failed: {$e->getMessage()}");
            Log::warning('Brain CRON situation analysis failed', [
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);
        }

        if ($this->isGone($project)) {
            return null;
        }

        $cronResults['performance_review'] = $this->reviewCampaigns($user, $lookedAfter);

        if ($this->isGone($project)) {
            return null;
        }

        // Step 1: Auto-create goals if none exist
        try {
            $cronResults['goals_created'] = $this->autoCreateGoals($user, $analysisReport, $workMode);
            if (!empty($cronResults['goals_created'])) {
                $this->info("[Brain CRON] User #{$user->id}: Auto-created " . count($cronResults['goals_created']) . " goals.");
            }
        } catch (\Exception $e) {
            $this->warn("[Brain CRON] User #{$user->id}: Auto-goal creation failed: {$e->getMessage()}");
        }

        if ($this->isGone($project)) {
            return null;
        }

        $this->measureGoals($user, $lookedAfter);

        // Step 2: Knowledge base enrichment — DISABLED
        // AI auto-additions to KB have been removed. Only users can add KB entries.

        if ($this->isGone($project)) {
            return null;
        }

        // Step 2.5: Generate weekly campaign calendar (if not yet planned)
        try {
            $calendarService = app(CampaignCalendarService::class);
            $calendarResult = $calendarService->generateWeeklyPlan($user);
            if ($calendarResult['generated']) {
                $cronResults['calendar_generated'] = $calendarResult['entries'];
                $this->info("[Brain CRON] User #{$user->id}: Generated {$calendarResult['entries']} calendar entries.");
            }
        } catch (\Exception $e) {
            $this->warn("[Brain CRON] User #{$user->id}: Calendar generation failed: {$e->getMessage()}");
        }

        $cronResults = [...$cronResults, ...$this->continueOwnersPlans($orchestrator, $user, $settings, $project)];

        if ($this->isGone($project)) {
            return null;
        }

        // Step 3: Convert AI priorities to executable tasks
        $aiTasks = [];
        if ($analysisReport && !empty($analysisReport['priorities'])) {
            $aiTasks = collect($analysisReport['priorities'])
                ->map(fn($p) => [
                    'id' => 'ai_analysis_' . md5($p['action'] ?? ''),
                    'category' => 'ai_analysis',
                    'icon' => '🧠',
                    'title' => $p['title'] ?? $p['action'] ?? 'AI Task',
                    'description' => $p['reasoning'] ?? '',
                    'priority' => $p['priority'] ?? 'medium',
                    'action' => $p['action'] ?? '',
                    'agent' => $p['agent'] ?? null,
                    'parameters' => array_filter([
                        'target_list_ids' => $p['target_list_ids'] ?? [],
                        'exclude_segments' => $p['exclude_segments'] ?? [],
                    ]),
                ])->toArray();
        }

        // Step 4: Get rule-based suggested tasks from MarketingSalesSkill
        $suggestedTasks = MarketingSalesSkill::getSuggestedTasks($user);

        // Step 5: Merge — AI analysis priorities first, then rule-based tasks
        $allTasks = array_merge($aiTasks, $suggestedTasks);

        // Step 5.5: Score and rank tasks using TaskScorer
        $taskScorer = app(TaskScorer::class);
        $maxTasks = (int) ($settings->cron_max_tasks ?? 5);
        $eligibleTasks = $taskScorer->scoreAll($allTasks, $user, $maxTasks);

        if ($eligibleTasks->isEmpty()) {
            $this->line("[Brain CRON] User #{$user->id}: No eligible tasks.");

            AiBrainActivityLog::logEvent(
                $user->id,
                'cron_run',
                'success',
                null,
                [
                    'message' => 'No eligible tasks found.',
                    'suggested_tasks_count' => count($allTasks),
                    'eligible_count' => 0,
                    'analysis_summary' => $analysisReport['summary'] ?? null,
                    'goals_created' => count($cronResults['goals_created']),
                ],
            );

            return $eligibleTasks;
        }

        $this->info("[Brain CRON] User #{$user->id}: Found {$eligibleTasks->count()} eligible tasks.");

        // Step 6: Route based on per-agent mode
        foreach ($eligibleTasks as $i => $task) {
            if ($this->isGone($project)) {
                break;
            }

            $agentType = $task['agent'] ?? 'campaign';
            $agentMode = $settings->getAgentMode($agentType);

            if ($agentMode === ModeController::MODE_AUTONOMOUS) {
                // Autonomous: execute immediately
                $this->line("[Brain CRON]   → [{$agentType}:autonomous] Executing: {$task['title']}");
                try {
                    $result = $orchestrator->executeCronTask($task, $user);
                    $status = ($result['type'] ?? '') === 'error' ? 'error' : 'success';
                    $cronResults['tasks_executed'][$i] = $status;

                    // A failed task keeps its reason, so the Monitor shows why it failed
                    AiBrainActivityLog::logEvent(
                        $user->id,
                        'cron_task',
                        $status,
                        null,
                        array_filter([
                            'task_title' => $task['title'] ?? '',
                            'agent' => $agentType,
                            'mode' => 'autonomous',
                            'error' => $status === 'error' ? mb_substr((string) ($result['message'] ?? ''), 0, 300) : null,
                        ], fn ($value) => $value !== null)
                    );
                } catch (\Exception $e) {
                    $cronResults['tasks_executed'][$i] = 'error';
                    Log::warning('Brain CRON autonomous task failed', [
                        'user_id' => $user->id,
                        'task' => $task['title'] ?? '',
                        'error' => $e->getMessage(),
                    ]);

                    AiBrainActivityLog::logEvent($user->id, 'cron_task', 'error', null, [
                        'task_title' => $task['title'] ?? '',
                        'agent' => $agentType,
                        'mode' => 'autonomous',
                        'error' => mb_substr($e->getMessage(), 0, 300),
                    ]);
                }
            } elseif ($agentMode === ModeController::MODE_SEMI_AUTO) {
                // Semi-auto: create plan and send for approval
                $this->line("[Brain CRON]   → [{$agentType}:semi_auto] Queuing for approval: {$task['title']}");
                try {
                    $agentName = $task['agent'] ?? null;
                    $agents = $orchestrator->getAgents();
                    $agent = $agents[$agentName] ?? null;

                    if (!$agent) {
                        $this->warn("[Brain CRON]   ✗ Agent '{$agentName}' not found.");
                        continue;
                    }

                    $autoContext = $orchestrator->gatherAutoContext($user, $agentName);
                    $intent = [
                        'requires_agent' => true,
                        'agent' => $agentName,
                        'intent' => $task['action'] ?? $task['title'] ?? '',
                        'task_type' => $agentName,
                        'confidence' => 1.0,
                        'channel' => 'cron',
                        'has_user_details' => true,
                        'parameters' => array_merge(
                            $task['parameters'] ?? [],
                            ['auto_context' => $autoContext],
                            ['cron_task' => true],
                        ),
                    ];

                    // Planning a cron task is one task with its own token limit
                    $plan = TaskTokenBudget::run($user, fn () => $agent->plan(
                        $intent,
                        $user,
                        app(KnowledgeBaseService::class)->getContext($user, $agentName, query: $intent['intent'] ?? null),
                    ));

                    if (!$plan) {
                        $this->warn("[Brain CRON]   ✗ Plan creation failed for: {$task['title']}");
                        continue;
                    }

                    $plan->update(['status' => 'pending_approval']);
                    $about = AgentOrchestrator::approvalLines($plan);
                    $approval = AiPendingApproval::create([
                        'ai_action_plan_id' => $plan->id,
                        'user_id' => $user->id,
                        'channel' => 'telegram',
                        'status' => 'pending',
                        'summary' => "📋 **{$plan->title}**\n{$plan->description}\n\n" . ($about ? "{$about}\n\n" : '') . "🤖 Agent: {$agentName}\n⏰ " . __('brain.approval_expiry'),
                        'expires_at' => now()->addHours(24),
                    ]);

                    $this->sendTaskApprovalToTelegram($settings, $user, $plan, $approval, $task);
                    $cronResults['tasks_pending_approval'][] = $plan->id;

                    $this->line("[Brain CRON]   📩 Sent for Telegram approval (plan #{$plan->id})");

                    AiBrainActivityLog::logEvent(
                        $user->id,
                        'cron_task_pending_approval',
                        'pending',
                        $agentName,
                        [
                            'task_title' => $task['title'] ?? null,
                            'plan_id' => $plan->id,
                            'approval_id' => $approval->id,
                            'mode' => 'semi_auto',
                        ],
                    );
                } catch (\Exception $e) {
                    Log::warning('Brain CRON semi-auto task failed', [
                        'user_id' => $user->id,
                        'task' => $task['title'] ?? '',
                        'error' => $e->getMessage(),
                    ]);
                }
            } else {
                // Manual mode: log suggestion but don't execute
                $this->line("[Brain CRON]   → [{$agentType}:manual] Skipped: {$task['title']}");
                AiBrainActivityLog::logEvent(
                    $user->id,
                    'cron_task_skipped',
                    'info',
                    null,
                    [
                        'task_title' => $task['title'] ?? '',
                        'agent' => $agentType,
                        'mode' => 'manual',
                        'reason' => 'Agent in manual mode',
                    ]
                );
            }
        }

        $settings->update(['last_activity_at' => now()]);

        $executedCount = count(array_filter($cronResults['tasks_executed'], fn($r) => $r === 'success'));
        $pendingCount = count($cronResults['tasks_pending_approval']);
        $this->info("[Brain CRON] User #{$user->id}: Executed: {$executedCount}, Pending approval: {$pendingCount}");

        return $eligibleTasks;
    }

    /** Whether the project was archived or deleted since the cycle began. General work is never gone. */
    private function isGone(?BrainProject $project): bool
    {
        return $project !== null && !BrainProject::active()->whereKey($project->id)->exists();
    }

    /**
     * Runs $work in the project of a stored row.
     *
     * @return mixed null, without running it, when the project is not active any more
     */
    private function inProjectOf(?int $projectId, callable $work): mixed
    {
        $project = $projectId === null ? null : BrainProject::active()->find($projectId);

        return $projectId !== null && $project === null ? null : CurrentProject::run($project, $work);
    }

    /**
     * Step 0.5: Performance review — learn from completed campaigns.
     *
     * @param  list<?int>  $lookedAfter
     * @return ?array{reviewed: int, lessons: array} null when there was none to review
     */
    private function reviewCampaigns(User $user, array $lookedAfter): ?array
    {
        $reviewed = null;

        foreach ($lookedAfter as $projectId) {
            try {
                $performanceReview = $this->inProjectOf($projectId, fn () => app(PerformanceTracker::class)->reviewCompletedCampaigns($user));

                if (($performanceReview['reviewed'] ?? 0) > 0) {
                    $this->info("[Brain CRON] User #{$user->id}: Reviewed {$performanceReview['reviewed']} campaign(s) performance.");
                    $reviewed = [
                        'reviewed' => ($reviewed['reviewed'] ?? 0) + $performanceReview['reviewed'],
                        'lessons' => [...$reviewed['lessons'] ?? [], ...$performanceReview['lessons'] ?? []],
                    ];
                }
            } catch (\Exception $e) {
                $this->warn("[Brain CRON] User #{$user->id}: Performance review failed: {$e->getMessage()}");
                Log::warning('Brain CRON performance review failed', [
                    'user_id' => $user->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $reviewed;
    }

    /**
     * Step 1.5: Outcome-driven goal evaluation (Brain 2.0 Phase 4) — metric goals complete when the
     * metric reaches target, not when sub-plans finish.
     *
     * @param  list<?int>  $lookedAfter
     */
    private function measureGoals(User $user, array $lookedAfter): void
    {
        foreach ($lookedAfter as $projectId) {
            try {
                $outcome = $this->inProjectOf($projectId, fn () => app(\App\Services\Brain\GoalOutcomeService::class)->evaluateForUser($user));
                if (($outcome['evaluated'] ?? 0) > 0) {
                    $this->info("[Brain CRON] User #{$user->id}: Evaluated {$outcome['evaluated']} metric goals ({$outcome['completed']} completed).");
                }
            } catch (\Exception $e) {
                $this->warn("[Brain CRON] User #{$user->id}: Goal metric evaluation failed: {$e->getMessage()}");
            }
        }
    }

    /**
     * Goals and calendar entries that are there already. This part of a run needs no initiative.
     *
     * @return array{goals_continued?: array, calendar_executed?: array}
     */
    private function continueOwnersPlans(
        AgentOrchestrator $orchestrator,
        User $user,
        AiBrainSettings $settings,
        ?BrainProject $project,
    ): array {
        $cronResults = [];

        if ($this->isGone($project)) {
            return $cronResults;
        }

        // Step 2.7: Continue active goals — execute next sub-plans
        try {
            $cronResults['goals_continued'] = $this->continueActiveGoals($orchestrator, $user, $settings, $project);
            if (!empty($cronResults['goals_continued'])) {
                $this->info("[Brain CRON] User #{$user->id}: Continued " . count($cronResults['goals_continued']) . " goal(s).");
            }
        } catch (\Exception $e) {
            $this->warn("[Brain CRON] User #{$user->id}: Goal continuation failed: {$e->getMessage()}");
        }

        if ($this->isGone($project)) {
            return $cronResults;
        }

        // Step 2.6: Execute due campaign calendar entries
        try {
            $cronResults['calendar_executed'] = $this->executeDueCalendarEntries($orchestrator, $user, $settings, $project);
            if (!empty($cronResults['calendar_executed'])) {
                $this->info("[Brain CRON] User #{$user->id}: Executed " . count($cronResults['calendar_executed']) . " calendar entry/entries.");
            }
        } catch (\Exception $e) {
            $this->warn("[Brain CRON] User #{$user->id}: Calendar execution failed: {$e->getMessage()}");
        }

        return $cronResults;
    }

    /**
     * Weekly digest — generated and sent when it is due. It sums up the account's week, not
     * the tasks of one cycle, so a cycle that found no tasks sends it as well.
     */
    private function sendWeeklyDigestIfDue(User $user): void
    {
        try {
            $digestService = app(WeeklyDigestService::class);
            if (!$digestService->shouldSendDigest($user)) {
                return;
            }

            $digest = $digestService->generateDigest($user);
            $digestService->sendViaTelegram($user, $digest);
            $this->info("[Brain CRON] User #{$user->id}: Weekly digest sent via Telegram.");
        } catch (\Throwable $e) {
            // An Error as well: one account's digest must not end the run for the accounts after it
            Log::warning('Brain CRON weekly digest failed', [
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Auto-create goals from situation analysis when the run's project (or general work) has no
     * active goal.
     * In semi-auto mode: sends proposals to Telegram for approval.
     * In autonomous mode: creates goals immediately.
     */
    private function autoCreateGoals(User $user, ?array $analysisReport, string $workMode = 'autonomous'): array
    {
        if (!$analysisReport || empty($analysisReport['priorities'])) {
            return [];
        }

        // Goals of another project do not count
        try {
            $activeGoals = AiGoal::forUser($user->id)->active()->inProject(CurrentProject::id())->count();
            if ($activeGoals > 0) {
                return []; // There are goals already, don't auto-create
            }
        } catch (\Exception $e) {
            return []; // Table may not exist
        }

        $goalPlanner = app(GoalPlanner::class);
        $createdGoals = [];

        // Create goals from top priorities (max 3)
        $topPriorities = collect($analysisReport['priorities'])
            ->where('priority', 'high')
            ->take(3);

        foreach ($topPriorities as $priority) {
            try {
                $title = $priority['title'] ?? 'Strategic Goal';
                $description = $priority['reasoning'] ?? $priority['action'] ?? null;
                $goalPriority = $priority['priority'] ?? 'medium';

                if ($workMode === ModeController::MODE_SEMI_AUTO) {
                    // Semi-auto: propose goal via Telegram for approval
                    $approval = $this->proposeGoalForApproval($user, $title, $description, $goalPriority);

                    if ($approval) {
                        $createdGoals[] = [
                            'id' => 'pending_' . $approval->id,
                            'title' => $title,
                            'status' => 'pending_approval',
                            'approval_id' => $approval->id,
                        ];
                        $this->line("[Brain CRON]   🎯 Goal proposed for approval: {$title}");
                    }
                } else {
                    // Autonomous: create immediately
                    $goal = $goalPlanner->createGoal(
                        $user,
                        $title,
                        $description,
                        $goalPriority,
                        null,
                        null,
                    );

                    // Decompose goal into executable sub-plans immediately
                    $subPlanCount = 0;
                    try {
                        $subPlans = $goalPlanner->decomposeGoal($goal, $user);
                        $subPlanCount = count($subPlans);
                        $this->line("[Brain CRON]   📋 Goal '{$goal->title}': decomposed into {$subPlanCount} sub-plans.");
                    } catch (\Exception $decomposeEx) {
                        Log::warning('Auto-goal decomposition failed', [
                            'goal_id' => $goal->id,
                            'error' => $decomposeEx->getMessage(),
                        ]);
                        $this->warn("[Brain CRON]   ⚠️  Goal '{$goal->title}': decomposition failed: {$decomposeEx->getMessage()}");
                    }

                    AiBrainActivityLog::logEvent($user->id, 'auto_goal_created', 'completed', null, [
                        'goal_id' => $goal->id,
                        'title' => $goal->title,
                        'source' => 'cron_analysis',
                        'sub_plans' => $subPlanCount,
                    ]);

                    $createdGoals[] = [
                        'id' => $goal->id,
                        'title' => $goal->title,
                        'status' => 'created',
                        'sub_plans' => $subPlanCount,
                    ];

                    $this->line("[Brain CRON]   🎯 Auto-created goal: {$goal->title}");
                }
            } catch (\Exception $e) {
                Log::warning('Auto-goal creation failed', [
                    'title' => $priority['title'] ?? '',
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $createdGoals;
    }

    /**
     * Propose a goal for Telegram approval in semi-auto mode.
     */
    private function proposeGoalForApproval(User $user, string $title, ?string $description, string $priority): ?AiPendingApproval
    {
        $settings = AiBrainSettings::getForUser($user->id);
        $project = CurrentProject::get();

        // Store the goal data in the approval record so we can create it when approved
        $approval = AiPendingApproval::create([
            'user_id' => $user->id,
            'channel' => 'telegram',
            'status' => 'pending',
            'summary' => json_encode([
                'type' => 'goal_proposal',
                'title' => $title,
                'description' => $description,
                'priority' => $priority,
                ...$project ? ['project' => ProjectContext::printedName($project)] : [],
            ]),
            'expires_at' => now()->addHours(48),
        ]);

        // Send to Telegram
        if ($settings->isTelegramConnected() && !empty($settings->telegram_chat_id)) {
            try {
                $telegram = app(TelegramBotService::class);

                $priorityIcon = match ($priority) {
                    'urgent' => '🔴',
                    'high' => '🟠',
                    'medium' => '🟡',
                    'low' => '🟢',
                    default => '⚪',
                };

                $message = "🎯 *" . __('brain.goal_proposal_title') . "*\n\n";
                $message .= "*{$title}*\n";
                if ($description) {
                    $message .= "{$description}\n";
                }
                if ($project) {
                    $message .= "\n" . TelegramBotService::escapeMarkdown(AgentOrchestrator::projectLine($project)) . "\n";
                }
                $message .= "\n{$priorityIcon} " . __('brain.monitor.priority') . ": {$priority}\n";
                $message .= "⏰ " . __('brain.approval_expiry');

                $keyboard = [
                    'inline_keyboard' => [
                        [
                            ['text' => '✅ ' . __('brain.approve'), 'callback_data' => "approve_goal:{$approval->id}"],
                            ['text' => '❌ ' . __('brain.reject'), 'callback_data' => "reject_goal:{$approval->id}"],
                        ],
                    ],
                ];

                $telegram->sendMessage($settings->telegram_chat_id, $message, $keyboard);
            } catch (\Exception $e) {
                Log::warning('Telegram goal proposal failed', [
                    'user_id' => $user->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $approval;
    }

    /**
     * Execute due campaign calendar entries.
     *
     * Finds calendar entries where planned_date <= today and status = 'draft',
     * converts them into tasks, and routes through the per-agent mode pipeline.
     *
     * @param  ?BrainProject  $run  the project of the run; null for the general one
     */
    private function executeDueCalendarEntries(
        AgentOrchestrator $orchestrator,
        User $user,
        AiBrainSettings $settings,
        ?BrainProject $run = null,
    ): array {
        $executed = [];

        // Check weekly send limits from strategy
        $strategy = $settings->getStrategyForAgent('campaign');
        $maxPerWeek = $strategy['max_sends_per_week'] ?? 5;

        // Count campaigns already executed this week. Each entry asks only the calendar of its
        // own project (or of none), so a full one does not stop the others
        $weekStart = now()->startOfWeek(\Carbon\Carbon::MONDAY);
        $remainingSlots = [];
        $skippedCount = 0;

        try {
            $due = AiCampaignCalendar::forUser($user->id)
                ->where('status', 'draft')
                ->where('planned_date', '<=', now()->endOfDay())
                ->inAnyProject(app(ProjectRuns::class)->looksAfter($user, $run));

            // One row per project (or none) that has something due
            $numbers = (clone $due)
                ->groupBy('brain_project_id')
                ->selectRaw('brain_project_id, count(*) as number')
                ->get();
            $open = [];

            foreach ($numbers as $row) {
                $left = max(0, $maxPerWeek - AiCampaignCalendar::forUser($user->id)
                    ->where('status', 'completed')
                    ->where('planned_date', '>=', $weekStart)
                    ->inProject($row->brain_project_id)
                    ->count());
                $remainingSlots[(int) $row->brain_project_id] = $left;

                if ($left === 0) {
                    $skippedCount += (int) $row->number;
                } else {
                    $open[] = $row->brain_project_id;
                }
            }

            // Left out before the limit: entries that have to wait must not take the places of others
            $dueEntries = $open === [] ? collect() : $due
                ->inAnyProject($open)
                ->orderBy('planned_date')
                ->limit(3) // Safety: max 3 per run
                ->get();
        } catch (\Exception $e) {
            return []; // Table may not exist
        }

        foreach ($dueEntries as $entry) {
            $group = (int) $entry->brain_project_id;

            if ($remainingSlots[$group] === 0) {
                $skippedCount++;
                continue;
            }

            $remainingSlots[$group]--;

            $executed[] = $this->inProjectOf(
                $entry->brain_project_id,
                fn () => $this->executeCalendarEntry($orchestrator, $user, $settings, $entry, $strategy),
            );
        }

        if ($skippedCount > 0) {
            $this->line("[Brain CRON]   ⚠ {$skippedCount} calendar entries skipped — weekly limit ({$maxPerWeek}) reached.");
        }

        return array_values(array_filter($executed));
    }

    /** @return ?array{calendar_id: int, project_id: ?int, topic: string, status: string} null when it was skipped */
    private function executeCalendarEntry(
        AgentOrchestrator $orchestrator,
        User $user,
        AiBrainSettings $settings,
        AiCampaignCalendar $entry,
        array $strategy,
    ): ?array {
        $executed = null;

        $this->line("[Brain CRON]   📅 Calendar entry due: {$entry->topic} ({$entry->campaign_type})");

        // Build task from calendar entry
        $task = [
            'id' => 'calendar_' . $entry->id,
            'category' => 'campaign_calendar',
            'icon' => '📅',
            'title' => $entry->topic,
            'description' => $entry->description ?? '',
            'priority' => 'high',
            'action' => "Execute planned campaign: {$entry->topic}. "
                . "Type: {$entry->campaign_type}. "
                . "Target audience: {$entry->target_audience}. "
                . "Description: {$entry->description}. "
                . "Tone: " . ($strategy['tone'] ?? 'professional') . ". "
                . "This is a pre-planned calendar campaign — execute it with full creative autonomy.",
            'agent' => 'campaign',
            'parameters' => [
                'campaign_type' => $entry->campaign_type,
                'target_audience' => $entry->target_audience,
                'calendar_entry_id' => $entry->id,
            ],
        ];

        $agentMode = $settings->getAgentMode('campaign');

        if ($agentMode === ModeController::MODE_AUTONOMOUS) {
            try {
                $entry->update(['status' => 'executing']);
                $result = $orchestrator->executeCronTask($task, $user);
                $status = ($result['type'] ?? '') === 'error' ? 'error' : 'success';

                $entry->update([
                    'status' => $status === 'success' ? 'completed' : 'failed',
                    'executed_at' => now(),
                    // Link the executed plan for revenue-per-campaign-type
                    // attribution (Brain 2.0 Phase 5 allocator)
                    'metadata' => array_merge($entry->metadata ?? [], [
                        'plan_id' => $result['plan_id'] ?? null,
                    ]),
                ]);

                $executed = [
                    'calendar_id' => $entry->id,
                    'project_id' => $entry->brain_project_id,
                    'topic' => $entry->topic,
                    // The entry counts as completed even then, but the report must not call it done
                    'status' => empty($result['failed']) ? $status : 'error',
                ];

                $this->line("[Brain CRON]   ✓ Calendar campaign {$status}: {$entry->topic}");
            } catch (\Exception $e) {
                $entry->update(['status' => 'failed']);
                $executed = [
                    'calendar_id' => $entry->id,
                    'project_id' => $entry->brain_project_id,
                    'topic' => $entry->topic,
                    'status' => 'error',
                ];
                Log::warning('Calendar execution failed', [
                    'calendar_id' => $entry->id,
                    'error' => $e->getMessage(),
                ]);
            }
        } elseif ($agentMode === ModeController::MODE_SEMI_AUTO) {
            $entry->update(['status' => 'pending_approval']);
            $executed = [
                'calendar_id' => $entry->id,
                'project_id' => $entry->brain_project_id,
                'topic' => $entry->topic,
                'status' => 'pending_approval',
            ];
            $this->line("[Brain CRON]   📩 Calendar campaign queued for approval: {$entry->topic}");
        } else {
            $entry->update(['status' => 'skipped']);
            $this->line("[Brain CRON]   ⏭ Calendar campaign skipped (manual mode): {$entry->topic}");
        }

        return $executed;
    }

    /**
     * Continue active goals by executing their next sub-plans.
     * Max 2 goals per run to avoid blocking the CRON run.
     *
     * @param  ?BrainProject  $run  the project of the run; null for the general one
     */
    private function continueActiveGoals(
        AgentOrchestrator $orchestrator,
        User $user,
        AiBrainSettings $settings,
        ?BrainProject $run = null,
    ): array {

        try {
            $activeGoals = AiGoal::forUser($user->id)
                ->active()
                ->inAnyProject(app(ProjectRuns::class)->looksAfter($user, $run))
                ->orderBy('priority', 'desc')
                ->take(2)
                ->get();
        } catch (\Exception $e) {
            return []; // ai_goals table may not exist
        }

        $continued = [];
        foreach ($activeGoals as $goal) {
            $continued[] = $this->inProjectOf(
                $goal->brain_project_id,
                fn () => $this->continueGoal($orchestrator, $user, $settings, $goal),
            );
        }

        return array_values(array_filter($continued));
    }

    /** @return ?array{title: string, project_id: ?int, status: string, progress: int} null when nothing was done for it */
    private function continueGoal(
        AgentOrchestrator $orchestrator,
        User $user,
        AiBrainSettings $settings,
        AiGoal $goal,
    ): ?array {
        $continued = null;
        $goalPlanner = app(GoalPlanner::class);

        // Refresh progress first
        $goal->updateProgress();
        $goal->refresh();

        // Skip if goal auto-completed during updateProgress
        if ($goal->status === 'completed') {
            $this->sendGoalCompletionReport($settings, $user, $goal);

            return [
                'title' => $goal->title,
                'project_id' => $goal->brain_project_id,
                'status' => 'completed',
                'progress' => 100,
            ];
        }

        // Ensure goal has decomposition — run if missing (fixes goals created without decomposition)
        if (empty($goal->context['decomposition'])) {
            try {
                $subPlans = $goalPlanner->decomposeGoal($goal, $user);
                if (empty($subPlans)) {
                    $this->warn("[Brain CRON]   ⚠️  Goal '{$goal->title}': decomposition returned no plans.");
                    return null;
                }
                $this->line("[Brain CRON]   📋 Goal '{$goal->title}': decomposed into " . count($subPlans) . " sub-plans.");
            } catch (\Exception $e) {
                $this->warn("[Brain CRON]   ⚠️  Goal '{$goal->title}': decomposition failed: {$e->getMessage()}");
                return null;
            }
        }

        // Get the next action for this goal
        $nextAction = $goalPlanner->getNextAction($goal);

        if (!$nextAction) {
            return null; // No pending sub-plans
        }

        $agentName = $nextAction['agent'] ?? null;
        if (!$agentName) {
            return null;
        }

        $this->line("[Brain CRON]   🎯 Goal '{$goal->title}': continuing with '{$nextAction['title']}'");

        try {
            $task = [
                'id' => 'goal_' . $goal->id . '_' . md5($nextAction['intent'] ?? ''),
                'category' => 'goal_continuation',
                'icon' => '🎯',
                'title' => $nextAction['title'] ?? $nextAction['intent'] ?? 'Goal sub-plan',
                'description' => $nextAction['description'] ?? '',
                'priority' => $goal->priority,
                'action' => $nextAction['intent'] ?? $nextAction['description'] ?? $nextAction['title'] ?? '',
                'agent' => $agentName,
                'parameters' => [
                    'goal_id' => $goal->id,
                    'goal_title' => $goal->title,
                    'goal_step' => $nextAction['order'] ?? null,
                ],
            ];

            if ($settings->work_mode === ModeController::MODE_AUTONOMOUS) {
                $result = $orchestrator->executeCronTask($task, $user);
                $status = ($result['type'] ?? '') === 'error' ? 'error' : 'in_progress';

                AiBrainActivityLog::logEvent($user->id, 'goal_sub_plan_executed', $status, $agentName, [
                    'goal_id' => $goal->id,
                    'task_title' => $task['title'],
                ]);
            } elseif ($settings->work_mode === ModeController::MODE_SEMI_AUTO) {
                // Route through semi-auto approval path
                $agents = $orchestrator->getAgents();
                $agent = $agents[$agentName] ?? null;

                if ($agent) {
                    $autoContext = $orchestrator->gatherAutoContext($user, $agentName);
                    $intent = [
                        'requires_agent' => true,
                        'agent' => $agentName,
                        'intent' => $task['action'],
                        'task_type' => $agentName,
                        'confidence' => 1.0,
                        'channel' => 'cron',
                        'has_user_details' => true,
                        'parameters' => array_merge(
                            $task['parameters'],
                            ['auto_context' => $autoContext, 'cron_task' => true],
                        ),
                    ];

                    // Planning a cron task is one task with its own token limit
                    $plan = TaskTokenBudget::run($user, fn () => $agent->plan(
                        $intent,
                        $user,
                        app(KnowledgeBaseService::class)->getContext($user, $agentName, query: $intent['intent'] ?? null),
                    ));

                    if ($plan) {
                        $plan->update([
                            'status' => 'pending_approval',
                            'ai_goal_id' => $goal->id,
                            'plan_data' => array_merge($plan->plan_data ?? [], ['goal_step' => (int) ($nextAction['order'] ?? 0)]),
                        ]);

                        $about = AgentOrchestrator::approvalLines($plan);
                        $approval = AiPendingApproval::create([
                            'ai_action_plan_id' => $plan->id,
                            'user_id' => $user->id,
                            'channel' => 'telegram',
                            'status' => 'pending',
                            'summary' => "🎯 Goal: {$goal->title}\n📋 {$plan->title}\n{$plan->description}" . ($about ? "\n\n{$about}" : ''),
                            'expires_at' => now()->addHours(24),
                        ]);

                        $this->sendTaskApprovalToTelegram($settings, $user, $plan, $approval, $task);
                        $status = 'pending_approval';
                    }
                }

                $status = $status ?? 'skipped';
            }

            // Refresh goal after executing
            $goal->updateProgress();
            $goal->refresh();

            $continued = [
                'title' => $goal->title,
                'project_id' => $goal->brain_project_id,
                'status' => $goal->status === 'completed' ? 'completed' : 'in_progress',
                'progress' => $goal->progress_percent,
            ];

            // If goal just completed after this sub-plan
            if ($goal->status === 'completed') {
                $this->sendGoalCompletionReport($settings, $user, $goal);
            }
        } catch (\Exception $e) {
            Log::warning('Goal continuation failed for goal', [
                'goal_id' => $goal->id,
                'error' => $e->getMessage(),
            ]);

            $goalPlanner->handlePlanFailure(
                $goal->plans()->latest()->first() ?? new AiActionPlan(),
                $e->getMessage(),
                $user
            );
        }

        return $continued;
    }

    /**
     * Send goal completion report via Telegram.
     */
    private function sendGoalCompletionReport(AiBrainSettings $settings, User $user, AiGoal $goal): void
    {
        if (!$settings->isTelegramConnected() || empty($settings->telegram_chat_id)) {
            return;
        }

        try {
            $telegram = app(TelegramBotService::class);

            $message = "🏆 *" . __('brain.goals.completed_report', [
                'title' => $goal->title,
                'count' => $goal->completed_plans,
            ]) . "*\n\n";

            // List all completed plans
            $plans = $goal->plans()->where('status', 'completed')->get();
            foreach ($plans as $plan) {
                $message .= "  ✅ {$plan->title}\n";
            }

            $message .= "\n📊 " . __('brain.goals.progress_bar', [
                'percent' => 100,
                'completed' => $goal->completed_plans,
                'total' => $goal->total_plans,
            ]);

            $telegram->sendMessage($settings->telegram_chat_id, $message);
        } catch (\Exception $e) {
            Log::warning('Goal completion Telegram report failed', [
                'user_id' => $user->id,
                'goal_id' => $goal->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Send a single task approval request to Telegram with inline buttons.
     */
    private function sendTaskApprovalToTelegram(
        AiBrainSettings $settings,
        User $user,
        AiActionPlan $plan,
        AiPendingApproval $approval,
        array $task,
    ): void {
        if (!$settings->isTelegramConnected() || empty($settings->telegram_chat_id)) {
            return;
        }

        try {
            $telegram = app(TelegramBotService::class);

            $message = "🤖 *" . __('brain.monitor.cron_approval_title') . "*\n\n";
            $message .= "📋 *{$plan->title}*\n";
            if ($plan->description) {
                $message .= "{$plan->description}\n";
            }
            if ($about = AgentOrchestrator::approvalLines($plan)) {
                $message .= "\n" . TelegramBotService::escapeMarkdown($about) . "\n";
            }
            $message .= "\n🎯 Agent: {$task['agent']}\n";
            $score = $task['score'] ?? null;
            $scoreLine = $score !== null ? " (score: {$score}/100)" : '';
            $message .= "📊 " . __('brain.monitor.priority') . ": {$task['priority']}{$scoreLine}\n";
            $message .= "\n⏰ " . __('brain.approval_expiry');

            $keyboard = [
                'inline_keyboard' => [
                    [
                        ['text' => '✅ ' . __('brain.approve'), 'callback_data' => "approve:{$approval->id}"],
                        ['text' => '❌ ' . __('brain.reject'), 'callback_data' => "reject:{$approval->id}"],
                    ],
                ],
            ];

            $telegram->sendMessage($settings->telegram_chat_id, $message, $keyboard);
        } catch (\Exception $e) {
            Log::warning('Telegram approval message failed', [
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * What a run did, without the heading and the end of the report.
     *
     * @param  ?\Illuminate\Support\Collection  $tasks  null when the run looked for none
     * @return ?string null when there is nothing to say; an account without projects gets its report anyway
     */
    private function reportPart(
        User $user,
        AiBrainSettings $settings,
        ?BrainProject $project,
        $tasks,
        array $taskResults,
        array $cronResults,
    ): ?string {
        // Without projects the report says what it always said, which leaves the calendar out
        $withProjects = app(ProjectDirectory::class)->hasAny($user->id);

        try {
            $lines = $this->reportLines($user, $settings, $project, $tasks, $taskResults, [
                ...$cronResults,
                'calendar_executed' => $withProjects ? $cronResults['calendar_executed'] ?? [] : [],
            ]);
        } catch (\Exception $e) {
            // The run itself has done its work, so it must not count as a failed one
            Log::warning('Brain CRON Telegram report failed', [
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);

            return null;
        }

        if ($lines === [] && ($tasks === null || $withProjects)) {
            return null;
        }

        if ($tasks !== null && $tasks->isEmpty()) {
            $lines[] = __('brain.monitor.cron_no_tasks');
        }

        return implode("\n", $lines);
    }

    /** @return list<string> empty when none of what $cronResults and $tasks hold is worth a line */
    private function reportLines(
        User $user,
        AiBrainSettings $settings,
        ?BrainProject $project,
        $tasks,
        array $taskResults,
        array $cronResults,
    ): array {
        $workMode = $settings->work_mode;
        $lines = [];

        // The general run also continues what belongs to projects without a run of their own
        $whose = function (array $row) use ($user, $project): string {
            $other = $project ? null : app(ProjectDirectory::class)->find($user->id, $row['project_id'] ?? null);

            return $other
                ? TelegramBotService::escapeMarkdown(__('brain.projects.lists.suffix', ['project' => ProjectContext::printedName($other)]))
                : '';
        };

        // Include AI situation analysis summary
        $analysisReport = $cronResults['analysis'] ?? null;
        if ($analysisReport && !empty($analysisReport['summary'])) {
            $lines[] = "📋 " . $analysisReport['summary'] . "\n";
        }

        // Report performance reviews
        $performanceReview = $cronResults['performance_review'] ?? null;
        if ($performanceReview && $performanceReview['reviewed'] > 0) {
            $lines[] = "📊 *" . __('brain.monitor.performance_reviewed', ['count' => $performanceReview['reviewed']]) . "*";
            foreach ($performanceReview['lessons'] ?? [] as $lesson) {
                $icon = ($lesson['above_average'] ?? false) ? '🟢' : '🟡';
                $lines[] = "  {$icon} {$lesson['title']}: OR {$lesson['open_rate']}%, CTR {$lesson['click_rate']}%";
            }
            $lines[] = "";
        }

        // Report auto-created goals
        $goalsCreated = $cronResults['goals_created'] ?? [];
        if (!empty($goalsCreated)) {
            $lines[] = "🎯 *" . __('brain.monitor.goals_auto_created', ['count' => count($goalsCreated)]) . "*";
            foreach ($goalsCreated as $goal) {
                $lines[] = "  • {$goal['title']}";
            }
            $lines[] = "";
        }

        // Report knowledge enrichment
        if ($cronResults['knowledge_saved'] ?? false) {
            $lines[] = "📚 " . __('brain.monitor.kb_enriched');
        }

        // Report goal continuations
        $goalsContinued = $cronResults['goals_continued'] ?? [];
        if (!empty($goalsContinued)) {
            $lines[] = "🎯 *" . __('brain.monitor.goals_continued', ['count' => count($goalsContinued)]) . "*";
            foreach ($goalsContinued as $gc) {
                $icon = ($gc['status'] === 'completed') ? '✅' : '▶️';
                $lines[] = "  {$icon} {$gc['title']}{$whose($gc)} ({$gc['progress']}%)";
            }
            $lines[] = "";
        }

        // Report the campaigns the calendar had for today
        if (!empty($cronResults['calendar_executed'])) {
            $lines[] = "📅 *" . __('brain.projects.report.calendar') . "*";
            foreach ($cronResults['calendar_executed'] as $entry) {
                [$icon, $outcome] = match ($entry['status']) {
                    'success' => ['✅', 'calendar_done'],
                    'pending_approval' => ['📩', 'calendar_for_approval'],
                    default => ['❌', 'calendar_failed'],
                };
                $lines[] = "  {$icon} " . TelegramBotService::escapeMarkdown($entry['topic']) . $whose($entry)
                    . ' — ' . __("brain.projects.report.{$outcome}");
            }
            $lines[] = "";
        }

        // Report tasks
        if ($tasks?->isNotEmpty()) {
            $lines[] = __('brain.monitor.cron_tasks_found', ['count' => $tasks->count()]) . "\n";

            if ($workMode === ModeController::MODE_SEMI_AUTO) {
                // Semi-auto: report pending approvals
                $pendingTasks = $cronResults['tasks_pending_approval'] ?? [];
                foreach ($tasks as $i => $task) {
                    $isPending = collect($pendingTasks)->contains('title', $task['title']);
                    $icon = $isPending ? '📩' : '⏭️';
                    $lines[] = "{$icon} {$task['title']}";
                }

                if (!empty($pendingTasks)) {
                    $lines[] = "\n📩 " . __('brain.monitor.cron_pending_approval', ['count' => count($pendingTasks)]);
                }
            } elseif ($workMode === ModeController::MODE_AUTONOMOUS) {
                // Autonomous: report executed tasks
                foreach ($tasks as $i => $task) {
                    $status = $taskResults[$i] ?? 'skipped';
                    $icon = $status === 'success' ? '✅' : ($status === 'error' ? '❌' : '⏭️');
                    $score = $task['score'] ?? null;
                    $scoreLabel = $score !== null ? " [{$score}]" : '';
                    $lines[] = "{$icon}{$scoreLabel} {$task['title']}";
                }

                $successCount = collect($taskResults)->filter(fn($r) => $r === 'success')->count();
                $lines[] = "\n📊 " . __('brain.monitor.cron_executed', [
                    'success' => $successCount,
                    'total' => $tasks->count(),
                ]);
            } else {
                // Manual mode: just list suggestions
                foreach ($tasks as $task) {
                    $lines[] = "💡 {$task['title']}";
                }
                $lines[] = "\n📝 " . __('brain.monitor.cron_manual_mode');
            }
        }

        return $lines;
    }

    /**
     * Send the report of a cycle to Telegram (if connected).
     *
     * @param  list<array{project: ?BrainProject, text: string}>  $parts
     */
    private function sendTelegramReport(AiBrainSettings $settings, User $user, array $parts): void
    {
        if ($parts === [] || !$settings->isTelegramConnected() || empty($settings->telegram_chat_id)) {
            return;
        }

        try {
            $telegram = app(TelegramBotService::class);
            $interval = (int) $settings->cron_interval_minutes;
            $nextRun = now()->addMinutes($interval)->format('H:i');

            // A single part needs no name
            $texts = count($parts) === 1 ? [$parts[0]['text']] : array_map(function (array $part) {
                $name = $part['project']
                    ? ProjectContext::printedName($part['project'])
                    : __('brain.projects.whole_account');

                // Not bold: Telegram reads no escapes inside bold, so a name with "_" or "*" would break
                return '📌 ' . TelegramBotService::escapeMarkdown($name) . "\n" . rtrim($part['text']) . "\n";
            }, $parts);

            $lines = ["🧠 *Brain CRON Report*\n", ...$texts];
            $lines[] = "⏰ " . __('brain.monitor.cron_next_run', ['time' => $nextRun]);

            $message = implode("\n", $lines);
            $telegram->sendMessage($settings->telegram_chat_id, $message);
        } catch (\Exception $e) {
            Log::warning('Brain CRON Telegram report failed', [
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}

<?php

namespace App\Services\Brain;

use App\Models\AiActionPlan;
use App\Models\AiActionPlanStep;
use App\Models\AiBrainActivityLog;
use App\Models\AiBrainSettings;
use App\Models\AiExecutionLog;
use App\Models\AiGoal;
use App\Models\ContactList;
use App\Models\Subscriber;
use App\Models\User;
use App\Services\AI\AiService;
use App\Services\Brain\PerformanceLearner;
use App\Services\Brain\PerformanceTracker;
use App\Services\Brain\Projects\CurrentProject;
use App\Services\Brain\Projects\ProjectContext;
use App\Services\Brain\Projects\ProjectDirectory;
use App\Services\Brain\Projects\ProjectLists;
use App\Services\Brain\Skills\MarketingSalesSkill;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;

/**
 * SituationAnalyzer — AI-powered strategic analysis of the user's current state.
 *
 * Called during the CRON cycle BEFORE rule-based task detection.
 * Reviews the full context (goals, CRM, campaigns, activity) and uses AI
 * to decide what the highest-impact actions are.
 */
class SituationAnalyzer
{
    public function __construct(
        protected AiService $aiService,
        protected GoalPlanner $goalPlanner,
        protected KnowledgeBaseService $knowledgeBase,
    ) {}

    /**
     * Perform a full situation analysis for the user.
     *
     * @return array{summary: string, priorities: array}|null
     */
    public function analyze(User $user): ?array
    {
        // The model assigned to this task in the Brain settings, else the Brain model
        [$integration, $brainModel] = \App\Models\AiBrainSettings::getForUser($user->id)->aiFor('analytics');
        if (!$integration) {
            return null;
        }

        $settings = AiBrainSettings::getForUser($user->id);

        try {
            $context = $this->gatherContext($user, $settings);
            $prompt = $this->buildAnalysisPrompt($context, $user, $settings);

            // Call AI with date context (tracked: budget + execution log)
            $response = BrainAi::generate(
                $user,
                'situation_analysis',
                AiService::prependDateContext($prompt, $user->timezone),
                $integration,
                [
                    'model' => $brainModel,
                    'max_tokens' => 8000,
                    'temperature' => 0.3,
                ]
            );

            $report = $this->withOwnLists($this->parseReport($response), $user);

            if ($report) {
                // Log the analysis
                AiBrainActivityLog::logEvent($user->id, 'situation_analysis', 'completed', null, [
                    'summary' => mb_substr($report['summary'] ?? '', 0, 500),
                    'priorities_count' => count($report['priorities'] ?? []),
                    'priorities' => array_map(fn($p) => [
                        'title' => $p['title'] ?? '',
                        'agent' => $p['agent'] ?? null,
                        'priority' => $p['priority'] ?? 'medium',
                    ], $report['priorities'] ?? []),
                ]);

                return $report;
            }
        } catch (\Exception $e) {
            Log::warning('SituationAnalyzer: analysis failed', [
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);

            AiBrainActivityLog::logEvent($user->id, 'situation_analysis', 'error', null, [
                'error' => $e->getMessage(),
            ]);
        }

        return null;
    }

    /**
     * Gather all relevant context data for the analysis.
     */
    protected function gatherContext(User $user, AiBrainSettings $settings): array
    {
        $now = now();
        $context = [];

        // 1. Goals summary
        $context['goals'] = $this->goalPlanner->getGoalsSummary($user);

        // 2. Recent execution activity (last 7 days)
        try {
            $recentLogs = AiExecutionLog::forUser($user->id)
                ->ofCurrentProject()
                ->where('created_at', '>=', $now->copy()->subDays(7))
                ->selectRaw('agent_type, status, COUNT(*) as count')
                ->groupBy('agent_type', 'status')
                ->get();

            $context['recent_activity'] = [
                'total_executions' => $recentLogs->sum('count'),
                'success_count' => $recentLogs->where('status', 'success')->sum('count'),
                'error_count' => $recentLogs->where('status', 'error')->sum('count'),
                'agents_used' => $recentLogs->pluck('agent_type')->unique()->values()->toArray(),
            ];
        } catch (\Exception $e) {
            $context['recent_activity'] = ['total_executions' => 0];
        }

        // 3. Pending and failed action plans
        try {
            $pendingPlans = AiActionPlan::forUser($user->id)
                ->ofCurrentProject()
                ->whereIn('status', ['pending_approval', 'draft'])
                ->count();
            $failedPlans = AiActionPlan::forUser($user->id)
                ->ofCurrentProject()
                ->where('status', 'failed')
                ->where('created_at', '>=', $now->copy()->subDays(7))
                ->count();
            $completedPlans = AiActionPlan::forUser($user->id)
                ->ofCurrentProject()
                ->where('status', 'completed')
                ->where('created_at', '>=', $now->copy()->subDays(7))
                ->count();

            $context['plans'] = [
                'pending' => $pendingPlans,
                'failed_recent' => $failedPlans,
                'completed_recent' => $completedPlans,
            ];
        } catch (\Exception $e) {
            $context['plans'] = ['pending' => 0, 'failed_recent' => 0, 'completed_recent' => 0];
        }

        // 4. CRM summary. The CRM belongs to no project, so in one the key says whose numbers these are
        $crm = 'crm' . ProjectContext::wholeAccount($user);
        try {
            $context[$crm] = [
                'total_contacts' => \App\Models\CrmContact::where('user_id', $user->id)->count(),
                'hot_leads' => \App\Models\CrmContact::where('user_id', $user->id)->where('score', '>=', AiBrainSettings::hotLeadScore($user->id))->count(),
                'open_deals' => \App\Models\CrmDeal::where('user_id', $user->id)->whereNull('closed_at')->count(),
            ];
        } catch (\Exception $e) {
            $context[$crm] = ['total_contacts' => 0, 'hot_leads' => 0, 'open_deals' => 0];
        }

        // 5. Subscriber/campaign metrics
        try {
            $projectLists = app(ProjectLists::class);
            $lists = $projectLists->ofProject(ContactList::where('user_id', $user->id))->withCount('subscribers')->get();
            // The sum counts a person once per list, also after they left it
            $totalSubscribers = $projectLists->pickingFor($user)
                ? $projectLists->onProjectLists(Subscriber::where('user_id', $user->id))->count()
                : $lists->sum('subscribers_count');
            $listCount = $lists->count();

            $recentCampaigns = AiActionPlan::forUser($user->id)
                ->ofCurrentProject()
                ->where('agent_type', 'campaign')
                ->where('created_at', '>=', $now->copy()->subDays(7))
                ->count();

            $context['marketing'] = [
                'total_subscribers' => $totalSubscribers,
                'list_count' => $listCount,
                'recent_campaigns' => $recentCampaigns,
            ];
        } catch (\Exception $e) {
            $context['marketing'] = ['total_subscribers' => 0, 'list_count' => 0, 'recent_campaigns' => 0];
        }

        // 6. Knowledge base size
        try {
            $context['knowledge_entries'] = \App\Models\KnowledgeEntry::where('user_id', $user->id)
                // What work in a project reads: its own entries and the shared ones
                ->when(app(ProjectLists::class)->pickingFor($user), fn ($query, $project) => $query->inAnyProject([$project->id, null]))
                ->count();
        } catch (\Exception $e) {
            $context['knowledge_entries'] = 0;
        }

        // 6.5 Revenue (Brain 2.0 Phase 2 — unified ledger). Gives the planner
        // actual money signals: what we earned and which campaigns earned it.
        try {
            $revenue30d = (int) \App\Models\RevenueEvent::visibleTo($user)->money()->ofCurrentProject()->recent(30)->sum('amount');
            $attributed30d = (int) \App\Models\RevenueEvent::visibleTo($user)->money()->ofCurrentProject()->recent(30)->attributed()->sum('amount');
            $topCampaigns = \App\Models\RevenueEvent::visibleTo($user)->money()->ofCurrentProject()
                ->recent(30)
                ->attributed()
                ->selectRaw('attributed_message_id, SUM(amount) as total')
                ->groupBy('attributed_message_id')
                ->orderByDesc('total')
                ->limit(3)
                ->get()
                ->map(fn ($row) => [
                    'message_id' => $row->attributed_message_id,
                    'subject' => \App\Models\Message::find($row->attributed_message_id)?->subject,
                    'revenue' => round($row->total / 100, 2),
                ])
                ->toArray();

            $context['revenue'] = [
                'last_30d_total' => round($revenue30d / 100, 2),
                'attributed_to_campaigns' => round($attributed30d / 100, 2),
                'top_earning_campaigns' => $topCampaigns,
            ];
        } catch (\Exception $e) {
            $context['revenue'] = ['last_30d_total' => 0];
        }

        // 7. Last situation analysis (to avoid repeating)
        try {
            $lastAnalysis = AiBrainActivityLog::where('user_id', $user->id)
                ->where('event_type', 'situation_analysis')
                ->where('status', 'completed')
                // The analysis of another project would tell this run what not to repeat
                ->when(app(ProjectDirectory::class)->hasAny($user->id), fn ($query) => $query->inProject(CurrentProject::id()))
                ->latest()
                ->first();

            if ($lastAnalysis) {
                $context['last_analysis'] = [
                    'summary' => $lastAnalysis->metadata['summary'] ?? null,
                    'priorities' => $lastAnalysis->metadata['priorities'] ?? [],
                    'at' => $lastAnalysis->created_at->toIso8601String(),
                ];
            }
        } catch (\Exception $e) {
            // ignore
        }

        // 8. Work mode
        $context['work_mode'] = $settings->work_mode;

        // 9. Campaign performance history (from PerformanceTracker)
        try {
            $performanceTracker = app(PerformanceTracker::class);
            $context['campaign_performance'] = $performanceTracker->getPerformanceContext($user);
        } catch (\Exception $e) {
            $context['campaign_performance'] = ['has_data' => false];
        }

        // 10. Upcoming campaign calendar
        try {
            $calendarService = app(CampaignCalendarService::class);
            $calendarContext = $calendarService->getUpcomingContext($user);
            if (!empty($calendarContext)) {
                $context['campaign_calendar'] = $calendarContext;
            }
        } catch (\Exception $e) {
            // Ignore — table may not exist
        }

        // 11. Performance learning signals
        try {
            $learner = app(PerformanceLearner::class);
            $signals = $learner->getTuningSignals($user);
            if (!empty($signals['has_data'])) {
                $context['performance_insights'] = $learner->formatAsPromptContext($signals);
            }
        } catch (\Exception $e) {
            // Ignore
        }

        // 12. User strategy constraints
        $campaignStrategy = $settings->getStrategyForAgent('campaign');
        if (!empty($campaignStrategy)) {
            $learnerForStrategy = app(PerformanceLearner::class);
            $context['strategy_constraints'] = $learnerForStrategy->formatStrategyAsPromptContext($campaignStrategy, 'campaign');
        }

        // 13. The lists the tasks may choose from, for an account with projects
        $projectLists = app(ProjectLists::class);
        if ($lists = $projectLists->toChooseFrom($user)) {
            $context['lists_to_choose_from'] = [
                'ids' => $lists->pluck('id')->all(),
                'lines' => $lists
                    ->map(fn (ContactList $list) => "  - {$list->name} (ID: {$list->id}, {$list->subscribers_count} subscribers)" . $projectLists->suffix($list))
                    ->push($projectLists->moreLine())
                    ->filter()
                    ->all(),
            ];
        }

        return $context;
    }

    /**
     * Analyze the situation AND create action plans from priorities.
     * This is the main entry point for interactive chat requests.
     *
     * @return array{summary: string, priorities: array, created_tasks: array}|null
     */
    public function analyzeAndCreateTasks(User $user): ?array
    {
        $report = $this->analyze($user);

        if (!$report || empty($report['priorities'])) {
            return $report;
        }

        $createdTasks = [];

        foreach ($report['priorities'] as $priority) {
            if (empty($priority['action']) || empty($priority['agent'])) {
                continue;
            }

            try {
                // Create an action plan for this priority
                $plan = AiActionPlan::create([
                    'user_id' => $user->id,
                    'agent_type' => $priority['agent'],
                    'title' => $priority['title'] ?? 'Situation Analysis Task',
                    'description' => $priority['reasoning'] ?? $priority['action'],
                    'intent' => $priority['action'],
                    'status' => 'draft',
                    'priority' => $priority['priority'] ?? 'medium',
                ]);

                // Create a single step for the plan
                AiActionPlanStep::create([
                    'ai_action_plan_id' => $plan->id,
                    'step_order' => 1,
                    'action_type' => 'execute_action',
                    'title' => $priority['title'] ?? 'Execute',
                    'description' => $priority['action'],
                    'config' => [
                        'source' => 'situation_analysis',
                        'estimated_impact' => $priority['estimated_impact'] ?? 'medium',
                    ],
                    'status' => 'pending',
                ]);

                $createdTasks[] = [
                    'plan_id' => $plan->id,
                    'title' => $plan->title,
                    'agent' => $plan->agent_type,
                    'priority' => $priority['priority'] ?? 'medium',
                    'action' => $priority['action'],
                    'status' => 'draft',
                ];
            } catch (\Exception $e) {
                Log::warning('SituationAnalyzer: failed to create task', [
                    'priority' => $priority['title'] ?? '',
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $report['created_tasks'] = $createdTasks;

        return $report;
    }

    /**
     * Build the AI prompt for situation analysis.
     */
    protected function buildAnalysisPrompt(array $context, User $user, AiBrainSettings $settings): string
    {
        $langCode = $settings->resolveLanguage($user);
        $langName = AiBrainSettings::getLanguageName($langCode);

        // The project and the lists come in text, not as one more number of the context
        $lists = $context['lists_to_choose_from'] ?? null;
        unset($context['lists_to_choose_from']);

        $projectSection = '';
        $listRule = '';
        $exampleIds = '1, 2';
        if ($lists !== null) {
            $project = CurrentProject::get();
            $heading = $project ? "THE PROJECT'S CONTACT LISTS" : 'CONTACT LISTS THIS WORK MAY USE';
            if ($project) {
                $projectSection = ProjectContext::block($project)
                    . "\n\nThis analysis is for that project only, not for the user's other businesses.\n";
            }
            $projectSection .= "{$heading}:\n" . (implode("\n", $lists['lines']) ?: '  none') . "\n\n";
            $listRule = "\n11. In target_list_ids use only ids from {$heading}; leave it empty when none of them fits";
            $exampleIds = implode(', ', array_slice($lists['ids'], 0, 2));
        }

        $contextJson = json_encode($context, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);

        // Include last analysis to help the AI avoid repeating itself
        $lastAnalysisNote = '';
        if (!empty($context['last_analysis']['summary'])) {
            $lastAnalysisNote = <<<NOTE

PREVIOUS ANALYSIS (avoid repeating the exact same recommendations if the situation hasn't changed):
Summary: {$context['last_analysis']['summary']}
NOTE;
        }

        // Include performance insights if available
        $performanceInsightsSection = '';
        if (!empty($context['performance_insights'])) {
            $performanceInsightsSection = "\n{$context['performance_insights']}";
        }

        // Include strategy constraints if set
        $strategySection = '';
        if (!empty($context['strategy_constraints'])) {
            $strategySection = "\n{$context['strategy_constraints']}";
        }

        return <<<PROMPT
You are an expert marketing strategist and CRM advisor for an email marketing & CRM platform.

Analyze the user's current situation and decide what the most impactful next actions should be.
Your goal is to act like a proactive business advisor who identifies opportunities and risks.
You should generate ACTIONABLE tasks that agents can execute autonomously WITHOUT asking the user for more details.

{$projectSection}CURRENT CONTEXT:
{$contextJson}
{$lastAnalysisNote}
{$performanceInsightsSection}
{$strategySection}

AVAILABLE AGENTS (you can assign tasks to any of these):
- campaign: email/SMS campaigns, drip series, automation
- list: subscriber lists, cleanup, import, hygiene
- message: content creation, email copy, A/B testing
- crm: contacts, deals, pipelines, tasks, follow-ups
- analytics: reports, trends, comparisons, performance reviews
- segmentation: tags, segments, scoring, audience targeting
- research: web research, competitor analysis, market trends

INSTRUCTIONS:
1. Summarize the current situation in 2-3 concise sentences (what's going well, what needs attention)
2. Identify 1-3 highest-impact priorities based on the data
3. For each priority, specify what agent should handle it and a DETAILED, SELF-CONTAINED action message
4. The action message MUST contain all info the agent needs — topic, audience, tone, goal — so it can execute WITHOUT asking the user
5. Consider: campaign gaps, CRM opportunities, data hygiene, engagement optimization
6. If there are active goals, prioritize actions that advance those goals
7. Don't suggest actions that were recently completed (check recent_activity)
8. If campaign_performance data is available, use lessons from past campaigns to inform new recommendations
   - If a campaign had low open rates → suggest better subject lines or different audience targeting
   - If a campaign performed well → suggest similar approaches or scaling up
   - Reference specific past campaign metrics when relevant
9. If PERFORMANCE INSIGHTS are provided, use them to optimize timing, audience, and content strategy
10. If USER STRATEGY CONSTRAINTS are provided, you MUST respect them:
    - Do NOT suggest campaigns on excluded days
    - Respect max_sends_per_week limits
    - Match the specified tone in action descriptions
    - Focus on the specified goal_focus area{$listRule}

Respond in VALID JSON ONLY:
{
  "summary": "2-3 sentence situational summary",
  "priorities": [
    {
      "title": "short title (max 10 words)",
      "agent": "campaign|list|message|crm|analytics|segmentation|research",
      "action": "detailed, self-contained action message with topic, audience, tone, and goal — the agent must be able to execute this without asking for clarification",
      "priority": "high|medium|low",
      "reasoning": "why this matters now (1 sentence)",
      "estimated_impact": "high|medium|low",
      "target_list_ids": [{$exampleIds}],
      "exclude_segments": ["churned", "bounced"]
    }
  ]
}

IMPORTANT: Respond in {$langName}. All text fields (summary, title, action, reasoning) must be in {$langName}.
PROMPT;
    }

    /**
     * Drops the list ids of the answer that are no lists of the user, and in general background work
     * those of projects that work by themselves. Only for an account with projects: without them the
     * model is shown no lists, and its answer is used as it always was.
     */
    protected function withOwnLists(?array $report, User $user): ?array
    {
        if (empty($report['priorities']) || !app(ProjectDirectory::class)->hasAny($user->id)) {
            return $report;
        }

        $asked = fn (array $priority) => collect(Arr::wrap($priority['target_list_ids'] ?? []))
            ->filter(fn ($id) => is_int($id) || (is_string($id) && ctype_digit($id)))
            ->map(fn ($id) => (int) $id);

        $own = ContactList::where('user_id', $user->id)
            ->whereIn('id', collect($report['priorities'])->flatMap($asked)->unique()->all())
            ->whereNotIn('id', app(ProjectLists::class)->skippedNow($user))
            ->pluck('id');

        foreach ($report['priorities'] as &$priority) {
            if (array_key_exists('target_list_ids', $priority)) {
                $priority['target_list_ids'] = $asked($priority)->intersect($own)->unique()->values()->all();
            }
        }

        return $report;
    }

    /**
     * Parse the AI response into a structured report.
     */
    protected function parseReport(string $response): ?array
    {
        // Strip markdown code blocks
        $response = preg_replace('/```(?:json)?\s*/', '', $response);
        $response = preg_replace('/```\s*$/', '', $response);
        $response = trim($response);

        $data = json_decode($response, true);

        if (!$data || !isset($data['summary'])) {
            return null;
        }

        // Validate priorities structure
        if (!empty($data['priorities'])) {
            $data['priorities'] = array_filter($data['priorities'], function ($p) {
                return !empty($p['action']) && !empty($p['agent']);
            });
            $data['priorities'] = array_values($data['priorities']);
        }

        return $data;
    }
}

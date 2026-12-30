<?php

namespace App\Services\Brain;

use App\Models\AiBrainSettings;
use App\Models\AiCampaignCalendar;
use App\Models\AiGoal;
use App\Models\AiPerformanceSnapshot;
use App\Models\User;
use App\Services\AI\AiService;
use App\Services\Brain\PerformanceLearner;
use App\Services\Brain\Projects\CurrentProject;
use App\Services\Brain\Projects\ProjectLists;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * CampaignCalendarService — Proactive campaign planning.
 *
 * Generates a weekly campaign calendar based on goals, audience,
 * and past performance patterns. Called from CRON to keep the calendar fresh.
 */
class CampaignCalendarService
{
    public function __construct(
        protected AiService $aiService,
    ) {}

    /**
     * Generate a weekly campaign plan for the upcoming week.
     * Only generates if no plan exists for the current/next week yet.
     *
     * @return array{generated: bool, entries: int}
     */
    public function generateWeeklyPlan(User $user): array
    {
        $weekStart = now()->startOfWeek(Carbon::MONDAY)->addWeek();

        // Check if we already have a plan for this week
        // Each project plans its own week, and general work the week of the entries of no project
        $existingCount = AiCampaignCalendar::forUser($user->id)
            ->forWeek($weekStart)
            ->inProject(CurrentProject::id())
            ->count();

        if ($existingCount > 0) {
            return ['generated' => false, 'entries' => 0];
        }

        // The model assigned to this task in the Brain settings, else the Brain model
        [$integration, $brainModel] = \App\Models\AiBrainSettings::getForUser($user->id)->aiFor('campaign');
        if (!$integration) {
            return ['generated' => false, 'entries' => 0];
        }

        // Gather context for planning
        $context = $this->gatherPlanningContext($user);

        $langInstruction = $this->getLanguageInstruction($user);

        // Gather strategy constraints for campaign agent
        $settings = AiBrainSettings::getForUser($user->id);
        $strategy = $settings->getStrategyForAgent('campaign');

        $strategySection = '';
        if (!empty($strategy)) {
            $maxSends = $strategy['max_sends_per_week'] ?? 5;
            $tone = $strategy['tone'] ?? 'professional';
            $excludedDays = $strategy['excluded_days'] ?? [];
            $preferredHours = $strategy['preferred_send_hours'] ?? ['start' => 9, 'end' => 17];
            $goalFocus = $strategy['goal_focus'] ?? 'engagement';
            $preferredTopics = $strategy['preferred_topics'] ?? [];

            $strategySection = "\nSTRATEGY CONSTRAINTS:\n";
            $strategySection .= "- Maximum campaigns per week: {$maxSends}\n";
            $strategySection .= "- Tone: {$tone}\n";
            if (!empty($excludedDays)) {
                $strategySection .= "- Do NOT schedule on days: " . implode(', ', $excludedDays) . " (1=Monday, 7=Sunday)\n";
            }
            $strategySection .= "- Preferred send hours: {$preferredHours['start']}:00 - {$preferredHours['end']}:00\n";
            $strategySection .= "- Goal focus: {$goalFocus}\n";
            if (!empty($preferredTopics)) {
                $strategySection .= "- Preferred topics: " . implode(', ', $preferredTopics) . "\n";
            }
        }

        // Gather performance insights
        $performanceSection = '';
        try {
            $learner = app(PerformanceLearner::class);
            $signals = $learner->getTuningSignals($user);
            if (!empty($signals['has_data'])) {
                $performanceSection = "\n" . $learner->formatAsPromptContext($signals);
            }
        } catch (\Exception $e) {
            // Ignore
        }

        // Attention-budget allocation (Brain 2.0 Phase 5): the weekly send
        // budget is distributed across campaign types by measured RPM
        $allocationSection = '';
        try {
            $allocator = app(AllocationService::class);
            $allocationSection = "\n" . $allocator->formatAsPromptContext($allocator->computeAllocation($user));
        } catch (\Exception $e) {
            // Ignore — allocation is an optimization, not a requirement
        }

        $prompt = <<<PROMPT
You are a marketing strategist planning the upcoming week's email campaigns.

CURRENT CONTEXT:
- Total subscribers: {$context['total_subscribers']}
- Active goals: {$context['goals']}
- Recent performance: {$context['performance']}
- Today: {$context['today']}
- Planning for week: {$weekStart->format('Y-m-d')} to {$weekStart->copy()->addDays(6)->format('Y-m-d')}
{$strategySection}
{$performanceSection}
{$allocationSection}

{$langInstruction}

Plan 2-4 campaigns for the upcoming week. For each campaign include:
- planned_day: 1-7 (Monday=1, Sunday=7)
- campaign_type: newsletter, promotion, nurturing, win_back, or announcement
- topic: short topic description
- description: 1-2 sentence description of what this campaign should cover
- target_audience: who should receive it

IMPORTANT:
- Respect all STRATEGY CONSTRAINTS above (max sends, excluded days, tone, goal focus)
- If PERFORMANCE INSIGHTS are available, schedule campaigns on the best-performing days
- Use performance-proven patterns and topics when possible

Respond in JSON array format:
[
  {
    "planned_day": 2,
    "campaign_type": "newsletter",
    "topic": "Weekly industry insights",
    "description": "Share latest trends and company updates",
    "target_audience": "All active subscribers"
  }
]

Be specific and strategic. Align campaigns with active goals when possible.
PROMPT;

        try {
            $response = BrainAi::generate(
                $user,
                'weekly_calendar_planning',
                AiService::prependDateContext($prompt, $user->timezone),
                $integration,
                ['model' => $brainModel, 'max_tokens' => 2000, 'temperature' => 0.5]
            );

            $plans = $this->parseJson($response);

            if (empty($plans)) {
                return ['generated' => false, 'entries' => 0];
            }

            // Get active goal for linking
            $activeGoalId = null;
            try {
                $activeGoalId = AiGoal::forUser($user->id)->ofCurrentProject()->active()->latest()->value('id');
            } catch (\Exception $e) {
                // ai_goals table may not exist
            }

            $created = 0;
            foreach ($plans as $plan) {
                $day = (int) ($plan['planned_day'] ?? 2);
                $plannedDate = $weekStart->copy()->addDays(max(0, min(6, $day - 1)));

                AiCampaignCalendar::create([
                    'user_id' => $user->id,
                    'week_start' => $weekStart,
                    'planned_date' => $plannedDate,
                    'campaign_type' => $plan['campaign_type'] ?? 'newsletter',
                    'target_audience' => $plan['target_audience'] ?? null,
                    'topic' => mb_substr($plan['topic'] ?? 'Campaign', 0, 255),
                    'description' => $plan['description'] ?? null,
                    'status' => 'draft',
                    'ai_goal_id' => $activeGoalId,
                ]);
                $created++;
            }

            return ['generated' => true, 'entries' => $created];
        } catch (\Exception $e) {
            Log::warning('CampaignCalendar: plan generation failed', [
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);
            return ['generated' => false, 'entries' => 0];
        }
    }

    /**
     * Get upcoming planned campaigns for context injection into SituationAnalyzer.
     */
    public function getUpcomingContext(User $user): string
    {
        try {
            $upcoming = AiCampaignCalendar::forUser($user->id)
                ->ofCurrentProject()
                ->upcoming()
                ->orderBy('planned_date')
                ->limit(7)
                ->get();

            if ($upcoming->isEmpty()) {
                return '';
            }

            $lines = ["--- CAMPAIGN CALENDAR ---"];
            foreach ($upcoming as $entry) {
                $dayName = $entry->planned_date->format('l');
                $date = $entry->planned_date->format('m/d');
                $status = strtoupper($entry->status);
                $lines[] = "[{$status}] {$dayName} {$date}: {$entry->topic} ({$entry->campaign_type}) → {$entry->target_audience}";
            }

            return implode("\n", $lines) . "\n";
        } catch (\Exception $e) {
            return '';
        }
    }

    /**
     * Get upcoming campaigns as structured array (for API/Telegram). With a project, only its
     * entries.
     */
    public function getUpcomingCampaigns(User $user, int $limit = 7, ?int $projectId = null): Collection
    {
        try {
            return AiCampaignCalendar::forUser($user->id)
                ->upcoming()
                ->when($projectId, fn ($query) => $query->inProject($projectId))
                ->orderBy('planned_date')
                ->limit($limit)
                ->get();
        } catch (\Exception $e) {
            return collect();
        }
    }

    /**
     * Gather context data for AI planning.
     */
    protected function gatherPlanningContext(User $user): array
    {
        // Total subscribers
        $totalSubscribers = 0;
        try {
            $totalSubscribers = app(ProjectLists::class)->onProjectLists(\App\Models\Subscriber::where('user_id', $user->id))->count();
        } catch (\Exception $e) {
            // Ignore
        }

        // Active goals
        $goals = 'None set';
        try {
            $activeGoals = AiGoal::forUser($user->id)->ofCurrentProject()->active()->get(['title', 'priority']);
            if ($activeGoals->isNotEmpty()) {
                $goals = $activeGoals->map(fn($g) => "{$g->title} ({$g->priority})")->join(', ');
            }
        } catch (\Exception $e) {
            // ai_goals table may not exist
        }

        // Recent performance
        $performance = 'No data';
        $snapshots = AiPerformanceSnapshot::forUser($user->id)
            ->ofCurrentProject()
            ->orderByDesc('captured_at')
            ->limit(3)
            ->get();
        if ($snapshots->isNotEmpty()) {
            $performance = $snapshots->map(fn($s) =>
                "{$s->campaign_title}: OR {$s->open_rate}%, CTR {$s->click_rate}%"
            )->join('; ');
        }

        return [
            'total_subscribers' => $totalSubscribers,
            'goals' => $goals,
            'performance' => $performance,
            'today' => now()->format('Y-m-d (l)'),
        ];
    }

    /**
     * Get language instruction for AI prompts.
     */
    protected function getLanguageInstruction(User $user): string
    {
        $settings = \App\Models\AiBrainSettings::getForUser($user->id);
        $langCode = $settings->resolveLanguage($user);
        $langName = \App\Models\AiBrainSettings::getLanguageName($langCode);
        return "IMPORTANT: Respond in {$langName}.";
    }

    /**
     * Parse JSON from AI response.
     */
    protected function parseJson(string $response): ?array
    {
        $response = preg_replace('/```(?:json)?\s*/', '', $response);
        $response = preg_replace('/```\s*$/', '', $response);
        $response = trim($response);

        $data = json_decode($response, true);
        return is_array($data) ? $data : null;
    }
}

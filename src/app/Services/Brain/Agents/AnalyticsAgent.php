<?php

namespace App\Services\Brain\Agents;

use App\Models\AiActionPlan;
use App\Models\AiActionPlanStep;
use App\Models\AiExecutionLog;
use App\Models\ContactList;
use App\Models\EmailClick;
use App\Models\EmailOpen;
use App\Models\Message;
use App\Models\MessageQueueEntry;
use App\Models\Subscriber;
use App\Models\User;
use App\Services\Brain\Projects\ProjectLists;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

class AnalyticsAgent extends BaseAgent
{
    public function getName(): string { return 'analytics'; }
    public function getLabel(): string { return __('brain.analytics.label'); }

    public function getCapabilities(): array
    {
        return [
            'campaign_analytics', 'subscriber_analytics', 'monthly_report',
            'compare_campaigns', 'engagement_analysis', 'ai_usage_stats',
        ];
    }

    public function plan(array $intent, User $user, string $knowledgeContext = ''): ?AiActionPlan
    {
        $intentDesc = $intent['intent'];
        $paramsJson = json_encode($intent['parameters'] ?? []);

        $langInstruction = $this->getLanguageInstruction($user);

        $actionsBlock = \App\Services\Brain\Tools\ToolRegistry::promptSection('analytics');

        $prompt = <<<PROMPT
You are a marketing analytics expert. The user wants:
Intent: {$intentDesc}
Parameters: {$paramsJson}
{$knowledgeContext}

{$langInstruction}

Create an analysis plan in JSON:
{"title":"","description":"","steps":[{"action_type":"","title":"","description":"","config":{}}]}

{$actionsBlock}

Analytics agent is read-only — never modifies data.
PROMPT;

        try {
            $response = $this->callAi($prompt, ['max_tokens' => 3000, 'temperature' => 0.3], $user, 'analytics');
            $data = $this->parseJson($response);
            if (!$data || empty($data['steps'])) return null;

            return $this->createPlan($user, $intent['intent'] ?? 'analytics',
                $data['title'] ?? __('brain.analytics.plan_title'), $data['description'] ?? null, $data['steps']);
        } catch (\Exception $e) {
            Log::error('AnalyticsAgent plan failed', ['error' => $e->getMessage()]);
            return null;
        }
    }

    public function execute(AiActionPlan $plan, User $user): array
    {
        $steps = $plan->steps()->orderBy('step_order')->get();
        $messages = [];

        foreach ($steps as $step) {
            try {
                $result = $this->executeStep($step, $user);
                if (!empty($result['message'])) $messages[] = $result['message'];
            } catch (\Exception $e) {
                $messages[] = "⚠️ {$step->title}: {$e->getMessage()}";
            }
        }

        return [
            'type' => 'execution_result',
            'message' => implode("\n\n---\n\n", $messages) ?: __('brain.analytics.analysis_done'),
        ];
    }

    protected function executeStepAction(AiActionPlanStep $step, User $user): array
    {
        return match ($step->action_type) {
            'fetch_campaign_stats' => $this->fetchCampaignStats($step, $user),
            'fetch_subscriber_stats' => $this->fetchSubscriberStats($step, $user),
            'generate_report' => $this->generateReport($step, $user),
            'compare_performance' => $this->comparePerformance($step, $user),
            'analyze_trends' => $this->analyzeTrends($step, $user),
            'ai_usage_report' => $this->aiUsageReport($step, $user),
            default => $this->failUnknownAction($step),
        };
    }

    public function advise(array $intent, User $user, string $knowledgeContext = ''): array
    {
        $stats = $this->gatherQuickStats($user);
        $langInstruction = $this->getLanguageInstruction($user);
        $prompt = "You are an analytics expert. Statistics:\n{$stats}\nQuestion: {$intent['intent']}\n{$knowledgeContext}\n\n{$langInstruction}\n\nProvide analysis with numbers and recommendations. Use emoji.";
        $response = $this->callAi($prompt, ['max_tokens' => 4000, 'temperature' => 0.5], $user, 'analytics');
        return ['type' => 'advice', 'message' => $response];
    }

    // === Step Executors ===

    protected function fetchCampaignStats(AiActionPlanStep $step, User $user): array
    {
        $days = $step->config['days'] ?? 30;
        $since = Carbon::now()->subDays($days);

        $totalSent = app(ProjectLists::class)->toProjectLists(Message::where('user_id', $user->id))->where('status', 'sent')
            ->where('updated_at', '>=', $since)->count();
        $uniqueOpens = EmailOpen::whereHas('message', fn($q) => app(ProjectLists::class)->toProjectLists($q->where('user_id', $user->id)))
            ->where('created_at', '>=', $since)->distinct('subscriber_id')->count('subscriber_id');
        $uniqueClicks = EmailClick::whereHas('message', fn($q) => app(ProjectLists::class)->toProjectLists($q->where('user_id', $user->id)))
            ->where('created_at', '>=', $since)->distinct('subscriber_id')->count('subscriber_id');

        // Rates against actually delivered emails in the period — not the
        // whole active-subscriber base (which understates real engagement)
        $delivered = MessageQueueEntry::whereHas('message', fn($q) => app(ProjectLists::class)->toProjectLists($q->where('user_id', $user->id)))
            ->where('status', MessageQueueEntry::STATUS_SENT)
            ->withoutOneOffSms()
            ->where('sent_at', '>=', $since)
            ->count();
        $openRate = $delivered > 0 ? round(($uniqueOpens / $delivered) * 100, 2) : 0;
        $clickRate = $delivered > 0 ? round(($uniqueClicks / $delivered) * 100, 2) : 0;

        $msg = __('brain.analytics.campaign_header', ['days' => $days]) . "\n" . __('brain.analytics.campaign_sent', ['count' => $totalSent]) . "\n" . __('brain.analytics.campaign_opens', ['count' => $uniqueOpens]) . "\n" . __('brain.analytics.campaign_clicks', ['count' => $uniqueClicks]) . "\n" . __('brain.analytics.campaign_rates', ['open_rate' => $openRate, 'click_rate' => $clickRate]);

        return ['status' => 'completed', 'data' => compact('totalSent', 'delivered', 'uniqueOpens', 'uniqueClicks', 'openRate', 'clickRate'), 'message' => $msg];
    }

    protected function fetchSubscriberStats(AiActionPlanStep $step, User $user): array
    {
        $days = $step->config['days'] ?? 30;
        $since = Carbon::now()->subDays($days);

        $total = app(ProjectLists::class)->onProjectLists(Subscriber::where('user_id', $user->id))->count();
        $active = app(ProjectLists::class)->onProjectLists(Subscriber::where('user_id', $user->id))->active()->count();
        $newSubs = app(ProjectLists::class)->onProjectLists(Subscriber::where('user_id', $user->id))->where('created_at', '>=', $since)->count();
        $unsubs = app(ProjectLists::class)->everOnProjectLists(Subscriber::where('user_id', $user->id))->where('status', 'unsubscribed')
            ->where('updated_at', '>=', $since)->count();
        $bounced = app(ProjectLists::class)->everOnProjectLists(Subscriber::where('user_id', $user->id))->where('status', 'bounced')->count();
        $growth = $active > 0 ? round((($newSubs - $unsubs) / $active) * 100, 2) : 0;

        $msg = __('brain.analytics.subscriber_header', ['days' => $days]) . "\n" . __('brain.analytics.subscriber_total', ['total' => $total, 'active' => $active]) . "\n" . __('brain.analytics.subscriber_new', ['new' => $newSubs, 'unsubs' => $unsubs]) . "\n" . __('brain.analytics.subscriber_bounced', ['bounced' => $bounced, 'growth' => $growth]);

        return ['status' => 'completed', 'data' => compact('total', 'active', 'newSubs', 'unsubs', 'bounced', 'growth'), 'message' => $msg];
    }

    protected function generateReport(AiActionPlanStep $step, User $user): array
    {
        $plan = $step->plan;
        $completed = $plan->steps()->where('status', 'completed')->where('id', '!=', $step->id)->get();

        $ctx = $completed->map(fn($s) => "**{$s->title}**:\n" . json_encode($s->result['data'] ?? $s->result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE))->join("\n\n");
        if (empty($ctx)) $ctx = $this->gatherQuickStats($user);

        $langInstruction = $this->getLanguageInstruction(User::find($step->plan->user_id));

        $prompt = "Generate a professional report based on:\n{$ctx}\n\n{$langInstruction}\n\nFormat: 1) Summary 2) Analysis 3) Trends 4) Recommendations. Use emoji.";
        $response = $this->callAi($prompt, ['max_tokens' => 6000, 'temperature' => 0.4], $user, 'analytics');

        return ['status' => 'completed', 'message' => $response];
    }

    protected function comparePerformance(AiActionPlanStep $step, User $user): array
    {
        // The campaigns of the report's period: the last five sent ones used to be compared
        // whatever their date, and a report "for the last 30 days" named an August campaign the
        // best of the period
        $days = (int) ($step->config['days'] ?? 30);
        $since = Carbon::now()->subDays($days);
        $sent = fn () => app(ProjectLists::class)->toProjectLists(Message::where('user_id', $user->id))->where('status', 'sent');

        $messages = $sent()
            ->where(fn ($q) => $q->where('scheduled_at', '>=', $since)
                ->orWhere(fn ($q) => $q->whereNull('scheduled_at')->where('updated_at', '>=', $since)))
            ->orderByDesc('updated_at')->limit(10)->get();
        $header = __('brain.analytics.compare_header_period', ['days' => $days]);

        if ($messages->isEmpty()) {
            $messages = $sent()->orderByDesc('updated_at')->limit(5)->get();
            $header = __('brain.analytics.compare_outside_period', ['days' => $days]);
        }

        if ($messages->isEmpty()) return ['status' => 'completed', 'message' => __('brain.analytics.no_campaigns')];

        $cmp = $header . "\n\n";
        foreach ($messages as $msg) {
            $delivered = $msg->queueEntries()->where('status', MessageQueueEntry::STATUS_SENT)->count();
            $opens = EmailOpen::where('message_id', $msg->id)->distinct('subscriber_id')->count('subscriber_id');
            $clicks = EmailClick::where('message_id', $msg->id)->distinct('subscriber_id')->count('subscriber_id');
            $or = $delivered > 0 ? round(($opens / $delivered) * 100, 1) : 0;
            $ctor = $opens > 0 ? round(($clicks / $opens) * 100, 1) : 0;
            $cmp .= "📧 **{$msg->subject}** ({$msg->updated_at->format('d.m')}): 📤{$delivered} 👁️{$opens} (OR:{$or}%) 🖱️{$clicks} CTOR:{$ctor}%\n";
        }

        return ['status' => 'completed', 'message' => $cmp];
    }

    protected function analyzeTrends(AiActionPlanStep $step, User $user): array
    {
        $days = $step->config['days'] ?? 14;
        $half = intdiv($days, 2);

        // Unique openers, like the campaign statistics step (all open events gave "32 opens"
        // next to "7 opens" in the same report)
        $recentOpens = EmailOpen::whereHas('message', fn($q) => app(ProjectLists::class)->toProjectLists($q->where('user_id', $user->id)))
            ->where('created_at', '>=', Carbon::now()->subDays($half))
            ->distinct('subscriber_id')->count('subscriber_id');
        $prevOpens = EmailOpen::whereHas('message', fn($q) => app(ProjectLists::class)->toProjectLists($q->where('user_id', $user->id)))
            ->whereBetween('created_at', [Carbon::now()->subDays($days), Carbon::now()->subDays($half)])
            ->distinct('subscriber_id')->count('subscriber_id');

        $recentSubs = app(ProjectLists::class)->onProjectLists(Subscriber::where('user_id', $user->id))
            ->where('created_at', '>=', Carbon::now()->subDays($half))->count();
        $prevSubs = app(ProjectLists::class)->onProjectLists(Subscriber::where('user_id', $user->id))
            ->whereBetween('created_at', [Carbon::now()->subDays($days), Carbon::now()->subDays($half)])->count();

        $opensTrend = $prevOpens > 0 ? round((($recentOpens - $prevOpens) / $prevOpens) * 100, 1) : 0;
        $subsTrend = $prevSubs > 0 ? round((($recentSubs - $prevSubs) / $prevSubs) * 100, 1) : 0;
        $icon = fn($v) => $v > 0 ? '📈' : ($v < 0 ? '📉' : '➡️');

        $msg = __('brain.analytics.trends_header', ['days' => $days]) . "\n{$icon($opensTrend)} " . __('brain.analytics.trends_opens', ['recent' => $recentOpens, 'previous' => $prevOpens, 'pct' => $opensTrend]) . "\n{$icon($subsTrend)} " . __('brain.analytics.trends_subs', ['recent' => $recentSubs, 'previous' => $prevSubs, 'pct' => $subsTrend]);

        return ['status' => 'completed', 'message' => $msg];
    }

    protected function aiUsageReport(AiActionPlanStep $step, User $user): array
    {
        $days = $step->config['days'] ?? 30;
        $since = Carbon::now()->subDays($days);

        $logs = AiExecutionLog::where('user_id', $user->id)->ofCurrentProject()->where('created_at', '>=', $since);
        $total = $logs->count();
        $tokensIn = $logs->sum('tokens_input');
        $tokensOut = $logs->sum('tokens_output');
        $success = (clone $logs)->where('status', 'success')->count();
        $errors = (clone $logs)->where('status', 'error')->count();
        $avgMs = round((clone $logs)->avg('duration_ms') ?? 0);

        $byAgent = AiExecutionLog::where('user_id', $user->id)->ofCurrentProject()->where('created_at', '>=', $since)
            ->selectRaw('agent_type, COUNT(*) as cnt, SUM(tokens_input+tokens_output) as tkns')
            ->groupBy('agent_type')->get();

        $msg = __('brain.analytics.ai_usage_header', ['days' => $days]) . "\n" . __('brain.analytics.ai_usage_exec', ['total' => $total, 'success' => $success, 'errors' => $errors]) . "\n" . __('brain.analytics.ai_usage_tokens', ['tokens' => number_format($tokensIn + $tokensOut), 'avg_ms' => $avgMs]);
        foreach ($byAgent as $row) {
            $msg .= "\n  • {$row->agent_type}: {$row->cnt}x, " . number_format($row->tkns) . " tkn";
        }

        return ['status' => 'completed', 'message' => $msg];
    }

    protected function gatherQuickStats(User $user): string
    {
        $subs = app(ProjectLists::class)->onProjectLists(Subscriber::where('user_id', $user->id))->count();
        $active = app(ProjectLists::class)->onProjectLists(Subscriber::where('user_id', $user->id))->active()->count();
        $lists = app(ProjectLists::class)->ofProject(ContactList::where('user_id', $user->id))->count();
        $sent = app(ProjectLists::class)->toProjectLists(Message::where('user_id', $user->id))->where('status', 'sent')->count();
        return __('brain.analytics.quick_stats', ['subs' => $subs, 'active' => $active, 'lists' => $lists, 'sent' => $sent]);
    }
}

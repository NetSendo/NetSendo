<?php

namespace App\Services\Brain\Agents;

use App\Licensing\Feature;
use App\Models\AbTest;
use App\Models\AbTestVariant;
use App\Models\AiActionPlan;
use App\Models\AiActionPlanStep;
use App\Models\ContactList;
use App\Models\CrmContact;
use App\Models\Mailbox;
use App\Models\Message;
use App\Models\User;
use App\Services\AbTestService;
use App\Services\AI\AiService;
use App\Services\LicenseService;
use App\Services\Brain\KnowledgeBaseService;
use App\Services\Brain\Projects\ProjectLists;
use App\Services\Brain\Projects\ProjectSender;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;

class CampaignAgent extends BaseAgent
{
    public function __construct(
        protected AiService $aiService,
        protected KnowledgeBaseService $knowledgeBase,
        protected AbTestService $abTestService,
    ) {
        parent::__construct($aiService, $knowledgeBase);
    }

    public function getName(): string
    {
        return 'campaign';
    }

    public function getLabel(): string
    {
        return __('brain.campaign.label');
    }

    public function getCapabilities(): array
    {
        return [
            'create_campaign',
            'plan_drip_sequence',
            'analyze_campaign_results',
            'optimize_send_time',
            'suggest_audience',
            'schedule_campaign',
            'create_ab_test',
            'start_ab_test',
            'apply_ab_winner',
            'check_ab_results',
            'list_ab_tests',
        ];
    }

    /**
     * Check if we need more information before creating a campaign plan.
     */
    public function needsMoreInfo(array $intent, User $user, string $knowledgeContext = ''): bool
    {
        $params = $intent['parameters'] ?? [];

        // Cron tasks have auto-filled context — never block autonomous execution
        if (($intent['channel'] ?? '') === 'cron' || !empty($params['cron_task'])) {
            return false;
        }

        // If user already provided details via the info-gathering step, no more info needed
        if (!empty($params['user_details'])) {
            return false;
        }

        // If conversation already has rich campaign context (detected by orchestrator),
        // don't re-ask questions — the campaign was already designed in this conversation
        if (!empty($params['conversation_has_campaign_context'])) {
            return false;
        }

        // Need something to write about. The classifier names it in different ways ("subject",
        // "content", "theme"...): only "topic", "goal" and "product" counted, so a request that
        // gave the list, the subject and the timing was still answered with the full questionnaire
        foreach (['topic', 'goal', 'product', 'subject', 'content', 'content_type', 'message', 'theme', 'purpose', 'offer', 'campaign_name', 'title'] as $key) {
            if (!empty($params[$key])) {
                return false;
            }
        }

        // A longer request is a brief in itself. The chat says what counts as one, because the
        // intent can also hold a text about files the request did not come with
        $request = (string) ($intent['brief'] ?? $intent['intent'] ?? '');
        if (preg_match("/User's request:\s*(.+)$/s", $request, $m)) {
            $request = $m[1];
        }

        return mb_strlen(trim($request)) < 60;
    }

    /**
     * Generate campaign-specific questions for the user.
     */
    public function getInfoQuestions(array $intent, User $user, string $knowledgeContext = ''): string
    {
        // Lists only when the request names none — and the larger ones first, at most 15
        $params = $intent['parameters'] ?? [];
        $listGiven = !empty($params['list_name']) || !empty($params['list_id']) || !empty($params['list_ids']) || !empty($params['lists']);
        $listsInfo = '';
        if (!$listGiven) {
            $lists = ContactList::where('user_id', $user->id)->withCount('subscribers')
                ->orderByDesc('subscribers_count')->limit(15)->get();
            $projectLists = app(ProjectLists::class);
            $listsInfo = $projectLists->arrange($lists, $user)
                ->map(fn($l) => "• {$l->name} ({$l->subscribers_count})" . $projectLists->ownerSuffix($l))
                ->push($projectLists->ownerMoreLine())
                ->filter()
                ->join("\n");
        }

        $response = __('brain.campaign.info_header') . "\n\n"
            . __('brain.campaign.info_goal') . "\n"
            . __('brain.campaign.info_topic') . "\n"
            . __('brain.campaign.info_tone') . "\n"
            . __('brain.campaign.info_audience') . "\n";

        if ($listsInfo) {
            $response .= "\n" . __('brain.campaign.info_lists') . "\n{$listsInfo}\n";
        }

        $response .= "\n" . __('brain.campaign.info_when') . "\n\n"
            . __('brain.campaign.info_footer');

        return $response;
    }

    /**
     * Create a plan for campaign-related actions.
     */
    public function plan(array $intent, User $user, string $knowledgeContext = ''): ?AiActionPlan
    {
        $intentDesc = $intent['intent'];
        $params = $intent['parameters'] ?? [];

        // Always provide available lists and CRM data for AI context
        $listsBlock = $this->buildAvailableListsContext($user);
        $crmBlock = $this->buildCrmSegmentsContext($user);

        // For cron tasks, enrich intent with auto-context so AI has everything it needs
        $autoContextBlock = '';
        if (!empty($params['cron_task']) && !empty($params['auto_context'])) {
            $auto = $params['auto_context'];
            $autoContextBlock = "\n\nAUTOMATIC EXECUTION CONTEXT (cron mode — no user interaction available):\n";
            if (!empty($auto['recent_topics'])) {
                $autoContextBlock .= "Recently used topics (avoid repeating): " . implode(', ', $auto['recent_topics']) . "\n";
            }
            $autoContextBlock .= "IMPORTANT: Since this is a cron task, you MUST choose a concrete topic, audience, and tone. Do NOT leave them empty or ask for clarification. Pick the best option based on the available data.\n";
            // Remove auto_context from params to avoid huge JSON
            unset($params['auto_context']);
            unset($params['cron_task']);
        }

        $paramsJson = json_encode($params);
        $langInstruction = $this->getLanguageInstruction($user);

        $actionsBlock = \App\Services\Brain\Tools\ToolRegistry::promptSection('campaign');

        $prompt = <<<PROMPT
You are an email marketing expert. The user wants to perform the following action:
Intent: {$intentDesc}
Parameters: {$paramsJson}
{$autoContextBlock}

{$listsBlock}

{$crmBlock}

{$knowledgeContext}

{$langInstruction}

Create a detailed campaign plan. Respond in JSON:
{
  "title": "short plan title",
  "description": "description of what the plan will achieve",
  "steps": [
    {
      "action_type": "action_type",
      "title": "step title",
      "description": "step description",
      "config": {}
    }
  ]
}

{$actionsBlock}

NOTE: When selecting audience, you can use list_ids for mailing lists AND/OR crm_contact_ids/crm_segment for CRM contacts.
PROMPT;

        try {
            $response = $this->callAi($prompt, ['max_tokens' => 4000, 'temperature' => 0.3], $user, 'campaign');
            $data = $this->parseJson($response);

            if (!$data || empty($data['steps'])) {
                return null;
            }

            return $this->createPlan(
                $user,
                $intent['intent'] ?? 'campaign',
                $data['title'] ?? __('brain.campaign.plan_title'),
                $data['description'] ?? null,
                $data['steps']
            );
        } catch (\Exception $e) {
            Log::error('CampaignAgent plan failed', ['error' => $e->getMessage()]);
            return null;
        }
    }

    /**
     * Execute a campaign plan.
     */
    public function execute(AiActionPlan $plan, User $user): array
    {
        $steps = $plan->steps()->orderBy('step_order')->get();
        $stepReports = [];
        $hasErrors = false;

        foreach ($steps as $step) {
            try {
                $result = $this->executeStep($step, $user);
                $detail = $result['message'] ?? '';
                $stepReports[] = "  {$step->step_order}. ✅ **{$step->title}**" . ($detail ? "\n     ↳ {$detail}" : '');
            } catch (\Exception $e) {
                $hasErrors = true;
                $stepReports[] = "  {$step->step_order}. ❌ **{$step->title}**\n     ↳ {$e->getMessage()}";
            }
        }

        $completedCount = count(array_filter($stepReports, fn($r) => str_contains($r, '✅')));
        $icon = $hasErrors ? '⚠️' : '✅';
        $report = "{$icon} **{$plan->title}**\n";

        if ($plan->description) {
            $report .= "{$plan->description}\n";
        }

        $report .= "\n📋 **" . __('brain.campaign.steps_done', ['done' => $completedCount, 'total' => $plan->total_steps]) . "**\n"
            . implode("\n", $stepReports);

        return [
            'type' => 'execution_result',
            'message' => $report,
        ];
    }

    // === Context Builders ===

    /**
     * Build available mailing lists context for AI prompt.
     */
    protected function buildAvailableListsContext(User $user): string
    {
        try {
            $lists = ContactList::where('user_id', $user->id)
                ->withCount('subscribers')
                ->orderByDesc('subscribers_count')
                ->limit(20)
                ->get();

            $projectLists = app(ProjectLists::class);
            $lists = $projectLists->arrange($lists, $user);

            if ($lists->isEmpty()) {
                return "AVAILABLE MAILING LISTS: none";
            }

            $block = "AVAILABLE MAILING LISTS:\n";
            foreach ($lists as $list) {
                $block .= "  - ID: {$list->id} | \"{$list->name}\" | {$list->subscribers_count} subscribers" . $projectLists->suffix($list) . "\n";
            }
            if ($more = $projectLists->moreLine()) {
                $block .= "{$more}\n";
            }
            return $block;
        } catch (\Exception $e) {
            return '';
        }
    }

    /**
     * Build CRM contact segments context for AI prompt.
     */
    protected function buildCrmSegmentsContext(User $user): string
    {
        try {
            // Counts what a segment would take
            $contacts = $this->crmContactsToPickFrom($user);
            $where = app(ProjectLists::class)->pickedFrom($user);

            $totalContacts = (clone $contacts)->count();
            if ($totalContacts === 0) {
                return "CRM CONTACTS: none{$where}";
            }

            $hotLeads = (clone $contacts)->hotLeads(\App\Models\AiBrainSettings::hotLeadScore($user->id))->count();
            $qualified = (clone $contacts)->withStatus('qualified')->count();
            $leads = (clone $contacts)->withStatus('lead')->count();

            $block = "CRM CONTACT SEGMENTS{$where} (can be targeted via crm_segment in select_audience):\n";
            $block .= "  - all: {$totalContacts} total CRM contacts\n";
            $block .= "  - hot_leads: {$hotLeads} contacts (score ≥ 50, recently active)\n";
            $block .= "  - warm: {$qualified} contacts (qualified status)\n";
            $block .= "  - cold: {$leads} contacts (lead status)\n";
            return $block;
        } catch (\Exception $e) {
            return '';
        }
    }

    /**
     * The contacts a CRM segment picks from. Contacts named by ID do not go through here.
     */
    protected function crmContactsToPickFrom(User $user): Builder
    {
        $projectLists = app(ProjectLists::class);
        $contacts = $projectLists->onProjectLists(CrmContact::forUser($user->id), 'subscriber.contactLists');

        return $projectLists->withoutPeopleOfAutonomousProjects($contacts, $user, 'subscriber.contactLists');
    }

    /**
     * Execute a specific campaign step action.
     */
    protected function executeStepAction(AiActionPlanStep $step, User $user): array
    {
        return match ($step->action_type) {
            'select_audience' => $this->executeSelectAudience($step, $user),
            'generate_content' => $this->executeGenerateContent($step, $user),
            'create_message' => $this->executeCreateMessage($step, $user),
            'schedule_send' => $this->executeScheduleSend($step, $user),
            'create_ab_test' => $this->executeCreateAbTest($step, $user),
            'start_ab_test' => $this->executeStartAbTest($step, $user),
            'apply_ab_winner' => $this->executeApplyAbWinner($step, $user),
            'check_ab_results' => $this->executeCheckAbResults($step, $user),
            'list_ab_tests' => $this->executeListAbTests($step, $user),
            default => $this->failUnknownAction($step),
        };
    }

    /**
     * Advise on campaign actions (manual mode).
     */
    public function advise(array $intent, User $user, string $knowledgeContext = ''): array
    {
        $intentDesc = $intent['intent'];
        $paramsJson = json_encode($intent['parameters'] ?? []);

        $langInstruction = $this->getLanguageInstruction($user);

        $prompt = <<<PROMPT
You are an email marketing expert. The user is in manual mode and needs advice.
Intent: {$intentDesc}
Parameters: {$paramsJson}

{$knowledgeContext}

{$langInstruction}

Provide detailed step-by-step instructions on how the user can do this manually in the NetSendo panel.
Include best practices and optimization tips.
Respond in a readable format with emoji.
PROMPT;

        $response = $this->callAi($prompt, ['max_tokens' => 4000, 'temperature' => 0.5], $user, 'campaign');

        return [
            'type' => 'advice',
            'message' => $response,
        ];
    }

    // === Step Executors ===

    protected function executeSelectAudience(AiActionPlanStep $step, User $user): array
    {
        $config = $step->config;
        $listIds = $config['list_ids'] ?? [];
        $crmContactIds = $config['crm_contact_ids'] ?? [];
        $crmSegment = $config['crm_segment'] ?? null;

        $selectedLists = collect();
        $crmContacts = collect();
        $messages = [];

        // Select mailing lists
        if (!empty($listIds)) {
            $selectedLists = ContactList::whereIn('id', $listIds)
                ->where('user_id', $user->id)
                ->withCount('subscribers')
                ->get();
        } elseif (empty($crmContactIds) && empty($crmSegment)) {
            // Auto-select best lists if nothing specified
            $projectLists = app(ProjectLists::class);
            $selectedLists = $projectLists->defaults($user, 3);

            // Never fall back to the rest of the account: these people belong to another business
            if ($selectedLists?->isEmpty()) {
                $project = $projectLists->pickingFor($user);

                return ['status' => 'failed', 'message' => $project
                    ? __('brain.projects.no_lists', ['name' => $project->name])
                    : __('brain.campaign.send_no_lists')];
            }

            $selectedLists ??= ContactList::where('user_id', $user->id)
                ->withCount('subscribers')
                ->orderByDesc('subscribers_count')
                ->limit(3)
                ->get();
        }

        if ($selectedLists->isNotEmpty()) {
            $listsNames = app(ProjectLists::class)->namesTaken($selectedLists, $user)->join(', ');
            $messages[] = __('brain.campaign.audience_selected', [
                'count' => $selectedLists->count(),
                'subscribers' => $selectedLists->sum('subscribers_count'),
            ]) . " ({$listsNames})";
        }

        // Select CRM contacts by IDs
        if (!empty($crmContactIds)) {
            $crmContacts = CrmContact::forUser($user->id)
                ->whereIn('id', $crmContactIds)
                ->get();
            $messages[] = __('brain.campaign.crm_contacts_selected', ['count' => $crmContacts->count()]);
        }

        // Select CRM contacts by segment. A segment names no people, only a rule for picking
        // them, so in a project it picks from the people on the project's lists
        if ($crmSegment && empty($crmContactIds)) {
            $query = $this->crmContactsToPickFrom($user);
            $segmentLabel = $crmSegment;

            switch ($crmSegment) {
                case 'hot_leads':
                    $query->hotLeads(\App\Models\AiBrainSettings::hotLeadScore($user->id));
                    $segmentLabel = 'Hot Leads (score ≥ 50)';
                    break;
                case 'warm':
                    $query->withStatus('qualified');
                    $segmentLabel = 'Qualified';
                    break;
                case 'cold':
                    $query->withStatus('lead');
                    $segmentLabel = 'Cold leads';
                    break;
                default:
                    // 'all' — no filter
                    break;
            }

            $crmContacts = $query->limit(500)->get();
            $messages[] = __('brain.campaign.crm_segment_selected', [
                'segment' => $segmentLabel,
                'count' => $crmContacts->count(),
            ]);
        }

        // Extract subscriber IDs from CRM contacts
        $crmSubscriberIds = $crmContacts
            ->pluck('subscriber_id')
            ->filter()
            ->unique()
            ->values()
            ->toArray();

        $outside = app(ProjectLists::class)->outside($user, $selectedLists->pluck('id')->all());

        return [
            'status' => 'completed',
            'selected_lists' => $selectedLists->pluck('id')->toArray(),
            ...($outside ? ['outside_project' => $outside] : []),
            'total_subscribers' => $selectedLists->sum('subscribers_count') + count($crmSubscriberIds),
            'crm_contact_ids' => $crmContacts->pluck('id')->toArray(),
            'crm_subscriber_ids' => $crmSubscriberIds,
            'message' => implode("\n", $messages),
        ];
    }

    protected function executeGenerateContent(AiActionPlanStep $step, User $user): array
    {
        $config = $step->config;
        $knowledgeContext = $this->knowledgeBase->getContext($user, 'message', query: $config['topic'] ?? null);

        $type = $config['type'] ?? 'email';
        $tone = $config['tone'] ?? 'profesjonalny';
        $topic = $config['topic'] ?? '';

        $langInstruction = $this->getLanguageInstruction($user);

        $prompt = <<<PROMPT
Generate {$type} marketing message content.

Topic/goal: {$topic}
Tone: {$tone}

{$knowledgeContext}

{$langInstruction}

Respond in JSON:
{
  "subject": "message subject (for email)",
  "preview_text": "preview text (for email)",
  "content": "message content (HTML for email, text for SMS)",
  "cta_text": "CTA button text",
  "variants": [
    {"subject": "alternative subject 1"},
    {"subject": "alternative subject 2"}
  ]
}
PROMPT;

        $response = $this->callAi($prompt, ['max_tokens' => 6000, 'temperature' => 0.7], $user, 'content_generation');
        $data = $this->parseJson($response);

        // An answer without a body is a failed step: the message step after it would otherwise
        // save (and the send step mail) an empty or placeholder message
        if (!is_array($data) || trim(strip_tags((string) ($data['content'] ?? ''))) === '') {
            return ['status' => 'failed', 'message' => __('brain.campaign.content_generation_empty')];
        }

        return [
            'status' => 'completed',
            'generated_content' => $data,
            'message' => __('brain.campaign.content_generated', ['subject' => $data['subject'] ?? '-']),
        ];
    }

    protected function executeCreateMessage(AiActionPlanStep $step, User $user): array
    {
        $config = $step->config;

        // Content comes from the plan's generate_content step. When that step failed, there is no
        // message to save — a "<p>Message content</p>" placeholder used to be saved and then sent
        $plan = $step->plan;
        $contentStep = $plan->steps()
            ->where('action_type', 'generate_content')
            ->where('step_order', '<', $step->step_order)
            ->orderByDesc('step_order')
            ->first();

        $content = null;
        if ($contentStep) {
            $content = $contentStep->status === 'completed'
                ? ($contentStep->result['generated_content'] ?? null)
                : null;
            if (!is_array($content)) {
                return ['status' => 'failed', 'message' => __('brain.campaign.message_without_content')];
            }
        }

        $subject = $config['subject'] ?? $content['subject'] ?? __('brain.campaign.default_message');
        $body = $content['content'] ?? $config['content'] ?? null;

        if (trim(strip_tags((string) $body)) === '') {
            return ['status' => 'failed', 'message' => __('brain.campaign.message_without_content')];
        }

        $message = Message::create([
            'user_id' => $user->id,
            'subject' => $subject,
            'preheader' => $content['preview_text'] ?? '',
            'content' => $body,
            'channel' => ($config['type'] ?? 'email') === 'sms' ? 'sms' : 'email',
            'type' => 'broadcast',
            'status' => 'draft',
        ]);

        return [
            'status' => 'completed',
            'message_id' => $message->id,
            'message' => __('brain.campaign.message_created', ['subject' => $subject, 'id' => $message->id]),
        ];
    }

    /**
     * Schedule or immediately dispatch a Brain campaign through the REAL
     * platform send pipeline (cron:process-queue → SendEmailJob).
     *
     * Every send passes the Pre-Send Safety Pipeline first: spam analysis,
     * weekly send limit, audience cap, send-window adjustment, suppression.
     */
    protected function executeScheduleSend(AiActionPlanStep $step, User $user): array
    {
        $config = $step->config;
        $sendAt = $config['send_at'] ?? 'immediate';
        $plan = $step->plan;

        [$message, $error] = $this->resolvePlanMessage($step, $user);
        if (!$message) {
            return ['status' => 'failed', 'message' => $error];
        }
        $messageId = $message->id;

        // Never convert an autoresponder into a broadcast send
        if ($message->type === 'autoresponder') {
            return ['status' => 'failed', 'message' => __('brain.campaign.send_autoresponder_blocked', ['id' => $messageId])];
        }

        // Never mail an empty body or the placeholder older Brain versions saved
        $plainBody = trim(strip_tags((string) $message->content));
        if (($message->channel ?? 'email') !== 'sms' && ($plainBody === '' || $plainBody === 'Message content')) {
            return ['status' => 'failed', 'message' => __('brain.campaign.send_empty_content', ['id' => $messageId])];
        }

        // Resolve target lists: config → select_audience step
        $listIds = (array) ($config['list_ids'] ?? (isset($config['list_id']) ? [$config['list_id']] : []));
        $crmContactIds = (array) ($config['crm_contact_ids'] ?? []);

        if (empty($listIds) && empty($crmContactIds)) {
            $audienceStep = $plan->steps()
                ->where('action_type', 'select_audience')
                ->where('status', 'completed')
                ->first();
            $listIds = $audienceStep?->result['selected_lists'] ?? [];
            $crmContactIds = $audienceStep?->result['crm_contact_ids'] ?? [];
        }

        // Only lists/contacts owned by this user
        $listIds = ContactList::where('user_id', $user->id)->whereIn('id', $listIds)->pluck('id')->all();
        if (!empty($crmContactIds)) {
            $crmContactIds = CrmContact::forUser($user->id)->whereIn('id', $crmContactIds)->pluck('id')->all();
        }

        if (empty($listIds) && empty($crmContactIds)) {
            return ['status' => 'failed', 'message' => __('brain.campaign.send_no_lists')];
        }

        // Broadcast settings and the audience are set in memory first: a dry run counts the
        // recipients without changing the message, and only a real send saves them
        $message->fill([
            'channel' => in_array($message->channel, ['email', 'sms'], true) ? $message->channel : 'email',
            'type' => 'broadcast',
        ]);
        $message->unsetRelation('excludedLists')->unsetRelation('excludedCrmContacts');
        $message->setRelation('contactLists', ContactList::whereIn('id', $listIds)->get());
        $message->setRelation('crmContacts', !empty($crmContactIds)
            ? CrmContact::whereIn('id', $crmContactIds)->get()
            : $message->crmContacts()->get());

        // Lists without a mailbox of their own send from their project's mailbox
        // The relation query still reads the lists the message has now: they are replaced on save
        [$message->mailbox_id, $written] = app(ProjectSender::class)->readdress(
            $user, $message, fn () => $message->contactLists()->withTrashed()->pluck('contact_lists.id')->all(), $listIds,
        );
        $sender = $written ? ['sender' => Mailbox::find($message->mailbox_id)->from_email] : [];

        $recipients = $message->getUniqueRecipients();
        $recipientsCount = $recipients->count();

        // Resolve requested send time
        $immediate = empty($sendAt) || $sendAt === 'immediate' || $sendAt === 'now';
        if ($immediate) {
            $sendTime = now();
        } else {
            try {
                $sendTime = \Carbon\Carbon::parse($sendAt);
            } catch (\Exception $e) {
                return ['status' => 'failed', 'message' => __('brain.campaign.send_invalid_date', ['date' => $sendAt])];
            }
            if ($sendTime->isPast()) {
                $immediate = true;
                $sendTime = now();
            }
        }

        /** @var \App\Services\Brain\PreSendSafetyService $safety */
        $safety = app(\App\Services\Brain\PreSendSafetyService::class);

        // Enforce the user's send window (preferred hours + excluded days)
        $adjusted = $safety->adjustToSendWindow($user, $sendTime);
        $windowAdjusted = !$adjusted->equalTo($sendTime);
        if ($windowAdjusted) {
            $sendTime = $adjusted;
            $immediate = false;
        }

        // Learned best send time (Brain 2.0 Phase 4): for scheduled sends,
        // snap to the historically best-performing hour — same day only,
        // and only when it stays inside the allowed send window
        $bestTimeApplied = false;
        if (!$immediate) {
            try {
                $best = app(\App\Services\Brain\PerformanceLearner::class)->getBestSendTime($user);
                if ($best && $best['hour'] !== null && $sendTime->hour !== $best['hour']) {
                    $candidate = $safety->adjustToSendWindow($user, $sendTime->copy()->setTime($best['hour'], 0));
                    if ($candidate->isFuture() && $candidate->isSameDay($sendTime)) {
                        $sendTime = $candidate;
                        $bestTimeApplied = true;
                    }
                }
            } catch (\Exception $e) {
                // learning data optional
            }
        }

        // Blocking safety checks
        $checkResult = $safety->check($user, $message, $recipientsCount);
        $warnings = $checkResult['warnings'];

        if (!$checkResult['allowed']) {
            return [
                'status' => 'failed',
                'message_id' => $message->id,
                'message' => __('brain.campaign.send_blocked') . "\n  - " . implode("\n  - ", $checkResult['violations']),
            ];
        }

        $listNames = ContactList::whereIn('id', $listIds)->pluck('name')->join(', ') ?: '-';

        // Dry-run mode: report what would happen, send nothing. An immediate send has its own
        // sentence ("would go out now"): "at now" read wrong in every language
        if ($this->isDryRun($user)) {
            return [
                'status' => 'completed',
                'message_id' => $message->id,
                'dry_run' => true,
                'recipients' => $recipientsCount,
                ...$sender,
                'message' => $immediate
                    ? __('brain.campaign.dry_run_notice_now', [
                        'recipients' => $recipientsCount,
                        'lists' => $listNames,
                    ])
                    : __('brain.campaign.dry_run_notice', [
                        'recipients' => $recipientsCount,
                        'lists' => $listNames,
                        'schedule' => $sendTime->format('d.m.Y H:i'),
                    ]),
            ];
        }

        // A real send: save the broadcast settings and the audience
        $message->save();
        $message->contactLists()->sync($listIds);
        if (!empty($crmContactIds)) {
            $message->crmContacts()->sync($crmContactIds);
        }
        $message->unsetRelation('contactLists')->unsetRelation('excludedLists')->unsetRelation('crmContacts');

        $notes = [];
        if ($windowAdjusted) {
            $notes[] = __('brain.campaign.send_window_adjusted', ['time' => $sendTime->format('d.m.Y H:i')]);
        }
        if ($bestTimeApplied) {
            $notes[] = __('brain.campaign.best_time_applied', ['time' => $sendTime->format('H:i')]);
        }
        foreach ($warnings as $warning) {
            $notes[] = $warning;
        }

        if ($immediate) {
            // "Send now" — same path as MessageController immediate send:
            // scheduled + scheduled_at=now, eager recipient sync, cron dispatches
            $message->update([
                'status' => 'scheduled',
                'scheduled_at' => now(),
                'send_at' => null,
            ]);
            $message->syncPlannedRecipients();

            $suppressed = $safety->applySuppression($message);
            if ($suppressed > 0) {
                $notes[] = __('brain.campaign.send_suppressed', ['count' => $suppressed]);
            }

            $plannedCount = $message->queueEntries()->where('status', 'planned')->count();
            $summary = __('brain.campaign.send_queued', [
                'subject' => $message->subject,
                'recipients' => $plannedCount,
                'lists' => $listNames,
            ]);
        } else {
            $message->update([
                'status' => 'scheduled',
                'send_at' => $sendTime,
                'scheduled_at' => $sendTime,
            ]);
            $summary = __('brain.campaign.send_scheduled', [
                'subject' => $message->subject,
                'schedule' => $sendTime->format('d.m.Y H:i'),
                'recipients' => $recipientsCount,
                'lists' => $listNames,
            ]);
        }

        if (!empty($notes)) {
            $summary .= "\n  " . implode("\n  ", $notes);
        }

        return [
            'status' => 'completed',
            'message_id' => $message->id,
            'recipients' => $recipientsCount,
            'scheduled_for' => $immediate ? now()->toDateTimeString() : $sendTime->toDateTimeString(),
            ...$sender,
            'message' => $summary,
        ];
    }

    // === A/B Test Executors ===

    /**
     * A/B tests are GOLD: the failed step result when the installation has no GOLD licence.
     */
    protected function abTestsNotLicensed(): ?array
    {
        if (app(LicenseService::class)->allows(Feature::AbTests)) {
            return null;
        }

        return [
            'status' => 'failed',
            'message' => __('license.gating.requires_gold', ['feature' => Feature::AbTests->label()]),
        ];
    }

    protected function executeCreateAbTest(AiActionPlanStep $step, User $user): array
    {
        if ($refused = $this->abTestsNotLicensed()) {
            return $refused;
        }

        $config = $step->config;

        [$message, $error] = $this->resolvePlanMessage($step, $user);
        if (!$message) {
            return ['status' => 'failed', 'message' => $error];
        }
        $messageId = $message->id;

        $testType = $config['test_type'] ?? AbTest::TYPE_SUBJECT;
        $winningMetric = $config['winning_metric'] ?? AbTest::METRIC_OPEN_RATE;
        $samplePct = $config['sample_percentage'] ?? 20;
        $durationHours = $config['test_duration_hours'] ?? 24;
        $autoWinner = $config['auto_select_winner'] ?? true;

        // Create the A/B test
        $abTest = AbTest::create([
            'message_id' => $messageId,
            'user_id' => $user->id,
            'name' => $config['name'] ?? __('brain.campaign.ab_test_name', ['subject' => mb_substr($message->subject ?? $message->name, 0, 30)]),
            'status' => AbTest::STATUS_DRAFT,
            'test_type' => $testType,
            'winning_metric' => $winningMetric,
            'sample_percentage' => min(50, max(5, $samplePct)),
            'test_duration_hours' => min(168, max(1, $durationHours)),
            'auto_select_winner' => $autoWinner,
            'confidence_threshold' => $config['confidence_threshold'] ?? 95,
        ]);

        // Create variants
        $variants = $config['variants'] ?? [];
        if (empty($variants)) {
            // Auto-generate 2 variants if none provided
            $variants = [
                ['subject' => $message->subject, 'is_control' => true],
                ['subject' => $message->subject . ' — sprawdź!', 'is_control' => false],
            ];
        }

        $createdVariants = [];
        foreach ($variants as $i => $variantData) {
            $letter = AbTestVariant::VARIANT_LETTERS[$i] ?? chr(65 + $i);

            $variant = AbTestVariant::create([
                'ab_test_id' => $abTest->id,
                'variant_letter' => $letter,
                'subject' => $variantData['subject'] ?? $message->subject,
                'preheader' => $variantData['preheader'] ?? $message->preheader,
                'content' => $variantData['content'] ?? null,
                'from_name' => $variantData['from_name'] ?? null,
                'from_email' => $variantData['from_email'] ?? null,
                'weight' => 50,
                'is_control' => $variantData['is_control'] ?? ($i === 0),
                'is_ai_generated' => $i > 0,
            ]);

            $createdVariants[] = "{$letter}: \"{$variant->subject}\"";
        }

        $variantsList = implode("\n  ", $createdVariants);
        $testTypeLabel = match ($testType) {
            'subject' => 'Temat',
            'content' => 'Treść',
            'sender' => 'Nadawca',
            'send_time' => 'Czas wysyłki',
            'full' => 'Pełny test',
            default => $testType,
        };

        return [
            'status' => 'completed',
            'ab_test_id' => $abTest->id,
            'message' => __('brain.campaign.ab_test_created', [
                'name' => $abTest->name,
                'id' => $abTest->id,
                'type' => $testTypeLabel,
                'variants' => count($createdVariants),
                'sample' => $samplePct,
                'duration' => $durationHours,
            ]) . "\n  {$variantsList}",
        ];
    }

    /**
     * Start a draft A/B test so the send pipeline samples variants.
     * Resolves the test from config or the plan's create_ab_test step.
     */
    protected function executeStartAbTest(AiActionPlanStep $step, User $user): array
    {
        if ($refused = $this->abTestsNotLicensed()) {
            return $refused;
        }

        $abTest = $this->resolveAbTest($step, $user);

        if (!$abTest) {
            return ['status' => 'failed', 'message' => __('brain.campaign.ab_no_tests')];
        }

        if ($abTest->status === AbTest::STATUS_RUNNING) {
            return [
                'status' => 'completed',
                'ab_test_id' => $abTest->id,
                'message' => __('brain.campaign.ab_already_running', ['name' => $abTest->name]),
            ];
        }

        if ($this->isDryRun($user)) {
            return [
                'status' => 'completed',
                'ab_test_id' => $abTest->id,
                'dry_run' => true,
                'message' => __('brain.campaign.ab_dry_run_start', ['name' => $abTest->name]),
            ];
        }

        try {
            $this->abTestService->startTest($abTest);
        } catch (\Exception $e) {
            return [
                'status' => 'failed',
                'ab_test_id' => $abTest->id,
                'message' => __('brain.campaign.ab_start_failed', ['error' => $e->getMessage()]),
            ];
        }

        return [
            'status' => 'completed',
            'ab_test_id' => $abTest->id,
            'message' => __('brain.campaign.ab_started', [
                'name' => $abTest->name,
                'sample' => $abTest->sample_percentage,
            ]),
        ];
    }

    /**
     * Complete a running A/B test: determine the winner and send the winning
     * variant to the remaining audience. Refuses (without force) when the
     * test window has not elapsed and results are not yet significant.
     */
    protected function executeApplyAbWinner(AiActionPlanStep $step, User $user): array
    {
        $abTest = $this->resolveAbTest($step, $user);

        if (!$abTest) {
            return ['status' => 'failed', 'message' => __('brain.campaign.ab_no_tests')];
        }

        if ($abTest->status === AbTest::STATUS_COMPLETED) {
            $winner = $abTest->winnerVariant;
            return [
                'status' => 'completed',
                'ab_test_id' => $abTest->id,
                'message' => __('brain.campaign.ab_winner_applied', [
                    'letter' => $winner?->variant_letter ?? '-',
                    'name' => $abTest->name,
                ]),
            ];
        }

        if ($abTest->status !== AbTest::STATUS_RUNNING) {
            return [
                'status' => 'failed',
                'ab_test_id' => $abTest->id,
                'message' => __('brain.campaign.ab_not_running', ['name' => $abTest->name, 'status' => $abTest->status]),
            ];
        }

        $force = (bool) ($step->config['force'] ?? false);

        if (!$force && !$abTest->hasDurationElapsed()) {
            $results = $this->abTestService->getResults($abTest);
            $isSignificant = (bool) ($results['is_significant'] ?? false);

            if (!$isSignificant) {
                $elapsed = $abTest->test_started_at ? $abTest->test_started_at->diffForHumans(null, true) : '?';
                return [
                    'status' => 'completed',
                    'ab_test_id' => $abTest->id,
                    'winner_applied' => false,
                    'message' => __('brain.campaign.ab_not_ready', [
                        'elapsed' => $elapsed,
                        'duration' => $abTest->test_duration_hours,
                    ]),
                ];
            }
        }

        if ($this->isDryRun($user)) {
            $winner = $abTest->determineWinner();
            return [
                'status' => 'completed',
                'ab_test_id' => $abTest->id,
                'dry_run' => true,
                'message' => __('brain.campaign.ab_dry_run_winner', [
                    'name' => $abTest->name,
                    'letter' => $winner?->variant_letter ?? '?',
                ]),
            ];
        }

        try {
            $this->abTestService->completeTest($abTest, true);
        } catch (\Exception $e) {
            return [
                'status' => 'failed',
                'ab_test_id' => $abTest->id,
                'message' => __('brain.campaign.ab_start_failed', ['error' => $e->getMessage()]),
            ];
        }

        $abTest->refresh();
        $winner = $abTest->winnerVariant;

        return [
            'status' => 'completed',
            'ab_test_id' => $abTest->id,
            'winner_applied' => true,
            'message' => __('brain.campaign.ab_winner_applied', [
                'letter' => $winner?->variant_letter ?? '-',
                'name' => $abTest->name,
            ]),
        ];
    }

    /**
     * Resolve an A/B test from step config, the plan's create_ab_test step,
     * or the user's most recent test.
     */
    protected function resolveAbTest(AiActionPlanStep $step, User $user): ?AbTest
    {
        // A test created earlier in this plan always wins, for the same reason as messages
        // (resolvePlanMessage): planners put the create_ab_test STEP number into ab_test_id
        $createStep = $step->plan->steps()
            ->where('action_type', 'create_ab_test')
            ->where('step_order', '<', $step->step_order)
            ->orderByDesc('step_order')
            ->first();

        if ($createStep) {
            $abTestId = $createStep->status === 'completed' ? ($createStep->result['ab_test_id'] ?? null) : null;
        } else {
            $abTestId = $this->resolveStepReference($step, $step->config['ab_test_id'] ?? null, 'ab_test_id');
        }

        // Starting a test or sending its winner needs to know which test — never "the latest one"
        return $abTestId ? AbTest::forUser($user->id)->find($abTestId) : null;
    }

    /**
     * The message a send or A/B step works on.
     *
     * A message created earlier in this plan always wins. Planners fill "message_id" with the
     * NUMBER of the create_message step ("message_id": 3), and that number used to be read as a
     * database ID: the send replaced the lists of whichever older message had that ID and mailed
     * it. A configured ID is used only by plans that create no message of their own.
     *
     * @return array{0: ?Message, 1: ?string} the message, or null and the reason
     */
    protected function resolvePlanMessage(AiActionPlanStep $step, User $user): array
    {
        $createStep = $step->plan->steps()
            ->where('action_type', 'create_message')
            ->where('step_order', '<', $step->step_order)
            ->orderByDesc('step_order')
            ->first();

        if ($createStep) {
            $messageId = $createStep->status === 'completed' ? ($createStep->result['message_id'] ?? null) : null;
            if (!$messageId) {
                return [null, __('brain.campaign.message_step_failed')];
            }
        } else {
            $messageId = $this->resolveStepReference($step, $step->config['message_id'] ?? null, 'message_id');
            if (!$messageId) {
                return [null, __('brain.campaign.ab_no_message')];
            }
        }

        $message = Message::where('user_id', $user->id)->find($messageId);
        if (!$message) {
            return [null, __('brain.campaign.ab_message_not_found', ['id' => $messageId])];
        }

        return [$message, null];
    }

    /**
     * Resolve a config reference: "step_3" (the result of step 3 of this plan) or a plain ID.
     */
    protected function resolveStepReference(AiActionPlanStep $step, mixed $reference, string $resultKey): ?int
    {
        if (is_string($reference) && preg_match('/^step[_\s-]?(\d+)$/i', trim($reference), $m)) {
            $referenced = $step->plan->steps()->where('step_order', (int) $m[1])->first();

            return $referenced?->status === 'completed' ? ($referenced->result[$resultKey] ?? null) : null;
        }

        return is_numeric($reference) ? (int) $reference : null;
    }

    /**
     * The tests on campaigns of the current project, or all of the account. A test on a message
     * with no list yet counts too: Brain's own drafts get their lists only when they are sent.
     */
    private function abTestsInReach(User $user): Builder
    {
        $projectLists = app(ProjectLists::class);

        return AbTest::forUser($user->id)->when(
            $projectLists->pickingFor($user),
            fn (Builder $tests) => $tests->whereHas('message', fn (Builder $message) => $projectLists->onProjectListsOrNone($message)),
        );
    }

    protected function executeCheckAbResults(AiActionPlanStep $step, User $user): array
    {
        $abTestId = $step->config['ab_test_id'] ?? null;

        if (!$abTestId) {
            // Try to find the most recent test
            $abTest = $this->abTestsInReach($user)->latest()->first();
        } else {
            $abTest = AbTest::forUser($user->id)->find($abTestId);
        }

        if (!$abTest) {
            return ['status' => 'failed', 'message' => __('brain.campaign.ab_no_tests')];
        }

        $results = $abTest->calculateResults();
        $winner = $abTest->determineWinner();

        $msg = __('brain.campaign.ab_results_header', [
            'name' => $abTest->name,
            'status' => strtoupper($abTest->status),
        ]) . "\n\n";

        foreach ($results as $letter => $data) {
            $isWinner = $winner && $winner->variant_letter === $letter;
            $winnerIcon = $isWinner ? ' 🏆' : '';

            $msg .= "**{$letter}**{$winnerIcon}:\n";
            $msg .= "  📤 " . __('brain.campaign.ab_sent') . ": {$data['sent']}\n";
            $msg .= "  👁️ OR: {$data['open_rate']}%\n";
            $msg .= "  🖱️ CR: {$data['click_rate']}%\n";
            $msg .= "  📊 CTOR: {$data['click_to_open_rate']}%\n\n";
        }

        if ($winner) {
            $msg .= "🏆 " . __('brain.campaign.ab_winner', [
                'letter' => $winner->variant_letter,
                'metric' => $abTest->winning_metric,
            ]);
        } elseif ($abTest->isRunning()) {
            $elapsed = $abTest->test_started_at ? $abTest->test_started_at->diffForHumans(null, true) : '?';
            $msg .= "⏳ " . __('brain.campaign.ab_still_running', ['elapsed' => $elapsed]);
        }

        return ['status' => 'completed', 'message' => $msg];
    }

    protected function executeListAbTests(AiActionPlanStep $step, User $user): array
    {
        $tests = $this->abTestsInReach($user)
            ->with('variants')
            ->orderByDesc('created_at')
            ->limit(10)
            ->get();

        if ($tests->isEmpty()) {
            return ['status' => 'completed', 'message' => __('brain.campaign.ab_no_tests')];
        }

        $msg = __('brain.campaign.ab_list_header', ['count' => $tests->count()]) . "\n\n";

        foreach ($tests as $test) {
            $statusIcon = match ($test->status) {
                AbTest::STATUS_RUNNING => '🟢',
                AbTest::STATUS_COMPLETED => '✅',
                AbTest::STATUS_PAUSED => '⏸️',
                AbTest::STATUS_CANCELLED => '❌',
                default => '📝',
            };

            $variantCount = $test->variants->count();
            $winner = $test->winner_variant_id
                ? $test->variants->firstWhere('id', $test->winner_variant_id)?->variant_letter ?? '-'
                : '-';

            $msg .= "{$statusIcon} **#{$test->id} {$test->name}**\n";
            $msg .= "  🧪 {$test->test_type} | {$variantCount} " . __('brain.campaign.ab_variants_label') . "\n";
            $msg .= "  📊 " . __('brain.campaign.ab_metric') . ": {$test->winning_metric}";

            if ($winner !== '-') {
                $msg .= " | 🏆 {$winner}";
            }

            $msg .= "\n  📅 " . $test->created_at->format('d.m.Y H:i') . "\n\n";
        }

        return ['status' => 'completed', 'message' => $msg];
    }
}

<?php

namespace App\Services\Automation;

use App\Services\Erasure\AddressMatcher;
use App\Models\AutomationRule;
use App\Models\AutomationRuleLog;
use App\Models\Subscriber;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

class AutomationService
{
    /**
     * Operator of each field condition (Subscriber::matchesFieldCondition()).
     */
    protected const FIELD_CONDITION_OPERATORS = [
        'field_equals' => 'equals',
        'field_not_equals' => 'not_equals',
        'field_contains' => 'contains',
        'field_is_empty' => 'empty',
        'field_is_not_empty' => 'not_empty',
    ];

    protected AutomationActionExecutor $actionExecutor;

    public function __construct(AutomationActionExecutor $actionExecutor)
    {
        $this->actionExecutor = $actionExecutor;
    }

    /**
     * Process an event and trigger matching automations.
     */
    public function processEvent(string $triggerEvent, array $context): void
    {
        Log::info('AutomationService: Processing event', [
            'trigger_event' => $triggerEvent,
            // The ids only: the rest of the context describes the person
            ...array_filter($context, fn ($key) => preg_match('/(^|_)ids?$/', $key) === 1, ARRAY_FILTER_USE_KEY),
        ]);

        $subscriber = $this->getSubscriberFromContext($context);
        $rules = $this->findMatchingRules($triggerEvent, $context);

        Log::info('AutomationService: Found matching rules', [
            'trigger_event' => $triggerEvent,
            'rules_count' => $rules->count(),
            'rule_ids' => $rules->pluck('id')->toArray(),
        ]);

        foreach ($rules as $rule) {
            try {
                $this->executeRule($rule, $subscriber, $context, $triggerEvent);
            } catch (\Exception $e) {
                Log::error('Automation rule execution failed', [
                    'rule_id' => $rule->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * Find all active rules matching the trigger event and conditions.
     */
    public function findMatchingRules(string $triggerEvent, array $context): \Illuminate\Support\Collection
    {
        // A rule only ever runs for events of its own account. Without an
        // account to attribute the event to, no rule matches.
        $ownerId = $this->resolveOwnerId($context);

        if ($ownerId === null) {
            Log::warning('AutomationService: event without an owning account, no rules run', [
                'trigger_event' => $triggerEvent,
            ]);

            return collect();
        }

        $rules = AutomationRule::active()
            ->forTrigger($triggerEvent)
            ->forUser($ownerId)
            ->get();

        // Filter by trigger config and conditions
        return $rules->filter(function ($rule) use ($context) {
            return $this->matchesTriggerConfig($rule, $context)
                && $this->evaluateConditions($rule, $context);
        });
    }

    /**
     * Check if the rule's trigger config matches the event context.
     */
    protected function matchesTriggerConfig(AutomationRule $rule, array $context): bool
    {
        $config = $rule->trigger_config ?? [];

        // Check user_id ownership (security) — before anything else, so a rule
        // without trigger config does not match other accounts' events.
        if (!empty($context['user_id']) && (int) $rule->user_id !== (int) $context['user_id']) {
            Log::debug('AutomationService: user_id ownership mismatch', [
                'rule_id' => $rule->id,
                'rule_user_id' => $rule->user_id,
                'context_user_id' => $context['user_id'],
            ]);
            return false;
        }

        // Events raised for one rule (inactivity) run that rule only.
        if (!empty($context['target_rule_id']) && (int) $context['target_rule_id'] !== (int) $rule->id) {
            return false;
        }

        // Without a link to look for, a "specific link" rule would run on
        // every click — that is email_clicked.
        if ($rule->trigger_event === 'specific_link_clicked' && empty($config['link_url'])) {
            return false;
        }

        // No config means match all events of the rule's account
        if (empty($config)) {
            return true;
        }

        // Field rules: the field that changed, and optionally its new value
        // (compared as text, ignoring case and surrounding spaces).
        if ($rule->trigger_event === 'field_updated') {
            if (!empty($config['field']) && ($context['field'] ?? null) !== $config['field']) {
                return false;
            }

            if (isset($config['value']) && $config['value'] !== '' && $config['value'] !== null) {
                $expected = mb_strtolower(trim((string) $config['value']));
                $actual = mb_strtolower(trim((string) ($context['new_value'] ?? '')));

                if ($expected !== $actual) {
                    return false;
                }
            }
        }

        // A returning visitor counts after being away at least min_days_away.
        if (!empty($config['min_days_away'])
            && (int) ($context['days_away'] ?? 0) < (int) $config['min_days_away']) {
            return false;
        }

        // Check list_id filter (cast both to int for reliable comparison).
        // Date events (birthday, anniversary, date reached) are about the
        // subscriber, not one list: they carry every list the subscriber is an
        // active member of in list_ids.
        if (!empty($config['list_id'])) {
            $contextListId = (int) ($context['list_id'] ?? 0);
            $configListId = (int) $config['list_id'];
            $contextListIds = array_map('intval', (array) ($context['list_ids'] ?? []));

            if ($contextListId !== $configListId && !in_array($configListId, $contextListIds, true)) {
                Log::debug('AutomationService: list_id mismatch', [
                    'rule_id' => $rule->id,
                    'context_list_id' => $contextListId,
                    'config_list_id' => $configListId,
                ]);
                return false;
            }
        }

        // A date_reached rule runs on its own date only: processEvent is called
        // with the date of whichever rule is due today.
        if ($rule->trigger_event === 'date_reached' && !empty($config['date']) && !empty($context['date'])) {
            try {
                if (Carbon::parse($config['date'])->toDateString() !== Carbon::parse($context['date'])->toDateString()) {
                    return false;
                }
            } catch (\Throwable) {
                return false;
            }
        }

        // Check form_id filter
        if (!empty($config['form_id'])) {
            $contextFormId = (int) ($context['form_id'] ?? 0);
            $configFormId = (int) $config['form_id'];
            if ($contextFormId !== $configFormId) {
                return false;
            }
        }

        // Check message_id filter
        if (!empty($config['message_id'])) {
            $contextMessageId = (int) ($context['message_id'] ?? 0);
            $configMessageId = (int) $config['message_id'];
            if ($contextMessageId !== $configMessageId) {
                return false;
            }
        }

        // Check tag_id filter
        if (!empty($config['tag_id'])) {
            $contextTagId = (int) ($context['tag_id'] ?? 0);
            $configTagId = (int) $config['tag_id'];
            if ($contextTagId !== $configTagId) {
                return false;
            }
        }

        // Check page URL pattern for page_visited trigger
        if (!empty($config['url_pattern'])) {
            $pageUrl = $context['page_url'] ?? '';
            if (!$this->matchesUrlPattern($pageUrl, $config['url_pattern'])) {
                return false;
            }
        }

        // Check specific link URL for specific_link_clicked trigger
        if (!empty($config['link_url'])) {
            // EmailClicked sends the link as clicked_url
            $clickedUrl = $context['clicked_url'] ?? $context['url'] ?? '';
            if (!$this->matchesUrlPattern($clickedUrl, $config['link_url'])) {
                return false;
            }
        }

        // Check read time threshold
        if (!empty($config['read_time_threshold'])) {
            $readTimeSeconds = $context['read_time_seconds'] ?? 0;
            $threshold = (int) $config['read_time_threshold'];
            if ($readTimeSeconds < $threshold) {
                return false;
            }
        }

        // ===== CRM Trigger Config Matching =====

        // Check pipeline_id filter
        if (!empty($config['pipeline_id'])) {
            $contextPipelineId = (int) ($context['pipeline_id'] ?? 0);
            $configPipelineId = (int) $config['pipeline_id'];
            if ($contextPipelineId !== $configPipelineId) {
                return false;
            }
        }

        // Check stage_id filter (for current stage)
        if (!empty($config['stage_id'])) {
            $contextStageId = (int) ($context['stage_id'] ?? $context['new_stage_id'] ?? 0);
            $configStageId = (int) $config['stage_id'];
            if ($contextStageId !== $configStageId) {
                return false;
            }
        }

        // Check from_stage_id filter (for stage change FROM)
        if (!empty($config['from_stage_id'])) {
            $contextFromStageId = (int) ($context['old_stage_id'] ?? 0);
            $configFromStageId = (int) $config['from_stage_id'];
            if ($contextFromStageId !== $configFromStageId) {
                return false;
            }
        }

        // Check to_stage_id filter (for stage change TO)
        if (!empty($config['to_stage_id'])) {
            $contextToStageId = (int) ($context['new_stage_id'] ?? 0);
            $configToStageId = (int) $config['to_stage_id'];
            if ($contextToStageId !== $configToStageId) {
                return false;
            }
        }

        // Check deal_value_min filter
        if (!empty($config['deal_value_min'])) {
            $dealValue = (float) ($context['deal_value'] ?? 0);
            $minValue = (float) $config['deal_value_min'];
            if ($dealValue < $minValue) {
                return false;
            }
        }

        // Check deal_value_max filter
        if (!empty($config['deal_value_max'])) {
            $dealValue = (float) ($context['deal_value'] ?? 0);
            $maxValue = (float) $config['deal_value_max'];
            if ($dealValue > $maxValue) {
                return false;
            }
        }

        // Check owner_id filter
        if (!empty($config['owner_id'])) {
            $contextOwnerId = (int) ($context['owner_id'] ?? 0);
            $configOwnerId = (int) $config['owner_id'];
            if ($contextOwnerId !== $configOwnerId) {
                return false;
            }
        }

        // Check contact_status filter
        if (!empty($config['contact_status'])) {
            $contextStatus = $context['status'] ?? $context['new_status'] ?? '';
            if ($contextStatus !== $config['contact_status']) {
                return false;
            }
        }

        // Check score_threshold filter
        if (!empty($config['score_threshold'])) {
            $newScore = (int) ($context['new_score'] ?? $context['score'] ?? 0);
            $threshold = (int) $config['score_threshold'];
            $direction = $config['score_direction'] ?? 'above';

            if ($direction === 'above' && $newScore < $threshold) {
                return false;
            }
            if ($direction === 'below' && $newScore > $threshold) {
                return false;
            }
        }

        // Check idle_days filter
        if (!empty($config['idle_days'])) {
            $contextIdleDays = (int) ($context['idle_days'] ?? 0);
            $configIdleDays = (int) $config['idle_days'];
            if ($contextIdleDays < $configIdleDays) {
                return false;
            }
        }

        // Check task_type filter
        if (!empty($config['task_type'])) {
            $contextTaskType = $context['task_type'] ?? '';
            if ($contextTaskType !== $config['task_type']) {
                return false;
            }
        }

        // Check activity_type filter
        if (!empty($config['activity_type'])) {
            $contextActivityType = $context['activity_type'] ?? '';
            if ($contextActivityType !== $config['activity_type']) {
                return false;
            }
        }

        // ===== AutoTag Pro - Purchase Trigger Filters =====

        // Check product_id filter (for purchase trigger)
        if (!empty($config['product_id'])) {
            $contextProductId = $context['product_id'] ?? '';
            if ($contextProductId !== $config['product_id']) {
                return false;
            }
        }

        // Check product_category filter (for purchase trigger)
        if (!empty($config['product_category'])) {
            $contextCategory = $context['product_category'] ?? '';
            if ($contextCategory !== $config['product_category']) {
                return false;
            }
        }

        // Check min_value filter (for purchase trigger)
        if (!empty($config['min_value'])) {
            $purchaseValue = (float) ($context['value'] ?? 0);
            $minValue = (float) $config['min_value'];
            if ($purchaseValue < $minValue) {
                return false;
            }
        }

        // Check max_value filter (for purchase trigger)
        if (!empty($config['max_value'])) {
            $purchaseValue = (float) ($context['value'] ?? 0);
            $maxValue = (float) $config['max_value'];
            if ($purchaseValue > $maxValue) {
                return false;
            }
        }

        // ===== AutoTag Pro - Link Category Filter =====

        // Check link_category filter (for email_clicked trigger)
        if (!empty($config['link_category'])) {
            $linkCategory = $context['link_category'] ?? $context['category'] ?? '';
            if ($linkCategory !== $config['link_category']) {
                return false;
            }
        }

        return true;
    }

    /**
     * Match URL against a pattern (supports wildcards).
     */
    protected function matchesUrlPattern(string $url, string $pattern): bool
    {
        // Exact match
        if ($url === $pattern) {
            return true;
        }

        // Wildcard pattern matching
        // (preg_quote escapes * as \* and / as \/, so only \* is swapped.)
        if (str_contains($pattern, '*')) {
            $regex = '/^' . str_replace('\\*', '.*', preg_quote($pattern, '/')) . '$/i';

            return (bool) preg_match($regex, $url);
        }

        // Contains match (if pattern doesn't have protocol, check if URL contains it)
        if (!str_starts_with($pattern, 'http')) {
            return str_contains($url, $pattern);
        }

        return false;
    }

    /**
     * Evaluate conditions for a rule.
     */
    public function evaluateConditions(AutomationRule $rule, array $context): bool
    {
        $conditions = $rule->conditions ?? [];

        if (empty($conditions)) {
            return true;
        }

        $subscriber = $this->getSubscriberFromContext($context);
        if (!$subscriber) {
            return false;
        }

        $results = [];
        foreach ($conditions as $condition) {
            $results[] = $this->evaluateSingleCondition($condition, $subscriber, $context);
        }

        // Apply condition logic (all = AND, any = OR)
        if ($rule->condition_logic === 'any') {
            return in_array(true, $results, true);
        }

        return !in_array(false, $results, true);
    }

    /**
     * Evaluate a single condition.
     *
     * A field condition names the field in `field`: a custom field of the
     * subscriber's account or a standard field (Subscriber::getFieldValue()).
     */
    protected function evaluateSingleCondition(array $condition, Subscriber $subscriber, array $context): bool
    {
        $type = $condition['type'] ?? '';
        $value = $condition['value'] ?? null;

        return match ($type) {
            'list_is' => ($context['list_id'] ?? null) == $value,
            'list_is_not' => ($context['list_id'] ?? null) != $value,
            'tag_exists' => $subscriber->tags()->where('tags.id', $value)->exists(),
            'tag_not_exists' => !$subscriber->tags()->where('tags.id', $value)->exists(),
            'field_equals', 'field_not_equals', 'field_contains', 'field_is_empty', 'field_is_not_empty'
                => $subscriber->matchesFieldCondition($condition['field'] ?? null, self::FIELD_CONDITION_OPERATORS[$type], $value),
            'email_opened_message' => $this->checkEmailOpened($subscriber, $value),
            'email_clicked_message' => $this->checkEmailClicked($subscriber, $value),
            'subscribed_days_ago' => $this->checkSubscribedDaysAgo($subscriber, $value, $context),
            'source_is' => ($context['source'] ?? null) === $value,
            default => true,
        };
    }

    protected function checkEmailOpened(Subscriber $subscriber, $messageId): bool
    {
        return $subscriber->emailOpens()->where('message_id', $messageId)->exists();
    }

    protected function checkEmailClicked(Subscriber $subscriber, $messageId): bool
    {
        return $subscriber->emailClicks()->where('message_id', $messageId)->exists();
    }

    protected function checkSubscribedDaysAgo(Subscriber $subscriber, $days, array $context): bool
    {
        $listId = $context['list_id'] ?? null;
        if (!$listId) {
            return false;
        }

        $pivot = $subscriber->contactLists()->where('contact_lists.id', $listId)->first()?->pivot;
        if (!$pivot || !$pivot->subscribed_at) {
            return false;
        }

        // Carbon 3 diffs are signed floats: now()->diffInDays($past) is negative,
        // so "subscribed at least N days ago" never matched. Whole days since the
        // subscription (the pivot value is an uncast string).
        $subscribedDaysAgo = (int) floor(Carbon::parse($pivot->subscribed_at)->diffInDays(now()));

        return $subscribedDaysAgo >= (int) $days;
    }

    /**
     * The users whose rows a rule's actions may use: the rule's author and, for a
     * team member, the owner of the account (CRM rows and shared lists are theirs).
     */
    protected function accountUserIds(AutomationRule $rule): array
    {
        $accountOwnerId = \App\Models\User::whereKey($rule->user_id)->value('admin_user_id');

        return array_values(array_unique(array_filter([(int) $rule->user_id, (int) $accountOwnerId])));
    }

    /**
     * Execute a single rule.
     */
    public function executeRule(AutomationRule $rule, ?Subscriber $subscriber, array $context, string $triggerEvent): void
    {
        // Check rate limiting
        if ($subscriber && !$rule->canExecuteForSubscriber($subscriber->id)) {
            AutomationRuleLog::logSkipped($rule, $subscriber, $triggerEvent, $context, 'Rate limit exceeded');
            return;
        }

        $startTime = microtime(true);
        $actionsExecuted = [];
        $hasErrors = false;

        // The ids in a rule's actions are stored as sent: the actions look every row
        // up within the rule's own account
        $actionContext = array_merge($context, ['account_user_ids' => $this->accountUserIds($rule)]);

        foreach ($rule->actions as $actionConfig) {
            try {
                $result = $this->actionExecutor->execute($actionConfig, $subscriber, $actionContext);
                $actionsExecuted[] = [
                    'type' => $actionConfig['type'] ?? 'unknown',
                    'status' => 'success',
                    'result' => $result,
                ];
            } catch (\Exception $e) {
                $hasErrors = true;
                $actionsExecuted[] = [
                    'type' => $actionConfig['type'] ?? 'unknown',
                    'status' => 'failed',
                    'error' => $e->getMessage(),
                ];
                Log::error('Automation action failed', [
                    'rule_id' => $rule->id,
                    'action' => $actionConfig,
                    'error' => AddressMatcher::withoutAddress($e, (string) $subscriber?->email),
                ]);
            }
        }

        $executionTime = (int) ((microtime(true) - $startTime) * 1000);

        // Log execution
        if ($hasErrors) {
            $successCount = collect($actionsExecuted)->where('status', 'success')->count();
            $status = $successCount > 0 ? AutomationRuleLog::STATUS_PARTIAL : AutomationRuleLog::STATUS_FAILED;

            AutomationRuleLog::create([
                'automation_rule_id' => $rule->id,
                'subscriber_id' => $subscriber?->id,
                'trigger_event' => $triggerEvent,
                'trigger_data' => $context,
                'actions_executed' => $actionsExecuted,
                'status' => $status,
                'error_message' => 'Some actions failed',
                'execution_time_ms' => $executionTime,
                'executed_at' => now(),
            ]);
        } else {
            AutomationRuleLog::logSuccess($rule, $subscriber, $triggerEvent, $context, $actionsExecuted, $executionTime);
        }

        // Update rule stats
        $rule->incrementExecutionCount();
    }

    /**
     * Account an event belongs to: the context's user_id, or else the owner of
     * the event's subscriber (email, tag and form events carry no user_id).
     */
    protected function resolveOwnerId(array $context): ?int
    {
        if (!empty($context['user_id'])) {
            return (int) $context['user_id'];
        }

        $ownerId = $this->getSubscriberFromContext($context)?->user_id;

        return $ownerId ? (int) $ownerId : null;
    }

    /**
     * Get subscriber from context.
     */
    protected function getSubscriberFromContext(array $context): ?Subscriber
    {
        if (!empty($context['subscriber_id'])) {
            return Subscriber::find($context['subscriber_id']);
        }
        return null;
    }
}

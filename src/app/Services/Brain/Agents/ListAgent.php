<?php

namespace App\Services\Brain\Agents;

use App\Models\AiActionPlan;
use App\Models\AiActionPlanStep;
use App\Models\ContactList;
use App\Models\Subscriber;
use App\Models\Tag;
use App\Models\User;
use App\Services\Brain\Projects\ProjectLists;
use Illuminate\Support\Facades\Log;

class ListAgent extends BaseAgent
{
    public function getName(): string
    {
        return 'list';
    }

    public function getLabel(): string
    {
        return __('brain.list.label');
    }

    public function getCapabilities(): array
    {
        return [
            'create_list',
            'clean_list',
            'tag_subscribers',
            'list_stats',
        ];
    }

    /**
     * Create a plan for list operations.
     */
    public function plan(array $intent, User $user, string $knowledgeContext = ''): ?AiActionPlan
    {
        $langInstruction = $this->getLanguageInstruction($user);

        $intentDesc = $intent['intent'];
        $paramsJson = json_encode($intent['parameters'] ?? []);

        $actionsBlock = \App\Services\Brain\Tools\ToolRegistry::promptSection('list');

        $prompt = <<<PROMPT
You are an email list management expert. The user wants:
Intent: {$intentDesc}
Parameters: {$paramsJson}

{$knowledgeContext}

Current user lists:
{$this->getUserListsSummary($user)}

{$langInstruction}

Create an action plan. Respond in JSON:
{
  "title": "plan title",
  "description": "description",
  "steps": [
    {
      "action_type": "type",
      "title": "step title",
      "description": "description",
      "config": {}
    }
  ]
}

{$actionsBlock}
PROMPT;

        try {
            $response = $this->callAi($prompt, ['max_tokens' => 4000, 'temperature' => 0.3], $user, 'list');
            $data = $this->parseJson($response);

            if (!$data || empty($data['steps'])) {
                return null;
            }

            return $this->createPlan(
                $user,
                $intent['intent'] ?? 'list_management',
                $data['title'] ?? __('brain.list.plan_title'),
                $data['description'] ?? null,
                $data['steps']
            );
        } catch (\Exception $e) {
            Log::error('ListAgent plan failed', ['error' => $e->getMessage()]);
            return null;
        }
    }

    /**
     * Execute list management plan.
     */
    public function execute(AiActionPlan $plan, User $user): array
    {
        $steps = $plan->steps()->orderBy('step_order')->get();
        $messages = [];

        foreach ($steps as $step) {
            try {
                $result = $this->executeStep($step, $user);
                $messages[] = $result['message'] ?? "✅ {$step->title}";
            } catch (\Exception $e) {
                $messages[] = "❌ {$step->title}: {$e->getMessage()}";
            }
        }

        return [
            'type' => 'execution_result',
            'message' => __('brain.list.management_done') . "\n\n" . implode("\n", $messages),
        ];
    }

    /**
     * Execute specific list step actions.
     */
    protected function executeStepAction(AiActionPlanStep $step, User $user): array
    {
        return match ($step->action_type) {
            'create_list' => $this->executeCreateList($step, $user),
            'clean_bounced' => $this->executeCleanBounced($step, $user),
            'tag_subscribers' => $this->executeTagSubscribers($step, $user),
            'show_stats' => $this->executeShowStats($step, $user),
            default => $this->failUnknownAction($step),
        };
    }

    /**
     * Advise on list management.
     */
    public function advise(array $intent, User $user, string $knowledgeContext = ''): array
    {
        $listsSummary = $this->getUserListsSummary($user);

        $intentDesc = $intent['intent'];
        $paramsJson = json_encode($intent['parameters'] ?? []);

        $langInstruction = $this->getLanguageInstruction($user);

        $prompt = <<<PROMPT
Advise the user on email list management. Manual mode — provide instructions.

Intent: {$intentDesc}
Parameters: {$paramsJson}

Current lists:
{$listsSummary}

{$knowledgeContext}

{$langInstruction}

Provide specific step-by-step instructions to follow in the NetSendo panel.
PROMPT;

        $response = $this->callAi($prompt, ['max_tokens' => 4000, 'temperature' => 0.5], $user, 'list');

        return [
            'type' => 'advice',
            'message' => $response,
        ];
    }

    // === Step Executors ===

    protected function executeCreateList(AiActionPlanStep $step, User $user): array
    {
        $config = $step->config;

        $list = ContactList::create([
            'user_id' => $user->id,
            'name' => $config['name'] ?? __('brain.list.default_name'),
            'description' => $config['description'] ?? '',
        ]);

        return [
            'status' => 'completed',
            'list_id' => $list->id,
            'message' => __('brain.list.list_created', ['name' => $list->name, 'id' => $list->id]),
        ];
    }

    protected function executeCleanBounced(AiActionPlanStep $step, User $user): array
    {
        $config = $step->config;
        $query = Subscriber::where('user_id', $user->id)
            ->whereIn('status', ['bounced', 'complained']);

        if (isset($config['list_id'])) {
            $this->onlyMembersOf($query, $config['list_id']);
        } else {
            app(ProjectLists::class)->everOnProjectLists($query);
        }

        $count = $query->count();
        $query->update(['status' => 'unsubscribed']);

        return [
            'status' => 'completed',
            'cleaned_count' => $count,
            'message' => __('brain.list.cleaned', ['count' => $count]),
        ];
    }

    protected function executeTagSubscribers(AiActionPlanStep $step, User $user): array
    {
        $config = $step->config;
        $tagName = $config['tag_name'] ?? 'ai-tagged';

        $tag = Tag::firstOrCreate(
            ['name' => $tagName, 'user_id' => $user->id],
            ['name' => $tagName, 'user_id' => $user->id]
        );

        $query = Subscriber::where('user_id', $user->id);
        if (isset($config['list_id'])) {
            $this->onlyMembersOf($query, $config['list_id']);
        } else {
            app(ProjectLists::class)->onProjectLists($query);
        }

        $subscribers = $query->limit(1000)->get();
        $tagged = 0;

        foreach ($subscribers as $subscriber) {
            // Asked of the pivot table: `$subscriber->tags` is the legacy JSON column of the
            // same name (null), not the relation
            $changes = $subscriber->tags()->syncWithoutDetaching([$tag->id]);
            if (!empty($changes['attached'])) {
                $tagged++;
            }
        }

        return [
            'status' => 'completed',
            'tagged_count' => $tagged,
            'message' => __('brain.list.tagged', ['count' => $tagged, 'tag' => $tagName]),
        ];
    }

    protected function executeShowStats(AiActionPlanStep $step, User $user): array
    {
        $config = $step->config;

        if (isset($config['list_id'])) {
            $list = ContactList::where('id', $config['list_id'])
                ->where('user_id', $user->id)
                ->withCount('subscribers')
                ->first();

            if ($list) {
                return [
                    'status' => 'completed',
                    'stats' => [
                        'name' => $list->name,
                        'subscribers' => $list->subscribers_count ?? 0,
                    ],
                    'message' => __('brain.list.stats_list', ['name' => $list->name, 'count' => $list->subscribers_count]),
                ];
            }
        }

        $projectLists = app(ProjectLists::class);
        $lists = $projectLists->ofProject(ContactList::where('user_id', $user->id))->withCount('subscribers')->get();
        // The sum counts a person once per list, also after they left it
        $total = $projectLists->pickingFor($user)
            ? $projectLists->onProjectLists(Subscriber::where('user_id', $user->id))->count()
            : $lists->sum('subscribers_count');

        return [
            'status' => 'completed',
            'stats' => [
                'total_lists' => $lists->count(),
                'total_subscribers' => $total,
            ],
            'message' => __('brain.list.stats_total', ['lists' => $lists->count(), 'subscribers' => $total]),
        ];
    }

    /**
     * Narrow a subscriber query to the members of one list. A subscriber belongs to a list
     * through `contact_list_subscriber`; the `subscribers` table has no list column.
     */
    protected function onlyMembersOf($query, $listId): void
    {
        $query->whereHas('contactLists', fn ($lists) => $lists->where('contact_lists.id', $listId));
    }

    /**
     * Get summary of user's lists for context.
     */
    protected function getUserListsSummary(User $user): string
    {
        $lists = ContactList::where('user_id', $user->id)
            ->withCount('subscribers')
            ->orderByDesc('subscribers_count')
            ->limit(10)
            ->get();

        $projectLists = app(ProjectLists::class);
        $lists = $projectLists->arrange($lists, $user);

        if ($lists->isEmpty()) {
            return __('brain.list.no_lists');
        }

        return $lists->map(function ($list) use ($projectLists) {
            return "- [{$list->id}] {$list->name}: {$list->subscribers_count} subscribers" . $projectLists->suffix($list);
        })->push($projectLists->moreLine())->filter()->join("\n");
    }
}

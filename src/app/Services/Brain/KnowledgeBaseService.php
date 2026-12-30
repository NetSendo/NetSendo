<?php

namespace App\Services\Brain;

use App\Models\KnowledgeEntry;
use App\Models\User;
use App\Services\AI\AiService;
use App\Services\Brain\Knowledge\KnowledgeChunker;
use App\Services\Brain\Knowledge\KnowledgeScope;
use App\Services\Brain\Knowledge\SemanticKnowledgeSearch;
use App\Services\Brain\Projects\CurrentProject;
use App\Services\Brain\Projects\ProjectContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

class KnowledgeBaseService
{
    /** Categories Brain reads for each kind of task (the SILVER way; a small bonus in semantic search). */
    private const CATEGORY_MAP = [
        'campaign' => ['company', 'products', 'brand_voice', 'audience', 'best_practices', 'goals', 'style_preference', 'performance_pattern'],
        'message' => ['brand_voice', 'products', 'company', 'templates', 'audience', 'style_preference', 'performance_pattern'],
        'list' => ['audience', 'products', 'goals'],
        'analysis' => ['insights', 'best_practices', 'goals', 'competitors', 'performance_pattern'],
        'general' => ['company', 'products', 'brand_voice', 'goals'],
    ];

    /** As a project filter: only the entries with no project (null means no filter; ids start at 1). */
    public const NO_PROJECT = 0;

    /** Who the company is and how it speaks: kept in every semantic context of a task that uses them. */
    private const CORE_CATEGORIES = ['brand_voice', 'company', 'style_preference'];

    private const SEMANTIC_CHUNKS = 8;

    private const CORE_ENTRY_CHARS = 1500;

    /** Upper bound of the semantic knowledge context in characters (about 2,500 tokens). */
    private const SEMANTIC_BUDGET = 10000;

    public function __construct(
        protected AiService $aiService,
        protected SemanticKnowledgeSearch $semanticSearch,
    ) {}

    /**
     * Add a knowledge entry manually (from user).
     */
    public function addEntry(
        User $user,
        string $category,
        string $title,
        string $content,
        string $source = 'user',
        ?string $sourceReference = null,
        array $tags = [],
        ?int $projectId = null,
    ): KnowledgeEntry {
        // An unknown category (e.g. one web research made up) would hide the entry from Brain,
        // which reads the knowledge base by category: keep it as a tag instead
        $known = KnowledgeEntry::normalizeCategory($category);
        if ($known !== $category && $category !== '' && !in_array($category, $tags, true)) {
            $tags[] = $category;
        }

        // Without a given project the key stays out, so that the entry gets the project of the running task
        return KnowledgeEntry::create([
            ...($projectId === null ? [] : ['brain_project_id' => $projectId]),
            'user_id' => $user->id,
            'category' => $known,
            'title' => $title,
            'content' => $content,
            'source' => $source,
            'source_reference' => $sourceReference,
            'tags' => $tags,
            'confidence' => $source === 'user' ? 1.0 : 0.7,
            'is_verified' => $source === 'user',
        ]);
    }

    /**
     * Search knowledge base for a user.
     *
     * With the semantic knowledge base (GOLD) entries come by meaning, best first; otherwise,
     * or when it cannot run, by MySQL full-text search and then LIKE. Without a scope the one of
     * the running task is searched. $projectId narrows the result to one project (NO_PROJECT: to
     * the entries without one).
     */
    public function search(User $user, string $query, ?string $category = null, int $limit = 10, ?KnowledgeScope $scope = null, ?int $projectId = null): Collection
    {
        $scope ??= KnowledgeScope::current($user, $query);

        $hits = $this->semanticSearch->search($user->id, $query, $limit, [], 1, $category, $scope, projectId: $projectId);
        if ($hits !== null && $hits->isNotEmpty()) {
            return $hits->pluck('entry')->values();
        }

        return $this->searchByWords($user, $query, $category, $limit, $scope, $projectId);
    }

    /**
     * Passages of the knowledge base that match a query, best first: the matching chunks with the
     * semantic knowledge base (GOLD), otherwise the part of each entry where the words stand.
     * Without a scope the one of the running task is searched.
     *
     * @return Collection<int, array{title: string, text: string}>
     */
    public function passages(User $user, string $query, int $limit = 5, ?KnowledgeScope $scope = null, bool $labelled = false): Collection
    {
        $scope ??= KnowledgeScope::current($user, $query);

        $hits = $this->semanticSearch->search($user->id, $query, $limit, scope: $scope);
        $found = $hits !== null && $hits->isNotEmpty()
            ? $hits->map(fn (array $hit) => ['entry' => $hit['entry'], 'text' => $hit['content']])
            : $this->searchByWords($user, $query, null, $limit, $scope)
                ->map(fn (KnowledgeEntry $entry) => ['entry' => $entry, 'text' => $this->around($entry->content, $query)])
                ->values();

        $labelled = $labelled && $scope->labelled;

        if ($labelled) {
            $this->loadProjects($found->pluck('entry'), $scope);
        }

        return $found->map(fn (array $passage) => [
            'title' => ($labelled ? ProjectContext::label($passage['entry']).' ' : '').$passage['entry']->title,
            'text' => $passage['text'],
        ]);
    }

    /** The part of a text around the first place where a word of the query stands, else its start. */
    private function around(?string $text, string $query): string
    {
        $text = (string) $text;
        $places = [];
        foreach (preg_split('/\s+/u', $query, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            $place = mb_strlen($word) >= 3 ? mb_stripos($text, $word) : false;
            if ($place !== false) {
                $places[] = $place;
            }
        }

        $start = $places === [] ? 0 : max(0, min($places) - 300);

        return ($start > 0 ? '…' : '') . $this->cut(mb_substr($text, $start), KnowledgeChunker::MAX);
    }

    private function searchByWords(User $user, string $query, ?string $category, int $limit, KnowledgeScope $scope, ?int $projectId = null): Collection
    {
        $entries = fn () => $this->ofProject(KnowledgeEntry::forUser($user->id), $projectId)
            ->active()
            ->within($scope)
            ->when($category, fn ($q) => $q->forCategory($category));

        // Try full-text search first
        try {
            $results = $this->bestOf($entries()->search($query), $scope, $limit);
            if ($results->isNotEmpty()) {
                return $results;
            }
        } catch (\Exception $e) {
            // Full-text search may fail, fall back to LIKE
        }

        // Fallback: LIKE search
        return $this->bestOf($entries()->where(function ($q) use ($query) {
            $q->where('title', 'LIKE', "%{$query}%")
              ->orWhere('content', 'LIKE', "%{$query}%");
        }), $scope, $limit);
    }

    /**
     * The best entries of a query; in a project its own come first, then shared ones, then those
     * of the projects named.
     */
    private function bestOf(Builder $query, KnowledgeScope $scope, int $limit): Collection
    {
        if ($scope->everything) {
            return $query->byRelevance()->limit($limit)->get();
        }

        $of = fn (?int $projectId) => $query->clone()->inProject($projectId)->byRelevance()->limit($limit)->get();

        // A scope of only the shared entries has no project: both parts are the same then
        return KnowledgeScope::shareLimit(
            $of($scope->projectId)->concat($of(null))->unique('id'),
            $this->ofNamedProjects($query, $scope),
            $limit,
        );
    }

    /**
     * The best few entries of a query from each other project the text names.
     *
     * @return Collection<int, Collection<int, KnowledgeEntry>> one collection for each project
     */
    private function ofNamedProjects(Builder $query, KnowledgeScope $scope): Collection
    {
        return collect($scope->alsoProjectIds)->map(fn (int $projectId) => $query->clone()
            ->inProject($projectId)
            ->byRelevance()
            ->limit(KnowledgeScope::ENTRIES_PER_NAMED_PROJECT)
            ->get());
    }

    /**
     * Get knowledge context for a specific task type.
     * Returns a formatted string ready to inject into AI prompts.
     *
     * Given the task's text ($query: the user's message, the topic of the e-mail, the goal),
     * the semantic knowledge base (GOLD) supplies the chunks that match it. Otherwise, or when
     * that cannot run, Brain reads the best entries of the task's categories (SILVER).
     *
     * In a project the text starts with the project's block, which has no part in the limits.
     */
    public function getContext(User $user, string $taskType, int $maxEntries = 5, ?string $query = null): string
    {
        $categories = self::CATEGORY_MAP[$taskType] ?? self::CATEGORY_MAP['general'];
        $scope = $this->contextScope($user, $query);

        $knowledge = (filled($query) ? $this->semanticContext($user, $categories, $query, $scope) : null)
            ?? $this->categoryContext($user, $categories, $maxEntries, $scope);

        return $scope->everything ? $knowledge : ProjectContext::block(CurrentProject::get()) . "\n" . $knowledge;
    }

    /**
     * The scope of the running task, in which the project's own voice, company and style replace
     * the shared ones: the model must not get two that contradict each other.
     */
    private function contextScope(User $user, ?string $query): KnowledgeScope
    {
        $scope = KnowledgeScope::current($user, $query);

        return $scope->everything ? $scope : $scope->replacingShared(
            KnowledgeEntry::forUser($user->id)
                ->active()
                ->inProject($scope->projectId)
                ->whereIn('category', self::CORE_CATEGORIES)
                ->distinct()
                ->pluck('category')
                ->all()
        );
    }

    /**
     * The best entries of the task's categories, whole.
     *
     * @param  list<string>  $categories
     */
    private function categoryContext(User $user, array $categories, int $maxEntries, KnowledgeScope $scope): string
    {
        $entries = $this->categoryEntries($user, $categories, $maxEntries, $scope);

        if ($entries->isEmpty()) {
            return '';
        }

        // Record usage
        $entries->each(fn($entry) => $entry->recordUsage());
        $this->loadProjects($entries, $scope);

        // Format for AI context. Whole entries go in, but no longer than SILVER allows: longer
        // ones were written for the semantic knowledge base, which sends only their matching chunks
        $context = "--- KNOWLEDGE BASE ---\n";
        foreach ($entries as $entry) {
            $context .= $this->line($entry, $this->cut($entry->content, KnowledgeEntry::CONTENT_LIMIT), $scope);
        }

        return $context;
    }

    /**
     * In a project the core entries come first, one of each category, so that neither its other
     * entries nor many of one category push out the voice. Then the project's further core
     * entries, its other entries and the other shared ones. The entries of a project named in the
     * text are added on top.
     *
     * @param  list<string>  $categories
     */
    private function categoryEntries(User $user, array $categories, int $maxEntries, KnowledgeScope $scope): Collection
    {
        $query = KnowledgeEntry::forUser($user->id)->active()->within($scope);

        if ($scope->everything) {
            return $this->bestPerCategory($query, $categories)->take($maxEntries);
        }

        $core = array_intersect(self::CORE_CATEGORIES, $categories);
        $own = $query->clone()->inProject($scope->projectId);

        return $this->corePerCategory($query, $core, $scope)
            ->concat($this->bestPerCategory($own, $core))
            ->concat($this->bestPerCategory($own, array_diff($categories, $core)))
            ->concat($this->bestPerCategory($query->clone()->inProject(null), $categories))
            ->unique('id')
            ->take($maxEntries)
            ->concat($this->ofNamedProjects($query->clone()->whereIn('category', $categories), $scope)->collapse());
    }

    /**
     * For each core category the project's best entry, or the best shared one where it has none.
     *
     * @param  array<int, string>  $categories
     */
    private function corePerCategory(Builder $query, array $categories, KnowledgeScope $scope): Collection
    {
        return collect($categories)
            ->map(fn (string $category) => $query->clone()
                ->inProject(in_array($category, $scope->replacedCategories, true) ? $scope->projectId : null)
                ->forCategory($category)
                ->byRelevance()
                ->first())
            ->filter()
            ->values();
    }

    /** @param  array<int, string>  $categories */
    private function bestPerCategory(Builder $query, array $categories): Collection
    {
        return collect($categories)->flatMap(
            fn (string $category) => $query->clone()->forCategory($category)->byRelevance()->limit(3)->get()
        );
    }

    /** The labels need the projects: one query for all of them. */
    private function loadProjects(Collection $entries, KnowledgeScope $scope): void
    {
        if ($scope->labelled) {
            (new EloquentCollection($entries->all()))->loadMissing('project');
        }
    }

    /** One entry, or a part of it, as the model reads it. */
    private function line(KnowledgeEntry $entry, string $text, KnowledgeScope $scope, string $part = ''): string
    {
        $verified = $entry->is_verified ? '✓' : '~';
        $label = $scope->labelled ? ProjectContext::label($entry) . ' ' : '';

        return "[{$verified}] [{$entry->category}] {$label}{$entry->title}{$part}: {$text}\n";
    }

    /**
     * The start of the task's core entries (brand voice, company) and the chunks that match
     * the query; null when semantic search cannot run, so the caller reads by category.
     *
     * @param  list<string>  $categories
     */
    protected function semanticContext(User $user, array $categories, string $query, KnowledgeScope $scope): ?string
    {
        $hits = $this->semanticSearch->search($user->id, $query, self::SEMANTIC_CHUNKS, $categories, scope: $scope, namedOnTop: true);
        if ($hits === null || $hits->isEmpty()) {
            return null;
        }

        $coreCategories = array_values(array_intersect(self::CORE_CATEGORIES, $categories));
        $core = $this->coreEntries($user, $coreCategories, $scope);
        $this->loadProjects($core->concat($hits->pluck('entry')), $scope);

        $context = "--- KNOWLEDGE BASE ---\n";
        $used = collect();

        foreach ($core as $entry) {
            $context .= $this->line($entry, $this->cut($entry->content, self::CORE_ENTRY_CHARS), $scope);
            $used->put($entry->id, $entry);
        }

        $length = mb_strlen($context);
        $isFull = false;

        foreach ($hits as $hit) {
            $entry = $hit['entry'];
            // The start of a core entry is already in
            if ($used->has($entry->id) && $hit['chunk_index'] === 0 && $core->contains('id', $entry->id)) {
                continue;
            }

            $part = $hit['chunks_total'] > 1 ? ' (' . ($hit['chunk_index'] + 1) . "/{$hit['chunks_total']})" : '';
            $line = $this->line($entry, $hit['content'], $scope, $part);

            // The few chunks of a project named in the text are on top of the budget as well
            if (!$scope->names($entry->brain_project_id)) {
                $isFull = $isFull || $length + mb_strlen($line) > self::SEMANTIC_BUDGET;
                if ($isFull) {
                    continue;
                }
                $length += mb_strlen($line);
            }

            $context .= $line;
            $used->put($entry->id, $entry);
        }

        $used->each(fn (KnowledgeEntry $entry) => $entry->recordUsage());

        return $context;
    }

    /**
     * The two best core entries. In a project they are of different categories where it can be,
     * and the project's own go first, so that shared ones never push them out.
     *
     * @param  list<string>  $categories
     */
    private function coreEntries(User $user, array $categories, KnowledgeScope $scope): Collection
    {
        if ($categories === []) {
            return collect();
        }

        $query = KnowledgeEntry::forUser($user->id)->active()->within($scope);

        if ($scope->everything) {
            return $query->whereIn('category', $categories)->byRelevance()->limit(2)->get();
        }

        $rank = fn (KnowledgeEntry $entry) => [$entry->brain_project_id !== null, $entry->is_verified, $entry->confidence, $entry->usage_count];

        return $this->corePerCategory($query, $categories, $scope)
            ->sort(fn (KnowledgeEntry $a, KnowledgeEntry $b) => $rank($b) <=> $rank($a))
            ->concat($query->clone()->inProject($scope->projectId)->whereIn('category', $categories)->byRelevance()->limit(2)->get())
            ->unique('id')
            ->take(2);
    }

    private function cut(?string $text, int $limit): string
    {
        $text = (string) $text;

        return mb_strlen($text) > $limit ? rtrim(mb_substr($text, 0, $limit)) . '…' : $text;
    }

    /**
     * Auto-enrich knowledge base from conversation content.
     * AI extracts useful information and creates knowledge entries.
     */
    public function autoEnrich(User $user, string $conversationContent, ?string $sourceReference = null): array
    {
        // The model assigned to this task in the Brain settings, else the Brain model
        [$integration, $brainModel] = \App\Models\AiBrainSettings::getForUser($user->id)->aiFor('conversation');
        if (!$integration) {
            return [];
        }

        $prompt = <<<PROMPT
You are analyzing a conversation between a user and an AI assistant in the context of email marketing.
Extract NEW information from this conversation that is worth remembering in the knowledge base.

CATEGORIES:
- company: information about the user's company
- products: products, services, offerings
- brand_voice: tone of communication, writing style, preferred phrases
- audience: information about the target audience
- best_practices: conclusions, what works, what doesn't
- insights: data / observations from campaigns
- goals: business goals, KPIs

CONVERSATION:
{$conversationContent}

Respond in JSON as an array of objects:
[
  {"category": "...", "title": "short title", "content": "information content", "tags": ["tag1"]},
  ...
]

If there is no valuable information to extract, respond: []
IMPORTANT: Extract ONLY specific, useful information. Do not repeat general knowledge.
PROMPT;

        try {
            $response = BrainAi::generate(
                $user,
                'kb_auto_enrich',
                AiService::prependDateContext($prompt),
                $integration,
                ['model' => $brainModel, 'max_tokens' => 4000, 'temperature' => 0.3]
            );

            $entries = $this->parseEnrichmentResponse($response);
            $created = [];

            foreach ($entries as $entry) {
                $created[] = $this->addEntry(
                    user: $user,
                    category: $entry['category'],
                    title: $entry['title'],
                    content: $entry['content'],
                    source: 'ai_enrichment',
                    sourceReference: $sourceReference,
                    tags: $entry['tags'] ?? [],
                );
            }

            return $created;
        } catch (\Exception $e) {
            Log::warning('Knowledge auto-enrichment failed', [
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);
            return [];
        }
    }

    /**
     * Extract style preferences from an executed action plan.
     * Called after successful plan execution to learn from user-approved content.
     */
    public function extractStylePreferences(User $user, \App\Models\AiActionPlan $plan): void
    {
        // Only extract from campaign/message plans
        $relevantAgents = ['campaign', 'message'];
        if (!in_array($plan->agent_type, $relevantAgents)) {
            return;
        }

        // Avoid duplicate extractions
        $existing = KnowledgeEntry::forUser($user->id)
            ->active()
            ->forCategory('style_preference')
            ->where('source_reference', 'plan:' . $plan->id)
            ->exists();

        if ($existing) {
            return;
        }

        // Gather plan details
        $steps = $plan->steps->map(fn($s) => [
            'action' => $s->action_type,
            'config' => $s->config,
            'result' => mb_substr(json_encode($s->result ?? [], JSON_UNESCAPED_UNICODE) ?: '', 0, 500),
        ])->toArray();

        $planSummary = json_encode($steps, JSON_UNESCAPED_UNICODE);

        // The model assigned to this task in the Brain settings, else the Brain model
        [$integration, $brainModel] = \App\Models\AiBrainSettings::getForUser($user->id)->aiFor('content_generation');
        if (!$integration) {
            return;
        }

        try {
            $prompt = <<<PROMPT
Analyze this executed marketing plan and extract the user's content preferences and style patterns.

Plan type: {$plan->agent_type}
Title: {$plan->title}
Description: {$plan->description}
Steps: {$planSummary}

Extract specific, reusable observations about:
- Writing tone (formal/casual/humorous)
- Subject line style (short/long, emojis, questions)
- Content structure (paragraphs, bullets, CTA placement)
- Preferred topics or angles
- Any unique patterns

Respond as a single compact paragraph (max 200 words) summarizing the style preferences.
If there's nothing notable to extract, respond with: SKIP
PROMPT;

            $response = BrainAi::generate(
                $user,
                'style_extraction',
                AiService::prependDateContext($prompt),
                $integration,
                ['model' => $brainModel, 'max_tokens' => 500, 'temperature' => 0.3]
            );

            $response = trim($response);
            if ($response === 'SKIP' || strlen($response) < 20) {
                return;
            }

            $this->addEntry(
                user: $user,
                category: 'style_preference',
                title: "Style from: {$plan->title}",
                content: $response,
                source: 'ai_enrichment',
                sourceReference: 'plan:' . $plan->id,
                tags: ['auto_extracted', $plan->agent_type],
            );
        } catch (\Exception $e) {
            Log::warning('Style preference extraction failed', [
                'plan_id' => $plan->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Extract performance patterns from a high-performing campaign snapshot.
     * Called from PerformanceTracker when a campaign performs above benchmark.
     */
    public function extractPerformancePatterns(
        User $user,
        \App\Models\AiPerformanceSnapshot $snapshot,
    ): void {
        // Only extract from above-benchmark campaigns
        $comparison = $snapshot->benchmark_comparison ?? [];
        $isAbove = ($comparison['open_rate'] ?? '') === 'above'
            || ($comparison['click_rate'] ?? '') === 'above';

        if (!$isAbove) {
            return;
        }

        // Avoid duplicate extractions. Only where the new entry would go: another project's is its own
        $existing = KnowledgeEntry::forUser($user->id)
            ->active()
            ->inProject(CurrentProject::liveId())
            ->forCategory('performance_pattern')
            ->where('source_reference', 'snapshot:' . $snapshot->id)
            ->exists();

        if ($existing) {
            return;
        }

        // Build a concise pattern summary without AI (rule-based, fast)
        $parts = [];
        $parts[] = "Campaign: {$snapshot->campaign_name}";
        $parts[] = "Sent: {$snapshot->sent_count}, OR: {$snapshot->open_rate}%, CTR: {$snapshot->click_rate}%";

        if (($comparison['open_rate'] ?? '') === 'above') {
            $parts[] = "Open rate ABOVE benchmark";
        }
        if (($comparison['click_rate'] ?? '') === 'above') {
            $parts[] = "Click rate ABOVE benchmark";
        }

        $lessons = $snapshot->lessons_learned;
        if (!empty($lessons['what_worked'])) {
            $worked = is_array($lessons['what_worked'])
                ? implode('; ', $lessons['what_worked'])
                : $lessons['what_worked'];
            $parts[] = "What worked: {$worked}";
        }

        $content = implode('. ', $parts);

        $this->addEntry(
            user: $user,
            category: 'performance_pattern',
            title: "Top campaign: {$snapshot->campaign_name}",
            content: $content,
            source: 'performance_tracker',
            sourceReference: 'snapshot:' . $snapshot->id,
            tags: ['auto_extracted', 'top_performer'],
        );
    }

    /**
     * Get summary of knowledge base for a user (dashboard widget), of all projects or of one.
     */
    public function getSummary(User $user, ?int $projectId = null): array
    {
        $entries = $this->ofProject(KnowledgeEntry::forUser($user->id), $projectId)->active();

        return [
            'total_entries' => (clone $entries)->count(),
            'verified_entries' => (clone $entries)->verified()->count(),
            'by_category' => (clone $entries)
                ->selectRaw('category, COUNT(*) as count')
                ->groupBy('category')
                ->pluck('count', 'category')
                ->toArray(),
            'recent' => (clone $entries)
                ->orderByDesc('created_at')
                ->limit(5)
                ->get(['id', 'title', 'category', 'source', 'created_at']),
            'most_used' => (clone $entries)
                ->where('usage_count', '>', 0)
                ->orderByDesc('usage_count')
                ->limit(5)
                ->get(['id', 'title', 'category', 'usage_count']),
        ];
    }

    /**
     * Get all entries for a user grouped by category, of all projects or of one. Brain reads
     * only the active ones; the switched-off ones are for the owner, who can switch them on again.
     */
    public function getAllGrouped(User $user, ?int $projectId = null, bool $includeInactive = false): Collection
    {
        return $this->ofProject(KnowledgeEntry::forUser($user->id), $projectId)
            ->when(! $includeInactive, fn (Builder $query) => $query->active())
            ->byRelevance()
            ->get()
            ->groupBy('category');
    }

    /** The filter the owner sets on the list: none, one project, or NO_PROJECT. */
    private function ofProject(Builder $query, ?int $projectId): Builder
    {
        return $projectId === null ? $query : $query->inProject($projectId === self::NO_PROJECT ? null : $projectId);
    }

    /**
     * Parse the AI enrichment response.
     */
    private function parseEnrichmentResponse(string $response): array
    {
        // Try to extract JSON from the response
        $response = trim($response);

        // Remove markdown code blocks if present
        if (preg_match('/```(?:json)?\s*\n?(.*?)\n?```/s', $response, $matches)) {
            $response = $matches[1];
        }

        $data = json_decode($response, true);

        if (!is_array($data)) {
            return [];
        }

        // Validate entries
        $validCategories = array_keys(KnowledgeEntry::CATEGORIES);
        return array_filter($data, function ($entry) use ($validCategories) {
            return isset($entry['category'], $entry['title'], $entry['content'])
                && in_array($entry['category'], $validCategories)
                && strlen($entry['content']) > 10;
        });
    }
}

<?php

namespace App\Services\Brain\Knowledge;

use App\Licensing\Feature;
use App\Models\KnowledgeChunk;
use App\Models\KnowledgeEntry;
use App\Services\LicenseService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Finds the knowledge chunks that match a question (semantic knowledge base, GOLD).
 *
 * MySQL Community cannot compare vectors, so the user's vectors are read in batches and
 * compared in PHP (a dot product of unit vectors is their cosine similarity): about 60 ms
 * for 5,000 chunks. Words that MySQL's full-text index finds in an entry, the task's
 * categories and verified entries add a small bonus, so exact names and numbers still win.
 */
class SemanticKnowledgeSearch
{
    private const CATEGORY_BONUS = 0.02;

    private const VERIFIED_BONUS = 0.01;

    private const KEYWORD_BONUS = 0.04;

    /** Knowledge of the current project goes before shared knowledge that matches about as well. */
    private const PROJECT_BONUS = 0.05;

    /** Chunks looked at from each other project named, also when many others match better. */
    private const NAMED_PROJECT_CANDIDATES = 10;

    /** Chunks scoring below this share of the best chunk are left out. */
    private const RELATIVE_FLOOR = 0.6;

    public function __construct(
        protected KnowledgeEmbedder $embedder,
        protected LicenseService $license,
    ) {}

    /**
     * Chunks matching the question, best first, at most $perEntry from one entry.
     * Null when semantic search cannot run (no GOLD, no embedding provider, nothing embedded
     * yet, the provider failed): the caller then reads the knowledge base the SILVER way.
     *
     * Projects named in the scope give chunks of at most two entries each. Together they get at
     * most half of the limit, or what the others leave free. With $namedOnTop they compete for all
     * places instead, and the best two chunks of each that match well enough are always among the
     * results: those that found no place in the limit come on top of it.
     *
     * @param  list<string>  $categories  categories of the task at hand (a small bonus)
     * @param  KnowledgeScope|null  $scope  null reads everything
     * @param  int|null  $projectId  a filter: only this project's entries, 0 only those without one
     * @return Collection<int, array{entry: KnowledgeEntry, chunk_index: int, chunks_total: int, content: string, score: float}>|null
     */
    public function search(
        int $userId,
        string $query,
        int $limit = 8,
        array $categories = [],
        int $perEntry = 2,
        ?string $category = null,
        ?KnowledgeScope $scope = null,
        bool $namedOnTop = false,
        ?int $projectId = null,
    ): ?Collection {
        $scope ??= new KnowledgeScope;
        $query = trim(mb_substr($query, 0, 2000));
        if ($query === '' || !$this->license->allows(Feature::SemanticKnowledge)) {
            return null;
        }

        try {
            $target = $this->embedder->resolve($userId);
            if (!$target || !KnowledgeChunk::where('user_id', $userId)->where('embedding_model', $target->key())->exists()) {
                return null;
            }

            $queryVector = $this->embedder->embedQuery($target, $query);
        } catch (\Throwable $e) {
            Log::warning('Semantic knowledge search unavailable, using categories', [
                'user_id' => $userId,
                'error' => $e->getMessage(),
            ]);

            return null;
        }

        [$scores, $namedScores] = $this->similarities($userId, $target, $queryVector, $category, $scope, $projectId);
        if ($scores === []) {
            return collect();
        }

        // Bonuses only reorder close results: look at the best few dozen chunks
        arsort($scores);
        $most = max(50, $limit * 6);
        $candidates = array_slice($scores, 0, $most, true);
        // Neither the named projects nor the others may hide each other here
        foreach ($namedScores as $ofProject) {
            arsort($ofProject);
            $candidates += array_slice($ofProject, 0, self::NAMED_PROJECT_CANDIDATES, true);
        }
        if ($namedScores !== []) {
            $candidates += array_slice(array_diff_key($scores, ...array_values($namedScores)), 0, $most, true);
        }
        $chunkRows = KnowledgeChunk::whereIn('id', array_keys($candidates))
            ->get(['id', 'knowledge_entry_id', 'chunk_index'])
            ->keyBy('id');
        $entries = KnowledgeEntry::whereIn('id', $chunkRows->pluck('knowledge_entry_id')->unique())
            ->get()
            ->keyBy('id');
        $keywordHits = $this->keywordHits($userId, $query, $scope);

        $ranked = [];
        foreach ($candidates as $chunkId => $similarity) {
            $row = $chunkRows[$chunkId] ?? null;
            $entry = $row ? ($entries[$row->knowledge_entry_id] ?? null) : null;
            if (!$entry) {
                continue;
            }

            $score = $similarity
                + (in_array($entry->category, $categories, true) ? self::CATEGORY_BONUS : 0)
                + ($entry->is_verified ? self::VERIFIED_BONUS : 0)
                + (isset($keywordHits[$entry->id]) ? self::KEYWORD_BONUS : 0);

            $ranked[] = ['chunk_id' => $chunkId, 'entry' => $entry, 'chunk_index' => $row->chunk_index, 'score' => $score];
        }
        usort($ranked, fn ($a, $b) => $b['score'] <=> $a['score']);

        $picked = $this->pick($this->matches($ranked, $perEntry, $scope), $limit, $scope, $namedOnTop);

        $contents = KnowledgeChunk::whereIn('id', $picked->pluck('chunk_id'))->pluck('content', 'id');
        $totals = KnowledgeChunk::whereIn('knowledge_entry_id', $picked->map(fn ($hit) => $hit['entry']->id)->unique())
            ->where('embedding_model', $target->key())
            ->selectRaw('knowledge_entry_id, COUNT(*) as total')
            ->groupBy('knowledge_entry_id')
            ->pluck('total', 'knowledge_entry_id');

        return $picked->map(fn ($hit) => [
            'entry' => $hit['entry'],
            'chunk_index' => (int) $hit['chunk_index'],
            'chunks_total' => (int) ($totals[$hit['entry']->id] ?? 1),
            'content' => (string) ($contents[$hit['chunk_id']] ?? ''),
            'score' => round($hit['score'], 4),
        ]);
    }

    /**
     * The ranked chunks that match well enough, without those one entry or one named project
     * has too many of.
     *
     * @param  list<array{chunk_id: int, entry: KnowledgeEntry, chunk_index: int, score: float}>  $ranked
     */
    private function matches(array $ranked, int $perEntry, KnowledgeScope $scope): Collection
    {
        // Far weaker matches than the best one are noise, not context
        $floor = ($ranked[0]['score'] ?? 0) * self::RELATIVE_FLOOR;

        $matches = [];
        $perEntryCount = [];
        $namedEntries = [];
        foreach ($ranked as $hit) {
            if ($matches !== [] && $hit['score'] < $floor) {
                break;
            }
            $entryId = $hit['entry']->id;
            if (($perEntryCount[$entryId] ?? 0) >= $perEntry) {
                continue;
            }
            $projectId = $hit['entry']->brain_project_id;
            if ($scope->names($projectId)) {
                $taken = $namedEntries[$projectId] ?? [];
                if (!isset($taken[$entryId]) && count($taken) >= KnowledgeScope::ENTRIES_PER_NAMED_PROJECT) {
                    continue;
                }
                $namedEntries[$projectId][$entryId] = true;
            }
            $perEntryCount[$entryId] = ($perEntryCount[$entryId] ?? 0) + 1;
            $matches[] = $hit;
        }

        return collect($matches);
    }

    /** The matches that are used, best first; search() says which places named projects get. */
    private function pick(Collection $matches, int $limit, KnowledgeScope $scope, bool $namedOnTop): Collection
    {
        $projectOf = fn (array $hit) => $hit['entry']->brain_project_id;
        $isNamed = fn (array $hit) => $scope->names($projectOf($hit));

        if ($namedOnTop) {
            $inside = $matches->take($limit);
            $insideOf = $inside->filter($isNamed)->countBy($projectOf);
            $onTop = $matches->slice($limit)->filter($isNamed)->groupBy($projectOf)->flatMap(
                fn (Collection $hits, int $projectId) => $hits->take(max(0, KnowledgeScope::ENTRIES_PER_NAMED_PROJECT - $insideOf->get($projectId, 0)))
            );
            $picked = $inside->concat($onTop);
        } else {
            [$named, $others] = $matches->partition($isNamed);
            $picked = KnowledgeScope::shareLimit($others, $named->groupBy($projectOf), $limit);
        }

        return $picked->sortByDesc('score')->values();
    }

    /**
     * Cosine similarity of every active chunk in the scope to the question, with the bonus of
     * the current project already in, so that it also counts when the best few dozen are taken.
     *
     * @param  list<float>  $queryVector
     * @return array{array<int, float>, array<int, array<int, float>>} chunk id => similarity, for
     *                                                                 all and for each other project named
     */
    private function similarities(int $userId, EmbeddingTarget $target, array $queryVector, ?string $category, KnowledgeScope $scope, ?int $filter): array
    {
        $dimensions = count($queryVector);
        $scores = [];
        $namedScores = [];

        DB::table('knowledge_chunks')
            ->join('knowledge_entries', 'knowledge_entries.id', '=', 'knowledge_chunks.knowledge_entry_id')
            ->where('knowledge_chunks.user_id', $userId)
            ->where('knowledge_chunks.embedding_model', $target->key())
            ->where('knowledge_chunks.dimensions', $dimensions)
            ->where('knowledge_entries.is_active', true)
            ->when($category, fn ($query) => $query->where('knowledge_entries.category', $category))
            // Chunks hold no project of their own, so a moved entry is found where it now is
            ->when($filter !== null, fn ($query) => $query->where('knowledge_entries.brain_project_id', $filter ?: null))
            ->when(!$scope->everything, fn ($query) => $query->whereIn(
                'knowledge_entries.id',
                KnowledgeEntry::forUser($userId)->within($scope)->select('id'),
            ))
            ->select('knowledge_chunks.id', 'knowledge_chunks.embedding', 'knowledge_entries.brain_project_id')
            ->chunkById(500, function ($rows) use (&$scores, &$namedScores, $queryVector, $dimensions, $scope) {
                foreach ($rows as $row) {
                    $vector = unpack('g*', $row->embedding);
                    $dot = 0.0;
                    for ($i = 0; $i < $dimensions; $i++) {
                        $dot += $queryVector[$i] * $vector[$i + 1];
                    }
                    $projectId = $row->brain_project_id === null ? null : (int) $row->brain_project_id;
                    $isOwn = $projectId !== null && $projectId === $scope->projectId;
                    $scores[$row->id] = $dot + ($isOwn ? self::PROJECT_BONUS : 0);
                    if ($scope->names($projectId)) {
                        $namedScores[$projectId][$row->id] = $dot;
                    }
                }
            }, 'knowledge_chunks.id', 'id');

        return [$scores, $namedScores];
    }

    /**
     * Entries MySQL's full-text index finds for the question (none on other databases).
     *
     * @return array<int, true>
     */
    private function keywordHits(int $userId, string $query, KnowledgeScope $scope): array
    {
        if (DB::getDriverName() !== 'mysql') {
            return [];
        }

        try {
            return KnowledgeEntry::where('user_id', $userId)
                ->active()
                ->within($scope)
                ->whereRaw('MATCH(title, content) AGAINST(? IN NATURAL LANGUAGE MODE)', [$query])
                ->limit(10)
                ->pluck('id')
                ->mapWithKeys(fn ($id) => [$id => true])
                ->all();
        } catch (\Throwable $e) {
            return [];
        }
    }
}

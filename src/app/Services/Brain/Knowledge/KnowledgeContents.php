<?php

namespace App\Services\Brain\Knowledge;

use App\Models\BrainProject;
use App\Models\KnowledgeEntry;
use Illuminate\Support\Collection;

/**
 * The table of contents of the knowledge base: what every project knows, by title. The page of
 * the knowledge base leads the owner with it to the right project.
 */
final class KnowledgeContents
{
    /** Titles shown on the card of one project */
    public const TITLES_ON_PAGE = 4;

    /**
     * Every active project, then the archived ones that still hold entries, then what belongs to
     * no project. Switched-off entries count: they are on the page too.
     *
     * @return array{projects: list<array<string, mixed>>, shared: array<string, mixed>}
     */
    public function of(int $userId): array
    {
        $entries = KnowledgeEntry::forUser($userId)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get(['id', 'brain_project_id', 'category', 'title'])
            ->groupBy(fn (KnowledgeEntry $entry) => (int) $entry->brain_project_id);

        $projects = BrainProject::forUser($userId)
            ->orderByRaw('archived_at is not null')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get(['id', 'name', 'archived_at'])
            ->filter(fn (BrainProject $project) => $project->archived_at === null || $entries->has($project->id))
            ->map(fn (BrainProject $project) => [
                'id' => $project->id,
                'name' => $project->name,
                'archived' => $project->archived_at !== null,
                ...$this->summary($entries->get($project->id, collect())),
            ]);

        return ['projects' => $projects->values()->all(), 'shared' => $this->summary($entries->get(0, collect()))];
    }

    /**
     * @param  Collection<int, KnowledgeEntry>  $entries  the newest first
     * @return array{entries: int, categories: array<string, int>, titles: list<string>}
     */
    private function summary(Collection $entries): array
    {
        return [
            'entries' => $entries->count(),
            // The largest category first; of two as large, the one with the newest entry
            'categories' => $entries->countBy('category')->sortDesc()->all(),
            'titles' => $entries->take(self::TITLES_ON_PAGE)->pluck('title')->all(),
        ];
    }
}

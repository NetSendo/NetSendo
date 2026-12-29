<?php

namespace App\Services\Brain\Knowledge;

use App\Models\User;
use App\Services\Brain\Projects\CurrentProject;
use App\Services\Brain\Projects\ProjectDirectory;
use Illuminate\Support\Collection;

/**
 * Which knowledge the running task reads: everything, or in a project its own entries, the
 * shared ones and those of the projects the task's text names. KnowledgeEntry::within()
 * turns it into a query.
 */
final readonly class KnowledgeScope
{
    /** Another project is named for comparison: it adds to the knowledge and must not fill it. */
    public const ENTRIES_PER_NAMED_PROJECT = 2;

    /**
     * @param  list<int>  $alsoProjectIds  the other projects named in the text
     * @param  bool  $labelled  whether a text for the model says which project an entry is from
     * @param  list<string>  $replacedCategories  categories whose shared entries are left out
     */
    public function __construct(
        public ?int $projectId = null,
        public array $alsoProjectIds = [],
        public bool $everything = true,
        public bool $labelled = false,
        public array $replacedCategories = [],
    ) {}

    /** The scope of the running task. The text is what the task is about. */
    public static function current(User $user, ?string $text = null): self
    {
        $projects = app(ProjectDirectory::class);

        if (! $projects->hasAny($user->id)) {
            return new self;
        }

        // The project may have been deleted since the task started: then the task has none
        $projectId = CurrentProject::liveId();

        if ($projectId === null) {
            return new self(labelled: true);
        }

        $named = filled($text) ? $projects->named($user->id, $text)->pluck('id') : collect();

        return new self($projectId, $named->reject($projectId)->values()->all(), everything: false, labelled: true);
    }

    /** Whether a row belongs to one of the other projects named in the text. */
    public function names(?int $projectId): bool
    {
        return in_array($projectId, $this->alsoProjectIds, true);
    }

    /** @param  list<string>  $categories  categories in which the project has an entry of its own */
    public function replacingShared(array $categories): self
    {
        return new self($this->projectId, $this->alsoProjectIds, $this->everything, $this->labelled, $categories);
    }

    /**
     * The results of an explicit search. The named projects take turns and together get at most
     * half of the places, or what the others leave free.
     *
     * @param  Collection<int, mixed>  $others  results of the current project and shared ones, best first
     * @param  Collection<int, Collection<int, mixed>>  $named  the results of each named project, best first
     */
    public static function shareLimit(Collection $others, Collection $named, int $limit): Collection
    {
        $inTurn = $named
            ->flatMap(fn (Collection $results) => $results->values()->toBase()->map(fn ($result, int $turn) => ['turn' => $turn, 'result' => $result]))
            ->sortBy('turn')
            ->map(fn (array $item) => $item['result'])
            ->take(max(intdiv($limit, 2), $limit - $others->count()));

        return $others->take($limit - $inTurn->count())->concat($inTurn)->values();
    }
}

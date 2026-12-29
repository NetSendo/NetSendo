<?php

namespace App\Services\Brain\Projects;

use App\Models\BrainProject;
use App\Models\ContactList;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * The contact lists as a prompt shows them: the current project's first, with their notes, and
 * the others under the name of their project. It changes what is shown, never what is picked.
 *
 * Bound as scoped. What follows a list's line is kept here and not on the model, where a later
 * save() would try to write it as a column.
 */
final class ProjectLists
{
    /** More lists of one project would crowd the rest of the prompt out. */
    private const MAX_OF_PROJECT = 60;

    private const NOTE_LENGTH = 200;

    /** @var array<int, string> list id => what follows its line */
    private array $suffixes = [];

    private int $leftOut = 0;

    public function __construct(
        private readonly ProjectDirectory $directory,
        private readonly ProjectResources $resources,
    ) {}

    /**
     * @param  Collection<int, ContactList>  $lists  as the site read them, with subscribers_count
     * @return Collection<int, ContactList> the same collection for an account without projects
     */
    public function arrange(Collection $lists, User $user): Collection
    {
        $this->leftOut = 0;

        if (! $this->directory->hasAny($user->id)) {
            return $lists;
        }

        $current = $this->currentProject($user);
        $own = $current ? $this->listsOf($current, $user) : collect();
        $first = $own->take(self::MAX_OF_PROJECT);
        $arranged = $first->concat($lists->whereNotIn('id', $first->pluck('id')->all()))->values();

        // A site that reads every list shows those beyond the limit too
        $this->leftOut = $own->whereNotIn('id', $arranged->pluck('id')->all())->count();

        $holders = $this->resources->projectsOf($user->id, 'list', $arranged->pluck('id')->all());
        $ofCurrent = $own->keyBy('id');

        foreach ($arranged as $list) {
            $mine = $ofCurrent->has($list->id);
            $project = $mine ? $current : ($holders[$list->id] ?? null);

            $this->suffixes[$list->id] = $project
                ? ' [project: '.ProjectContext::printedName($project).']'.($mine ? $this->note($list) : '')
                : '';
        }

        return $arranged;
    }

    /** Empty for a list that did not go through arrange(). */
    public function suffix(ContactList $list): string
    {
        return $this->suffixes[$list->id] ?? '';
    }

    /** How many lists of the current project the last arrange() could not show. */
    public function leftOut(): int
    {
        return $this->leftOut;
    }

    public function moreLine(): string
    {
        return $this->leftOut > 0 ? "(+ {$this->leftOut} more lists of this project not shown)" : '';
    }

    /**
     * Work started for a project that was archived since still belongs to it. A project of
     * another account is none.
     */
    private function currentProject(User $user): ?BrainProject
    {
        $project = CurrentProject::get();

        return $project && (int) $project->user_id === (int) $user->id ? $project : null;
    }

    /** @return Collection<int, ContactList> the largest first; a deleted list is left out */
    private function listsOf(BrainProject $project, User $user): Collection
    {
        return ContactList::where('user_id', $user->id)
            ->whereIn('id', $this->resources->ids($project, 'list'))
            ->withCount('subscribers')
            ->orderByDesc('subscribers_count')
            ->orderBy('id')
            ->get();
    }

    /** The description holds what the owner promised about a list, so the model has to read it. */
    private function note(ContactList $list): string
    {
        // The same cleaning a project's name gets: one line, no square brackets
        $note = rtrim(mb_substr(ProjectContext::printedName((string) $list->description), 0, self::NOTE_LENGTH));

        return $note === '' ? '' : " — note: {$note}";
    }
}

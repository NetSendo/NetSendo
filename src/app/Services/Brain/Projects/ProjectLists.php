<?php

namespace App\Services\Brain\Projects;

use App\Models\BrainProject;
use App\Models\ContactList;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * The contact lists as Brain shows them: the current project's first, with their notes, and the
 * others under the name of their project. It changes what is shown, never what is picked.
 *
 * suffix() and moreLine() are for text only a model reads; the owner gets the translated forms.
 *
 * Bound as scoped. What follows a list's line is kept here and not on the model, where a later
 * save() would try to write it as a column.
 */
final class ProjectLists
{
    /** More lists of one project would crowd the rest of the prompt out. */
    private const MAX_OF_PROJECT = 60;

    private const NOTE_LENGTH = 200;

    /** @var array<int, array{label: string, note: string}> by list id; a list without a project has none */
    private array $labels = [];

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
        $arranged = $first
            ->concat($lists->whereNotIn('id', $first->pluck('id')->all()))
            ->concat($this->makingUp($lists, $own, $user))
            ->values();

        // A site that reads every list shows those beyond the limit too
        $this->leftOut = $own->whereNotIn('id', $arranged->pluck('id')->all())->count();

        $holders = $this->resources->projectsOf($user->id, 'list', $arranged->pluck('id')->all());
        $ofCurrent = $own->keyBy('id');

        foreach ($arranged as $list) {
            $mine = $ofCurrent->has($list->id);
            $project = $mine ? $current : ($holders[$list->id] ?? null);

            if ($project) {
                $this->labels[$list->id] = [
                    'label' => ProjectContext::printedName($project),
                    'note' => $mine ? $this->note($list) : '',
                ];
            } else {
                unset($this->labels[$list->id]);
            }
        }

        return $arranged;
    }

    /** Empty for a list that did not go through arrange(). */
    public function suffix(ContactList $list): string
    {
        $shown = $this->labels[$list->id] ?? null;

        return $shown ? " [project: {$shown['label']}]{$shown['note']}" : '';
    }

    /** Without the note: the owner wrote it and knows it. */
    public function ownerSuffix(ContactList $list): string
    {
        $shown = $this->labels[$list->id] ?? null;

        return $shown ? __('brain.projects.lists.suffix', ['project' => $shown['label']]) : '';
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

    public function ownerMoreLine(): string
    {
        return $this->leftOut > 0 ? trans_choice('brain.projects.lists.more', $this->leftOut) : '';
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

    /**
     * The project's own lists take places among those the site read, and the rest of the account
     * keeps its number: as many of the next largest are added.
     *
     * @param  Collection<int, ContactList>  $lists  as the site read them
     * @param  Collection<int, ContactList>  $own
     * @return Collection<int, ContactList>
     */
    private function makingUp(Collection $lists, Collection $own, User $user): Collection
    {
        $taken = $lists->whereIn('id', $own->pluck('id')->all())->count();

        if ($taken === 0) {
            return collect();
        }

        return ContactList::where('user_id', $user->id)
            ->whereNotIn('id', $lists->pluck('id')->concat($own->pluck('id'))->all())
            ->withCount('subscribers')
            ->orderByDesc('subscribers_count')
            ->orderBy('id')
            ->limit($taken)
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

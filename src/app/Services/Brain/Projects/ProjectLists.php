<?php

namespace App\Services\Brain\Projects;

use App\Models\AbTest;
use App\Models\BrainProject;
use App\Models\ContactList;
use App\Models\Subscriber;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The contact lists as Brain shows them and as it picks them when a request names none.
 *
 * Shown: the current project's first, with their notes, and the others under the name of their
 * project. Picked: only the current project's lists and the people on them. What a request names
 * is used as it is and never comes here.
 *
 * suffix() and moreLine() are for text only a model reads; the owner gets the translated forms.
 *
 * outside() says which lists a request took from beyond the project. It is information only.
 *
 * Bound as scoped. What follows a list's line is kept here and not on the model, where a later
 * save() would try to write it as a column.
 */
final class ProjectLists
{
    /** More lists of one project would crowd the rest of the prompt out. */
    private const MAX_OF_PROJECT = 60;

    private const NOTE_LENGTH = 200;

    /** @var array<int, array{label: string, note: string}> by list id; a list without a project has no label */
    private array $labels = [];

    private int $leftOut = 0;

    /** Whether the lists left out are the current project's, for the words of moreLine(). */
    private bool $leftOutOfProject = true;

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
        $this->leftOutOfProject = true;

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

    /**
     * The lists a model may choose from when it plans work by itself: the current project's, or in
     * general background work all but those of projects that work by themselves. Every one carries
     * its note, because each of them may be written to. Null when the choice is not narrowed.
     *
     * @return ?Collection<int, ContactList> the largest first, with subscribers_count
     */
    public function toChooseFrom(User $user): ?Collection
    {
        if ($this->pickingFor($user)) {
            // Beside no other lists only the project's own are arranged
            return $this->arrange(collect(), $user);
        }

        if (! CurrentProject::inBackground() || ! $this->directory->hasAny($user->id)) {
            return null;
        }

        $free = $this->bySize($user)->whereNotIn('id', $this->skippedNow($user))->get();
        $shown = $free->take(self::MAX_OF_PROJECT)->values();
        $this->leftOut = $free->count() - $shown->count();
        $this->leftOutOfProject = false;

        $holders = $this->resources->projectsOf($user->id, 'list', $shown->pluck('id')->all());

        foreach ($shown as $list) {
            $project = $holders[$list->id] ?? null;
            $this->labels[$list->id] = [
                'label' => $project ? ProjectContext::printedName($project) : '',
                'note' => $this->note($list),
            ];
        }

        return $shown;
    }

    /** Empty for a list that went through neither arrange() nor toChooseFrom(). */
    public function suffix(ContactList $list): string
    {
        $shown = $this->labels[$list->id] ?? null;

        return $shown ? ($shown['label'] === '' ? '' : " [project: {$shown['label']}]").$shown['note'] : '';
    }

    /** Without the note: the owner wrote it and knows it. */
    public function ownerSuffix(ContactList $list): string
    {
        $shown = $this->labels[$list->id] ?? null;

        return ($shown['label'] ?? '') !== '' ? __('brain.projects.lists.suffix', ['project' => $shown['label']]) : '';
    }

    /**
     * The names of the lists a step took, as the owner reads them. A task of no project may take
     * lists of several businesses, so each one says whose it is.
     *
     * @param  Collection<int, ContactList>  $lists
     * @return Collection<int, string>
     */
    public function namesTaken(Collection $lists, User $user): Collection
    {
        if ($this->pickingFor($user)) {
            return $lists->pluck('name');
        }

        return $this->arrange($lists, $user)->map(function (ContactList $list) {
            $shown = $this->labels[$list->id] ?? null;

            return $list->name.(($shown['label'] ?? '') !== '' ? __('brain.projects.lists.taken', ['project' => $shown['label']]) : '');
        });
    }

    /**
     * Those of the lists that are not the current project's, as a plan keeps them. A list of an
     * archived project belongs to none; an id that is no list of the user is left out.
     *
     * @param  int[]  $listIds
     * @return list<string> in English, whatever the locale: ownerLabel() translates them
     */
    public function outside(User $user, array $listIds): array
    {
        $project = $listIds === [] ? null : $this->pickingFor($user);

        if (! $project) {
            return [];
        }

        $others = array_values(array_diff($listIds, $this->resources->ids($project, 'list')));

        if ($others === []) {
            return [];
        }

        $holders = $this->resources->projectsOf($user->id, 'list', $others);

        return ContactList::where('user_id', $user->id)
            ->whereIn('id', $others)
            ->orderBy('id')
            ->get(['id', 'name'])
            ->map(fn (ContactList $list) => $list->name.(isset($holders[$list->id])
                ? ' (project '.ProjectContext::printedName($holders[$list->id]).')'
                : ' (no project)'))
            ->unique()
            ->values()
            ->all();
    }

    /** A label of outside() in the owner's language. */
    public static function ownerLabel(string $label, ?string $locale = null): string
    {
        // The last bracket is ours; the list's name before it may hold a similar one. This check comes
        // first: the other pattern would take "X (project Y) (no project)" for a list X
        if (preg_match('/^(.*) \(no project\)$/su', $label, $parts)) {
            return __('brain.projects.outside_label.none', ['list' => $parts[1]], $locale);
        }

        if (preg_match('/^(.*) \(project (.+)\)$/su', $label, $parts)) {
            return __('brain.projects.outside_label.project', ['list' => $parts[1], 'project' => $parts[2]], $locale);
        }

        return $label;
    }

    /** How many lists of the current project the last arrange() could not show. */
    public function leftOut(): int
    {
        return $this->leftOut;
    }

    public function moreLine(): string
    {
        $whose = $this->leftOutOfProject ? ' of this project' : '';

        return $this->leftOut > 0 ? "(+ {$this->leftOut} more lists{$whose} not shown)" : '';
    }

    public function ownerMoreLine(): string
    {
        return $this->leftOut > 0 ? trans_choice('brain.projects.lists.more', $this->leftOut) : '';
    }

    /**
     * The lists to take when a request names none. Null keeps the caller's own pick from the whole
     * account. An empty collection means there is nothing to take, never "take the account".
     *
     * @return ?Collection<int, ContactList> the largest first, with subscribers_count
     */
    public function defaults(User $user, int $limit): ?Collection
    {
        if ($project = $this->pickingFor($user)) {
            return $this->listsOf($project, $user)->take($limit)->values();
        }

        $skipped = $this->skippedNow($user);

        return $skipped === [] ? null : $this->bySize($user)->whereNotIn('id', $skipped)->limit($limit)->get();
    }

    /**
     * Narrows a query to the people on the current project's lists. Someone who unsubscribed keeps
     * a row on the list and is not on it any more. For every pick of people to write to or to tag
     * (a CRM segment, tag_subscribers and apply_tag), and for every number of people, so that the
     * number Brain reports is the number it can write to.
     *
     * @param  string  $relation  the path from the queried model to its contact lists
     */
    public function onProjectLists(Builder $query, string $relation = 'contactLists'): Builder
    {
        $ids = $this->idsToPickFrom();

        return $ids === null ? $query : $query->whereHas($relation, fn ($lists) => $this->among($ids)($lists)
            ->where('contact_list_subscriber.status', Subscriber::STATUS_ACTIVE));
    }

    /**
     * Also the people who left those lists or bounced on them. Only for clean_bounced and for the
     * numbers of people who left: they are often no longer active on the list.
     */
    public function everOnProjectLists(Builder $query): Builder
    {
        $ids = $this->idsToPickFrom();

        return $ids === null ? $query : $query->whereHas('contactLists', $this->among($ids));
    }

    /**
     * The campaigns of the current project: messages with a list of it. One with lists of two
     * projects is a campaign of both, one with no list a campaign of none.
     */
    public function toProjectLists(Builder $messages): Builder
    {
        $ids = $this->idsToPickFrom();

        return $ids === null ? $messages : $messages->whereHas('contactLists', $this->among($ids));
    }

    /** Narrows a query on contact lists to those of the current project. */
    public function ofProject(Builder $lists): Builder
    {
        $ids = $this->idsToPickFrom();

        return $ids === null ? $lists : $this->among($ids)($lists);
    }

    /**
     * For messages: those addressed to a list of the project, or to no list yet. Brain gives its
     * own drafts their lists only when it sends them.
     */
    public function onProjectListsOrNone(Builder $query): Builder
    {
        $ids = $this->idsToPickFrom();

        return $ids === null ? $query : $query->where(fn (Builder $either) => $either
            ->whereHas('contactLists', $this->among($ids))
            // A deleted list was still an address, maybe of another project
            ->orWhereDoesntHave('contactLists', fn ($lists) => $lists->withTrashed()));
    }

    /**
     * In general background work, leaves out the people on the lists of skippedByGeneralWork().
     * Someone who is on another list too is left out as well: the project's own run writes to them.
     * Any membership counts, also one that ended: leaving out a person too many mails nobody.
     *
     * @param  string  $relation  the path from the queried model to its contact lists
     */
    public function withoutPeopleOfAutonomousProjects(Builder $query, User $user, string $relation = 'contactLists'): Builder
    {
        $skipped = $this->skippedNow($user);

        return $skipped === [] ? $query : $query->whereDoesntHave($relation, $this->among($skipped));
    }

    /**
     * How many people Brain has in reach. In a project each person on its lists once; for the
     * account the sum of the given lists, which counts a person on every list and also after they
     * left it.
     *
     * @param  Collection<int, ContactList>  $lists  with subscribers_count
     */
    public function peopleTotal(User $user, Collection $lists): int
    {
        return $this->pickingFor($user)
            ? $this->onProjectLists(Subscriber::where('user_id', $user->id))->count()
            : (int) $lists->sum('subscribers_count');
    }

    /**
     * The A/B tests on campaigns of the current project, or all of the account. A test on a message
     * with no list yet counts too: Brain's own drafts get their lists only when they are sent.
     */
    public function abTests(User $user): Builder
    {
        return AbTest::forUser($user->id)->when(
            $this->pickingFor($user),
            fn (Builder $tests) => $tests->whereHas('message', fn (Builder $message) => $this->onProjectListsOrNone($message)),
        );
    }

    /** Whom a pick is made from, as a model reads it after a heading; empty for the whole account. */
    public function pickedFrom(User $user): string
    {
        return match (true) {
            $this->pickingFor($user) !== null => " on this project's lists",
            $this->skippedNow($user) !== [] => ' outside the projects that work by themselves',
            default => '',
        };
    }

    /**
     * Projects that work by themselves write to their own lists, so general background work must
     * not write to the same people.
     *
     * @return int[] a list deleted since may still be among them
     */
    public function skippedByGeneralWork(User $user): array
    {
        $projects = $this->directory->active($user->id)->where('autonomous', true);

        return $projects->isEmpty() ? [] : $this->resources->heldBy($user->id, 'list', $projects->pluck('id')->all());
    }

    /** The project the default picks are taken from; null means the whole account. */
    public function pickingFor(User $user): ?BrainProject
    {
        return $this->directory->hasAny($user->id) ? $this->currentProject($user) : null;
    }

    /** @return ?int[] null when nothing is to be narrowed */
    private function idsToPickFrom(): ?array
    {
        $project = CurrentProject::get();

        return $project && $this->directory->hasAny((int) $project->user_id) ? $this->resources->ids($project, 'list') : null;
    }

    /** @return int[] the lists the running task must not pick; empty unless it is general background work */
    public function skippedNow(User $user): array
    {
        return CurrentProject::inBackground() && ! $this->pickingFor($user) ? $this->skippedByGeneralWork($user) : [];
    }

    /** @param  int[]  $ids */
    private function among(array $ids): Closure
    {
        return fn ($lists) => $lists->whereIn('contact_lists.id', $ids);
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
        return $this->bySize($user)->whereIn('id', $this->resources->ids($project, 'list'))->get();
    }

    /** The user's lists, the largest first. */
    private function bySize(User $user): Builder
    {
        return ContactList::where('user_id', $user->id)
            ->withCount('subscribers')
            ->orderByDesc('subscribers_count')
            ->orderBy('id');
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

        return $this->bySize($user)
            ->whereNotIn('id', $lists->pluck('id')->concat($own->pluck('id'))->all())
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

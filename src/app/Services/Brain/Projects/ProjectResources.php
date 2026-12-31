<?php

namespace App\Services\Brain\Projects;

use App\Jobs\RecalculateSaleProjects;
use App\Models\BrainConnection;
use App\Models\BrainProject;
use App\Models\BrainProjectResource;
use App\Models\ContactList;
use App\Models\Mailbox;
use App\Models\PolarProduct;
use App\Models\StripeProduct;
use App\Models\TpayProduct;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Which contact lists, mailboxes, products and tool connections belong to a project.
 *
 * It says what is a project's own and never forbids anything. Bound as scoped: the owners of a
 * type are read once per request or job.
 */
final class ProjectResources
{
    public const TYPES = ['list', 'mailbox', 'stripe_product', 'polar_product', 'tpay_product', 'connection'];

    /** The only type that may belong to several projects: one tool server serves many businesses. */
    private const SHARED = 'connection';

    /** The types that can decide whose a sale is. All of them are soft-deleted. */
    private const SALE_TYPES = ['list', 'stripe_product', 'polar_product', 'tpay_product'];

    /** All have a user_id and a name; the soft-deleted ones are left out by their own scope. */
    private const MODELS = [
        'list' => ContactList::class,
        'mailbox' => Mailbox::class,
        'stripe_product' => StripeProduct::class,
        'polar_product' => PolarProduct::class,
        'tpay_product' => TpayProduct::class,
        'connection' => BrainConnection::class,
    ];

    /** Which number of a project each type is part of. */
    private const COUNTED_AS = [
        'list' => 'lists',
        'mailbox' => 'mailboxes',
        'stripe_product' => 'offers',
        'polar_product' => 'offers',
        'tpay_product' => 'offers',
        'connection' => 'tools',
    ];

    /** @var array<int, array<string, array<int, int>>> user => type => resource id => project id */
    private array $holders = [];

    public function __construct(private readonly ProjectDirectory $directory) {}

    /** @return int[] as stored: a resource deleted since may still be among them */
    public function ids(BrainProject $project, string $type): array
    {
        $this->ensureKnown($type);

        return $this->assigned($project)[$type];
    }

    /** @return array<string, int[]> the stored ids of every type */
    public function assigned(BrainProject $project): array
    {
        $rows = BrainProjectResource::where('brain_project_id', $project->id)
            ->orderBy('resource_id')
            ->get(['resource_type', 'resource_id'])
            ->groupBy('resource_type');

        return collect(self::TYPES)
            ->mapWithKeys(fn (string $type) => [$type => $rows->get($type, collect())->pluck('resource_id')->all()])
            ->all();
    }

    /**
     * assigned() without what has been deleted since, for a client: such an id matches no option
     * and cannot be unticked. The stored assignment stays.
     *
     * @return array<string, int[]>
     */
    public function assignedExisting(BrainProject $project): array
    {
        return collect($this->assigned($project))
            ->map(fn (array $ids, string $type) => $ids === []
                ? []
                : array_values(array_intersect($ids, $this->owned((int) $project->user_id, $type, $ids))))
            ->all();
    }

    /**
     * Makes these the project's resources of one type. Ids that are not the user's are dropped.
     *
     * A deleted list or product stays where it is: it is in no picker, so a save cannot mean to
     * take it away, and the money it earned before stays with the business that earned it.
     */
    public function sync(BrainProject $project, string $type, array $ids): void
    {
        $this->ensureKnown($type);
        $userId = (int) $project->user_id;

        $changed = false;

        $this->writing($project, function () use ($project, $type, $ids, $userId, &$changed) {
            $ids = $this->owned($userId, $type, $ids);
            $removed = 0;

            if ($type !== self::SHARED) {
                $removed += BrainProjectResource::where('user_id', $userId)
                    ->where('resource_type', $type)
                    ->whereIn('resource_id', $ids)
                    ->where('brain_project_id', '!=', $project->id)
                    ->delete();
            }

            $removed += BrainProjectResource::where('brain_project_id', $project->id)
                ->where('resource_type', $type)
                ->whereNotIn('resource_id', $ids)
                ->when(in_array($type, self::SALE_TYPES, true), fn (Builder $query) => $query->whereNotIn(
                    'resource_id',
                    self::MODELS[$type]::onlyTrashed()->where('user_id', $userId)->select('id'),
                ))
                ->delete();

            $added = array_diff($ids, $this->ids($project, $type));
            $this->add($project, $type, $added);

            $changed = $removed > 0 || $added !== [];
        });

        // The history of sales follows what was assigned
        if ($changed && in_array($type, self::SALE_TYPES, true)) {
            RecalculateSaleProjects::queueFor($userId);
        }
    }

    /** Gives the project a resource that no project holds yet; one that is held stays where it is. */
    public function claim(BrainProject $project, string $type, int $id): void
    {
        $this->ensureKnown($type);
        $userId = (int) $project->user_id;

        $this->writing($project, function () use ($project, $type, $id, $userId) {
            $held = BrainProjectResource::where('user_id', $userId)
                ->where('resource_type', $type)
                ->where('resource_id', $id)
                ->exists();

            if (! $held) {
                $this->add($project, $type, $this->owned($userId, $type, [$id]));
            }
        });
    }

    /** The active project a resource belongs to. A connection has no single one. */
    public function projectOf(int $userId, string $type, int $id): ?BrainProject
    {
        return $this->projectsOf($userId, $type, [$id])[$id] ?? null;
    }

    /** @return array<int, BrainProject> resource id => its active project; the others are left out */
    public function projectsOf(int $userId, string $type, array $ids): array
    {
        $this->ensureKnown($type);

        if ($type === self::SHARED) {
            return [];
        }

        $holders = $this->holdersOf($userId, $type);

        // Asked of the directory every time, so a project archived or renamed meanwhile is never stale
        return collect($ids)
            ->mapWithKeys(fn ($id) => [(int) $id => $this->directory->find($userId, $holders[(int) $id] ?? null)])
            ->filter()
            ->all();
    }

    /**
     * The resources that any of these projects holds, however many projects in one read.
     *
     * @param  int[]  $projectIds
     * @return int[] as stored: a resource deleted since may still be among them
     */
    public function heldBy(int $userId, string $type, array $projectIds): array
    {
        $this->ensureKnown($type);

        if ($type === self::SHARED) {
            throw new InvalidArgumentException("A {$type} may belong to several projects");
        }

        return array_keys(array_intersect($this->holdersOf($userId, $type), $projectIds));
    }

    /**
     * What probably belongs to a project of this name. No model is asked, and what a project
     * already holds is left out.
     *
     * @return array<string, int[]> by type, without the connections
     */
    public function suggest(User $user, string $name, array $aliases): array
    {
        $needles = $this->needles([$name, ...$aliases]);
        $free = fn (string $type) => $this->owns($user->id, $type)->whereNotIn('id', BrainProjectResource::query()
            ->where('user_id', $user->id)
            ->where('resource_type', $type)
            ->select('resource_id'))->orderBy('id');
        $named = fn (Collection $rows, string ...$fields) => $rows->filter(
            fn (Model $row) => $this->mentions($needles, array_map(fn (string $field) => $row->getAttribute($field), $fields)),
        );

        $lists = $named($free('list')->get(['id', 'name', 'default_mailbox_id', 'broadcast_mailbox_id']), 'name');

        $mailboxes = $free('mailbox')->get(['id', 'from_email', 'from_name']);
        $ofLists = $lists->flatMap(fn (ContactList $list) => [$list->default_mailbox_id, $list->broadcast_mailbox_id])->filter()->all();
        $mailboxes = $named($mailboxes, 'from_email', 'from_name')->concat($mailboxes->whereIn('id', $ofLists))->unique('id')->sortBy('id');

        $suggested = ['list' => $lists, 'mailbox' => $mailboxes];

        foreach (['stripe_product', 'polar_product', 'tpay_product'] as $type) {
            $suggested[$type] = $named($free($type)->get(['id', 'name']), 'name');
        }

        return array_map(fn (Collection $rows) => $rows->pluck('id')->values()->all(), $suggested);
    }

    /**
     * Everything the user could give the project, by type.
     * `project` names the other project that holds it, archived or not; a connection may name several.
     *
     * @return array<string, list<array{id: int, name: string, detail: string, project: ?string, default?: bool}>>
     */
    public function options(BrainProject $project): array
    {
        $userId = (int) $project->user_id;

        $holders = BrainProjectResource::query()
            ->join('brain_projects', 'brain_projects.id', '=', 'brain_project_resources.brain_project_id')
            ->where('brain_project_resources.user_id', $userId)
            ->where('brain_project_id', '!=', $project->id)
            ->orderBy('brain_projects.name')
            ->get(['resource_type', 'resource_id', 'brain_projects.name as holder'])
            ->groupBy(['resource_type', 'resource_id']);

        $options = [];

        foreach (self::TYPES as $type) {
            $options[$type] = $this->owns($userId, $type)
                ->when($type === 'list', fn (Builder $query) => $query->withCount([
                    'subscribers' => fn ($people) => $people->where('contact_list_subscriber.status', 'active'),
                ]))
                ->orderBy('name')
                ->orderBy('id')
                ->get()
                ->map(fn (Model $row) => [
                    'id' => $row->id,
                    'name' => (string) $row->name,
                    'detail' => $this->detail($row),
                    'project' => $holders->get($type)?->get($row->id)?->pluck('holder')->implode(', '),
                    ...($type === 'mailbox' ? ['default' => $row->id === (int) $project->default_mailbox_id] : []),
                ])
                ->all();
        }

        return $options;
    }

    /**
     * How much belongs to each project, for all of them in one query per type.
     *
     * @param  iterable<BrainProject>  $projects
     * @return array<int, array{lists: int, mailboxes: int, offers: int, tools: int}> by project id
     */
    public function counts(iterable $projects): array
    {
        $ids = Collection::make($projects)->pluck('id');
        $counts = $ids->mapWithKeys(fn (int $id) => [$id => array_fill_keys(array_unique(array_values(self::COUNTED_AS)), 0)])->all();

        foreach (self::MODELS as $type => $model) {
            $numbers = BrainProjectResource::whereIn('brain_project_id', $ids)
                ->where('resource_type', $type)
                ->whereIn('resource_id', $model::query()
                    ->whereColumn('user_id', 'brain_project_resources.user_id')
                    ->select('id'))
                ->groupBy('brain_project_id')
                ->selectRaw('brain_project_id, count(*) as number')
                ->pluck('number', 'brain_project_id');

            foreach ($numbers as $id => $number) {
                $counts[$id][self::COUNTED_AS[$type]] += (int) $number;
            }
        }

        return $counts;
    }

    public function forget(int $userId): void
    {
        unset($this->holders[$userId]);
    }

    /**
     * Two saves at once could give one list to two projects, which no index forbids: the user's
     * projects are locked first, so the second waits for the first.
     *
     * @throws ModelNotFoundException when another request has deleted the project in the meantime
     */
    private function writing(BrainProject $project, callable $write): void
    {
        DB::transaction(function () use ($project, $write) {
            $projects = BrainProject::forUser((int) $project->user_id)->lockForUpdate()->pluck('id');

            if (! $projects->contains($project->id)) {
                throw (new ModelNotFoundException)->setModel(BrainProject::class, $project->id);
            }

            $write();
        });

        $this->forget((int) $project->user_id);
    }

    /** @param  iterable<int>  $ids */
    private function add(BrainProject $project, string $type, iterable $ids): void
    {
        foreach ($ids as $id) {
            BrainProjectResource::create([
                'brain_project_id' => $project->id,
                'user_id' => $project->user_id,
                'resource_type' => $type,
                'resource_id' => $id,
            ]);
        }
    }

    /** @return array<int, int> resource id => project id, archived projects included */
    private function holdersOf(int $userId, string $type): array
    {
        return $this->holders[$userId][$type] ??= BrainProjectResource::where('user_id', $userId)
            ->where('resource_type', $type)
            ->pluck('brain_project_id', 'resource_id')
            ->all();
    }

    private function owns(int $userId, string $type): Builder
    {
        return self::MODELS[$type]::query()->where('user_id', $userId);
    }

    /** @return int[] those of the ids that are the user's and still exist */
    private function owned(int $userId, string $type, array $ids): array
    {
        return array_values(array_intersect($this->owns($userId, $type)->pluck('id')->all(), array_map(intval(...), $ids)));
    }

    /** The second line of an option. */
    private function detail(Model $row): string
    {
        return match (true) {
            $row instanceof ContactList => ($row->type === 'sms' ? 'SMS · ' : '')
                .__('brain.projects.resources.people', ['count' => $row->subscribers_count]),
            $row instanceof Mailbox => (string) $row->from_email,
            $row instanceof BrainConnection => $row->host(),
            default => $row->formatted_price,
        };
    }

    /**
     * @param  array<mixed>  $names
     * @return list<string> folded, without the ones that would be found in any text
     */
    private function needles(array $names): array
    {
        return collect($names)
            ->filter(fn ($name) => is_string($name) && mb_strlen(trim($name)) >= ProjectDirectory::MIN_NAME_LENGTH)
            ->map(fn (string $name) => $this->directory->fold($name))
            // Signs with no Latin form fold to nothing
            ->filter(fn (string $name) => strlen($name) >= ProjectDirectory::MIN_NAME_LENGTH)
            ->unique()
            ->values()
            ->all();
    }

    /** @param  array<?string>  $texts */
    private function mentions(array $needles, array $texts): bool
    {
        foreach ($texts as $text) {
            $text = $this->directory->fold((string) $text);

            foreach ($needles as $needle) {
                if (str_contains($text, $needle)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function ensureKnown(string $type): void
    {
        if (! in_array($type, self::TYPES, true)) {
            throw new InvalidArgumentException("Unknown type of project resource: {$type}");
        }
    }
}

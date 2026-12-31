<?php

namespace App\Http\Controllers;

use App\Jobs\RecalculateSaleProjects;
use App\Licensing\Feature;
use App\Models\AiActionPlan;
use App\Models\AiBrainSettings;
use App\Models\AiGoal;
use App\Models\BrainProject;
use App\Models\Brand;
use App\Models\KnowledgeEntry;
use App\Models\Mailbox;
use App\Models\RevenueEvent;
use App\Models\User;
use App\Services\Brain\Projects\ProjectDirectory;
use App\Services\Brain\Projects\ProjectResources;
use App\Services\Brain\Projects\SendQuota;
use App\Services\LicenseService;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Projects of Brain: the two pages, and the JSON the panel and the public API share.
 *
 * Writes go through the models and ProjectResources only: that clears the caches of a request.
 */
class BrainProjectController extends Controller
{
    private const TABS = ['profile', 'knowledge', 'resources', 'offer', 'tools', 'results'];

    public function __construct(
        private readonly LicenseService $license,
        private readonly ProjectResources $resources,
    ) {}

    /** GET /brain/projects */
    public function page(Request $request): Response
    {
        return Inertia::render('Brain/Projects/Index', [
            'projects' => $this->presented($request),
            ...$this->formOptions($request),
        ]);
    }

    /** GET /brain/projects/{id} */
    public function show(Request $request, int $id): Response
    {
        $tab = $request->query('tab');
        $project = $this->ownProject($request, $id);

        return Inertia::render('Brain/Projects/Show', [
            'project' => self::present($project),
            // Closures: a reload that asks for the project alone does not read them
            'goals' => fn () => $this->activeGoals($project),
            'plans' => fn () => $this->lastPlans($project),
            'tab' => in_array($tab, self::TABS, true) ? $tab : self::TABS[0],
            // Set in the address by the form of a new project
            'suggest' => $request->boolean('suggest'),
            ...$this->formOptions($request),
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        return response()->json(['projects' => $this->presented($request, $request->boolean('active'))]);
    }

    /** GET /api/v1/brain/projects/{id} */
    public function read(Request $request, int $id): JsonResponse
    {
        return response()->json(['project' => self::present($this->ownProject($request, $id))]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);
        $this->ensureBackgroundWorkAllowed($data);

        $userId = $request->user()->id;

        $project = $this->saving(new BrainProject([
            'aliases' => [],
            ...$data,
            'user_id' => $userId,
            'sort_order' => (int) BrainProject::forUser($userId)->max('sort_order') + 1,
        ]));

        return response()->json(['project' => self::present($project)], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $project = $this->ownProject($request, $id);
        $data = $this->validated($request, $project);
        $this->ensureBackgroundWorkAllowed($data);

        $this->saving($project->fill($data));

        return response()->json(['project' => self::present($project)]);
    }

    /**
     * What belongs to the project, and what could.
     *
     * The options name every list, mailbox, product and tool server of the account, so over the
     * public API only a key that may assign them gets them.
     */
    public function resources(Request $request, int $id): JsonResponse
    {
        $project = $this->ownProject($request, $id);
        // Put there by ApiKeyAuth, over anything the caller sent under this name
        $maySeeOptions = ! $request->routeIs('api.v1.*') || $request->input('api_key')->hasPermission('brain:write');

        return response()->json([
            'assigned' => $this->resources->assignedExisting($project),
            ...$maySeeOptions ? ['options' => $this->resources->options($project)] : [],
        ]);
    }

    /** A type that is not in the body stays as it is; ids that are not the user's are dropped. */
    public function updateResources(Request $request, int $id): JsonResponse
    {
        $project = $this->ownProject($request, $id);
        $sent = $this->validatedResources($request);

        DB::transaction(function () use ($project, $sent) {
            foreach ($sent as $type => $ids) {
                $this->resources->sync($project, $type, $ids);
            }
        });

        return response()->json([
            'project' => self::present($project),
            'assigned' => $this->resources->assignedExisting($project),
        ]);
    }

    /** What probably belongs to a project of this name, which may not exist yet. */
    public function suggest(Request $request, ProjectDirectory $directory): JsonResponse
    {
        $this->cleanNames($request);
        $userId = $request->user()->id;

        $request->validate([
            'name' => 'required|string|max:'.BrainProject::NAME_MAX,
            'aliases' => 'nullable|array|max:10',
            'aliases.*' => 'string|max:80',
            // What this project holds is left out like everything that is held; only its owner may ask
            'project_id' => ['nullable', function (string $attribute, mixed $value, Closure $fail) use ($directory, $userId) {
                if (! $directory->find($userId, $value)) {
                    $fail('validation.exists')->translate();
                }
            }],
        ], [], $this->fieldNames());

        return response()->json([
            'suggested' => $this->resources->suggest($request->user(), $request->input('name'), $request->input('aliases') ?? []),
        ]);
    }

    public function archive(Request $request, int $id): JsonResponse
    {
        $project = $this->ownProject($request, $id);
        $request->validate(['archived' => 'required|boolean'], [], $this->fieldNames());

        // Archiving twice keeps the first date
        $project->archived_at = $request->boolean('archived') ? ($project->archived_at ?? now()) : null;
        $project->save();

        // The sales of an archived project have none, and come back with it
        if ($project->wasChanged('archived_at')) {
            RecalculateSaleProjects::queueFor($project->user_id);
        }

        return response()->json(['project' => self::present($project)]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $project = $this->ownProject($request, $id);
        $request->validate(['knowledge' => 'sometimes|required|string|in:share,delete'], [], $this->fieldNames());

        DB::transaction(function () use ($request, $project) {
            if ($request->input('knowledge') === 'delete') {
                // Through the model, the same as the endpoint that deletes one entry
                KnowledgeEntry::where('user_id', $project->user_id)
                    ->where('brain_project_id', $project->id)
                    ->get()
                    ->each
                    ->delete();
            }

            // What is left of the knowledge becomes shared through the foreign key
            $project->delete();
        });

        // Its sales may now belong to the project of the campaign that sold them
        RecalculateSaleProjects::queueFor($project->user_id);

        return response()->json(['success' => true]);
    }

    /**
     * A project as the panel and the API get it.
     *
     * @param  array<string, int>|null  $counts  from countsOf(), when they were read for a whole list
     * @param  array<string, mixed>|null  $stats  from statsOf(), likewise; empty leaves the key out
     */
    public static function present(BrainProject $project, ?array $counts = null, ?array $stats = null): array
    {
        $stats ??= self::statsOf(collect([$project]))[$project->id] ?? [];

        return [
            'id' => $project->id,
            'name' => $project->name,
            'aliases' => array_values($project->aliases ?? []),
            'description' => $project->description,
            'rules' => $project->rules,
            // Through the relation: a deleted mailbox leaves its id behind, which no save would accept
            'default_mailbox_id' => $project->defaultMailbox?->id,
            'brand_id' => $project->brand_id === null ? null : (int) $project->brand_id,
            'autonomous' => $project->autonomous,
            'archived' => $project->archived_at !== null,
            'counts' => $counts ?? self::countsOf(collect([$project]))[$project->id],
            ...($stats ? ['stats' => $stats] : []),
        ];
    }

    /**
     * What the projects of one user have sold and sent. One read for the money of all of them,
     * two for the sends of each. An archived project has no figures: it holds no sale and no list
     * of its own while it is archived.
     *
     * @param  Collection<int, BrainProject>  $projects
     * @return array<int, array<string, mixed>> by project id
     */
    private static function statsOf(Collection $projects): array
    {
        $active = $projects->whereNull('archived_at');

        if ($active->isEmpty()) {
            return [];
        }

        $user = User::findOrFail($active->first()->user_id);
        // As PreSendSafetyService reads it: nothing above zero means no limit
        $limit = (int) (AiBrainSettings::getForUser($user->id)->getStrategyForAgent('campaign')['max_sends_per_week'] ?? 5);

        // The same rows as the revenue of BrainController::kpi: sales and refunds, no licence asked
        $money = RevenueEvent::visibleTo($user)
            ->money()
            ->recent(30)
            ->whereIn('brain_project_id', $active->pluck('id'))
            ->groupBy('brain_project_id', 'currency')
            ->orderBy('currency')
            ->selectRaw('brain_project_id, currency, sum(amount) as total, sum(case when kind = ? then 1 else 0 end) as sales', [RevenueEvent::KIND_SALE])
            ->toBase()
            ->get()
            ->groupBy('brain_project_id');

        $quota = app(SendQuota::class);

        return $active->mapWithKeys(function (BrainProject $project) use ($money, $quota, $user, $limit) {
            $rows = $money->get($project->id, collect());

            return [$project->id => [
                'revenue_30d' => $rows->map(fn (object $row) => [
                    'currency' => $row->currency,
                    'amount' => round((int) $row->total / 100, 2),
                ])->values()->all(),
                'sales_30d' => (int) $rows->sum('sales'),
                'sends_this_week' => $quota->sentThisWeek($user, $project),
                'sends_limit' => $limit > 0 ? $limit : null,
            ]];
        })->all();
    }

    /** @return list<array{id: int, title: string, progress: int}> */
    private function activeGoals(BrainProject $project): array
    {
        return AiGoal::forUser($project->user_id)
            ->active()
            ->inProject($project->id)
            ->latest()
            ->orderByDesc('id')
            ->get(['id', 'title', 'progress_percent'])
            ->map(fn (AiGoal $goal) => ['id' => $goal->id, 'title' => $goal->title, 'progress' => (int) $goal->progress_percent])
            ->all();
    }

    /** @return list<array{id: int, title: ?string, status: string, created_at: ?string}> the newest first */
    private function lastPlans(BrainProject $project): array
    {
        return AiActionPlan::forUser($project->user_id)
            ->inProject($project->id)
            ->latest()
            ->orderByDesc('id')
            ->limit(5)
            ->get(['id', 'title', 'intent', 'status', 'created_at'])
            ->map(fn (AiActionPlan $plan) => [
                'id' => $plan->id,
                'title' => $plan->title ?: $plan->intent,
                'status' => $plan->status,
                'created_at' => $plan->created_at?->toIso8601String(),
            ])
            ->all();
    }

    /**
     * The numbers of these projects of one user, in as many queries for ten as for one.
     *
     * @param  Collection<int, BrainProject>  $projects
     * @return array<int, array<string, int>> by project id
     */
    private static function countsOf(Collection $projects): array
    {
        $knowledge = KnowledgeEntry::where('user_id', $projects->first()?->user_id)
            ->whereIn('brain_project_id', $projects->pluck('id'))
            ->groupBy('brain_project_id')
            ->selectRaw('brain_project_id, count(*) as number')
            ->pluck('number', 'brain_project_id');

        return collect(app(ProjectResources::class)->counts($projects))
            ->map(fn (array $counts, int $id) => ['knowledge' => (int) $knowledge->get($id, 0), ...$counts])
            ->all();
    }

    /** This user's project, or 404. */
    private function ownProject(Request $request, int $id): BrainProject
    {
        return BrainProject::forUser($request->user()->id)->findOrFail($id);
    }

    private function presented(Request $request, bool $activeOnly = false): array
    {
        $projects = BrainProject::forUser($request->user()->id)
            ->when($activeOnly, fn ($query) => $query->active())
            ->with('defaultMailbox:id')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();
        $counts = self::countsOf($projects);
        $stats = self::statsOf($projects);

        return $projects->map(fn (BrainProject $project) => self::present($project, $counts[$project->id], $stats[$project->id] ?? []))->all();
    }

    /** What the project form offers to choose from. */
    private function formOptions(Request $request): array
    {
        $userId = $request->user()->id;

        return [
            'mailboxes' => Mailbox::where('user_id', $userId)
                ->orderBy('name')
                ->get(['id', 'name', 'from_email'])
                ->map(fn (Mailbox $mailbox) => $mailbox->only(['id', 'name', 'from_email']))
                ->all(),
            'brands' => Brand::where('user_id', $userId)
                ->with('logo:id,stored_path')
                ->orderBy('name')
                ->get()
                ->map(fn (Brand $brand) => ['id' => $brand->id, 'name' => $brand->name, 'logo_url' => $brand->logo?->url])
                ->all(),
        ];
    }

    /**
     * The fields that were sent, cleaned and checked. With no project, a new one is being made.
     */
    private function validated(Request $request, ?BrainProject $project = null): array
    {
        $userId = $request->user()->id;

        $this->cleanNames($request);

        $request->validate([
            'name' => [
                ...($project ? ['sometimes'] : []),
                'required', 'string', 'max:'.BrainProject::NAME_MAX,
                function (string $attribute, mixed $value, Closure $fail) use ($userId, $project) {
                    if (is_string($value) && ($this->nameTaken($userId, $value, $project) || $this->isAliasOfAnother($userId, $value, $project))) {
                        $fail('validation.unique')->translate();
                    }
                },
            ],
            'aliases' => 'nullable|array|max:10',
            'aliases.*' => [
                'string', 'min:2', 'max:80',
                function (string $attribute, mixed $value, Closure $fail) use ($userId, $project) {
                    if (is_string($value) && $this->isNameOfAnother($userId, $value, $project)) {
                        $fail('validation.unique')->translate();
                    }
                },
            ],
            'description' => 'nullable|string|max:'.BrainProject::DESCRIPTION_MAX,
            'rules' => 'nullable|string|max:'.BrainProject::RULES_MAX,
            'default_mailbox_id' => [
                'nullable', 'integer',
                Rule::exists('mailboxes', 'id')->where('user_id', $userId)->whereNull('deleted_at'),
            ],
            'brand_id' => ['nullable', 'integer', Rule::exists('brands', 'id')->where('user_id', $userId)],
            'autonomous' => 'nullable|boolean',
        ], [], $this->fieldNames());

        // input(), not the validated array, which may reorder a list
        $data = [];

        foreach (['name', 'aliases', 'description', 'rules', 'default_mailbox_id', 'brand_id', 'autonomous'] as $field) {
            if ($request->has($field)) {
                $data[$field] = $request->input($field);
            }
        }

        if (array_key_exists('aliases', $data)) {
            $data['aliases'] ??= [];
        }

        if (array_key_exists('autonomous', $data)) {
            $data['autonomous'] = $request->boolean('autonomous');
        }

        return $data;
    }

    /** @return array<string, int[]> the types that were sent, each with a plain list of ids */
    private function validatedResources(Request $request): array
    {
        // The body alone: a key of the address is not a type. The first is added by ApiKeyAuth, the
        // others by a form
        $sent = Arr::except($request->post(), ['api_key', '_method', '_token']);
        $errors = [];

        foreach ($sent as $type => $ids) {
            if (! in_array($type, ProjectResources::TYPES, true)) {
                $errors[$type] = __('validation.prohibited', ['attribute' => $type]);
            } elseif (! is_array($ids) || ! array_is_list($ids) || ! collect($ids)->every($this->isId(...))) {
                $errors[$type] = __('brain.projects.resources.ids', ['attribute' => $this->fieldNames()[$type]]);
            }
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return $sent;
    }

    /** The rule "integer" would also take true and 1.0. A form sends numbers as text. */
    private function isId(mixed $value): bool
    {
        return is_int($value) || (is_string($value) && preg_match('/^\d+$/D', $value));
    }

    /** What a refusal calls each field. @return array<string, string> */
    private function fieldNames(): array
    {
        return __('brain.projects.fields');
    }

    private function cleanNames(Request $request): void
    {
        if (is_string($request->input('name'))) {
            $request->merge(['name' => trim($request->input('name'))]);
        }

        if (is_array($request->input('aliases'))) {
            $request->merge(['aliases' => $this->cleanAliases($request->input('aliases'))]);
        }
    }

    /** Trimmed, without empty ones and repeats, as a plain list. Other values are left for validation. */
    private function cleanAliases(array $aliases): array
    {
        return collect($aliases)
            ->map(fn ($alias) => is_string($alias) ? trim($alias) : $alias)
            ->reject(fn ($alias) => $alias === null || $alias === '')
            ->unique(fn ($alias) => is_string($alias) ? mb_strtolower($alias) : serialize($alias))
            ->values()
            ->all();
    }

    /**
     * MySQL's unique index ignores case and accents and SQLite's ignores neither, so the check
     * is made here.
     */
    private function nameTaken(int $userId, string $name, ?BrainProject $except): bool
    {
        return BrainProject::forUser($userId)
            ->when($except, fn ($query) => $query->whereKeyNot($except->id))
            ->pluck('name')
            ->contains(fn (string $other) => $this->plain($other) === $this->plain($name));
    }

    /**
     * A word that is one project's name and another's alias would name both, and recognition would
     * then take neither, without a word. Two projects may share an alias.
     */
    private function isNameOfAnother(int $userId, string $alias, ?BrainProject $except): bool
    {
        return $this->activeOthers($userId, $except)
            ->contains(fn (BrainProject $other) => $this->plain($other->name) === $this->plain($alias));
    }

    /** The other half of isNameOfAnother(). */
    private function isAliasOfAnother(int $userId, string $name, ?BrainProject $except): bool
    {
        return $this->activeOthers($userId, $except)
            ->flatMap(fn (BrainProject $other) => is_array($other->aliases) ? $other->aliases : [])
            ->contains(fn (mixed $alias) => is_string($alias) && $this->plain($alias) === $this->plain($name));
    }

    /** @return Collection<int, BrainProject> the projects recognition can take, without the one that is saved */
    private function activeOthers(int $userId, ?BrainProject $except): Collection
    {
        return app(ProjectDirectory::class)->active($userId)->where('id', '!=', $except?->id);
    }

    /** For comparing names. Only Latin letters lose their accents: other alphabets have no safe plain form. */
    private function plain(string $value): string
    {
        return preg_replace_callback(
            '/\p{Latin}/u',
            fn (array $letter) => Str::ascii($letter[0]),
            mb_strtolower(trim($value)),
        );
    }

    /** Saves the project. A default mailbox that was just chosen and that no project holds becomes its own. */
    private function saving(BrainProject $project): BrainProject
    {
        // The form sends every field, so a mailbox the owner has unticked must not come back with each save
        $chosen = $project->isDirty('default_mailbox_id') ? $project->default_mailbox_id : null;

        $this->writingName(fn () => $project->save());

        if ($chosen !== null) {
            $this->resources->claim($project, 'mailbox', (int) $chosen);
        }

        return $project;
    }

    /**
     * The unique index has the last word on a name: its collation treats more names as equal
     * than nameTaken does, and a second request can write between that check and this one.
     */
    private function writingName(Closure $write): mixed
    {
        try {
            return $write();
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([
                'name' => __('validation.unique', ['attribute' => $this->fieldNames()['name']]),
            ]);
        }
    }

    /**
     * Brain working on a project by itself is background work, refused (402) as in the settings.
     * Switching it off is free.
     */
    private function ensureBackgroundWorkAllowed(array $data): void
    {
        if ($data['autonomous'] ?? false) {
            $this->license->ensureAllows(Feature::BrainAutonomy);
        }
    }
}

<?php

namespace App\Http\Controllers;

use App\Licensing\Feature;
use App\Models\BrainProject;
use App\Models\Brand;
use App\Models\KnowledgeEntry;
use App\Models\Mailbox;
use App\Services\LicenseService;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Projects of Brain: the two pages, and the JSON the panel and the public API share.
 *
 * Writes go through the model only: its events clear the cache of ProjectDirectory.
 */
class BrainProjectController extends Controller
{
    private const TABS = ['profile', 'knowledge', 'resources', 'offer', 'tools', 'results'];

    public function __construct(private readonly LicenseService $license) {}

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

        return Inertia::render('Brain/Projects/Show', [
            'project' => self::present($this->ownProject($request, $id)),
            'tab' => in_array($tab, self::TABS, true) ? $tab : self::TABS[0],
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

        $project = $this->writingName(fn () => BrainProject::create([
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

        $this->writingName(fn () => $project->fill($data)->save());

        return response()->json(['project' => self::present($project)]);
    }

    public function archive(Request $request, int $id): JsonResponse
    {
        $project = $this->ownProject($request, $id);
        $request->validate(['archived' => 'required|boolean']);

        // Archiving twice keeps the first date
        $project->archived_at = $request->boolean('archived') ? ($project->archived_at ?? now()) : null;
        $project->save();

        return response()->json(['project' => self::present($project)]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $project = $this->ownProject($request, $id);
        $request->validate(['knowledge' => 'sometimes|required|string|in:share,delete']);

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

        return response()->json(['success' => true]);
    }

    /** A project as the panel and the API get it. */
    public static function present(BrainProject $project): array
    {
        return [
            'id' => $project->id,
            'name' => $project->name,
            'aliases' => array_values($project->aliases ?? []),
            'description' => $project->description,
            'rules' => $project->rules,
            'default_mailbox_id' => $project->default_mailbox_id === null ? null : (int) $project->default_mailbox_id,
            'brand_id' => $project->brand_id === null ? null : (int) $project->brand_id,
            'autonomous' => $project->autonomous,
            'archived' => $project->archived_at !== null,
            'counts' => [
                'knowledge' => KnowledgeEntry::where('user_id', $project->user_id)
                    ->where('brain_project_id', $project->id)
                    ->count(),
            ],
        ];
    }

    /** This user's project, or 404. */
    private function ownProject(Request $request, int $id): BrainProject
    {
        return BrainProject::forUser($request->user()->id)->findOrFail($id);
    }

    private function presented(Request $request, bool $activeOnly = false): array
    {
        return BrainProject::forUser($request->user()->id)
            ->when($activeOnly, fn ($query) => $query->active())
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get()
            ->map(fn (BrainProject $project) => self::present($project))
            ->all();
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

        if (is_string($request->input('name'))) {
            $request->merge(['name' => trim($request->input('name'))]);
        }

        if (is_array($request->input('aliases'))) {
            $request->merge(['aliases' => $this->cleanAliases($request->input('aliases'))]);
        }

        $request->validate([
            'name' => [
                ...($project ? ['sometimes'] : []),
                'required', 'string', 'max:'.BrainProject::NAME_MAX,
                function (string $attribute, mixed $value, Closure $fail) use ($userId, $project) {
                    if (is_string($value) && $this->nameTaken($userId, $value, $project)) {
                        $fail('validation.unique')->translate();
                    }
                },
            ],
            'aliases' => 'nullable|array|max:10',
            'aliases.*' => 'string|min:2|max:80',
            'description' => 'nullable|string|max:'.BrainProject::DESCRIPTION_MAX,
            'rules' => 'nullable|string|max:'.BrainProject::RULES_MAX,
            'default_mailbox_id' => [
                'nullable', 'integer',
                Rule::exists('mailboxes', 'id')->where('user_id', $userId)->whereNull('deleted_at'),
            ],
            'brand_id' => ['nullable', 'integer', Rule::exists('brands', 'id')->where('user_id', $userId)],
            'autonomous' => 'nullable|boolean',
        ]);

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
     * is made here. Only Latin letters lose their accents: other alphabets have no safe plain form.
     */
    private function nameTaken(int $userId, string $name, ?BrainProject $except): bool
    {
        $fold = fn (string $value) => preg_replace_callback(
            '/\p{Latin}/u',
            fn (array $letter) => Str::ascii($letter[0]),
            mb_strtolower(trim($value)),
        );

        return BrainProject::forUser($userId)
            ->when($except, fn ($query) => $query->whereKeyNot($except->id))
            ->pluck('name')
            ->contains(fn (string $other) => $fold($other) === $fold($name));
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
                'name' => __('validation.unique', ['attribute' => validator([], [])->getDisplayableAttribute('name')]),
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

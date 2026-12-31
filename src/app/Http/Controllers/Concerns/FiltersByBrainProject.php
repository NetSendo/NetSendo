<?php

namespace App\Http\Controllers\Concerns;

use App\Services\Brain\KnowledgeBaseService;
use App\Services\Brain\Projects\ProjectDirectory;
use Closure;
use Illuminate\Contracts\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/** The `project` parameter of the Monitor: an active project of the user, `none`, or absent for everything. */
trait FiltersByBrainProject
{
    /**
     * Only an active project of the user can receive an entry. $current is the one an entry is
     * in already: a form may send it back, also after that project was archived.
     */
    private function activeProject(Request $request, ProjectDirectory $projects, ?int $current = null): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($request, $projects, $current) {
            if ($current !== null && ($value === $current || $value === (string) $current)) {
                return;
            }

            if ($projects->find($request->user()->id, $value) === null) {
                $fail('validation.exists')->translate();
            }
        };
    }

    /** Null for everything, NO_PROJECT for `none`. */
    private function chosenProject(Request $request, ProjectDirectory $projects): ?int
    {
        $project = $request->query('project');

        if ($project === 'none') {
            return KnowledgeBaseService::NO_PROJECT;
        }

        if ($project === null) {
            return null;
        }

        // The value that is used, and not $request->validate(): that one reads the body of a GET first
        Validator::validate(['project' => $project], ['project' => [$this->activeProject($request, $projects)]]);

        return $projects->find($request->user()->id, $project)->id;
    }

    /** Narrows the rows of a list to what chosenProject() gave. */
    private function ofChosenProject(Builder $query, ?int $chosen): Builder
    {
        return $chosen === null ? $query : $query->inProject($chosen === KnowledgeBaseService::NO_PROJECT ? null : $chosen);
    }
}

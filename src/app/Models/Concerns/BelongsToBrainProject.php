<?php

namespace App\Models\Concerns;

use App\Models\BrainProject;
use App\Services\Brain\Projects\CurrentProject;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * For rows that may belong to a project of Brain (column brain_project_id).
 *
 * A new row belongs to the project of the running task. A model whose project is decided
 * another way opts out with `protected bool $projectFromTask = false;` (the trait cannot
 * declare the property itself, PHP would refuse the different default in the model).
 */
trait BelongsToBrainProject
{
    public static function bootBelongsToBrainProject(): void
    {
        static::creating(function (self $model) {
            if (property_exists($model, 'projectFromTask') && ! $model->projectFromTask) {
                return;
            }

            // A given value wins, also null: the writer says the row has no project
            if (! array_key_exists('brain_project_id', $model->getAttributes())) {
                $model->setAttribute('brain_project_id', CurrentProject::liveId());
            }
        });
    }

    // API bodies stay as they were; an endpoint that shows the project adds it by name
    public function initializeBelongsToBrainProject(): void
    {
        $this->mergeHidden(['brain_project_id']);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(BrainProject::class, 'brain_project_id');
    }

    /** Rows of one project; null means the rows with no project. */
    public function scopeInProject($query, ?int $projectId)
    {
        return $query->where($this->qualifyColumn('brain_project_id'), $projectId);
    }

    /**
     * Rows of any of these projects; null among the ids means the rows with no project.
     *
     * @param  array<?int>  $projectIds
     */
    public function scopeInAnyProject($query, array $projectIds)
    {
        $column = $this->qualifyColumn('brain_project_id');

        return $query->where(fn ($any) => $any
            ->whereIn($column, array_filter($projectIds))
            ->when(in_array(null, $projectIds, true), fn ($none) => $none->orWhereNull($column)));
    }
}

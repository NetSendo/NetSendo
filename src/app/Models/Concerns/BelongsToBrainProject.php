<?php

namespace App\Models\Concerns;

use App\Models\BrainProject;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * For rows that may belong to a project of Brain (column brain_project_id).
 */
trait BelongsToBrainProject
{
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
}

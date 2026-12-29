<?php

namespace App\Services\Brain\Projects;

use App\Models\BrainProject;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/** Puts the project of a row, by id and name, into what an endpoint or a page shows of it. */
final class ProjectLabels
{
    /** @param  iterable<Model>  $rows  rows of this user with a brain_project_id */
    public function add(int $userId, iterable $rows): void
    {
        $rows = Collection::make($rows);
        $ids = $rows->pluck('brain_project_id')->filter()->unique();
        // One query for the names, also of archived projects
        $names = $ids->isEmpty() ? collect() : BrainProject::forUser($userId)->whereIn('id', $ids)->pluck('name', 'id');

        foreach ($rows as $row) {
            $row->setAttribute('project_id', $row->brain_project_id);
            $row->setAttribute('project_name', $names->get($row->brain_project_id));
        }
    }
}

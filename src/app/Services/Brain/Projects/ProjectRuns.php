<?php

namespace App\Services\Brain\Projects;

use App\Models\AiBrainSettings;
use App\Models\BrainProject;
use App\Models\User;

/**
 * Which runs one cycle of background work has, and whose goals and calendar each of them continues.
 *
 * A project's switch decides about Brain's own initiative. What the owner planned in a project
 * goes on without it, so every active project is looked after by exactly one run.
 *
 * The switch of general work counts only beside an active project: without one the panel does not
 * show it, and the single run works as it did before projects.
 */
final class ProjectRuns
{
    public function __construct(
        private readonly ProjectDirectory $directory,
    ) {}

    /** @return list<array{project: ?BrainProject, initiative: bool}> the general run first */
    public function for(User $user, AiBrainSettings $settings): array
    {
        $runs = [[
            'project' => null,
            'initiative' => $settings->general_work_enabled || ! $this->directory->hasAny($user->id),
        ]];

        foreach ($this->directory->active($user->id)->where('autonomous', true) as $project) {
            $runs[] = ['project' => $project, 'initiative' => true];
        }

        return $runs;
    }

    /**
     * The projects of the rows a run continues; null among them means the rows of no project.
     * An archived project is in nobody's list, so its goals and its calendar stand still.
     *
     * @return non-empty-list<?int>
     */
    public function looksAfter(User $user, ?BrainProject $run): array
    {
        return $run
            ? [$run->id]
            : [null, ...$this->directory->active($user->id)->where('autonomous', false)->pluck('id')->all()];
    }
}

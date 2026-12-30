<?php

namespace App\Services\Brain\Projects;

use App\Models\BrainProject;

/**
 * The project the running Brain task works for; null means the whole account.
 *
 * Every entry point takes the project from the row it works on and runs the task inside run().
 * Unlike TaskTokenBudget, tasks nest here: an inner run() has its own project (also none) and
 * the outer one comes back after it, so a queue worker never keeps the project of an earlier job.
 */
final class CurrentProject
{
    private static ?BrainProject $project = null;

    private static bool $background = false;

    /**
     * Run $callback for $project. Without $background the task stays as it already was.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public static function run(?BrainProject $project, callable $callback, ?bool $background = null): mixed
    {
        [$previousProject, $previousBackground] = [self::$project, self::$background];

        self::$project = $project;
        self::$background = $background ?? $previousBackground;

        try {
            return $callback();
        } finally {
            self::$project = $previousProject;
            self::$background = $previousBackground;
        }
    }

    /**
     * Like run(), for a stored id. A deleted project runs as none; an archived one as itself,
     * because work that was started for it still belongs to it. A project of another account is
     * not refused here: an id from a request goes through ProjectDirectory::find() and run().
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public static function runId(?int $projectId, callable $callback, ?bool $background = null): mixed
    {
        return self::run($projectId === null ? null : BrainProject::find($projectId), $callback, $background);
    }

    /**
     * Change the project of the running task, for code that learns it half-way. The surrounding
     * run() restores the outer one. A generator body has no run() around it and must swap the
     * returned project back itself, in a finally.
     */
    public static function swap(?BrainProject $project): ?BrainProject
    {
        $previous = self::$project;
        self::$project = $project;

        return $previous;
    }

    public static function get(): ?BrainProject
    {
        return self::$project;
    }

    public static function id(): ?int
    {
        return self::$project?->id;
    }

    /**
     * The id for a new row. A project can be deleted while its task runs, and the foreign key
     * refuses the id of a deleted one: then the rest of the task runs without a project.
     */
    public static function liveId(): ?int
    {
        if (self::$project !== null && ! BrainProject::whereKey(self::$project->id)->exists()) {
            self::$project = null;
        }

        return self::id();
    }

    public static function inBackground(): bool
    {
        return self::$background;
    }
}

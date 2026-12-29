<?php

namespace App\Services\Brain\Projects;

use App\Models\BrainProject;
use App\Models\KnowledgeEntry;

/** What a prompt says about projects. */
final class ProjectContext
{
    /** The project the task works for, without a line break at the end. */
    public static function block(?BrainProject $project): string
    {
        if ($project === null) {
            return '';
        }

        $lines = ["--- PROJECT: {$project->name} ---"];

        if (filled($project->description)) {
            $lines[] = "What it sells and to whom: {$project->description}";
        }
        if (filled($project->rules)) {
            $lines[] = "Rules for this project (they come before the general strategy): {$project->rules}";
        }

        return implode("\n", [...$lines, '--- END PROJECT ---']);
    }

    /** Stands directly before the title of an entry. */
    public static function label(KnowledgeEntry $entry): string
    {
        return $entry->project ? "[project: {$entry->project->name}]" : '[shared]';
    }
}

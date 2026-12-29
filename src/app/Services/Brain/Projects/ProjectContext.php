<?php

namespace App\Services\Brain\Projects;

use App\Models\BrainProject;
use App\Models\KnowledgeEntry;
use Illuminate\Support\Str;

/** What a prompt says about projects. */
final class ProjectContext
{
    /** The project the task works for, without a line break at the end. */
    public static function block(?BrainProject $project): string
    {
        if ($project === null) {
            return '';
        }

        $lines = ['--- PROJECT: '.self::printedName($project).' ---'];

        if (filled($project->description)) {
            $lines[] = "What it sells and to whom: {$project->description}";
        }
        if (filled($project->rules)) {
            $lines[] = "Rules for this project (they come before the general strategy): {$project->rules}";
        }

        return implode("\n", [...$lines, '--- END PROJECT ---']);
    }

    /**
     * A project's name as every prompt prints it: on one line and without square brackets, which
     * would end a label early. The stored name may hold anything.
     */
    public static function printedName(BrainProject|string $project): string
    {
        $name = $project instanceof BrainProject ? (string) $project->name : $project;

        return strtr(Str::squish($name), ['[' => '(', ']' => ')']);
    }

    /** Stands directly before the title of an entry. */
    public static function label(KnowledgeEntry $entry): string
    {
        return $entry->project ? '[project: '.self::printedName($entry->project).']' : '[shared]';
    }
}

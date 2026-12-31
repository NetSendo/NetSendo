<?php

namespace App\Services\Brain\Operator\Internal;

use App\Models\User;
use App\Services\Brain\Knowledge\KnowledgeScope;
use App\Services\Brain\KnowledgeBaseService;
use App\Services\Brain\Projects\ProjectDirectory;

final class SearchKnowledge extends ReadTool
{
    private const LIMIT = 5;

    public function __construct(private KnowledgeBaseService $knowledge, private ProjectDirectory $projects) {}

    public function key(): string
    {
        return 'search_knowledge';
    }

    protected function description(): string
    {
        return 'Searches the knowledge base about the company, its products, prices, rules and tone of voice. '
            .'Gives up to '.self::LIMIT.' passages with the title of their source.';
    }

    protected function arguments(): array
    {
        return ['query' => ['type' => 'string', 'description' => 'What to look for, in a few words']];
    }

    protected function ownerArguments(User $owner): array
    {
        return $this->projects->hasAny($owner->id) ? ['all_projects' => [
            'type' => 'boolean',
            'description' => 'True to search the knowledge of every project, not only of the project of this task and the shared knowledge',
        ]] : [];
    }

    protected function required(): array
    {
        return ['query'];
    }

    public function run(User $owner, array $arguments): string
    {
        $query = $this->text($arguments, 'query');

        if ($query === null) {
            return 'query is required';
        }

        $scope = KnowledgeScope::current($owner, $query);

        // Only a task of a project is narrowed, so only there is something to widen
        if (! $scope->everything && filter_var($arguments['all_projects'] ?? false, FILTER_VALIDATE_BOOL)) {
            $scope = new KnowledgeScope(labelled: true);
        }

        $passages = $this->knowledge->passages($owner, $query, self::LIMIT, $scope, labelled: true);

        return $passages->isEmpty()
            ? self::NOTHING
            : $passages->map(fn (array $passage) => $this->row(['source' => $passage['title'], 'text' => $passage['text']]))->implode("\n");
    }
}

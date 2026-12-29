<?php

namespace App\Services\Brain\Operator\Internal;

use App\Models\User;
use App\Services\Brain\KnowledgeBaseService;

final class SearchKnowledge extends ReadTool
{
    private const LIMIT = 5;

    public function __construct(private KnowledgeBaseService $knowledge) {}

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

        $passages = $this->knowledge->passages($owner, $query, self::LIMIT);

        return $passages->isEmpty()
            ? self::NOTHING
            : $passages->map(fn (array $passage) => $this->row(['source' => $passage['title'], 'text' => $passage['text']]))->implode("\n");
    }
}

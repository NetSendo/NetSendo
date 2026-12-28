<?php

namespace App\Services\Brain\Operator\Internal;

final class InternalTools
{
    /** @var InternalTool[] */
    private array $tools;

    public function __construct(
        FindPerson $findPerson,
        PersonCard $personCard,
        PersonThreads $personThreads,
        SearchKnowledge $searchKnowledge,
        ListOffers $listOffers,
    ) {
        $this->tools = [$findPerson, $personCard, $personThreads, $searchKnowledge, $listOffers];
    }

    /** @return InternalTool[] */
    public function all(): array
    {
        return $this->tools;
    }

    public function find(string $key): ?InternalTool
    {
        return array_find($this->tools, fn (InternalTool $tool) => $tool->key() === $key);
    }
}

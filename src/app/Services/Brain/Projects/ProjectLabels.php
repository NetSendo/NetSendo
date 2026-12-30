<?php

namespace App\Services\Brain\Projects;

use App\Models\AiConversation;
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
        $names = $this->names($userId, $rows);

        foreach ($rows as $row) {
            $row->setAttribute('project_id', $row->brain_project_id);
            $row->setAttribute('project_name', $names->get($row->brain_project_id));
        }
    }

    /**
     * The name alone, as `project`; null for a row with none.
     *
     * @param  iterable<Model>  $rows  rows of this user with a brain_project_id, not saved afterwards
     */
    public function name(int $userId, iterable $rows): void
    {
        $rows = Collection::make($rows);
        $names = $this->names($userId, $rows);

        foreach ($rows as $row) {
            $row->setAttribute('project', $names->get($row->brain_project_id));
        }
    }

    /**
     * Prepares conversations for an answer or a page: without the flags Brain keeps in the context,
     * and with their project unless the reader must not see any.
     *
     * @param  iterable<AiConversation>  $conversations  conversations of this user, not saved afterwards
     */
    public function presentConversations(int $userId, iterable $conversations, bool $withProjects = true): void
    {
        foreach ($conversations as $conversation) {
            $conversation->context = ProjectRecognition::withoutFlags($conversation->context);
        }

        if ($withProjects) {
            $this->addToConversations($userId, $conversations);
        }
    }

    /**
     * Conversations show their project as one value, next to how it was chosen.
     *
     * @param  iterable<AiConversation>  $conversations
     */
    private function addToConversations(int $userId, iterable $conversations): void
    {
        $conversations = Collection::make($conversations);
        $names = $this->names($userId, $conversations);

        foreach ($conversations as $conversation) {
            $id = $conversation->brain_project_id;
            $conversation->setAttribute('project', $names->has($id) ? ['id' => $id, 'name' => $names->get($id)] : null);
            $conversation->makeVisible('project_choice');
        }
    }

    /** One query for the names, also of archived projects. */
    private function names(int $userId, Collection $rows): Collection
    {
        $ids = $rows->pluck('brain_project_id')->filter()->unique();

        return $ids->isEmpty() ? collect() : BrainProject::forUser($userId)->whereIn('id', $ids)->pluck('name', 'id');
    }
}

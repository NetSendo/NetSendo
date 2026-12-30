<?php

namespace App\Services\Brain\Projects;

use App\Models\BrainProject;
use App\Models\Message;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * The weekly send limit: one number, counted apart for the lists of each project and apart for
 * the lists of no project.
 *
 * The recipient lists decide the group, never the conversation, so the limit is the same in the
 * chat and in background work. A list of an archived project is a list of no project.
 */
final class SendQuota
{
    public function __construct(
        private readonly ProjectDirectory $directory,
        private readonly ProjectResources $resources,
    ) {}

    /** What takes a place this week, sent by hand or by Brain. Every count starts here. */
    public function broadcastsThisWeek(User $user): Builder
    {
        return Message::where('user_id', $user->id)
            ->where('type', 'broadcast')
            ->whereIn('status', ['scheduled', 'sent'])
            ->whereBetween('scheduled_at', [now()->startOfWeek(), now()->endOfWeek()]);
    }

    /**
     * The first group of the message that has no place left, in the order of its lists.
     *
     * @return ?array{project: ?BrainProject, sent: int, max: int}
     */
    public function full(User $user, Message $message, int $maxPerWeek): ?array
    {
        foreach ($this->groupsOf($user, $message) as $project) {
            $sent = $this->count($user, $project, $message->id);

            if ($sent >= $maxPerWeek) {
                return ['project' => $project, 'sent' => $sent, 'max' => $maxPerWeek];
            }
        }

        return null;
    }

    /** Null counts the broadcasts to lists of no project, and those with no list at all. */
    public function sentThisWeek(User $user, ?BrainProject $project): int
    {
        return $this->count($user, $project);
    }

    private function count(User $user, ?BrainProject $project, ?int $exceptId = null): int
    {
        // A list that was deleted is gone from the relation, so it puts a message in no project
        $own = fn (Builder $lists) => $lists->where('contact_lists.user_id', $user->id);

        return $this->broadcastsThisWeek($user)
            ->when($exceptId, fn (Builder $query) => $query->where('id', '!=', $exceptId))
            ->where(function (Builder $query) use ($user, $project, $own) {
                if ($project) {
                    $ids = $this->resources->ids($project, 'list');
                    $query->whereHas('contactLists', fn (Builder $lists) => $own($lists)->whereIn('contact_lists.id', $ids));

                    return;
                }

                $held = $this->resources->heldBy($user->id, 'list', $this->directory->active($user->id)->modelKeys());
                $query->whereHas('contactLists', fn (Builder $lists) => $own($lists)->whereNotIn('contact_lists.id', $held))
                    ->orWhereDoesntHave('contactLists', $own);
            })
            ->count();
    }

    /** @return array<int, ?BrainProject> each project of the message's lists once; null is the group of no project */
    private function groupsOf(User $user, Message $message): array
    {
        // The relation as it is in memory: a send sets its audience before it is saved
        $ids = $message->contactLists->where('user_id', $user->id)->pluck('id')->all();
        $projects = $this->resources->projectsOf($user->id, 'list', $ids);
        $groups = [];

        foreach ($ids as $id) {
            $project = $projects[$id] ?? null;
            $groups[$project?->id ?? 0] = $project;
        }

        return array_values($groups ?: [null]);
    }
}

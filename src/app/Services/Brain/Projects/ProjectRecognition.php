<?php

namespace App\Services\Brain\Projects;

use App\Models\AiConversation;
use App\Models\BrainProject;
use App\Models\User;
use InvalidArgumentException;

/**
 * The rules that give a conversation its project.
 *
 * A project chosen by hand never changes by itself. An automatic conversation moves to
 * the project a message is about. What the owner is told is returned as a decision.
 */
final class ProjectRecognition
{
    // Flags kept in the conversation's context until the owner has been told
    public const GONE = 'project_gone';

    public const INHERITED = 'project_inherited';

    public const UNRECOGNISED_TOLD = 'project_unrecognised_told';

    public function __construct(private ProjectDirectory $directory) {}

    /**
     * The owner's own choice: 'auto', 'none' or the id of an active project.
     */
    public function choose(AiConversation $conversation, User $user, int|string $project): void
    {
        if ($project === 'auto') {
            $conversation->project_choice = 'auto';
        } else {
            $chosen = $project === 'none' ? null : ($this->directory->find($user->id, $project)
                ?? throw new InvalidArgumentException('Not an active project of this user.'));

            $conversation->brain_project_id = $chosen?->id;
            $conversation->project_choice = 'manual';

            // Both would speak about a project the owner has just replaced
            $this->dropFlags($conversation, self::GONE, self::INHERITED);
        }

        $conversation->save();
    }

    /**
     * Settle the project of a conversation for one message and save what changed.
     *
     * @param  ?BrainProject  $recognised  the project a model saw in the message
     * @param  bool  $asked  whether a model was asked on this path
     * @return ?ProjectDecision null when projects play no part for this user and conversation
     */
    public function settle(AiConversation $conversation, User $user, ?BrainProject $recognised, bool $asked, string $message): ?ProjectDecision
    {
        if (! $this->directory->hasAny($user->id)
            && $conversation->brain_project_id === null
            && ! isset($conversation->context[self::GONE])) {
            return null;
        }

        [$notice, $otherId, $otherName] = $this->apply($conversation, $user, $recognised, $asked, $message);

        // Any notice already tells the owner where the conversation stands
        if (isset($conversation->context[self::INHERITED])) {
            if ($notice === null && $conversation->brain_project_id !== null) {
                $notice = 'inherited';
            }

            $this->dropFlags($conversation, self::INHERITED);
        }

        // Writes only when something changed
        $conversation->save();

        return new ProjectDecision(
            $this->directory->find($user->id, $conversation->brain_project_id),
            $conversation->project_choice,
            $notice,
            $otherId,
            $otherName,
        );
    }

    /**
     * Called before a project is deleted. The foreign key alone would leave its conversations
     * as "no project, chosen by hand", which the owner never chose.
     */
    public function releaseConversations(BrainProject $project): void
    {
        AiConversation::forUser($project->user_id)
            ->where('brain_project_id', $project->id)
            // By id, because the loop changes the column it filters on
            ->eachById(function (AiConversation $conversation) use ($project) {
                $conversation->brain_project_id = null;
                $conversation->project_choice = 'auto';
                $conversation->context = [...($conversation->context ?? []), self::GONE => $project->name];
                $conversation->save();
            });
    }

    /**
     * @return array{?string, ?int, ?string} the notice and the id and name of the other project
     */
    private function apply(AiConversation $conversation, User $user, ?BrainProject $recognised, bool $asked, string $message): array
    {
        $currentId = $conversation->brain_project_id;
        $current = $this->directory->find($user->id, $currentId);

        if ($currentId !== null && $current === null) {
            $name = (string) BrainProject::forUser($user->id)->find($currentId)?->name;

            $conversation->brain_project_id = null;
            $conversation->project_choice = 'auto';
            $this->dropFlags($conversation, self::GONE);

            return ['gone', null, $name];
        }

        $deleted = $conversation->context[self::GONE] ?? null;

        if ($deleted !== null) {
            $this->dropFlags($conversation, self::GONE);

            if ($current === null) {
                return ['gone', null, (string) $deleted];
            }
        }

        $automatic = $conversation->project_choice === 'auto';

        if (! $asked && $automatic && $current === null) {
            $named = $this->directory->named($user->id, $message);
            $recognised = $named->count() === 1 ? $named->first() : null;
        }

        // Only an active project of this user counts, whoever passed it in
        $recognised = $this->directory->find($user->id, $recognised?->id);
        $other = $recognised !== null && $recognised->id !== $current?->id ? $recognised : null;

        if (! $automatic) {
            return $current !== null && $other !== null ? ['hint', $other->id, $other->name] : [null, null, null];
        }

        if ($other !== null) {
            $conversation->brain_project_id = $other->id;

            return $current === null ? ['adopted', null, null] : ['moved', $current->id, $current->name];
        }

        if ($current === null && empty($conversation->context[self::UNRECOGNISED_TOLD])) {
            $conversation->context = [...($conversation->context ?? []), self::UNRECOGNISED_TOLD => true];

            return ['unrecognised', null, null];
        }

        return [null, null, null];
    }

    private function dropFlags(AiConversation $conversation, string ...$flags): void
    {
        $context = $conversation->context ?? [];
        $kept = array_diff_key($context, array_flip($flags));

        // An untouched context must not look changed
        if (count($kept) !== count($context)) {
            $conversation->context = $kept;
        }
    }
}

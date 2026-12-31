<?php

namespace App\Services\Brain\Projects;

use App\Models\AiConversation;
use App\Models\BrainProject;
use App\Models\User;
use Illuminate\Support\Str;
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

    private const DESCRIPTION_IN_PROMPT = 160;

    public function __construct(private ProjectDirectory $directory) {}

    /**
     * What a prompt that is sent anyway asks about the project of the message. Empty when there is
     * nothing to choose from, or when the owner chose to work without a project.
     */
    public function promptBlock(User $user, AiConversation $conversation): string
    {
        $projects = $this->directory->active($user->id);

        if ($projects->isEmpty() || ($conversation->project_choice === 'manual' && $conversation->brain_project_id === null)) {
            return '';
        }

        $lines = $projects->map(fn (BrainProject $project) => $this->promptLine($project))->implode("\n");
        $current = $this->directory->find($user->id, $conversation->brain_project_id);
        $currentLine = $current ? ProjectContext::printedName($current)." (id {$current->id})" : 'none';

        return <<<TEXT
        PROJECTS of this account (separate businesses of the owner):
        {$lines}
        Current project of this conversation: {$currentLine}
        Add to your JSON: "project_id": the id of the project this message is for, or null.
        Keep the current project unless the message is clearly for another one. Comparing with another project or mentioning it is not a move. A product named only as the tool to work in ("set up an autoresponder in NetSendo for the GAPLI list") is not the project.
        TEXT;
    }

    /** The project a model named; a wrong id counts as none. */
    public function fromAnswer(User $user, mixed $projectId): ?BrainProject
    {
        return $this->directory->find($user->id, $projectId);
    }

    /** The context of a conversation as others may see it: the flags are only for this class. */
    public static function withoutFlags(?array $context): ?array
    {
        return $context === null ? null : array_diff_key($context, array_flip([self::GONE, self::INHERITED, self::UNRECOGNISED_TOLD]));
    }

    /**
     * The owner's own choice: 'auto', 'none' or the id of an active project.
     *
     * @throws InvalidArgumentException when it is none of these now
     */
    public function choose(AiConversation $conversation, User $user, int|string $project): void
    {
        if ($project === 'auto') {
            $conversation->project_choice = 'auto';
        } else {
            // The project may have ended since the request was checked
            $this->directory->forget($user->id);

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
        $this->readAgain($conversation);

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

    /**
     * A model may have worked for a while since both were read, and the project can be archived or
     * deleted meanwhile. Other changes of the conversation stay as they are.
     */
    private function readAgain(AiConversation $conversation): void
    {
        $this->directory->forget($conversation->user_id);

        $stored = AiConversation::whereKey($conversation->getKey())->first(['brain_project_id', 'project_choice', 'context'])?->getAttributes();

        if ($stored !== null) {
            $conversation->setRawAttributes([...$conversation->getAttributes(), ...$stored]);
            $conversation->syncOriginalAttributes(array_keys($stored));
        }
    }

    private function promptLine(BrainProject $project): string
    {
        // A stored row may hold anything as aliases
        $aliases = collect($project->aliases)->filter(fn ($alias) => is_string($alias) && filled($alias))
            ->map(ProjectContext::printedName(...))->implode(', ');
        $description = mb_substr(Str::squish((string) $project->description), 0, self::DESCRIPTION_IN_PROMPT);

        return "- id {$project->id}: ".ProjectContext::printedName($project)
            .($aliases === '' ? '' : " (also: {$aliases})")
            .($description === '' ? '' : " — {$description}");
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

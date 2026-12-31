<?php

namespace App\Services\Brain\Telegram;

use App\Models\AiConversation;
use App\Models\BrainProject;
use App\Models\User;
use App\Services\Brain\ConversationManager;
use App\Services\Brain\Projects\ProjectDirectory;
use App\Services\Brain\Projects\ProjectRecognition;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * The project of a Telegram chat: what /projects, /project and their buttons answer, and which
 * project the other commands work in. The caller sets the user's language first.
 *
 * Every answer is a text for Telegram's Markdown and the buttons to send under it, if any.
 */
final class TelegramProjects
{
    public function __construct(
        private ProjectDirectory $directory,
        private ProjectRecognition $recognition,
        private ConversationManager $conversations,
    ) {}

    /** The project of the chat's conversation; null for the whole account. */
    public function current(User $user): ?BrainProject
    {
        // Without projects no conversation is opened just to learn that there is none
        if (! $this->directory->hasAny($user->id)) {
            return null;
        }

        return $this->projectOf($user, $this->conversation($user));
    }

    /**
     * /projects
     *
     * @return array{string, null}
     */
    public function list(User $user): array
    {
        if (! $this->directory->hasAny($user->id)) {
            return $this->noProjects();
        }

        $currentId = $this->current($user)?->id;
        $lines = $this->directory->active($user->id)
            ->map(fn (BrainProject $project) => ($project->id === $currentId ? '✅ ' : '▫️ ').$this->name($project));

        return [__('brain.projects.telegram.list')."\n".$lines->implode("\n"), null];
    }

    /**
     * /project, with what follows it.
     *
     * @return array{string, ?array}
     */
    public function command(User $user, string $argument): array
    {
        if (! $this->directory->hasAny($user->id)) {
            return $this->noProjects();
        }

        if ($argument === '') {
            return $this->state($user);
        }

        // Before the names, so a project called "auto" or "none" cannot take these two away
        $word = mb_strtolower($argument);

        if ($word !== 'auto' && $word !== 'none') {
            $named = $this->matching($user, $argument);

            if ($named->count() !== 1) {
                return $this->list($user);
            }

            $word = $named->first()->id;
        }

        return $this->choose($user, $word);
    }

    /**
     * A button under /project. Its value is as old as the message it hangs under.
     *
     * @return array{string, ?array}
     */
    public function button(User $user, string $value): array
    {
        if ($value === 'auto' || $value === 'none') {
            return $this->directory->hasAny($user->id) ? $this->choose($user, $value) : $this->noProjects();
        }

        // Also when it was the only project: the press was about that one, so the answer is too
        $project = $this->directory->find($user->id, $value);

        return $project ? $this->choose($user, $project->id) : $this->unavailable($user);
    }

    /** @return array{string, ?array} */
    private function choose(User $user, int|string $project): array
    {
        $conversation = $this->conversation($user);

        try {
            $this->recognition->choose($conversation, $user, $project);
        } catch (InvalidArgumentException) {
            // Ended since it was looked up
            return $this->unavailable($user);
        }

        return [$this->stateText($user, $conversation), null];
    }

    /** @return array{string, array} */
    private function state(User $user): array
    {
        return [$this->stateText($user, $this->conversation($user)), $this->keyboard($user)];
    }

    /**
     * The projects a typed argument means. A name typed whole comes first: the search in a text
     * skips very short names and finds more than one in "Shop outlet".
     *
     * @return Collection<int, BrainProject>
     */
    private function matching(User $user, string $argument): Collection
    {
        $fold = fn (string $name) => mb_strtolower(Str::squish($name));
        $typed = $fold($argument);

        $exact = $this->directory->active($user->id)->filter(fn (BrainProject $project) => collect([$project->name, ...is_array($project->aliases) ? $project->aliases : []])
            ->contains(fn (mixed $name) => is_string($name) && $fold($name) === $typed));

        return $exact->isNotEmpty() ? $exact->values() : $this->directory->named($user->id, $argument);
    }

    /** @return array{string, ?array} */
    private function unavailable(User $user): array
    {
        [$state, $keyboard] = $this->state($user);

        return [
            __('brain.projects.telegram.unavailable')."\n".$state,
            // Nothing to choose from leaves no buttons
            $this->directory->hasAny($user->id) ? $keyboard : null,
        ];
    }

    /** @return array{string, null} */
    private function noProjects(): array
    {
        return [__('brain.projects.telegram.none_yet'), null];
    }

    private function stateText(User $user, AiConversation $conversation): string
    {
        $project = $this->projectOf($user, $conversation);
        $manual = $conversation->project_choice === 'manual';

        if ($project) {
            return __('brain.projects.telegram.'.($manual ? 'state_manual' : 'state_auto_in'), ['name' => $this->name($project)]);
        }

        // A project that has ended leaves its id behind, and the next message turns to automatic
        return __('brain.projects.telegram.'.($manual && $conversation->brain_project_id === null ? 'state_none' : 'state_auto'));
    }

    private function keyboard(User $user): array
    {
        $rows = $this->directory->active($user->id)
            ->map(fn (BrainProject $project) => [['text' => Str::squish($project->name), 'callback_data' => "project:{$project->id}"]])
            ->values()
            ->all();

        $rows[] = [
            ['text' => __('brain.projects.telegram.button_auto'), 'callback_data' => 'project:auto'],
            ['text' => __('brain.projects.telegram.button_none'), 'callback_data' => 'project:none'],
        ];

        return ['inline_keyboard' => $rows];
    }

    private function conversation(User $user): AiConversation
    {
        return $this->conversations->getConversation($user, 'telegram');
    }

    private function projectOf(User $user, AiConversation $conversation): ?BrainProject
    {
        return $this->directory->find($user->id, $conversation->brain_project_id);
    }

    private function name(BrainProject $project): string
    {
        return TelegramBotService::escapeMarkdown(Str::squish($project->name));
    }
}

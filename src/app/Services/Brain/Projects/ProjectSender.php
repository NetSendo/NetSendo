<?php

namespace App\Services\Brain\Projects;

use App\Models\ContactList;
use App\Models\Mailbox;
use App\Models\Message;
use App\Models\User;
use Closure;

/**
 * Which mailbox Brain writes on a message: the sender follows the recipient lists, so mail to one
 * business never leaves under another's address. The project of the running task plays no part.
 *
 * Bound as scoped, like the other project services.
 */
final class ProjectSender
{
    public function __construct(
        private readonly ProjectDirectory $directory,
        private readonly ProjectResources $resources,
    ) {}

    /**
     * Null means: write nothing, the message is sent as it would be without projects.
     *
     * @param  int[]  $listIds  the lists the message goes to
     */
    public function mailboxId(User $user, array $listIds, string $type = Mailbox::TYPE_BROADCAST): ?int
    {
        if ($listIds === [] || ! $this->directory->hasAny($user->id)) {
            return null;
        }

        $listIds = array_values(array_unique(array_map('intval', $listIds)));
        $lists = ContactList::where('user_id', $user->id)->whereIn('id', $listIds)->get();

        // A mailbox on the message overrides a list's own one at send time, so one such list is enough
        if ($lists->count() !== count($listIds) || $lists->contains(fn (ContactList $list) => $this->hasOwnMailbox($list, $type))) {
            return null;
        }

        // Lists of no project or of an archived one are left out here
        $projects = collect($this->resources->projectsOf($user->id, 'list', $listIds));

        if ($projects->count() !== count($listIds) || $projects->unique('id')->count() !== 1) {
            return null;
        }

        $mailboxId = $projects->first()->default_mailbox_id;
        $mailbox = $mailboxId ? Mailbox::where('user_id', $user->id)->active()->find($mailboxId) : null;

        return $mailbox && $mailbox->canSendType($type) && ! $mailbox->hasReachedDailyLimit() ? $mailbox->id : null;
    }

    /**
     * The mailbox a message should carry once Brain addresses it to these lists.
     *
     * Nothing records who wrote a mailbox on a message. One that is exactly the rule's answer for the
     * lists the message has now counts as written by the rule and is decided again, also to none;
     * any other one was somebody's choice and stays.
     *
     * @param  Closure(): int[]  $currentListIds  read only when the answer depends on them
     * @param  int[]  $newListIds
     * @return array{0: ?int, 1: bool} the mailbox, and whether the rule wrote it now
     */
    public function readdress(User $user, Message $message, Closure $currentListIds, array $newListIds): array
    {
        $kept = [$message->mailbox_id, false];

        // An SMS has no mailbox
        if ($message->channel !== 'email' || ! $this->directory->hasAny($user->id)) {
            return $kept;
        }

        if ($message->mailbox_id && (int) $message->mailbox_id !== $this->mailboxId($user, $currentListIds(), $message->type)) {
            return $kept;
        }

        $mailboxId = $this->mailboxId($user, $newListIds, $message->type);

        return [$mailboxId, $mailboxId !== null];
    }

    private function hasOwnMailbox(ContactList $list, string $type): bool
    {
        $default = $list->defaultMailbox;

        if ($default && $default->is_active && $default->canSendType($type)) {
            return true;
        }

        return $type === Mailbox::TYPE_BROADCAST && $list->usableBroadcastMailbox() !== null;
    }
}

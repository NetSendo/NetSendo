<?php

namespace App\Services\Mail\DirectMail;

use App\Models\CrmContact;
use App\Models\Subscriber;
use App\Models\SuppressionList;

/**
 * Whether a person may be written to one-to-one.
 *
 * A deleted person, a person without an e-mail address and a bounced or suppressed address are
 * blocked for everyone. Past that, a human
 * writing from the CRM card (manual) decides for themselves and only gets
 * warnings, while an automated sender (agent) is blocked.
 */
class RecipientPolicy
{
    public const MODE_MANUAL = 'manual';
    public const MODE_AGENT = 'agent';

    public function check(Subscriber $recipient, string $mode): RecipientCheck
    {
        // A queued job restores trashed models too, so someone deleted after
        // queueing still arrives here
        if ($recipient->trashed()) {
            return RecipientCheck::blockedBy(RecipientCheck::DELETED);
        }

        if ($recipient->status === Subscriber::STATUS_BOUNCED) {
            return RecipientCheck::blockedBy(RecipientCheck::BOUNCED);
        }

        // A contact of an SMS list may have no e-mail address: nothing to
        // write to, and nothing the blocklist could know
        if (blank($recipient->email)) {
            return RecipientCheck::blockedBy(RecipientCheck::NO_ADDRESS);
        }

        if (SuppressionList::isSuppressed($recipient->user_id, $recipient->email)) {
            return RecipientCheck::blockedBy(RecipientCheck::SUPPRESSED);
        }

        $concerns = [];

        if ($recipient->display_status !== Subscriber::STATUS_ACTIVE) {
            $concerns[] = RecipientCheck::NOT_ACTIVE;
        }

        if ($recipient->isDoNotContact()) {
            $concerns[] = RecipientCheck::DO_NOT_CONTACT;
        }

        // Only an explicit manual mode gets warnings — any other is held to
        // the agent's rules
        if ($mode !== self::MODE_MANUAL) {
            if ($concerns !== []) {
                return RecipientCheck::blockedBy($concerns[0]);
            }

            if (CrmContact::onlyTrashed()->where('subscriber_id', $recipient->id)->exists()) {
                return RecipientCheck::blockedBy(RecipientCheck::CRM_CONTACT_DELETED);
            }

            return RecipientCheck::allowed();
        }

        if (!$recipient->contactLists()->wherePivot('status', Subscriber::STATUS_ACTIVE)->exists()) {
            $concerns[] = RecipientCheck::NO_ACTIVE_SUBSCRIPTION;
        }

        return RecipientCheck::allowed($concerns);
    }
}

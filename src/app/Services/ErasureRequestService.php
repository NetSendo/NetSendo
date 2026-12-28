<?php

namespace App\Services;

use App\Jobs\SweepErasedPerson;
use App\Models\ErasureRequest;
use App\Models\Mailbox;
use App\Models\Notification;
use App\Models\Subscriber;
use App\Models\User;
use App\Services\Erasure\ContentSweep;
use App\Services\Erasure\ErasureScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Records, dismisses and completes erasure requests. One account has at most one unfinished
 * request per address, so asking again does not restart the deadline. Completing a request
 * erases the person and records it in one transaction: both happen or neither does.
 */
class ErasureRequestService
{
    public function __construct(
        private NotificationService $notifications,
        private SubscriberErasureService $erasure,
    ) {
    }

    public function ownerIdFor(Subscriber $subscriber): int
    {
        return User::findOrFail($subscriber->user_id)->getAdminUserId();
    }

    /**
     * The person asked on the preferences page and was sent a confirmation link.
     * Do not call it inside a transaction: see underOwnerLock().
     */
    public function recordRequest(Subscriber $subscriber): ErasureRequest
    {
        $ownerId = $this->ownerIdFor($subscriber);
        $email = SubscriberErasureService::normaliseAddress($subscriber->email);

        return $this->underOwnerLock($ownerId, function () use ($ownerId, $email) {
            if ($waiting = $this->unfinishedFor($ownerId, $email)) {
                $waiting->update(['confirmation_sent_at' => now()]);

                return $waiting;
            }

            $request = ErasureRequest::create([
                'user_id' => $ownerId,
                'email' => $email,
                'source' => ErasureRequest::SOURCE_PREFERENCES,
                'status' => ErasureRequest::STATUS_AWAITING,
                'requested_at' => now(),
                'confirmation_sent_at' => now(),
            ]);

            $this->notifyOwner($ownerId, Notification::TYPE_INFO, 'erasure_request_new');

            return $request;
        });
    }

    /**
     * The confirmation email could not be sent, so the person has nothing to confirm with: the
     * request now waits for the owner. A finished request comes back as it is.
     * Do not call it inside a transaction: see underOwnerLock().
     */
    public function confirmationNotSent(ErasureRequest $request): ErasureRequest
    {
        return $this->underOwnerLock($request->user_id, function () use ($request) {
            // The caller's copy may be old: sending takes time, and the owner can act meanwhile
            $request->refresh();

            if ($request->isUnfinished()) {
                $request->update([
                    'status' => ErasureRequest::STATUS_OPEN,
                    'confirmation_sent_at' => null,
                ]);
            }

            return $request;
        });
    }

    /**
     * A request that reached the account another way (mail, phone) and was added by hand.
     *
     * When one for the address waits already, it comes back with the note added. It no longer
     * waits for the emailed link: the person has now also reached the owner directly.
     * Do not call it inside a transaction: see underOwnerLock().
     */
    public function addManual(User $owner, string $email, ?string $note = null): ErasureRequest
    {
        $ownerId = $owner->getAdminUserId();
        $email = SubscriberErasureService::normaliseAddress($email);

        return $this->underOwnerLock($ownerId, function () use ($ownerId, $email, $note) {
            if ($waiting = $this->unfinishedFor($ownerId, $email)) {
                $waiting->update([
                    'status' => ErasureRequest::STATUS_OPEN,
                    'note' => implode("\n", array_filter([$waiting->note, $note], 'filled')) ?: null,
                ]);

                return $waiting;
            }

            return ErasureRequest::create([
                'user_id' => $ownerId,
                'email' => $email,
                'source' => ErasureRequest::SOURCE_MANUAL,
                'status' => ErasureRequest::STATUS_OPEN,
                'requested_at' => now(),
                'note' => $note,
            ]);
        });
    }

    /**
     * Closes the request without erasing anything. A finished request comes back as it is.
     * Do not call it inside a transaction: see underOwnerLock().
     */
    public function dismiss(ErasureRequest $request, string $reason): ErasureRequest
    {
        return $this->underOwnerLock($request->user_id, function () use ($request, $reason) {
            // The caller's copy may be old: the request can have been finished meanwhile
            $request->refresh();

            if ($request->isUnfinished()) {
                $request->update([
                    'status' => ErasureRequest::STATUS_DISMISSED,
                    'dismissed_at' => now(),
                    'dismiss_reason' => $reason,
                ]);
            }

            return $request;
        });
    }

    /**
     * The person confirmed with the emailed link. The address of the request is erased, whatever
     * happened since to the subscriber row the link was sent from. The owner is told once the
     * data is gone.
     * A repeated confirmation returns the entry the first one left. A notification that fails
     * is only reported: the data is gone by then, and the person must not see an error.
     * Do not call it inside a transaction: see underOwnerLock().
     */
    public function completeByPerson(ErasureRequest $request): ErasureRequest
    {
        $completedNow = false;

        $request = $this->underOwnerLock($request->user_id, function () use ($request, &$completedNow) {
            $completedNow = false;
            // The caller's copy may be old: the request can have been finished meanwhile
            $request->refresh();

            if ($request->status === ErasureRequest::STATUS_DISMISSED) {
                $request = $this->entryInsteadOf($request);
            }

            if ($request->status === ErasureRequest::STATUS_COMPLETED) {
                return $request;
            }

            $completedNow = true;

            return $this->eraseAndComplete($request, null);
        });

        if ($completedNow) {
            try {
                $this->notifyOwner($request->user_id, Notification::TYPE_SUCCESS, 'erasure_request_completed');
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $request;
    }

    /**
     * Someone in the account erased the person from the subscriber list: closes the unfinished
     * request for the address, or adds a completed one when nobody registered it.
     *
     * Two calls can both load the subscriber before either erases it. The later one finds no row
     * of the address left and gets the entry the first one completed; nothing is erased or added.
     * Do not call it inside a transaction: see underOwnerLock().
     */
    public function completeFromPanel(Subscriber $subscriber, User $actor): ErasureRequest
    {
        $ownerId = $this->ownerIdFor($subscriber);
        $email = SubscriberErasureService::normaliseAddress($subscriber->email);

        return $this->underOwnerLock($ownerId, function () use ($ownerId, $email, $actor) {
            $request = $this->unfinishedFor($ownerId, $email);

            if (! $request && $completed = $this->completedAndGone($ownerId, $email)) {
                return $completed;
            }

            $request ??= new ErasureRequest([
                'user_id' => $ownerId,
                'email' => $email,
                'source' => ErasureRequest::SOURCE_PANEL,
                'requested_at' => now(),
            ]);

            return $this->eraseAndComplete($request, $actor);
        });
    }

    /**
     * The erase button in the register. A finished request comes back as it is and nothing is
     * erased: the person may have signed up again since.
     * Do not call it inside a transaction: see underOwnerLock().
     */
    public function erase(ErasureRequest $request, User $actor): ErasureRequest
    {
        return $this->underOwnerLock($request->user_id, function () use ($request, $actor) {
            // The caller's copy may be old: the request can have been finished meanwhile
            $request->refresh();

            return $request->isUnfinished() ? $this->eraseAndComplete($request, $actor) : $request;
        });
    }

    /**
     * Whether an erasure from before the register holds, so that its traces can be removed: the
     * account has no subscriber with the address, however it is written, no webinar registration
     * of it used since, and the address is not one of the account's own, whose traces are the
     * account's history. Otherwise the entry goes back to the owner to decide.
     * While another request for the address waits, this entry is left for later.
     * Do not call it inside a transaction: see underOwnerLock().
     */
    public function confirmEarlierErasure(ErasureRequest $request): bool
    {
        return $this->underOwnerLock($request->user_id, function () use ($request) {
            $request->refresh();

            // The cheap questions first: an entry that waits is asked about again and again
            if ($request->status !== ErasureRequest::STATUS_COMPLETED
                || $this->unfinishedFor($request->user_id, $request->email)) {
                return false;
            }

            if (! $this->isOwnAddress($request->user_id, $request->email)
                && $this->erasure->findSubscribers($request->user_id, $request->email)->isEmpty()
                && ! ErasureScope::usedRegistrationSince($request->user_id, $request->email, $request->cutoff_at)) {
                return true;
            }

            $request->update([
                'status' => ErasureRequest::STATUS_OPEN,
                'requested_at' => now(),
                'completed_at' => null,
            ]);

            return false;
        });
    }

    /**
     * What erasing would remove, for the confirmation window.
     *
     * @return array{counts: array<string, int>, brain_conversations: int, own_address: bool}
     */
    public function preview(ErasureRequest $request): array
    {
        return [
            'counts' => ErasureScope::forPerson($request->user_id, $request->email)->counts(),
            'brain_conversations' => ContentSweep::brainMentions($request->user_id, $request->email),
            'own_address' => $this->isOwnAddress($request->user_id, $request->email),
        ];
    }

    /** Whether the address is that of a user of the account or of one of its mailboxes. */
    private function isOwnAddress(int $ownerId, string $email): bool
    {
        $userIds = $this->erasure->accountUserIds($ownerId);
        $mailboxes = Mailbox::whereIn('user_id', $userIds)->get(['from_email', 'reply_to']);

        return User::whereKey($userIds)->pluck('email')
            ->concat($mailboxes->pluck('from_email'))
            ->concat($mailboxes->pluck('reply_to'))
            ->contains(fn (?string $own) => SubscriberErasureService::normaliseAddress((string) $own)
                === SubscriberErasureService::normaliseAddress($email));
    }

    public function unfinishedCount(int $ownerId): int
    {
        return ErasureRequest::where('user_id', $ownerId)->unfinished()->count();
    }

    /**
     * The person confirmed a request the owner had dismissed. Their decision counts, and the
     * dismissed entry stays as it is: what gets completed is the request that waits by now, or
     * a new one. After a double click it is the entry the first click completed.
     * Call under the owner lock only.
     */
    private function entryInsteadOf(ErasureRequest $dismissed): ErasureRequest
    {
        $ownerId = $dismissed->user_id;
        $email = $dismissed->email;

        if ($waiting = $this->unfinishedFor($ownerId, $email)) {
            return $waiting;
        }

        $completed = $this->completedAndGone($ownerId, $email);

        if ($completed && $completed->completed_at >= $dismissed->dismissed_at) {
            return $completed;
        }

        return new ErasureRequest([
            'user_id' => $ownerId,
            'email' => $email,
            'source' => ErasureRequest::SOURCE_PREFERENCES,
            'requested_at' => now(),
        ]);
    }

    /**
     * Call under the owner lock only. No actor means the person confirmed it themselves.
     */
    private function eraseAndComplete(ErasureRequest $request, ?User $actor): ErasureRequest
    {
        ['removed' => $removed, 'leftovers' => $leftovers] = $this->erasure->eraseAddress($request->user_id, $request->email);

        $request->fill([
            'status' => ErasureRequest::STATUS_COMPLETED,
            'confirmed_at' => $actor ? $request->confirmed_at : now(),
            'completed_at' => now(),
            'completed_by' => $actor?->id,
            // An entry from before the register becomes an ordinary erasure, as of now
            'cutoff_at' => null,
            'removed_counts' => $removed,
            'sweep_state' => $leftovers + ['cursor' => [], 'attempts' => 0],
        ])->save();

        DB::afterCommit(fn () => $this->queueCleanup($request));

        return $request;
    }

    /** A failure is only reported: the data is gone by then, and the command retries. */
    private function queueCleanup(ErasureRequest $request): void
    {
        try {
            // A new entry has no run number in memory yet
            SweepErasedPerson::dispatch($request->id, (int) $request->sweep_run);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * Runs the work in a transaction that holds the account owner's user row, so changes to one
     * account's register happen one at a time. The lock alone does not stop a double submit: the
     * work has to look the register up again, under the lock, before it adds or closes anything.
     *
     * This must be the outermost transaction: inside another one, MySQL's REPEATABLE READ would
     * let that lookup read a snapshot taken before the lock.
     *
     * After a deadlock the work runs again, so it may change nothing outside the database.
     */
    private function underOwnerLock(int $ownerId, \Closure $work): mixed
    {
        return DB::transaction(function () use ($ownerId, $work) {
            User::whereKey($ownerId)->lockForUpdate()->first();

            return $work();
        }, 3);
    }

    private function unfinishedFor(int $ownerId, string $email): ?ErasureRequest
    {
        return $this->firstForAddress(ErasureRequest::unfinished(), $ownerId, $email);
    }

    /** The last completed entry for the address, when the account has no row left for it. */
    private function completedAndGone(int $ownerId, string $email): ?ErasureRequest
    {
        $completed = $this->firstForAddress(
            ErasureRequest::where('status', ErasureRequest::STATUS_COMPLETED)
                ->orderByDesc('completed_at')
                ->orderByDesc('id'),
            $ownerId,
            $email,
        );

        return $completed && $this->erasure->findSubscribers($ownerId, $email)->isEmpty() ? $completed : null;
    }

    private function firstForAddress(Builder $requests, int $ownerId, string $email): ?ErasureRequest
    {
        // MySQL's collation ignores accents, so the address is compared again here
        return $requests->where('user_id', $ownerId)
            ->where('email', $email)
            ->get()
            ->first(fn (ErasureRequest $request) => $request->email === $email);
    }

    /**
     * Sends the owner the texts notifications.{$key} and notifications.{$key}_message.
     *
     * The request may come in on a public page that speaks the visitor's language, so the
     * texts are rendered in the owner's own. The application default is read from
     * localization config: app.locale follows whatever language the current request set.
     * That page may also be on another host than the panel, so the link names none.
     */
    private function notifyOwner(int $ownerId, string $type, string $key): void
    {
        $locale = User::whereKey($ownerId)->value('locale') ?: config('localization.default_locale', 'en');

        $this->notifications->create(
            $ownerId,
            $type,
            __("notifications.{$key}", [], $locale),
            __("notifications.{$key}_message", [], $locale),
            route('erasure-requests.index', absolute: false)
        );
    }
}

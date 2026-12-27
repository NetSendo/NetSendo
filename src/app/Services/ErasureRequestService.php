<?php

namespace App\Services;

use App\Models\ErasureRequest;
use App\Models\Notification;
use App\Models\Subscriber;
use App\Models\User;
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
     */
    public function recordRequest(Subscriber $subscriber): ErasureRequest
    {
        $ownerId = $this->ownerIdFor($subscriber);
        $email = mb_strtolower($subscriber->email);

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
     * A request that reached the account another way (mail, phone) and was added by hand.
     */
    public function addManual(User $owner, string $email, ?string $note = null): ErasureRequest
    {
        $ownerId = $owner->getAdminUserId();
        $email = mb_strtolower($email);

        return $this->underOwnerLock($ownerId, fn () => $this->unfinishedFor($ownerId, $email) ?? ErasureRequest::create([
            'user_id' => $ownerId,
            'email' => $email,
            'source' => ErasureRequest::SOURCE_MANUAL,
            'status' => ErasureRequest::STATUS_OPEN,
            'requested_at' => now(),
            'note' => $note,
        ]));
    }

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
     * The person confirmed with the emailed link. The owner is told once the data is gone.
     */
    public function completeByPerson(Subscriber $subscriber): ErasureRequest
    {
        $request = $this->completeFor($subscriber, ErasureRequest::SOURCE_PREFERENCES);

        $this->notifyOwner($request->user_id, Notification::TYPE_SUCCESS, 'erasure_request_completed');

        return $request;
    }

    /**
     * Someone in the account erased the person from the subscriber list.
     */
    public function completeFromPanel(Subscriber $subscriber, User $actor): ErasureRequest
    {
        return $this->completeFor($subscriber, ErasureRequest::SOURCE_PANEL, $actor);
    }

    /**
     * The erase button in the register. A finished request comes back as it is and nothing is
     * erased: the person may have signed up again since.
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
     * What erasing would remove, for the confirmation window.
     *
     * @return array{subscribers: int}
     */
    public function preview(ErasureRequest $request): array
    {
        return ['subscribers' => $this->erasure->findSubscribers($request->user_id, $request->email)->count()];
    }

    public function unfinishedCount(int $ownerId): int
    {
        return ErasureRequest::where('user_id', $ownerId)->unfinished()->count();
    }

    /**
     * Closes the unfinished request for the subscriber's address, or a new one with the given
     * source when nobody registered it. No actor means the person did it themselves.
     */
    private function completeFor(Subscriber $subscriber, string $source, ?User $actor = null): ErasureRequest
    {
        // Read now: the erasure deletes the subscriber
        $ownerId = $this->ownerIdFor($subscriber);
        $email = mb_strtolower($subscriber->email);

        return $this->underOwnerLock($ownerId, function () use ($ownerId, $email, $source, $actor) {
            $request = $this->unfinishedFor($ownerId, $email) ?? new ErasureRequest([
                'user_id' => $ownerId,
                'email' => $email,
                'source' => $source,
                'requested_at' => now(),
            ]);

            return $this->eraseAndComplete($request, $actor);
        });
    }

    /**
     * Call under the owner lock only. No actor means the person confirmed it themselves.
     */
    private function eraseAndComplete(ErasureRequest $request, ?User $actor): ErasureRequest
    {
        $removed = $this->erasure->eraseAddress($request->user_id, $request->email);

        $request->fill([
            'status' => ErasureRequest::STATUS_COMPLETED,
            'confirmed_at' => $actor ? $request->confirmed_at : now(),
            'completed_at' => now(),
            'completed_by' => $actor?->id,
            'removed_counts' => $removed,
        ])->save();

        return $request;
    }

    /**
     * Runs the work in a transaction that holds the account owner's user row, so changes to one
     * account's register happen one at a time: a double submit cannot add a second entry.
     */
    private function underOwnerLock(int $ownerId, \Closure $work): mixed
    {
        return DB::transaction(function () use ($ownerId, $work) {
            User::whereKey($ownerId)->lockForUpdate()->first();

            return $work();
        });
    }

    private function unfinishedFor(int $ownerId, string $email): ?ErasureRequest
    {
        // MySQL's collation ignores accents, so the address is compared again here
        return ErasureRequest::where('user_id', $ownerId)
            ->where('email', $email)
            ->unfinished()
            ->get()
            ->first(fn (ErasureRequest $request) => $request->email === $email);
    }

    /**
     * Sends the owner the texts notifications.{$key} and notifications.{$key}_message.
     *
     * The request may come in on a public page that speaks the visitor's language, so the
     * texts are rendered in the owner's own. The application default is read from
     * localization config: app.locale follows whatever language the current request set.
     */
    private function notifyOwner(int $ownerId, string $type, string $key): void
    {
        $locale = User::whereKey($ownerId)->value('locale') ?: config('localization.default_locale', 'en');

        $this->notifications->create(
            $ownerId,
            $type,
            __("notifications.{$key}", [], $locale),
            __("notifications.{$key}_message", [], $locale),
            url('/erasure-requests')
        );
    }
}

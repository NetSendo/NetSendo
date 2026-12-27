<?php

namespace App\Services;

use App\Models\ErasureRequest;
use App\Models\Subscriber;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Records and dismisses erasure requests. One account has at most one unfinished request per
 * address, so asking again does not restart the deadline.
 */
class ErasureRequestService
{
    public function __construct(private NotificationService $notifications)
    {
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

            $this->notifyOwner($ownerId);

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

    public function unfinishedCount(int $ownerId): int
    {
        return ErasureRequest::where('user_id', $ownerId)->unfinished()->count();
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
     * The request may come in on a public page that speaks the visitor's language, so the
     * texts are rendered in the owner's own. The application default is read from
     * localization config: app.locale follows whatever language the current request set.
     */
    private function notifyOwner(int $ownerId): void
    {
        $locale = User::whereKey($ownerId)->value('locale') ?: config('localization.default_locale', 'en');

        $this->notifications->info(
            $ownerId,
            __('notifications.erasure_request_new', [], $locale),
            __('notifications.erasure_request_new_message', [], $locale),
            url('/erasure-requests')
        );
    }
}

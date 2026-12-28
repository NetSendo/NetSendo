<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Suppression List Model
 *
 * Stores emails of users who have exercised their GDPR "right to be forgotten".
 * When a suppressed user re-subscribes, we remove them from suppression and log the event.
 *
 * @property int $id
 * @property int $user_id
 * @property string $email
 * @property string $reason
 * @property \Carbon\Carbon $suppressed_at
 */
class SuppressionList extends Model
{
    use HasFactory;

    protected $table = 'suppression_list';

    protected $fillable = [
        'user_id',
        'email',
        'reason',
        'suppressed_at',
    ];

    protected $casts = [
        'suppressed_at' => 'datetime',
    ];

    /**
     * Get the user that owns this suppression entry.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Check if an email is suppressed for a given user.
     */
    public static function isSuppressed(int $userId, string $email): bool
    {
        return static::where('user_id', $userId)
            ->where('email', strtolower($email))
            ->exists();
    }

    /**
     * Which of the addresses are on the user's suppression list, whatever the reason. For
     * imports: a query per thousand addresses, not per row.
     *
     * Look an address up in the result by its lowercase form. MySQL ignores accents, so the
     * query can also find an address that was not asked about.
     *
     * @param array<int, string> $emails
     * @return array<string, true>
     */
    public static function suppressedAmong(int $userId, array $emails): array
    {
        $suppressed = [];

        foreach (array_chunk(array_unique(array_map('mb_strtolower', $emails)), 1000) as $chunk) {
            $found = static::where('user_id', $userId)->whereIn('email', $chunk)->pluck('email');

            foreach ($found as $email) {
                $suppressed[mb_strtolower($email)] = true;
            }
        }

        return $suppressed;
    }

    /**
     * Add an email to the suppression list.
     */
    public static function suppress(int $userId, string $email, string $reason = 'gdpr_erasure'): static
    {
        return static::updateOrCreate(
            [
                'user_id' => $userId,
                'email' => strtolower($email),
            ],
            [
                'reason' => $reason,
                'suppressed_at' => now(),
            ]
        );
    }

    /**
     * A team member keeps contacts under their own ID and imports check their own list: without
     * the owner's erased addresses a member could bring an erased person back. An entry the
     * member already has stays as it is.
     */
    public static function copyErasuresTo(int $ownerId, int $memberId): void
    {
        static::where('user_id', $ownerId)
            ->where('reason', 'gdpr_erasure')
            ->chunkById(500, function ($entries) use ($memberId) {
                static::insertOrIgnore($entries->map(fn (self $entry) => [
                    'user_id' => $memberId,
                    'email' => $entry->email,
                    'reason' => $entry->reason,
                    'suppressed_at' => $entry->getRawOriginal('suppressed_at'),
                    'created_at' => now(),
                    'updated_at' => now(),
                ])->all());
            });
    }

    /**
     * What a person did themselves, such as a booking or an order, takes their address off the
     * account's blocklist, as signing up through a form does. Not what they did before the block:
     * a webhook can be run again, or report an old order, much later.
     *
     * @param string|null $happenedAt a readable date and time, UTC unless it says otherwise; null for now
     */
    public static function liftIfOlderThan(?string $happenedAt, int $userId, string $email, string $source): void
    {
        $blockedAt = static::where('user_id', $userId)
            ->where('email', strtolower($email))
            ->value('suppressed_at');

        if ($blockedAt && Carbon::parse($happenedAt ?? 'now')->gte($blockedAt)) {
            static::handleResubscription($userId, $email, $source);
        }
    }

    /**
     * Handle re-subscription for a previously suppressed email.
     * Removes from suppression list and logs the event.
     * Returns true if the email was previously suppressed (and is now allowed).
     */
    public static function handleResubscription(int $userId, string $email, string $source = 'form'): bool
    {
        $email = strtolower($email);

        $suppression = static::where('user_id', $userId)
            ->where('email', $email)
            ->first();

        if (!$suppression) {
            return false; // Was not suppressed
        }

        // Log the re-subscription attempt
        Log::info('Previously suppressed email re-subscribed (GDPR consent renewed)', [
            'user_id' => $userId,
            'original_suppression_reason' => $suppression->reason,
            'original_suppression_date' => $suppression->suppressed_at->toISOString(),
            'resubscription_source' => $source,
            'resubscription_date' => now()->toISOString(),
        ]);

        // Remove from suppression list
        $suppression->delete();

        return true; // Was suppressed, now removed
    }

    /**
     * Remove an email from suppression list without logging.
     */
    public static function unsuppress(int $userId, string $email): bool
    {
        return static::where('user_id', $userId)
            ->where('email', strtolower($email))
            ->delete() > 0;
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One entry of the register of erasure requests. It belongs to the account owner (user_id),
 * whichever team member holds the person's subscriber row. The address is stored lowercase.
 */
class ErasureRequest extends Model
{
    public const STATUS_AWAITING = 'awaiting_confirmation';
    public const STATUS_OPEN = 'open';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_DISMISSED = 'dismissed';

    public const SOURCE_PREFERENCES = 'preferences_page';
    public const SOURCE_PANEL = 'panel';
    public const SOURCE_MANUAL = 'manual';
    public const SOURCE_EARLIER = 'earlier';

    /** How long the emailed confirmation link works */
    private const LINK_HOURS = 24;

    private const UNFINISHED = [self::STATUS_AWAITING, self::STATUS_OPEN];

    private const FINISHED = [self::STATUS_COMPLETED, self::STATUS_DISMISSED];

    protected $fillable = [
        'user_id',
        'email',
        'source',
        'status',
        'requested_at',
        'confirmation_sent_at',
        'confirmed_at',
        'completed_at',
        'dismissed_at',
        'completed_by',
        'note',
        'dismiss_reason',
        'removed_counts',
        'cutoff_at',
        'logs_cleaned_at',
        'sweep_state',
        'sweep_run',
        'brain_mentions',
        'external_failed',
    ];

    /** Holds the person's phone numbers until the clean-up ends */
    protected $hidden = ['sweep_state'];

    protected $casts = [
        'requested_at' => 'datetime',
        'confirmation_sent_at' => 'datetime',
        'confirmed_at' => 'datetime',
        'completed_at' => 'datetime',
        'dismissed_at' => 'datetime',
        'removed_counts' => 'array',
        'cutoff_at' => 'datetime',
        'logs_cleaned_at' => 'datetime',
        'sweep_state' => 'encrypted:array',
        'sweep_run' => 'integer',
        'brain_mentions' => 'integer',
        'external_failed' => 'integer',
    ];

    public function completedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'completed_by');
    }

    public function scopeUnfinished($query)
    {
        return $query->whereIn('status', self::UNFINISHED);
    }

    public function scopeFinished($query)
    {
        return $query->whereIn('status', self::FINISHED);
    }

    public function isUnfinished(): bool
    {
        return in_array($this->status, self::UNFINISHED, true);
    }

    /**
     * One month from the first request.
     */
    public function dueAt(): Carbon
    {
        return $this->requested_at->copy()->addMonthNoOverflow();
    }

    public function isOverdue(): bool
    {
        return $this->isUnfinished() && $this->dueAt()->isPast();
    }

    public function linkExpired(): bool
    {
        return $this->status === self::STATUS_AWAITING
            && $this->confirmation_sent_at !== null
            && $this->confirmation_sent_at->lt(now()->subHours(self::LINK_HOURS));
    }
}

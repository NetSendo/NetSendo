<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBrainProject;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class AiActionPlan extends Model
{
    use BelongsToBrainProject;

    /** The key in plan_data that madeInBackground() reads. */
    public const BACKGROUND = 'background';

    protected $fillable = [
        'user_id',
        'ai_conversation_id',
        'ai_goal_id',
        'agent_type',
        'intent',
        'title',
        'description',
        'plan_data',
        'work_mode',
        'status',
        'execution_summary',
        'total_steps',
        'completed_steps',
        'failed_steps',
        'approved_at',
        'started_at',
        'completed_at',
        'brain_project_id',
    ];

    protected $casts = [
        'plan_data' => 'array',
        'execution_summary' => 'array',
        'total_steps' => 'integer',
        'completed_steps' => 'integer',
        'failed_steps' => 'integer',
        'approved_at' => 'datetime',
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
        'brain_project_id' => 'integer',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(AiConversation::class, 'ai_conversation_id');
    }

    public function goal(): BelongsTo
    {
        return $this->belongsTo(AiGoal::class, 'ai_goal_id');
    }

    public function steps(): HasMany
    {
        return $this->hasMany(AiActionPlanStep::class)->orderBy('step_order');
    }

    public function pendingApproval(): HasOne
    {
        return $this->hasOne(AiPendingApproval::class)->where('status', 'pending');
    }

    public function approvals(): HasMany
    {
        return $this->hasMany(AiPendingApproval::class);
    }

    public function executionLogs(): HasMany
    {
        return $this->hasMany(AiExecutionLog::class);
    }

    /**
     * Whether Brain made the plan by itself. It may run hours later, after an approval, and must
     * then pick lists as background work does. Kept only on an account with projects.
     */
    public function madeInBackground(): bool
    {
        return ($this->plan_data[self::BACKGROUND] ?? false) === true;
    }

    /** The mark is for the run alone: no answer that carries the plan shows it. */
    public function attributesToArray(): array
    {
        $attributes = parent::attributesToArray();

        if (is_array($attributes['plan_data'] ?? null)) {
            unset($attributes['plan_data'][self::BACKGROUND]);
        }

        return $attributes;
    }

    /**
     * Check if the plan is ready to execute.
     */
    public function isReadyToExecute(): bool
    {
        return in_array($this->status, ['approved', 'draft']) &&
               ($this->work_mode === 'autonomous' || $this->status === 'approved');
    }

    /**
     * Check if plan needs approval.
     */
    public function needsApproval(): bool
    {
        return $this->work_mode === 'semi_auto' && $this->status === 'draft';
    }

    /**
     * Get progress percentage.
     */
    public function getProgressAttribute(): float
    {
        if ($this->total_steps === 0) return 0;
        return round(($this->completed_steps / $this->total_steps) * 100, 1);
    }

    /**
     * Mark as approved.
     */
    public function approve(): void
    {
        $this->update([
            'status' => 'approved',
            'approved_at' => now(),
        ]);
    }

    /**
     * Mark as started.
     */
    public function markStarted(): void
    {
        $this->update([
            'status' => 'executing',
            'started_at' => now(),
        ]);
    }

    /**
     * Mark as completed.
     */
    public function markCompleted(array $summary = []): void
    {
        $this->update([
            'status' => 'completed',
            'completed_at' => now(),
            'execution_summary' => $summary,
        ]);

        // Propagate to parent goal
        $this->goal?->updateProgress();
    }

    /**
     * Mark as failed.
     */
    public function markFailed(array $summary = []): void
    {
        $this->update([
            'status' => 'failed',
            'completed_at' => now(),
            'execution_summary' => $summary,
        ]);

        // Propagate to parent goal
        $this->goal?->updateProgress();
    }

    // Scopes
    public function scopeForUser($query, int $userId)
    {
        return $query->where('user_id', $userId);
    }

    public function scopeWithStatus($query, string $status)
    {
        return $query->where('status', $status);
    }

    public function scopePending($query)
    {
        return $query->where('status', 'pending_approval');
    }

    public function scopeActive($query)
    {
        return $query->whereIn('status', ['draft', 'pending_approval', 'approved', 'executing']);
    }

    /**
     * A run takes minutes (ExecuteBrainPlanJob stops after 10): a plan still "executing" this
     * long after it started was interrupted and will not finish.
     */
    public const STALLED_AFTER_HOURS = 2;

    /** Executing plans that stopped moving (see STALLED_AFTER_HOURS). */
    public function scopeStalled($query)
    {
        return $query->where('status', 'executing')
            ->where(function ($q) {
                $cutoff = now()->subHours(self::STALLED_AFTER_HOURS);
                $q->where('started_at', '<', $cutoff)
                    ->orWhere(fn ($q) => $q->whereNull('started_at')->where('updated_at', '<', $cutoff));
            });
    }

    /** Executing plans that are really running (not stalled). */
    public function scopeRunning($query)
    {
        return $query->where('status', 'executing')
            ->where(function ($q) {
                $cutoff = now()->subHours(self::STALLED_AFTER_HOURS);
                $q->where('started_at', '>=', $cutoff)
                    ->orWhere(fn ($q) => $q->whereNull('started_at')->where('updated_at', '>=', $cutoff));
            });
    }
}

<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBrainProject;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class AiGoal extends Model
{
    use BelongsToBrainProject;

    /** Context key of the user's words and what Brain read in the files that came with them */
    public const REQUEST = 'request';

    protected $fillable = [
        'user_id',
        'ai_conversation_id',
        'title',
        'description',
        'status',
        'priority',
        'success_criteria',
        'target_metric',
        'target_value',
        'baseline_value',
        'context',
        'total_plans',
        'completed_plans',
        'failed_plans',
        'progress_percent',
        'target_date',
        'completed_at',
        'brain_project_id',
    ];

    protected $casts = [
        'success_criteria' => 'array',
        'target_value' => 'decimal:2',
        'baseline_value' => 'decimal:2',
        'context' => 'array',
        'total_plans' => 'integer',
        'completed_plans' => 'integer',
        'failed_plans' => 'integer',
        'progress_percent' => 'integer',
        'target_date' => 'datetime',
        'completed_at' => 'datetime',
        'brain_project_id' => 'integer',
    ];

    // ── Relations ──

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(AiConversation::class, 'ai_conversation_id');
    }

    public function plans(): HasMany
    {
        return $this->hasMany(AiActionPlan::class, 'ai_goal_id')->orderBy('created_at');
    }

    public function activePlan(): HasOne
    {
        return $this->hasOne(AiActionPlan::class, 'ai_goal_id')
                    ->whereIn('status', ['draft', 'approved', 'executing', 'pending_approval'])
                    ->latest();
    }

    // ── Progress ──

    /**
     * Recalculate progress.
     *
     * A decomposed goal is measured against its planned steps: counting only the plans already
     * linked made a five-step goal 100% complete (and closed it) after its first plan.
     */
    public function updateProgress(): void
    {
        $plans = $this->plans()->get();
        $completedPlans = $plans->where('status', 'completed');
        $failed = $plans->where('status', 'failed')->count();
        $decomposition = array_values((array) (($this->context ?? [])['decomposition'] ?? []));

        if (!empty($decomposition)) {
            $total = count($decomposition);
            $completed = collect($decomposition)
                ->filter(fn ($step) => $completedPlans->contains(fn ($plan) => self::planCoversStep($plan, (array) $step)))
                ->count();
        } else {
            $total = $plans->count();
            $completed = $completedPlans->count();
        }

        $progress = $total > 0 ? (int) round(($completed / $total) * 100) : 0;

        $this->update([
            'total_plans' => $total,
            'completed_plans' => $completed,
            'failed_plans' => $failed,
            'progress_percent' => $progress,
        ]);

        // Auto-complete goal when all plans are done
        if ($total > 0 && $completed === $total) {
            $this->complete();
        }
    }

    /**
     * Whether a plan carries out a step of this goal's decomposition: by the step number stored
     * with the plan, or (plans made before that existed) by the step's intent text.
     */
    public static function planCoversStep(AiActionPlan $plan, array $step): bool
    {
        $planStep = ($plan->plan_data ?? [])['goal_step'] ?? null;
        if ($planStep !== null && isset($step['order'])) {
            return (int) $planStep === (int) $step['order'];
        }

        $planIntent = mb_strtolower((string) $plan->intent);
        $stepIntent = mb_strtolower((string) ($step['intent'] ?? ''));

        return $stepIntent !== '' && $planIntent !== ''
            && (str_contains($planIntent, $stepIntent) || str_contains($stepIntent, $planIntent));
    }

    // ── Status Management ──

    public function pause(): void
    {
        $this->update(['status' => 'paused']);
    }

    public function resume(): void
    {
        $this->update(['status' => 'active']);
    }

    public function complete(): void
    {
        $this->update([
            'status' => 'completed',
            'progress_percent' => 100,
            'completed_at' => now(),
        ]);
    }

    public function fail(): void
    {
        $this->update([
            'status' => 'failed',
            'completed_at' => now(),
        ]);
    }

    public function cancel(): void
    {
        $this->update([
            'status' => 'cancelled',
            'completed_at' => now(),
        ]);
    }

    /**
     * Add context data to the goal (accumulates over time).
     */
    public function addContext(string $key, mixed $value): void
    {
        $context = $this->context ?? [];
        $context[$key] = $value;
        $this->update(['context' => $context]);
    }

    /** What the user asked for, when it came with files; null for every other goal. */
    public function requestWithFiles(): ?string
    {
        return $this->context[self::REQUEST] ?? null;
    }

    // ── Scopes ──

    public function scopeForUser($query, int $userId)
    {
        return $query->where('user_id', $userId);
    }

    public function scopeActive($query)
    {
        return $query->where('status', 'active');
    }

    public function scopeWithPriority($query, string $priority)
    {
        return $query->where('priority', $priority);
    }

    public function scopeNotCompleted($query)
    {
        return $query->whereNotIn('status', ['completed', 'cancelled', 'failed']);
    }
}

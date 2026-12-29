<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBrainProject;
use App\Models\Concerns\HoldsOperatorContent;
use App\Services\Brain\Operator\Enums\OperatorMode;
use App\Services\Brain\Operator\Enums\TaskStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One request of the owner that Brain works on with the connected tools. */
class BrainOperatorTask extends Model
{
    use BelongsToBrainProject;
    use HoldsOperatorContent;

    /** Goes after content_days and when a person named in it is erased */
    public const CONTENT = ['system_prompt', 'instruction', 'transcript', 'summary'];

    protected $fillable = [
        'user_id',
        'ai_conversation_id',
        'source',
        'mode',
        'dry_run',
        'status',
        'system_prompt',
        'instruction',
        'transcript',
        'tool_scope',
        'rounds',
        'calls_count',
        'tokens_input',
        'tokens_output',
        'work_ms',
        'model',
        'ai_integration_id',
        'summary',
        'stop_reason',
        'content_pruned_at',
        'last_progress_at',
        'finished_at',
        'brain_project_id',
    ];

    protected $attributes = [
        'source' => 'chat',
        'dry_run' => false,
        'rounds' => 0,
        'calls_count' => 0,
        'tokens_input' => 0,
        'tokens_output' => 0,
        'work_ms' => 0,
    ];

    protected $casts = [
        'mode' => OperatorMode::class,
        'dry_run' => 'boolean',
        'status' => TaskStatus::class,
        'instruction' => 'encrypted',
        'transcript' => 'encrypted:array',
        'tool_scope' => 'array',
        'rounds' => 'integer',
        'calls_count' => 'integer',
        'tokens_input' => 'integer',
        'tokens_output' => 'integer',
        'work_ms' => 'integer',
        'ai_integration_id' => 'integer',
        'person_hashes' => 'array',
        'content_pruned_at' => 'datetime',
        'last_progress_at' => 'datetime',
        'finished_at' => 'datetime',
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

    public function calls(): HasMany
    {
        return $this->hasMany(BrainToolCall::class);
    }

    /**
     * The model name to record usage and answers under. `model` is what the provider is asked
     * for; an integration that is not billed per token has a name of its own for the records.
     */
    public function usageModel(): ?string
    {
        $integration = $this->ai_integration_id ? AiIntegration::find($this->ai_integration_id) : null;

        return $integration ? $integration->usageModel($this->model) : $this->model;
    }
}

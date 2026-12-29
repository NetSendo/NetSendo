<?php

namespace App\Models;

use App\Models\Concerns\HoldsOperatorContent;
use App\Services\Brain\Operator\Enums\CallOutcome;
use App\Services\Brain\Tools\Enums\ToolLevel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A tool the model asked for in an operator task, what was decided and what came of it. */
class BrainToolCall extends Model
{
    use HoldsOperatorContent;

    /** Goes after content_days and when a person named in it is erased */
    public const CONTENT = ['arguments', 'result', 'note'];

    protected $fillable = [
        'brain_operator_task_id',
        'user_id',
        'brain_connection_id',
        'brain_connection_tool_id',
        'tool_name',
        'model_name',
        'internal',
        'level',
        'provider_call_id',
        'round',
        'arguments',
        'result',
        'result_truncated',
        'is_error',
        'outcome',
        'refusal_reason',
        'note',
        'outside_base',
        'decided_by',
        'decided_at',
        'executed_at',
        'expires_at',
        'duration_ms',
        'content_pruned_at',
    ];

    protected $attributes = [
        'internal' => false,
        'result_truncated' => false,
        'is_error' => false,
        'outside_base' => false,
    ];

    protected $casts = [
        'internal' => 'boolean',
        'level' => ToolLevel::class,
        'round' => 'integer',
        'arguments' => 'encrypted:array',
        'result' => 'encrypted',
        'result_truncated' => 'boolean',
        'is_error' => 'boolean',
        'outcome' => CallOutcome::class,
        'outside_base' => 'boolean',
        'person_hashes' => 'array',
        'decided_at' => 'datetime',
        'executed_at' => 'datetime',
        'expires_at' => 'datetime',
        'duration_ms' => 'integer',
        'content_pruned_at' => 'datetime',
    ];

    public function task(): BelongsTo
    {
        return $this->belongsTo(BrainOperatorTask::class, 'brain_operator_task_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function connection(): BelongsTo
    {
        return $this->belongsTo(BrainConnection::class, 'brain_connection_id');
    }

    public function connectionTool(): BelongsTo
    {
        return $this->belongsTo(BrainConnectionTool::class, 'brain_connection_tool_id');
    }
}

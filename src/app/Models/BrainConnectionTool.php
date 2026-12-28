<?php

namespace App\Models;

use App\Services\Brain\Tools\Enums\ToolLevel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A tool offered by a connected server, with the level the owner gave it. */
class BrainConnectionTool extends Model
{
    protected $fillable = [
        'brain_connection_id',
        'name',
        'title',
        'description',
        'input_schema',
        'annotations',
        'definition_hash',
        'previous_definition',
        'level',
        'suggested_level',
        'send_profile',
        'changed_at',
        'missing_at',
        'reviewed_at',
    ];

    protected $attributes = [
        'level' => 'off',
    ];

    protected $casts = [
        'input_schema' => 'array',
        'annotations' => 'array',
        'previous_definition' => 'array',
        'level' => ToolLevel::class,
        'suggested_level' => ToolLevel::class,
        'send_profile' => 'array',
        'changed_at' => 'datetime',
        'missing_at' => 'datetime',
        'reviewed_at' => 'datetime',
    ];

    public function brainConnection(): BelongsTo
    {
        return $this->belongsTo(BrainConnection::class, 'brain_connection_id');
    }

    /** Switched on by the owner and still offered by the server. */
    public function isEnabled(): bool
    {
        return $this->level !== ToolLevel::Off && $this->missing_at === null;
    }
}

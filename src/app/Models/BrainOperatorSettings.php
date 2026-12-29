<?php

namespace App\Models;

use App\Services\Brain\Operator\Enums\OperatorMode;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** How the account owner lets Brain use the connected tools. */
class BrainOperatorSettings extends Model
{
    protected $fillable = [
        'user_id',
        'mode',
        'stopped',
        'limits',
        'auto_enabled_at',
    ];

    protected $attributes = [
        'mode' => 'approval',
        'stopped' => false,
    ];

    protected $casts = [
        'mode' => OperatorMode::class,
        'stopped' => 'boolean',
        'limits' => 'array',
        'auto_enabled_at' => 'datetime',
    ];

    /** The stored settings, or unsaved ones with the defaults. */
    public static function forOwner(int $userId): self
    {
        return static::firstOrNew(['user_id' => $userId]);
    }

    /** @param  string  $key  of netsendo.brain_tools.operator */
    public function limit(string $key): int
    {
        return (int) ($this->limits[$key] ?? config("netsendo.brain_tools.operator.{$key}"));
    }

    public function mode(): OperatorMode
    {
        return $this->mode;
    }

    public function isStopped(): bool
    {
        return $this->stopped;
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

<?php

namespace App\Models;

use App\Services\Brain\Projects\ProjectDirectory;
use App\Services\Brain\Projects\ProjectRecognition;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One of the owner's separate businesses, which Brain can work for. */
class BrainProject extends Model
{
    public const NAME_MAX = 80;

    public const DESCRIPTION_MAX = 2000;

    public const RULES_MAX = 3000;

    protected $fillable = [
        'user_id',
        'name',
        'aliases',
        'description',
        'rules',
        'default_mailbox_id',
        'brand_id',
        'autonomous',
        'sort_order',
        'archived_at',
    ];

    // The column defaults are only applied by the database; a new model needs them too
    protected $attributes = [
        'autonomous' => false,
        'sort_order' => 0,
    ];

    protected $casts = [
        'aliases' => 'array',
        'autonomous' => 'boolean',
        'sort_order' => 'integer',
        'archived_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        // The directory keeps what it read; a change has to be seen in the same request
        $forget = fn (self $project) => app(ProjectDirectory::class)->forget($project->user_id);

        static::deleting(fn (self $project) => app(ProjectRecognition::class)->releaseConversations($project));
        static::saved($forget);
        static::deleted($forget);
    }

    public function resources(): HasMany
    {
        return $this->hasMany(BrainProjectResource::class);
    }

    public function defaultMailbox(): BelongsTo
    {
        return $this->belongsTo(Mailbox::class, 'default_mailbox_id');
    }

    public function scopeForUser($query, int $userId)
    {
        return $query->where('user_id', $userId);
    }

    public function scopeActive($query)
    {
        return $query->whereNull('archived_at');
    }
}

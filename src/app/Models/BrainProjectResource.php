<?php

namespace App\Models;

use App\Services\Brain\Projects\ProjectResources;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Says that a list, mailbox, product or tool connection belongs to a project. */
class BrainProjectResource extends Model
{
    protected $fillable = [
        'brain_project_id',
        'user_id',
        'resource_type',
        'resource_id',
    ];

    protected $casts = [
        'brain_project_id' => 'integer',
        'resource_id' => 'integer',
    ];

    protected static function booted(): void
    {
        // The service keeps who holds what; a change has to be seen in the same request
        $forget = fn (self $resource) => app(ProjectResources::class)->forget((int) $resource->user_id);

        static::saved($forget);
        static::deleted($forget);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(BrainProject::class, 'brain_project_id');
    }
}

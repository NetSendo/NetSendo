<?php

namespace App\Models;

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

    public function project(): BelongsTo
    {
        return $this->belongsTo(BrainProject::class, 'brain_project_id');
    }
}

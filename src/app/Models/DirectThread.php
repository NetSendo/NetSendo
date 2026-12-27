<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A one-to-one email conversation with a person.
 */
class DirectThread extends Model
{
    protected $fillable = [
        'user_id',
        'subscriber_id',
        'crm_contact_id',
        'subject',
        'last_outbound_at',
        'last_inbound_at',
    ];

    protected $casts = [
        'last_outbound_at' => 'datetime',
        'last_inbound_at' => 'datetime',
    ];

    /**
     * The subject without the reply prefixes mail clients put in front of it.
     */
    public static function baseSubject(string $subject): string
    {
        return trim(preg_replace('/^(?:\s*(?:re|odp|aw|sv|antw|rif|res)\s*:)+/iu', '', $subject) ?? $subject);
    }

    public function messages(): HasMany
    {
        return $this->hasMany(DirectThreadMessage::class);
    }

    public function subscriber(): BelongsTo
    {
        return $this->belongsTo(Subscriber::class);
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(CrmContact::class, 'crm_contact_id');
    }
}

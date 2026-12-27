<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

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

    /**
     * Remove the conversation for good, together with the text of the mails
     * sent in it, which lives on their `messages` rows.
     */
    public function purge(): void
    {
        DB::transaction(function () {
            // Read first: deleting a message row makes the foreign key write to
            // the table a subquery would be reading
            $sentIds = $this->messages()
                ->where('direction', DirectThreadMessage::DIRECTION_OUTBOUND)
                ->whereNotNull('message_id')
                ->pluck('message_id');

            // Past the soft delete, and as one query: the model's events would
            // copy each subject into the activity log while erasing it
            Message::withTrashed()->whereIn('id', $sentIds)->forceDelete();

            $this->messages()->delete();
            $this->delete();
        });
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

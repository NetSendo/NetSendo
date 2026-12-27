<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One email of a DirectThread. An outbound one points at the individual
 * message that carries it; an inbound one keeps its own body, and body_full
 * with the quoted conversation when the body leaves something out.
 */
class DirectThreadMessage extends Model
{
    public const DIRECTION_OUTBOUND = 'outbound';
    public const DIRECTION_INBOUND = 'inbound';

    public const STATUS_QUEUED = 'queued';
    public const STATUS_SENT = 'sent';
    public const STATUS_FAILED = 'failed';
    public const STATUS_BLOCKED = 'blocked';
    public const STATUS_RECEIVED = 'received';

    protected $fillable = [
        'direct_thread_id',
        'direction',
        'send_mode',
        'status',
        'error',
        'mailbox_id',
        'message_id', // messages.id, not the RFC Message-ID
        'created_by_id',
        'rfc_message_id',
        'in_reply_to',
        'subject',
        'body',
        'body_full',
        'sent_at',
    ];

    protected $casts = [
        'sent_at' => 'datetime',
    ];

    public function thread(): BelongsTo
    {
        return $this->belongsTo(DirectThread::class, 'direct_thread_id');
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(Message::class);
    }

    public function mailbox(): BelongsTo
    {
        return $this->belongsTo(Mailbox::class);
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_id');
    }
}

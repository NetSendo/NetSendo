<?php

namespace App\Models;

use App\Services\Brain\Attachments\AttachmentPayload;
use App\Services\Brain\Attachments\FileDescriber;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AiConversationMessage extends Model
{
    protected $fillable = [
        'ai_conversation_id',
        'role',
        'content',
        'metadata',
        'tool_calls',
        'tool_results',
        'tokens_input',
        'tokens_output',
        'model_used',
    ];

    protected $casts = [
        'metadata' => 'array',
        'tool_calls' => 'array',
        'tool_results' => 'array',
        'tokens_input' => 'integer',
        'tokens_output' => 'integer',
    ];

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(AiConversation::class, 'ai_conversation_id');
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(BrainAttachment::class, 'ai_conversation_message_id')->orderBy('id');
    }

    /** The text and, on a new line, the names of the files, for the places that do not read them. */
    public function textWithFiles(): string
    {
        $line = app(AttachmentPayload::class)->listLine($this->attachments);

        return $line === '' ? (string) $this->content : ltrim($this->content."\n".$line);
    }

    /** Without what Brain has written down about the files: a long text for its own use, not for a reader. */
    public function attributesToArray(): array
    {
        $attributes = parent::attributesToArray();

        if (is_array($attributes['metadata'] ?? null)) {
            unset($attributes['metadata'][FileDescriber::KEPT]);
        }

        return $attributes;
    }

    /**
     * Get total tokens for this message.
     */
    public function getTotalTokensAttribute(): int
    {
        return $this->tokens_input + $this->tokens_output;
    }

    /**
     * Get the detected intent from metadata.
     */
    public function getIntentAttribute(): ?string
    {
        return $this->metadata['intent'] ?? null;
    }

    /**
     * Get the agent that handled this message.
     */
    public function getAgentAttribute(): ?string
    {
        return $this->metadata['agent'] ?? null;
    }
}

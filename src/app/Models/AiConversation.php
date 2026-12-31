<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBrainProject;
use App\Services\Brain\Projects\ProjectDirectory;
use App\Services\Brain\Projects\ProjectRecognition;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AiConversation extends Model
{
    use BelongsToBrainProject;

    // A conversation's project is chosen by the user or recognised from what they write
    protected bool $projectFromTask = false;

    // The default below makes the attribute always present; this tells a given value from it
    private bool $projectChoiceGiven = false;

    protected $fillable = [
        'user_id',
        'channel',
        'title',
        'status',
        'context',
        'summary',
        'message_count',
        'total_tokens',
        'last_activity_at',
        'brain_project_id',
        'project_choice',
    ];

    // The column default is only applied by the database; a new model needs it too
    protected $attributes = [
        'project_choice' => 'auto',
    ];

    protected $hidden = ['project_choice'];

    protected $casts = [
        'context' => 'array',
        'summary' => 'array',
        'last_activity_at' => 'datetime',
        'message_count' => 'integer',
        'total_tokens' => 'integer',
        'brain_project_id' => 'integer',
    ];

    protected static function booted(): void
    {
        static::creating(fn (self $conversation) => $conversation->inheritTelegramProject());
    }

    public function setProjectChoiceAttribute(string $value): void
    {
        $this->attributes['project_choice'] = $value;
        $this->projectChoiceGiven = true;
    }

    /**
     * Telegram has no project filter, so a new conversation there keeps what the owner
     * chose by hand in the previous one.
     */
    private function inheritTelegramProject(): void
    {
        if ($this->channel !== 'telegram'
            || $this->projectChoiceGiven
            || array_key_exists('brain_project_id', $this->attributes)) {
            return;
        }

        $previous = static::forUser($this->user_id)
            ->forChannel('telegram')
            ->orderByDesc('last_activity_at')
            ->orderByDesc('id')
            ->first();

        if ($previous?->project_choice !== 'manual') {
            return;
        }

        if ($previous->brain_project_id !== null) {
            if (! app(ProjectDirectory::class)->find($this->user_id, $previous->brain_project_id)) {
                return;
            }

            $this->brain_project_id = $previous->brain_project_id;
            // The first answer reminds the owner which project this is
            $this->context = [...($this->context ?? []), ProjectRecognition::INHERITED => true];
        }

        $this->project_choice = 'manual';
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function messages(): HasMany
    {
        return $this->hasMany(AiConversationMessage::class)->orderBy('created_at');
    }

    public function plans(): HasMany
    {
        return $this->hasMany(AiActionPlan::class);
    }

    /**
     * Add a message to this conversation.
     */
    public function addMessage(string $role, string $content, array $metadata = []): AiConversationMessage
    {
        $message = $this->messages()->create([
            'role' => $role,
            'content' => $content,
            'metadata' => $metadata,
        ]);

        $this->update([
            'message_count' => $this->message_count + 1,
            'last_activity_at' => now(),
        ]);

        return $message;
    }

    /**
     * Get recent messages for AI context window.
     */
    public function getRecentMessages(int $limit = 20): \Illuminate\Database\Eloquent\Collection
    {
        // messages() is ordered oldest first; without reorder() that order wins and
        // the query takes the oldest messages, so the AI got them back to front
        return $this->messages()
            ->reorder()
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->reverse()
            ->values();
    }

    /**
     * Build the messages array for AI API calls.
     */
    public function buildAiMessages(int $limit = 20): array
    {
        return $this->getRecentMessages($limit)->map(function ($msg) {
            return [
                'role' => $msg->role === 'tool' ? 'assistant' : $msg->role,
                'content' => $msg->content,
            ];
        })->toArray();
    }

    // Scopes
    public function scopeActive($query)
    {
        return $query->where('status', 'active');
    }

    public function scopeForUser($query, int $userId)
    {
        return $query->where('user_id', $userId);
    }

    public function scopeForChannel($query, string $channel)
    {
        return $query->where('channel', $channel);
    }

    /**
     * The conversation a user + channel is in now, or null when the next message opens a new one.
     */
    public static function findActive(int $userId, string $channel = 'web'): ?self
    {
        $conversation = static::forUser($userId)
            ->forChannel($channel)
            ->active()
            ->orderByDesc('last_activity_at')
            ->first();

        // None when the last message was > 2 hours ago
        // (increased from 30 min — short timeouts caused context loss during natural conversation pauses)
        return $conversation?->last_activity_at?->lt(now()->subMinutes(120)) ? null : $conversation;
    }

    /**
     * Get or create an active conversation for user + channel.
     */
    public static function getOrCreateActive(int $userId, string $channel = 'web'): self
    {
        return static::findActive($userId, $channel) ?? static::create([
            'user_id' => $userId,
            'channel' => $channel,
            'status' => 'active',
            'last_activity_at' => now(),
        ]);
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/**
 * A file one user added to the Brain chat. Its folder on the private disk holds image.jpg and
 * thumb.jpg for a photo; file.pdf, page-NNN.jpg and text-NNN.txt for a PDF.
 */
class BrainAttachment extends Model
{
    public const KIND_IMAGE = 'image';

    public const KIND_PDF = 'pdf';

    public const DISK = 'local';

    public const ROOT = 'brain-attachments';

    protected $fillable = [
        'user_id',
        'ai_conversation_id',
        'ai_conversation_message_id',
        'channel',
        'kind',
        'original_name',
        'size',
        'width',
        'height',
        'pages',
        'pages_read',
        'pages_rendered',
        'directory',
    ];

    protected $casts = [
        'size' => 'integer',
        'width' => 'integer',
        'height' => 'integer',
        'pages' => 'integer',
        'pages_read' => 'integer',
        'pages_rendered' => 'integer',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(AiConversation::class, 'ai_conversation_id');
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(AiConversationMessage::class, 'ai_conversation_message_id');
    }

    public function scopeForUser($query, int $userId)
    {
        return $query->where('user_id', $userId);
    }

    /** Added but not yet sent with a message */
    public function scopeUnsent($query)
    {
        return $query->whereNull('ai_conversation_message_id');
    }

    public function isImage(): bool
    {
        return $this->kind === self::KIND_IMAGE;
    }

    public function isPdf(): bool
    {
        return $this->kind === self::KIND_PDF;
    }

    public function mainFile(): string
    {
        return $this->isPdf() ? 'file.pdf' : 'image.jpg';
    }

    /**
     * The pictures a model can be shown.
     *
     * @return array<int, string>
     */
    public function pictureFiles(): array
    {
        if (! $this->isPdf()) {
            return ['image.jpg'];
        }

        $files = [];

        for ($page = 1; $page <= (int) $this->pages_rendered; $page++) {
            $files[] = sprintf('page-%03d.jpg', $page);
        }

        return $files;
    }

    public function pageText(int $page): string
    {
        return (string) Storage::disk(self::DISK)->get($this->directory.'/'.sprintf('text-%03d.txt', $page));
    }

    public function absolutePath(string $file): string
    {
        return Storage::disk(self::DISK)->path($this->directory.'/'.$file);
    }

    /**
     * What the chat page gets. Where the file is kept stays on the server.
     *
     * @return array{id:int, kind:string, name:string, size:int, width:?int, height:?int, pages:?int, url:string, thumb_url:?string, available:bool}
     */
    public function forPanel(): array
    {
        return [
            'id' => $this->id,
            'kind' => $this->kind,
            'name' => $this->original_name,
            'size' => $this->size,
            'width' => $this->width,
            'height' => $this->height,
            'pages' => $this->pages,
            // Relative, so that a wrong APP_URL behind a proxy does not break the pictures
            'url' => route('brain.attachments.file', $this->id, false),
            'thumb_url' => $this->isImage() ? route('brain.attachments.thumb', $this->id, false) : null,
            'available' => $this->isAvailable(),
        ];
    }

    public function isAvailable(): bool
    {
        return Storage::disk(self::DISK)->exists($this->directory.'/'.$this->mainFile());
    }
}

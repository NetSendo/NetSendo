<?php

namespace App\Services\Brain\Attachments;

use App\Models\BrainAttachment;
use App\Models\User;
use finfo;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Keeps the files of the Brain chat, each in a folder of its own on the private disk.
 */
class AttachmentStore
{
    private const PHOTO_TYPES = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];

    private const LABEL_LENGTH = 120;

    public function __construct(private ImageNormalizer $normalizer) {}

    public function enabled(): bool
    {
        return (bool) config('netsendo.brain_attachments.enabled');
    }

    /**
     * What the panel shows and checks before it sends a file.
     *
     * @return array{enabled: bool, pdf: bool, max_files: int, max_image_bytes: int, max_pdf_bytes: int}
     */
    public function limits(): array
    {
        return [
            'enabled' => $this->enabled(),
            'pdf' => false,
            'max_files' => (int) config('netsendo.brain_attachments.max_files'),
            'max_image_bytes' => $this->uploadable((int) config('netsendo.brain_attachments.max_image_bytes')),
            'max_pdf_bytes' => $this->uploadable((int) config('netsendo.brain_attachments.max_pdf_bytes')),
        ];
    }

    /** @throws AttachmentRejected */
    public function store(User $user, string $path, string $originalName, string $channel): BrainAttachment
    {
        if (! $this->enabled()) {
            throw new AttachmentRejected('disabled');
        }

        // The name and the type a sender claims say nothing about the content
        if (! in_array((new finfo(FILEINFO_MIME_TYPE))->file($path), self::PHOTO_TYPES, true)) {
            throw new AttachmentRejected('unsupported');
        }

        $size = (int) filesize($path);
        $maxBytes = (int) config('netsendo.brain_attachments.max_image_bytes');

        if ($size > $maxBytes) {
            throw new AttachmentRejected('too_large', ['limit' => round($maxBytes / 1048576, 1)]);
        }

        $this->guardPixels($path);

        $disk = Storage::disk(BrainAttachment::DISK);
        $directory = BrainAttachment::ROOT.'/'.$user->id.'/'.Str::uuid();
        $disk->makeDirectory($directory);

        try {
            $image = $disk->path($directory.'/image.jpg');
            $written = $this->normalizer->toJpeg($path, $image, (int) config('netsendo.brain_attachments.image_long_edge'));
            $this->normalizer->toJpeg($image, $disk->path($directory.'/thumb.jpg'), (int) config('netsendo.brain_attachments.thumb_long_edge'));

            return BrainAttachment::create([
                'user_id' => $user->id,
                'channel' => $channel,
                'kind' => BrainAttachment::KIND_IMAGE,
                'original_name' => $this->label($originalName),
                'size' => $size,
                'width' => $written['width'],
                'height' => $written['height'],
                'directory' => $directory,
            ]);
        } catch (Throwable $e) {
            $disk->deleteDirectory($directory);

            throw $e;
        }
    }

    public function delete(BrainAttachment $attachment): void
    {
        // The folder first: a row left behind can be deleted again, a folder left behind is lost.
        // The disk does not throw, it only answers false
        if (! Storage::disk(BrainAttachment::DISK)->deleteDirectory($attachment->directory)) {
            throw new RuntimeException("The folder of attachment {$attachment->id} could not be removed.");
        }

        $attachment->delete();
    }

    /** A small file can unpack into more memory than the server has, so the header is asked first */
    private function guardPixels(string $path): void
    {
        $header = @getimagesize($path);

        if ($header === false) {
            throw new AttachmentRejected('corrupt');
        }

        $pixels = $header[0] * $header[1];
        $allowed = (int) config('netsendo.brain_attachments.max_image_pixels');

        if ($pixels > $allowed || ! $this->fitsInMemory($pixels)) {
            throw new AttachmentRejected('too_many_pixels');
        }
    }

    /** Running out of memory ends PHP, so the need of decoding is estimated: 5 bytes per pixel */
    private function fitsInMemory(int $pixels): bool
    {
        $limit = ini_parse_quantity((string) ini_get('memory_limit'));

        // -1 means no limit
        return $limit < 0 || $pixels * 5 <= $limit - memory_get_usage();
    }

    /** PHP refuses a larger upload before the application sees it */
    private function uploadable(int $bytes): int
    {
        foreach (['upload_max_filesize', 'post_max_size'] as $setting) {
            $limit = ini_parse_quantity((string) ini_get($setting));

            // 0 means no limit
            if ($limit > 0) {
                $bytes = min($bytes, $limit);
            }
        }

        return $bytes;
    }

    /** The name the sender gave, only to be shown */
    private function label(string $name): string
    {
        $name = str_replace('\\', '/', mb_scrub($name, 'UTF-8'));
        $name = Str::afterLast($name, '/');
        // Control and invisible characters, some of which reverse the order of the text
        $name = trim((string) preg_replace('/\p{C}+/u', '', $name));
        $name = mb_substr($name, 0, self::LABEL_LENGTH);

        return in_array($name, ['', '.', '..'], true) ? 'file' : $name;
    }
}

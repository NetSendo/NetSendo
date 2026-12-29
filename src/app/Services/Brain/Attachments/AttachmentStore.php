<?php

namespace App\Services\Brain\Attachments;

use App\Models\AiConversation;
use App\Models\BrainAttachment;
use App\Models\User;
use finfo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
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

    /** A folder younger than this may belong to an upload that is still being made */
    private const ORPHAN_HOURS = 24;

    public function __construct(private ImageNormalizer $normalizer, private PdfReader $pdfReader) {}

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
            'pdf' => $this->pdfReader->available(),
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
        $type = (new finfo(FILEINFO_MIME_TYPE))->file($path);
        $isPdf = $type === 'application/pdf' && file_get_contents($path, length: 5) === '%PDF-';

        if (! $isPdf && ! in_array($type, self::PHOTO_TYPES, true)) {
            throw new AttachmentRejected('unsupported');
        }

        $size = (int) filesize($path);
        $maxBytes = (int) config('netsendo.brain_attachments.'.($isPdf ? 'max_pdf_bytes' : 'max_image_bytes'));

        if ($size > $maxBytes) {
            throw new AttachmentRejected('too_large', ['limit' => round($maxBytes / 1048576, 1)]);
        }

        if (! $isPdf) {
            $this->guardPixels($path);
        }

        $disk = Storage::disk(BrainAttachment::DISK);
        $directory = BrainAttachment::ROOT.'/'.$user->id.'/'.Str::uuid();
        $disk->makeDirectory($directory);

        try {
            $written = $isPdf ? $this->writePdf($path, $directory) : $this->writePhoto($path, $directory);

            return BrainAttachment::create([
                'user_id' => $user->id,
                'channel' => $channel,
                'original_name' => $this->label($originalName),
                'size' => $size,
                'directory' => $directory,
                ...$written,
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

    /**
     * The rows go at once, the folders when the surrounding transaction has committed: files
     * cannot be brought back if it is rolled back.
     */
    public function deleteForConversation(AiConversation $conversation): void
    {
        $query = BrainAttachment::where('ai_conversation_id', $conversation->id);
        $folders = $query->pluck('directory')->all();
        $query->delete();

        DB::afterCommit(function () use ($folders) {
            // A folder that stays has no row any more, so removeOrphans() takes it later
            foreach ($folders as $folder) {
                $this->deleteFolder($folder);
            }
        });
    }

    /** Uploads that were never sent with a message */
    public function removeUnsent(): int
    {
        $oldest = now()->subHours((int) config('netsendo.brain_attachments.unsent_hours'));
        $removed = 0;

        foreach (BrainAttachment::unsent()->where('created_at', '<', $oldest)->lazyById() as $attachment) {
            try {
                $this->delete($attachment);
                $removed++;
            } catch (Throwable $e) {
                Log::warning('An unsent file of the Brain chat could not be removed', [
                    'attachment_id' => $attachment->id,
                    'exception' => $e::class,
                ]);
            }
        }

        return $removed;
    }

    /** Folders nothing points to, as a deleted user leaves them: their rows go by cascade */
    public function removeOrphans(): int
    {
        $disk = Storage::disk(BrainAttachment::DISK);
        $oldest = now()->subHours(self::ORPHAN_HOURS)->getTimestamp();
        $known = BrainAttachment::pluck('directory')->flip();
        $removed = 0;

        foreach ($disk->directories(BrainAttachment::ROOT) as $userFolder) {
            try {
                $folders = $disk->directories($userFolder);
            } catch (Throwable $e) {
                Log::warning('A folder of the Brain chat could not be listed', ['folder' => $userFolder, 'exception' => $e::class]);

                continue;
            }

            foreach ($folders as $folder) {
                if (! $known->has($folder) && $this->isOlder($folder, $oldest) && $this->deleteFolder($folder)) {
                    $removed++;
                }
            }
        }

        return $removed;
    }

    /** @return array<string, mixed> the columns that describe a photo */
    private function writePhoto(string $path, string $directory): array
    {
        $disk = Storage::disk(BrainAttachment::DISK);
        $image = $disk->path($directory.'/image.jpg');
        $written = $this->normalizer->toJpeg($path, $image, (int) config('netsendo.brain_attachments.image_long_edge'));
        $this->normalizer->toJpeg($image, $disk->path($directory.'/thumb.jpg'), (int) config('netsendo.brain_attachments.thumb_long_edge'));

        return [
            'kind' => BrainAttachment::KIND_IMAGE,
            'width' => $written['width'],
            'height' => $written['height'],
        ];
    }

    /** @return array<string, mixed> the columns that describe a PDF */
    private function writePdf(string $path, string $directory): array
    {
        $disk = Storage::disk(BrainAttachment::DISK);
        $file = $disk->path($directory.'/file.pdf');

        if (! copy($path, $file)) {
            throw new RuntimeException('The file could not be stored.');
        }

        return ['kind' => BrainAttachment::KIND_PDF] + $this->pdfReader->read($file, $disk->path($directory));
    }

    private function isOlder(string $folder, int $timestamp): bool
    {
        try {
            return Storage::disk(BrainAttachment::DISK)->lastModified($folder) < $timestamp;
        } catch (Throwable $e) {
            Log::warning('The age of a Brain chat folder could not be read', ['folder' => $folder, 'exception' => $e::class]);

            return false;
        }
    }

    /** Never throws: one folder that stays must not keep the others */
    private function deleteFolder(string $folder): bool
    {
        try {
            if (Storage::disk(BrainAttachment::DISK)->deleteDirectory($folder)) {
                return true;
            }

            Log::warning('A folder of the Brain chat could not be removed', ['folder' => $folder]);
        } catch (Throwable $e) {
            Log::warning('A folder of the Brain chat could not be removed', ['folder' => $folder, 'exception' => $e::class]);
        }

        return false;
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

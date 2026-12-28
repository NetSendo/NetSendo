<?php

namespace App\Services;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Export and import files hold addresses and nothing else removes them: each folder keeps
 * a file only for a limited time.
 */
class TemporaryFiles
{
    /** Uploads waiting for their CRM import, on the "local" disk: one folder per user. */
    public const CRM_UPLOADS = 'crm-imports';

    public function removeAbandonedUploads(): void
    {
        $this->removeOlderThan(24, Storage::disk('local'), self::CRM_UPLOADS, withSubfolders: true);
    }

    /** On the default disk, where ExportSubscribersCsv writes them. */
    public function removeOldExports(): void
    {
        $this->removeOlderThan(48, Storage::disk(), 'exports', withSubfolders: false);
    }

    private function removeOlderThan(int $hours, Filesystem $disk, string $folder, bool $withSubfolders): void
    {
        $oldest = now()->subHours($hours)->getTimestamp();

        foreach ($disk->listContents($folder, $withSubfolders) as $file) {
            if (!$file->isFile() || $file->lastModified() >= $oldest) {
                continue;
            }

            try {
                if (!$disk->delete($file->path())) {
                    Log::warning('Old file could not be removed', ['path' => $file->path()]);
                }
            } catch (\Throwable $e) {
                Log::warning('Old file could not be removed', ['path' => $file->path(), 'exception' => $e::class]);
            }
        }
    }
}

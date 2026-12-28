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
        $this->removeOlderThan(24, 'local', self::CRM_UPLOADS, withSubfolders: true);
    }

    /** On the default disk, where ExportSubscribersCsv writes them. */
    public function removeOldExports(): void
    {
        $this->removeOlderThan(48, null, 'exports', withSubfolders: false);
    }

    /** A null disk is the default one. Nothing here throws: the maintenance goes on. */
    private function removeOlderThan(int $hours, ?string $diskName, string $folder, bool $withSubfolders): void
    {
        $oldest = now()->subHours($hours)->getTimestamp();

        try {
            $disk = Storage::disk($diskName);

            foreach ($disk->listContents($folder, $withSubfolders) as $file) {
                if ($file->isFile() && $file->lastModified() < $oldest) {
                    $this->remove($disk, $file->path());
                }
            }
        } catch (\Throwable $e) {
            Log::warning('Old files could not be listed', ['folder' => $folder, 'exception' => $e::class]);
        }
    }

    private function remove(Filesystem $disk, string $path): void
    {
        try {
            if (!$disk->delete($path)) {
                Log::warning('Old file could not be removed', ['path' => $path]);
            }
        } catch (\Throwable $e) {
            Log::warning('Old file could not be removed', ['path' => $path, 'exception' => $e::class]);
        }
    }
}

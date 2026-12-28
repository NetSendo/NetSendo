<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Finder\SplFileInfo;

/**
 * Takes uploads that a webserver would run as a script out of the public folder.
 *
 * The upload code names files after their content and cannot store one like that; this command is
 * for those from before. It goes by the extension only, and none of these belongs to a format the
 * panel accepts. The files are moved, not deleted: to `quarantine/` on the private disk, where
 * the webserver does not reach them and the administrator can look at them.
 */
class QuarantineUploadedScripts extends Command
{
    protected $signature = 'uploads:quarantine-scripts {--dry-run : Only list the files}';

    protected $description = 'Move uploaded files with a script extension out of the public folder';

    /** Folders of the public disk that the panel's uploads go to. */
    private const UPLOAD_FOLDERS = ['cardintel', 'media', 'templates'];

    private const SCRIPT = '/\.(php\d*|phtml|phps|pht|phar)$/iD';

    public function handle(): int
    {
        $failed = false;

        // One folder or file that cannot be handled does not keep the others where they are
        foreach (self::UPLOAD_FOLDERS as $folder) {
            try {
                $paths = $this->scriptsIn($folder);
            } catch (\Throwable $e) {
                $failed = true;
                $this->error("Could not be read: {$folder}");
                report($e);

                continue;
            }

            foreach ($paths as $path) {
                if ($this->option('dry-run')) {
                    $this->line($path);

                    continue;
                }

                try {
                    $movedTo = $this->quarantine($path);
                    $this->warn("Moved to quarantine: {$path}");
                    Log::warning('Uploaded script moved out of the public folder', ['file' => $path, 'moved_to' => $movedTo]);
                } catch (\Throwable $e) {
                    $failed = true;
                    $this->error("Could not be moved: {$path}");
                    report($e);
                }
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /** @return array<int, string> paths on the public disk */
    private function scriptsIn(string $folder): array
    {
        $root = Storage::disk('public')->path($folder);
        if (! is_dir($root)) {
            return [];
        }

        // Links are left alone: an upload is never one, somebody made it on the server
        $files = Finder::create()->files()->in($root)
            ->ignoreDotFiles(false)->ignoreVCS(false)->ignoreUnreadableDirs()
            ->name(self::SCRIPT)
            ->filter(fn (SplFileInfo $file) => ! $file->isLink());

        return array_values(array_map(
            fn (SplFileInfo $file) => "{$folder}/{$file->getRelativePathname()}",
            iterator_to_array($files, false),
        ));
    }

    /** @return string the new path on the private disk */
    private function quarantine(string $path): string
    {
        $target = "quarantine/{$path}";
        for ($copy = 1; Storage::disk('local')->exists($target); $copy++) {
            $target = "quarantine/{$path}.{$copy}";
        }

        File::ensureDirectoryExists(dirname(Storage::disk('local')->path($target)));
        if (! File::move(Storage::disk('public')->path($path), Storage::disk('local')->path($target))) {
            throw new \RuntimeException("Could not move {$path} to {$target}");
        }

        return $target;
    }
}

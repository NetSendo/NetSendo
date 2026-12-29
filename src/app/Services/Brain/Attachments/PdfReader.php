<?php

namespace App\Services\Brain\Attachments;

use RuntimeException;
use Symfony\Component\Process\Exception\ExceptionInterface as ProcessException;
use Symfony\Component\Process\Process;

/**
 * Turns a PDF into page pictures and page texts with the programs of poppler. They get their
 * arguments as a list, so nothing in a file name is ever read by a shell.
 */
class PdfReader
{
    private const BINARIES = ['pdfinfo', 'pdftotext', 'pdftoppm'];

    public function available(): bool
    {
        foreach (self::BINARIES as $binary) {
            try {
                $exit = $this->process($binary, ['-v'])->run();
            } catch (ProcessException) {
                return false;
            }

            // Some versions of poppler answer -v with an error code; these two mean nothing started
            if (in_array($exit, [126, 127], true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Writes page-NNN.jpg (first pdf_pages_rendered pages) and text-NNN.txt (first pdf_pages_read
     * pages) into $targetDir.
     *
     * @return array{pages: int, pages_read: int, pages_rendered: int}
     *
     * @throws AttachmentRejected pdf_unavailable | pdf_password | corrupt
     */
    public function read(string $pdfPath, string $targetDir): array
    {
        if (! $this->available()) {
            throw new AttachmentRejected('pdf_unavailable');
        }

        $pages = $this->pageCount($pdfPath);
        $read = min($pages, (int) config('netsendo.brain_attachments.pdf_pages_read'));
        $rendered = min($pages, (int) config('netsendo.brain_attachments.pdf_pages_rendered'));

        $this->writeTexts($pdfPath, $targetDir, $read);
        $this->writePictures($pdfPath, $targetDir, $rendered);

        return ['pages' => $pages, 'pages_read' => $read, 'pages_rendered' => $rendered];
    }

    private function pageCount(string $pdfPath): int
    {
        if (! preg_match('/^Pages:\s+(\d+)/m', $this->output('pdfinfo', [$pdfPath]), $found) || (int) $found[1] < 1) {
            throw new AttachmentRejected('corrupt');
        }

        return (int) $found[1];
    }

    private function writeTexts(string $pdfPath, string $targetDir, int $pages): void
    {
        if ($pages < 1) {
            return;
        }

        // A form feed closes every page
        $texts = explode("\f", $this->output('pdftotext', [
            '-f', '1', '-l', (string) $pages, '-enc', 'UTF-8', $pdfPath, '-',
        ]));

        for ($page = 1; $page <= $pages; $page++) {
            if (file_put_contents($targetDir.'/'.sprintf('text-%03d.txt', $page), $texts[$page - 1] ?? '') === false) {
                throw new RuntimeException('The text of a page could not be written.');
            }
        }
    }

    private function writePictures(string $pdfPath, string $targetDir, int $pages): void
    {
        if ($pages < 1) {
            return;
        }

        $this->output('pdftoppm', [
            '-jpeg', '-scale-to', (string) (int) config('netsendo.brain_attachments.pdf_page_long_edge'),
            '-f', '1', '-l', (string) $pages, $pdfPath, $targetDir.'/page',
        ]);

        // pdftoppm pads the page number to the length of the last one of the document
        foreach (scandir($targetDir) as $file) {
            if (preg_match('/^page-(\d+)\.jpg$/', $file, $found)) {
                rename($targetDir.'/'.$file, $targetDir.'/'.sprintf('page-%03d.jpg', $found[1]));
            }
        }

        // The stored count promises these files to whoever shows them
        for ($page = 1; $page <= $pages; $page++) {
            if (! is_file($targetDir.'/'.sprintf('page-%03d.jpg', $page))) {
                throw new AttachmentRejected('corrupt');
            }
        }
    }

    /**
     * What a program printed. Its complaints may quote the file, so they are never passed on.
     *
     * @param  array<int, string>  $arguments
     */
    private function output(string $binary, array $arguments): string
    {
        $process = $this->process($binary, $arguments);

        try {
            $process->run();
        } catch (ProcessException) {
            // Too slow, or killed for what it took from the server
            throw new AttachmentRejected('corrupt');
        }

        if (! $process->isSuccessful()) {
            throw new AttachmentRejected(
                str_contains($process->getErrorOutput(), 'Incorrect password') ? 'pdf_password' : 'corrupt'
            );
        }

        return $process->getOutput();
    }

    /** @param  array<int, string>  $arguments */
    private function process(string $binary, array $arguments): Process
    {
        $folder = (string) config('netsendo.brain_attachments.poppler_path');

        if ($folder !== '') {
            $binary = rtrim($folder, '/').'/'.$binary;
        }

        $process = new Process([$binary, ...$arguments]);
        $process->setTimeout((int) config('netsendo.brain_attachments.process_timeout'));

        return $process;
    }
}

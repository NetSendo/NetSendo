<?php

namespace App\Services\Brain\Attachments;

use Closure;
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

    private const COMPLAINT_BYTES = 4096;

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
     * pages) into $targetDir. The texts together stay within pdf_text_max_bytes, so pages_read
     * can be lower.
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

        $read = $this->writeTexts($pdfPath, $targetDir, $read);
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

    /**
     * Writes the text of each page as it arrives. A small PDF can hold more text than PHP has
     * memory, so the program is stopped once the cap is reached.
     *
     * @return int the number of pages that got a text file
     */
    private function writeTexts(string $pdfPath, string $targetDir, int $pages): int
    {
        if ($pages < 1) {
            return 0;
        }

        $left = (int) config('netsendo.brain_attachments.pdf_text_max_bytes');
        $written = 0;
        $text = '';
        $write = function (string $text) use ($targetDir, &$written, &$left): void {
            if (file_put_contents($targetDir.'/'.sprintf('text-%03d.txt', ++$written), $text) === false) {
                throw new RuntimeException('The text of a page could not be written.');
            }

            $left -= strlen($text);
        };
        // The page that crosses the cap, cut between two characters
        $writeCut = function () use (&$text, &$left, $write): void {
            $cut = mb_strcut($text, 0, max(0, $left), 'UTF-8');

            if ($cut !== '') {
                $write($cut);
            }
        };
        $full = false;

        $this->stream('pdftotext', ['-f', '1', '-l', (string) $pages, '-enc', 'UTF-8', $pdfPath, '-'],
            function (string $piece) use (&$text, &$left, &$written, &$full, $pages, $write, $writeCut): bool {
                // A form feed closes every page
                foreach (explode("\f", $piece) as $index => $part) {
                    if ($index > 0) {
                        $write($text);
                        $text = '';
                    }

                    if ($written >= $pages) {
                        return false;
                    }

                    $text .= $part;

                    if (strlen($text) > $left) {
                        $writeCut();
                        $full = true;

                        return false;
                    }
                }

                return true;
            });

        // Pages the program said nothing more about
        while (! $full && $written < $pages) {
            $write($text);
            $text = '';
        }

        return $written;
    }

    private function writePictures(string $pdfPath, string $targetDir, int $pages): void
    {
        if ($pages < 1) {
            return;
        }

        $this->stream('pdftoppm', [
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
     * All a program printed, for the ones that print little.
     *
     * @param  array<int, string>  $arguments
     */
    private function output(string $binary, array $arguments): string
    {
        $output = '';
        $this->stream($binary, $arguments, function (string $piece) use (&$output): bool {
            $output .= $piece;

            return true;
        });

        return $output;
    }

    /**
     * Runs a program and hands what it prints to $take piece by piece, keeping none of it. When
     * $take answers false the program is stopped. Its complaints may quote the file, so they are
     * never passed on.
     *
     * @param  array<int, string>  $arguments
     * @param  (Closure(string): bool)|null  $take
     */
    private function stream(string $binary, array $arguments, ?Closure $take = null): void
    {
        $process = $this->process($binary, $arguments);
        $complaint = '';

        try {
            $process->start();

            // The iterator empties the output buffer of the process as it goes
            foreach ($process as $type => $piece) {
                if ($type === Process::ERR) {
                    $complaint = substr($complaint.$piece, 0, self::COMPLAINT_BYTES);
                } elseif ($take !== null && ! $take($piece)) {
                    $process->stop(0);

                    return;
                }
            }

            $process->wait();
        } catch (ProcessException) {
            // Too slow, or killed for what it took from the server
            throw new AttachmentRejected('corrupt');
        }

        if (! $process->isSuccessful()) {
            throw new AttachmentRejected(str_contains($complaint, 'Incorrect password') ? 'pdf_password' : 'corrupt');
        }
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

<?php

namespace App\Services\Brain\Attachments;

use Closure;
use RuntimeException;

/**
 * Turns a PDF into page pictures and page texts with the programs of poppler. They get their
 * arguments as a list, so nothing in a file name is ever read by a shell. Their output is read
 * here and not through Symfony's Process, which hands over all that arrived since it last looked
 * as one string of any size.
 */
class PdfReader
{
    private const BINARIES = ['pdfinfo', 'pdftotext', 'pdftoppm'];

    private const PIECE_BYTES = 65536;

    private const COMPLAINT_BYTES = 4096;

    /** Of pdfinfo only the page count and the line about encryption are wanted */
    private const ANSWER_BYTES = 65536;

    public function available(): bool
    {
        if (! $this->canStartPrograms()) {
            return false;
        }

        foreach (self::BINARIES as $binary) {
            try {
                [$exit] = $this->run($binary, ['-v']);
            } catch (AttachmentRejected) {
                return false;
            }

            // Some versions of poppler answer -v with an error code; these two mean nothing started
            if (in_array($exit, [126, 127], true)) {
                return false;
            }
        }

        return true;
    }

    /** Some hosts switch these functions off, and calling one that is off is an error of PHP */
    protected function canStartPrograms(): bool
    {
        return array_all(['proc_open', 'proc_close', 'proc_get_status', 'proc_terminate'], fn (string $name) => function_exists($name));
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
     * The beginning of what a program printed, for the ones that print little.
     *
     * @param  array<int, string>  $arguments
     */
    private function output(string $binary, array $arguments): string
    {
        $output = '';
        $this->stream($binary, $arguments, function (string $piece) use (&$output): bool {
            $output = substr($output.$piece, 0, self::ANSWER_BYTES);

            return true;
        });

        return $output;
    }

    /**
     * Runs a program that has to succeed, unless $take stopped it. Its complaints may quote the
     * file, so they are never passed on.
     *
     * @param  array<int, string>  $arguments
     * @param  (Closure(string): bool)|null  $take
     */
    private function stream(string $binary, array $arguments, ?Closure $take = null): void
    {
        [$exit, $complaint] = $this->run($binary, $arguments, $take);

        // Null: stopped because nothing more of it was wanted
        if ($exit !== null && $exit !== 0) {
            throw new AttachmentRejected(str_contains($complaint, 'Incorrect password') ? 'pdf_password' : 'corrupt');
        }
    }

    /**
     * Runs a program and hands what it prints to $take in pieces of at most PIECE_BYTES, keeping
     * none of it. When $take answers false the program is stopped. It never outlives this method.
     *
     * @param  array<int, string>  $arguments
     * @param  (Closure(string): bool)|null  $take
     * @return array{?int, string} the exit code (null when stopped) and the start of its complaints
     *
     * @throws AttachmentRejected pdf_unavailable when it cannot be started, corrupt when it takes
     *                            too long or something else ends it
     */
    private function run(string $binary, array $arguments, ?Closure $take = null): array
    {
        $folder = (string) config('netsendo.brain_attachments.poppler_path');

        if ($folder !== '') {
            $binary = rtrim($folder, '/').'/'.$binary;
        }

        $deadline = microtime(true) + (int) config('netsendo.brain_attachments.process_timeout');

        // A missing program raises a warning besides returning false
        $process = @proc_open(
            [$binary, ...$arguments],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );

        if ($process === false) {
            throw new AttachmentRejected('pdf_unavailable');
        }

        try {
            foreach ($pipes as $pipe) {
                stream_set_blocking($pipe, false);
                // Data waiting in PHP's own buffer would be invisible to stream_select()
                stream_set_read_buffer($pipe, 0);
            }

            $open = $pipes;
            $complaint = '';

            // Both pipes are emptied: a program blocks for good on the one nobody reads
            while ($open !== []) {
                if (microtime(true) > $deadline) {
                    throw new AttachmentRejected('corrupt');
                }

                $status = proc_get_status($process);
                $ready = $open;
                $write = $except = null;

                // A signal to PHP interrupts the wait with a warning, then it is simply asked again
                if (! @stream_select($ready, $write, $except, 0, 50_000)) {
                    // Nothing left to read from a program that had ended before the wait
                    if (! $status['running']) {
                        break;
                    }

                    continue;
                }

                foreach ($ready as $key => $pipe) {
                    // stream_select() keeps the keys: 1 is the output, 2 the complaints
                    $piece = (string) fread($pipe, self::PIECE_BYTES);

                    if ($piece === '') {
                        if (feof($pipe)) {
                            unset($open[$key]);
                        }
                    } elseif ($key === 2) {
                        $complaint = substr($complaint.$piece, 0, self::COMPLAINT_BYTES);
                    } elseif ($take !== null && ! $take($piece)) {
                        return [null, $complaint];
                    }
                }
            }

            // It may have closed its pipes and still be at work
            while (($status = proc_get_status($process))['running']) {
                if (microtime(true) > $deadline) {
                    throw new AttachmentRejected('corrupt');
                }

                usleep(1000);
            }

            // Killed, for example for what it took from the server
            if ($status['signaled']) {
                throw new AttachmentRejected('corrupt');
            }

            return [$status['exitcode'], $complaint];
        } finally {
            $this->end($process);
            array_map(fclose(...), $pipes);
            proc_close($process);
        }
    }

    /** Asks a program that still runs to stop and, if it does not, kills it */
    private function end($process): void
    {
        // Its process number may belong to another program once it has ended
        if (! proc_get_status($process)['running']) {
            return;
        }

        proc_terminate($process);
        $patience = microtime(true) + 0.2;

        while (proc_get_status($process)['running']) {
            if (microtime(true) > $patience) {
                // SIGKILL, by number: the constant comes with pcntl, which a web server may not load
                proc_terminate($process, 9);

                return;
            }

            usleep(1000);
        }
    }
}

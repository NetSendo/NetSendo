<?php

namespace Tests\Feature\Brain\Attachments;

use App\Services\Brain\Attachments\AttachmentRejected;
use App\Services\Brain\Attachments\PdfReader;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class PdfReaderTest extends TestCase
{
    private string $folder;

    private string $target;

    protected function setUp(): void
    {
        parent::setUp();

        $this->folder = sys_get_temp_dir().'/pdf-reader-'.bin2hex(random_bytes(8));
        $this->target = $this->folder.'/pages';
        File::makeDirectory($this->target, recursive: true);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->folder);

        parent::tearDown();
    }

    public function test_pages_become_pictures_and_texts(): void
    {
        $this->useRealPoppler();

        $result = $this->read('three-pages.pdf');

        $this->assertSame(['pages' => 3, 'pages_read' => 3, 'pages_rendered' => 3], $result);

        foreach (['page-001.jpg', 'page-002.jpg', 'page-003.jpg'] as $file) {
            $picture = getimagesize($this->target.'/'.$file);
            $this->assertSame(IMAGETYPE_JPEG, $picture[2]);
            $this->assertSame(1600, max($picture[0], $picture[1]));
        }

        $this->assertStringContainsString('Page 1 of the offer', $this->text(1));
        $this->assertStringContainsString('Zażółć gęślą jaźń', $this->text(1));
        $this->assertStringContainsString('Page 3 of the offer', $this->text(3));
        $this->assertStringNotContainsString('Page 2', $this->text(1));
    }

    public function test_a_scan_without_text_is_still_read(): void
    {
        $this->useRealPoppler();

        $result = $this->read('scan.pdf');

        $this->assertSame(2, $result['pages']);
        $this->assertFileExists($this->target.'/page-001.jpg');
        $this->assertFileExists($this->target.'/page-002.jpg');
        $this->assertSame('', trim($this->text(1)));
        $this->assertSame('', trim($this->text(2)));
    }

    public function test_only_the_first_pages_are_rendered_and_read(): void
    {
        $this->useRealPoppler();
        config([
            'netsendo.brain_attachments.pdf_pages_rendered' => 1,
            'netsendo.brain_attachments.pdf_pages_read' => 2,
        ]);

        $result = $this->read('three-pages.pdf');

        $this->assertSame(['pages' => 3, 'pages_read' => 2, 'pages_rendered' => 1], $result);
        $this->assertFileExists($this->target.'/page-001.jpg');
        $this->assertFileDoesNotExist($this->target.'/page-002.jpg');
        $this->assertFileExists($this->target.'/text-002.txt');
        $this->assertFileDoesNotExist($this->target.'/text-003.txt');
    }

    public function test_a_password_pdf_is_rejected(): void
    {
        $this->useRealPoppler();

        $this->assertRejected('pdf_password', $this->fixture('password.pdf'));
    }

    public function test_page_files_get_fixed_names_whatever_pdftoppm_calls_them(): void
    {
        $this->usePoppler($this->fixture('fake-poppler'));

        $result = $this->read('three-pages.pdf');

        $this->assertSame(['pages' => 3, 'pages_read' => 3, 'pages_rendered' => 3], $result);
        $this->assertSame(
            ['page-001.jpg', 'page-002.jpg', 'page-003.jpg', 'text-001.txt', 'text-002.txt', 'text-003.txt'],
            array_values(array_diff(scandir($this->target), ['.', '..'])),
        );
        $this->assertSame('two', $this->text(2));
    }

    public function test_a_failing_binary_means_a_corrupt_file(): void
    {
        $this->usePoppler($this->fixture('fake-poppler'));
        $broken = $this->folder.'/broken.pdf';
        copy($this->fixture('three-pages.pdf'), $broken);

        $this->assertRejected('corrupt', $broken);
    }

    public function test_a_binary_that_takes_too_long_means_a_corrupt_file(): void
    {
        $this->usePoppler($this->slowPoppler());
        config(['netsendo.brain_attachments.process_timeout' => 1]);

        $this->assertRejected('corrupt', $this->fixture('three-pages.pdf'));
    }

    public function test_a_missing_binary_means_pdf_reading_is_unavailable(): void
    {
        $this->usePoppler($this->folder);

        $this->assertFalse((new PdfReader)->available());
        $this->assertRejected('pdf_unavailable', $this->fixture('three-pages.pdf'));
    }

    public function test_all_three_binaries_are_needed(): void
    {
        foreach (['pdfinfo', 'pdftotext'] as $binary) {
            copy($this->fixture('fake-poppler/'.$binary), $this->folder.'/'.$binary);
            chmod($this->folder.'/'.$binary, 0755);
        }
        $this->usePoppler($this->folder);

        $this->assertFalse((new PdfReader)->available());

        $this->usePoppler($this->fixture('fake-poppler'));

        $this->assertTrue((new PdfReader)->available());
    }

    public function test_binaries_run_without_a_shell(): void
    {
        $this->useRealPoppler();
        $name = $this->folder.'/a; touch x.pdf';
        copy($this->fixture('three-pages.pdf'), $name);
        $before = getcwd();
        chdir($this->folder);

        try {
            $result = (new PdfReader)->read($name, $this->target);
        } finally {
            chdir($before);
        }

        $this->assertSame(3, $result['pages']);
        $this->assertFileDoesNotExist($this->folder.'/x');
        $this->assertFileDoesNotExist($this->folder.'/x.pdf');
    }

    private function useRealPoppler(): void
    {
        $this->usePoppler('');

        if (! (new PdfReader)->available()) {
            $this->markTestSkipped('poppler is not installed');
        }
    }

    private function usePoppler(string $path): void
    {
        config(['netsendo.brain_attachments.poppler_path' => $path]);
    }

    private function slowPoppler(): string
    {
        foreach (['pdfinfo', 'pdftotext', 'pdftoppm'] as $binary) {
            file_put_contents($this->folder.'/'.$binary, "#!/bin/sh\n[ \"\$1\" = \"-v\" ] && exit 0\nexec sleep 5\n");
            chmod($this->folder.'/'.$binary, 0755);
        }

        return $this->folder;
    }

    /** @return array{pages: int, pages_read: int, pages_rendered: int} */
    private function read(string $fixture): array
    {
        return (new PdfReader)->read($this->fixture($fixture), $this->target);
    }

    private function text(int $page): string
    {
        return file_get_contents($this->target.sprintf('/text-%03d.txt', $page));
    }

    private function fixture(string $name): string
    {
        return base_path('tests/Fixtures/brain-attachments/'.$name);
    }

    private function assertRejected(string $reason, string $path): void
    {
        try {
            (new PdfReader)->read($path, $this->target);
        } catch (AttachmentRejected $rejection) {
            $this->assertSame($reason, $rejection->reason);

            return;
        }

        $this->fail(basename($path).' was accepted.');
    }
}

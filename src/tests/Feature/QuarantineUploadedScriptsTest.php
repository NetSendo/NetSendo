<?php

namespace Tests\Feature;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Uploads used to keep the extension of the name the browser sent. New ones cannot be stored as a
 * script any more; uploads:quarantine-scripts takes those from before out of the public folder.
 */
class QuarantineUploadedScriptsTest extends TestCase
{
    private const SCRIPTS = [
        'cardintel/7/one.php',
        'cardintel/7/two.PHP',
        'media/7/2026/02/three.phtml',
        'media/7/2026/02/four.php8',
        'templates/images/five.phar',
    ];

    private const OTHERS = [
        'cardintel/7/card.jpg',
        'cardintel/7/card.heic',
        'media/7/2026/02/logo.svg',
        'media/7/2026/02/offer.pdf',
        'media/7/2026/02/page.html',
        'media/7/2026/02/php',
        'media/7/2026/02/about-php.png',
        'media/7/2026/02/card.php.jpg',
        'templates/thumbnails/template-1-2.png',
        // Not an upload folder of the panel: whoever put it there did it on the server
        'tools/status.php',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Storage::fake('local');
        foreach ([...self::SCRIPTS, ...self::OTHERS] as $path) {
            Storage::disk('public')->put($path, "content of {$path}");
        }
    }

    public function test_scripts_are_moved_out_of_the_public_folder_and_nothing_else_is(): void
    {
        Log::spy();

        $this->artisan('uploads:quarantine-scripts')->assertSuccessful();

        $this->assertEqualsCanonicalizing(self::OTHERS, Storage::disk('public')->allFiles());
        $this->assertEqualsCanonicalizing(
            array_map(fn (string $path) => "quarantine/{$path}", self::SCRIPTS),
            Storage::disk('local')->allFiles(),
        );
        foreach (self::SCRIPTS as $path) {
            $this->assertSame("content of {$path}", Storage::disk('local')->get("quarantine/{$path}"));
        }
        Log::shouldHaveReceived('warning')->times(count(self::SCRIPTS));
    }

    public function test_a_dry_run_only_lists_them(): void
    {
        $command = $this->artisan('uploads:quarantine-scripts', ['--dry-run' => true]);
        foreach (self::SCRIPTS as $path) {
            $command->expectsOutputToContain($path);
        }
        $command->assertSuccessful()->run();

        $this->assertEqualsCanonicalizing([...self::SCRIPTS, ...self::OTHERS], Storage::disk('public')->allFiles());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_a_file_that_could_not_be_copied_is_not_lost(): void
    {
        // A file where the folder should be
        Storage::disk('local')->put('quarantine', '');

        $this->artisan('uploads:quarantine-scripts')->assertFailed();

        $this->assertEqualsCanonicalizing([...self::SCRIPTS, ...self::OTHERS], Storage::disk('public')->allFiles());
    }

    public function test_a_link_or_a_folder_it_cannot_read_does_not_stop_it(): void
    {
        $public = Storage::disk('public');
        symlink($public->path('media/7/2026/02/about-php.png'), $public->path('cardintel/7/linked.png'));
        symlink($public->path('tools/status.php'), $public->path('cardintel/7/linked.php'));
        $public->put('cardintel/8/closed.jpg', '');
        chmod($public->path('cardintel/8'), 0000);

        try {
            $this->artisan('uploads:quarantine-scripts')->run();
        } finally {
            chmod($public->path('cardintel/8'), 0755);
        }

        foreach (self::SCRIPTS as $path) {
            $this->assertFileDoesNotExist($public->path($path));
            $this->assertSame("content of {$path}", Storage::disk('local')->get("quarantine/{$path}"));
        }
        // Whoever made a link did it on the server
        $this->assertTrue(is_link($public->path('cardintel/7/linked.png')));
        $this->assertTrue(is_link($public->path('cardintel/7/linked.php')));
        $this->assertFileExists($public->path('tools/status.php'));
    }

    public function test_an_earlier_file_in_quarantine_is_kept(): void
    {
        Storage::disk('local')->put('quarantine/cardintel/7/one.php', 'the first one');

        $this->artisan('uploads:quarantine-scripts')->assertSuccessful();

        $this->assertSame('the first one', Storage::disk('local')->get('quarantine/cardintel/7/one.php'));
        $contents = array_map(fn (string $path) => Storage::disk('local')->get($path), Storage::disk('local')->allFiles('quarantine/cardintel/7'));
        $this->assertContains('content of cardintel/7/one.php', $contents);
        $this->assertFalse(Storage::disk('public')->exists('cardintel/7/one.php'));
    }

    public function test_without_any_upload_it_does_nothing(): void
    {
        Storage::fake('public');

        $this->artisan('uploads:quarantine-scripts')->doesntExpectOutputToContain('.')->assertSuccessful();
    }

    public function test_it_runs_by_itself_every_hour(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->sole(fn (Event $event) => str_contains((string) $event->command, 'uploads:quarantine-scripts'));

        $this->assertMatchesRegularExpression('/^\d+ \* \* \* \*$/', $event->expression);
    }
}

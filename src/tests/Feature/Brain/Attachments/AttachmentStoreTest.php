<?php

namespace Tests\Feature\Brain\Attachments;

use App\Models\AiConversation;
use App\Models\BrainAttachment;
use App\Models\User;
use App\Services\Brain\Attachments\AttachmentRejected;
use App\Services\Brain\Attachments\AttachmentStore;
use App\Services\Brain\Attachments\ImageNormalizer;
use App\Services\Brain\Attachments\PdfReader;
use App\Services\Erasure\PersonalDataMap;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class AttachmentStoreTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        config(['netsendo.brain_attachments.enabled' => true]);
        $this->user = User::factory()->create();
    }

    public function test_a_photo_is_stored_as_a_jpeg_in_the_users_private_folder(): void
    {
        $attachment = $this->store('photo.jpg');

        $this->assertSame(BrainAttachment::KIND_IMAGE, $attachment->kind);
        $this->assertSame($this->user->id, $attachment->user_id);
        $this->assertSame('web', $attachment->channel);
        $this->assertSame('photo.jpg', $attachment->original_name);
        $this->assertSame(filesize($this->fixture('photo.jpg')), $attachment->size);
        $this->assertSame([1200, 800], [$attachment->width, $attachment->height]);
        $this->assertMatchesRegularExpression("#^brain-attachments/{$this->user->id}/[0-9a-f-]{36}$#", $attachment->directory);

        Storage::disk('local')->assertExists([$attachment->directory.'/image.jpg', $attachment->directory.'/thumb.jpg']);
        $this->assertSame(IMAGETYPE_JPEG, getimagesize($attachment->absolutePath('image.jpg'))[2]);
        $this->assertSame([480, 320], array_slice(getimagesize($attachment->absolutePath('thumb.jpg')), 0, 2));

        $this->assertNull($attachment->ai_conversation_message_id);
        $this->assertSame([$attachment->id], BrainAttachment::forUser($this->user->id)->unsent()->pluck('id')->all());
        $this->assertTrue($attachment->isImage());
        $this->assertFalse($attachment->isPdf());
        $this->assertSame('image.jpg', $attachment->mainFile());
        $this->assertSame(['image.jpg'], $attachment->pictureFiles());
        $this->assertTrue($attachment->isAvailable());
    }

    public function test_without_gd_the_feature_is_off(): void
    {
        $this->assertTrue(app(AttachmentStore::class)->enabled());
        $this->app->instance(ImageNormalizer::class, new class extends ImageNormalizer
        {
            protected function hasGd(): bool
            {
                return false;
            }
        });

        $this->assertFalse(app(AttachmentStore::class)->enabled());
        $this->assertFalse(app(AttachmentStore::class)->limits()['enabled']);
        $this->actingAs($this->user)
            ->post(route('brain.api.attachments.store'), ['file' => new UploadedFile($this->fixture('photo.jpg'), 'photo.jpg', test: true)], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonPath('message', __('brain.attachments.rejected.disabled'));
        $this->assertSame(0, BrainAttachment::count());
    }

    public function test_a_long_edge_over_the_limit_is_scaled_down(): void
    {
        config(['netsendo.brain_attachments.image_long_edge' => 600]);

        $attachment = $this->store('photo.jpg');

        $this->assertSame([600, 400], [$attachment->width, $attachment->height]);
        $this->assertSame([600, 400], array_slice(getimagesize($attachment->absolutePath('image.jpg')), 0, 2));
    }

    public function test_a_sideways_phone_photo_comes_out_upright(): void
    {
        $attachment = $this->store('rotated.jpg');

        $this->assertSame([1200, 800], [$attachment->width, $attachment->height]);
        [$red, $green, $blue] = $this->pixel($attachment, 5, 5);
        $this->assertGreaterThan(200, $red);
        $this->assertLessThan(60, $green);
        $this->assertLessThan(60, $blue);
    }

    public function test_exif_data_is_gone_after_storing(): void
    {
        $source = exif_read_data($this->fixture('rotated.jpg'), null, true);
        $this->assertArrayHasKey('GPS', $source);

        $exif = exif_read_data($this->store('rotated.jpg')->absolutePath('image.jpg'), null, true);

        $this->assertArrayNotHasKey('GPS', $exif);
        $this->assertArrayNotHasKey('IFD0', $exif);
    }

    public function test_transparency_becomes_white(): void
    {
        $attachment = $this->store('alpha.png');

        $this->assertSame([255, 255, 255], $this->pixel($attachment, 0, 0));
    }

    public function test_a_colour_marked_as_transparent_becomes_white(): void
    {
        config(['netsendo.brain_attachments.image_long_edge' => 200]);

        $attachment = $this->store('colour-key.png');

        $this->assertSame([255, 255, 255], $this->pixel($attachment, 0, 0));
    }

    public function test_webp_and_the_first_frame_of_a_gif_are_accepted(): void
    {
        $webp = $this->store('picture.webp');
        $gif = $this->store('animated.gif');

        $this->assertSame([640, 480], [$webp->width, $webp->height]);
        $this->assertSame([60, 40], [$gif->width, $gif->height]);
        [$red, , $blue] = $this->pixel($gif, 30, 20);
        $this->assertGreaterThan(180, $red);
        $this->assertLessThan(60, $blue);
    }

    public function test_the_type_comes_from_the_content_not_the_name(): void
    {
        $this->assertRejected('unsupported', 'text.jpg');
        $this->assertRejected('unsupported', 'page.html', 'page.png');

        $this->assertSame(BrainAttachment::KIND_IMAGE, $this->store('photo.jpg', 'report.pdf')->kind);
    }

    public function test_a_picture_claiming_too_many_pixels_is_rejected_before_decoding(): void
    {
        // The fixture has no picture data, so decoding it first would end as 'corrupt'
        $this->assertRejected('too_many_pixels', 'huge-claims.png');
    }

    public function test_a_picture_too_large_for_the_memory_of_the_server_is_rejected(): void
    {
        // Allowed by the pixel limit, but decoding it would take some 400 MB
        config(['netsendo.brain_attachments.max_image_pixels' => 100_000_000]);
        $before = ini_get('memory_limit');
        ini_set('memory_limit', (string) (memory_get_usage(true) + 100 * 1024 * 1024));

        try {
            $this->assertRejected('too_many_pixels', 'huge-claims.png');
            $this->assertSame(1200, $this->store('photo.jpg')->width);
        } finally {
            ini_set('memory_limit', $before);
        }
    }

    public function test_a_photo_with_stray_bytes_is_still_stored(): void
    {
        $attachment = $this->store('stray-bytes.jpg');

        $this->assertSame([1200, 800], [$attachment->width, $attachment->height]);
    }

    public function test_a_picture_that_cannot_be_decoded_is_corrupt(): void
    {
        $this->assertRejected('corrupt', 'broken.png');
    }

    public function test_a_file_over_the_size_limit_is_rejected(): void
    {
        config(['netsendo.brain_attachments.max_image_bytes' => 1000]);

        $rejection = $this->assertRejected('too_large', 'photo.jpg');

        $this->assertArrayHasKey('limit', $rejection->params);
    }

    public function test_the_size_limit_is_named_in_megabytes(): void
    {
        config(['netsendo.brain_attachments.max_image_bytes' => 10 * 1024 * 1024]);

        $rejection = new AttachmentRejected('too_large', ['limit' => 10]);

        $this->assertStringContainsString('10 MB', $rejection->getMessage());
    }

    #[DataProvider('names')]
    public function test_the_original_name_is_only_a_cleaned_label(string $sent, string $label): void
    {
        $this->assertSame($label, $this->store('photo.jpg', $sent)->original_name);
    }

    public static function names(): array
    {
        return [
            'path' => ['../../etc/passwd.jpg', 'passwd.jpg'],
            'windows path' => ['C:\\Users\\anna\\zdjęcie.jpg', 'zdjęcie.jpg'],
            'long' => [str_repeat('ą', 400), str_repeat('ą', 120)],
            'control characters' => ["fak\x00tu\x1Fra\r\n\u{202E}.jpg", 'faktura.jpg'],
            'empty' => ['', 'file'],
            'dots only' => ['..', 'file'],
        ];
    }

    public function test_a_rejected_file_leaves_nothing_on_disk_or_in_the_table(): void
    {
        $this->assertRejected('unsupported', 'text.jpg');
        // This one fails after the folder was made
        $this->assertRejected('corrupt', 'broken.png');

        $this->assertDatabaseCount('brain_attachments', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertSame([], Storage::disk('local')->directories("brain-attachments/{$this->user->id}"));
    }

    public function test_nothing_is_stored_while_the_feature_is_off(): void
    {
        config(['netsendo.brain_attachments.enabled' => false]);

        $this->assertRejected('disabled', 'photo.jpg');
        $this->assertFalse(app(AttachmentStore::class)->enabled());
        $this->assertFalse(app(AttachmentStore::class)->limits()['enabled']);
        $this->assertDatabaseCount('brain_attachments', 0);
    }

    public function test_deleting_removes_the_folder_and_the_row(): void
    {
        $attachment = $this->store('photo.jpg');
        $other = $this->store('photo.jpg');

        app(AttachmentStore::class)->delete($attachment);

        Storage::disk('local')->assertMissing($attachment->directory);
        Storage::disk('local')->assertExists($other->directory.'/image.jpg');
        $this->assertModelMissing($attachment);
        $this->assertModelExists($other);
    }

    public function test_the_row_stays_when_the_folder_cannot_be_removed(): void
    {
        $attachment = $this->store('photo.jpg');
        $disk = Mockery::mock(Storage::disk('local'));
        $disk->shouldReceive('deleteDirectory')->once()->with($attachment->directory)->andReturn(false);
        Storage::set('local', $disk);

        $failure = null;

        try {
            app(AttachmentStore::class)->delete($attachment);
        } catch (RuntimeException $e) {
            $failure = $e->getMessage();
        }

        $this->assertSame("The folder of attachment {$attachment->id} could not be removed.", $failure);
        $this->assertModelExists($attachment);
    }

    public function test_limits_follow_the_lower_of_config_and_php(): void
    {
        config([
            'netsendo.brain_attachments.max_image_bytes' => PHP_INT_MAX,
            'netsendo.brain_attachments.max_pdf_bytes' => 1000,
        ]);
        $ini = array_filter([
            ini_parse_quantity(ini_get('upload_max_filesize')),
            ini_parse_quantity(ini_get('post_max_size')),
        ]);

        config(['netsendo.brain_attachments.poppler_path' => $this->fixture('fake-poppler')]);

        $limits = app(AttachmentStore::class)->limits();

        $this->assertSame([
            'enabled' => true,
            'pdf' => true,
            'max_files' => 5,
            'max_image_bytes' => min($ini),
            'max_pdf_bytes' => 1000,
        ], $limits);
    }

    public function test_a_pdf_is_stored_with_its_pages(): void
    {
        $this->needPoppler();

        $attachment = $this->store('three-pages.pdf');

        $this->assertSame(BrainAttachment::KIND_PDF, $attachment->kind);
        $this->assertSame([3, 3, 3], [$attachment->pages, $attachment->pages_read, $attachment->pages_rendered]);
        $this->assertSame([null, null], [$attachment->width, $attachment->height]);
        $this->assertSame(filesize($this->fixture('three-pages.pdf')), $attachment->size);
        $this->assertSame('three-pages.pdf', $attachment->original_name);
        $this->assertFileEquals($this->fixture('three-pages.pdf'), $attachment->absolutePath('file.pdf'));
        Storage::disk('local')->assertExists(array_map(
            fn (string $file) => $attachment->directory.'/'.$file,
            $attachment->pictureFiles(),
        ));
        $this->assertStringContainsString('Page 2 of the offer', $attachment->pageText(2));
        $this->assertTrue($attachment->isAvailable());
    }

    public function test_a_pdf_named_like_a_picture_is_still_a_pdf(): void
    {
        $this->needPoppler();

        $this->assertSame(BrainAttachment::KIND_PDF, $this->store('three-pages.pdf', 'photo.jpg')->kind);
    }

    public function test_a_pdf_over_its_limit_is_rejected(): void
    {
        config([
            'netsendo.brain_attachments.max_pdf_bytes' => 1000,
            'netsendo.brain_attachments.max_image_bytes' => 1,
        ]);

        $rejection = $this->assertRejected('too_large', 'three-pages.pdf');

        $this->assertSame(['limit' => round(1000 / 1048576, 1)], $rejection->params);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_a_pdf_that_cannot_be_read_leaves_nothing_behind(): void
    {
        $this->needPoppler();

        $this->assertRejected('pdf_password', 'password.pdf');

        $this->assertDatabaseCount('brain_attachments', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertSame([], Storage::disk('local')->directories("brain-attachments/{$this->user->id}"));
    }

    public function test_a_pdf_with_more_text_than_is_kept_is_still_stored(): void
    {
        config([
            'netsendo.brain_attachments.poppler_path' => $this->fixture('fake-poppler'),
            'netsendo.brain_attachments.pdf_text_max_bytes' => 5,
        ]);

        $attachment = $this->store('three-pages.pdf');

        $this->assertSame([3, 2, 3], [$attachment->pages, $attachment->pages_read, $attachment->pages_rendered]);
        $this->assertSame(['one', 'tw', ''], array_map($attachment->pageText(...), [1, 2, 3]));
        Storage::disk('local')->assertMissing($attachment->directory.'/text-003.txt');
    }

    public function test_without_poppler_a_pdf_is_refused_and_a_photo_still_works(): void
    {
        config(['netsendo.brain_attachments.poppler_path' => $this->fixture('no-such-folder')]);

        $this->assertFalse(app(AttachmentStore::class)->limits()['pdf']);
        $this->assertRejected('pdf_unavailable', 'three-pages.pdf');
        $this->assertSame([], Storage::disk('local')->directories("brain-attachments/{$this->user->id}"));
        $this->assertSame(BrainAttachment::KIND_IMAGE, $this->store('photo.jpg')->kind);
    }

    public function test_a_pdf_names_its_page_pictures_and_texts(): void
    {
        $attachment = BrainAttachment::create([
            'user_id' => $this->user->id,
            'channel' => 'web',
            'kind' => BrainAttachment::KIND_PDF,
            'original_name' => 'offer.pdf',
            'size' => 1000,
            'pages' => 30,
            'pages_read' => 30,
            'pages_rendered' => 2,
            'directory' => 'brain-attachments/'.$this->user->id.'/pdf',
        ]);
        Storage::disk('local')->put($attachment->directory.'/text-002.txt', 'Second page');

        $this->assertSame('file.pdf', $attachment->mainFile());
        $this->assertSame(['page-001.jpg', 'page-002.jpg'], $attachment->pictureFiles());
        $this->assertSame('Second page', $attachment->pageText(2));
        $this->assertSame('', $attachment->pageText(1));
        $this->assertFalse($attachment->isAvailable());
    }

    public function test_a_message_lists_its_files_in_the_order_they_were_added(): void
    {
        $first = $this->store('photo.jpg');
        $second = $this->store('picture.webp');
        $conversation = AiConversation::create(['user_id' => $this->user->id, 'channel' => 'web']);
        $message = $conversation->messages()->create(['role' => 'user', 'content' => 'Look at these']);

        foreach ([$second, $first] as $attachment) {
            $attachment->update(['ai_conversation_id' => $conversation->id, 'ai_conversation_message_id' => $message->id]);
        }

        $this->assertSame([$first->id, $second->id], $message->attachments->pluck('id')->all());
        $this->assertTrue($first->message->is($message));
        $this->assertTrue($first->conversation->is($conversation));
        $this->assertSame(0, BrainAttachment::unsent()->count());
    }

    public function test_the_table_is_on_the_personal_data_map(): void
    {
        $this->assertArrayHasKey('brain_attachments', PersonalDataMap::NOT_SEARCHED);
    }

    private function needPoppler(): void
    {
        if (! app(PdfReader::class)->available()) {
            $this->markTestSkipped('poppler is not installed');
        }
    }

    private function fixture(string $name): string
    {
        return base_path('tests/Fixtures/brain-attachments/'.$name);
    }

    private function store(string $fixture, ?string $name = null): BrainAttachment
    {
        return app(AttachmentStore::class)->store($this->user, $this->fixture($fixture), $name ?? $fixture, 'web');
    }

    private function assertRejected(string $reason, string $fixture, ?string $name = null): AttachmentRejected
    {
        try {
            $this->store($fixture, $name);
        } catch (AttachmentRejected $rejection) {
            $this->assertSame($reason, $rejection->reason);

            return $rejection;
        }

        $this->fail("{$fixture} was accepted.");
    }

    /** @return array{int, int, int} */
    private function pixel(BrainAttachment $attachment, int $x, int $y): array
    {
        $image = imagecreatefromjpeg($attachment->absolutePath('image.jpg'));
        $color = imagecolorsforindex($image, imagecolorat($image, $x, $y));

        return [$color['red'], $color['green'], $color['blue']];
    }
}

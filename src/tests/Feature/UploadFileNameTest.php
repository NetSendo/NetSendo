<?php

namespace Tests\Feature;

use App\Models\CardIntelScan;
use App\Models\Media;
use App\Models\Template;
use App\Models\User;
use App\Services\CardIntel\CardIntelStorageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Uploads on the public disk are served by the webserver, which decides by the file's extension
 * what to do with it. So the extension of the stored file follows from what the file contains,
 * never from the name or the type the browser sent.
 *
 * The files are real: UploadedFile::fake() reports the type its name suggests and would hide
 * the difference between the name and the content.
 */
class UploadFileNameTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    /** @var array<int, string> */
    private array $temporary = [];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Http::preventStrayRequests();
        $this->user = User::factory()->create();
        $this->actingAs($this->user);
    }

    protected function tearDown(): void
    {
        array_map(fn (string $path) => @unlink($path), $this->temporary);

        parent::tearDown();
    }

    private static function content(string $type): string
    {
        $image = function (callable $write): string {
            ob_start();
            $write(imagecreatetruecolor(4, 4));

            return ob_get_clean();
        };
        // The first box of the format: size, "ftyp", brand, version, compatible brands
        $heif = fn (string $brand, string $also) => pack('N', 24).'ftyp'.$brand.pack('N', 0).$brand.$also.str_repeat("\0", 64);

        return match ($type) {
            'jpeg' => $image(fn ($gd) => imagejpeg($gd)),
            'png' => $image(fn ($gd) => imagepng($gd)),
            'gif' => $image(fn ($gd) => imagegif($gd)),
            'webp' => $image(fn ($gd) => imagewebp($gd)),
            'heic' => $heif('heic', 'mif1'),
            'heif' => $heif('mif1', 'heic'),
            'pdf' => "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF\n",
            'svg' => '<svg xmlns="http://www.w3.org/2000/svg" width="4" height="4"><rect width="4" height="4"/></svg>',
            // What PHP does not recognise (application/octet-stream), as with some phone photos
            'unknown' => "\x01\x02\x03\x04".str_repeat("\xfe\x00\x81", 40),
            'html' => '<!DOCTYPE html><html><body><p>harmless</p></body></html>',
            'script' => "<?php\n// harmless\n",
            'text' => "harmless text\n",
        };
    }

    private function file(string $type, string $name, ?string $claimedType = null): UploadedFile
    {
        $this->temporary[] = $path = tempnam(sys_get_temp_dir(), 'upload-name-');
        file_put_contents($path, self::content($type));

        return new UploadedFile($path, $name, $claimedType, null, true);
    }

    /** @return array<int, string> */
    private function stored(): array
    {
        return Storage::disk('public')->allFiles();
    }

    private function assertStoredAs(string $extension, string $path): void
    {
        $this->assertSame([$path], $this->stored());
        $this->assertMatchesRegularExpression('#/[0-9a-z-]+\.'.$extension.'$#D', $path);
    }

    // ---- CardIntel ----------------------------------------------------------------

    public static function acceptedCards(): array
    {
        return [
            'jpeg' => ['jpeg', 'card.jpg', 'jpg'],
            'jpeg, long extension in capitals' => ['jpeg', 'CARD.JPEG', 'jpg'],
            'png' => ['png', 'card.png', 'png'],
            'webp' => ['webp', 'card.webp', 'webp'],
            'heic' => ['heic', 'IMG_0001.HEIC', 'heic'],
            'heif' => ['heif', 'IMG_0001.heif', 'heif'],
            'pdf' => ['pdf', 'card.pdf', 'pdf'],
            'camera photo without an extension' => ['jpeg', 'image', 'jpg'],
            'camera photo sent as octet-stream' => ['jpeg', 'image.jpg', 'jpg', 'application/octet-stream'],
            'unrecognised photo with an image extension' => ['unknown', 'IMG_0002.HEIC', 'heic', 'application/octet-stream'],
            'unrecognised photo, long extension' => ['unknown', 'IMG_0002.JPEG', 'jpg', 'application/octet-stream'],
            'the name says another image type' => ['png', 'card.jpg', 'png'],
            'image named .php' => ['jpeg', 'card.php', 'jpg'],
            'image named .PHP' => ['png', 'card.PHP', 'png'],
            'image named .phtml' => ['jpeg', 'card.phtml', 'jpg'],
            'image named .html' => ['jpeg', 'card.html', 'jpg'],
            'pdf named .svg' => ['pdf', 'card.svg', 'pdf'],
        ];
    }

    #[DataProvider('acceptedCards')]
    public function test_a_card_is_stored_under_the_extension_of_its_content(string $type, string $name, string $extension, ?string $claimed = null): void
    {
        $this->postJson(route('crm.cardintel.scan'), ['file' => $this->file($type, $name, $claimed)]);

        // No AI integration here, so the scan itself fails; the card was accepted and stored
        $this->assertStoredAs($extension, CardIntelScan::sole()->file_path);
        $this->assertStringEndsWith('.'.$extension, CardIntelScan::sole()->file_url);
    }

    public static function refusedCards(): array
    {
        return [
            'script that claims to be an image' => ['script', 'card.php', 'image/jpeg'],
            'script with an image name' => ['script', 'card.jpg', 'image/jpeg'],
            'page that claims to be an image' => ['html', 'card.html', 'image/png'],
            'page with an image name' => ['html', 'card.png', null],
            'text that claims to be a pdf' => ['text', 'card.pdf', 'application/pdf'],
            'unrecognised content without an image extension' => ['unknown', 'card.php', 'image/jpeg'],
            'unrecognised content without any extension' => ['unknown', 'card', 'image/jpeg'],
            'svg' => ['svg', 'card.svg', 'image/svg+xml'],
            'gif' => ['gif', 'card.gif', 'image/gif'],
        ];
    }

    #[DataProvider('refusedCards')]
    public function test_a_card_of_another_type_is_refused_and_not_kept(string $type, string $name, ?string $claimed): void
    {
        $this->postJson(route('crm.cardintel.scan'), ['file' => $this->file($type, $name, $claimed)])
            ->assertStatus(422)
            ->assertJson([
                'success' => false,
                'message' => __('validation.mimetypes', ['attribute' => 'file', 'values' => 'JPG, PNG, WebP, HEIC, PDF']),
            ]);

        $this->assertSame([], $this->stored());
        $this->assertSame(0, CardIntelScan::count());
    }

    public function test_a_card_whose_scan_could_not_be_recorded_is_not_kept(): void
    {
        CardIntelScan::creating(fn () => throw new \RuntimeException('not recorded'));

        $this->postJson(route('crm.cardintel.scan'), ['file' => $this->file('jpeg', 'card.jpg')])->assertStatus(422);

        $this->assertSame([], $this->stored());
    }

    public function test_a_card_sent_as_base64_is_stored_under_the_extension_of_its_content(): void
    {
        $stored = app(CardIntelStorageService::class)->storeFromBase64(base64_encode(self::content('png')), $this->user->id);

        $this->assertStoredAs('png', $stored['file_path']);
    }

    #[DataProvider('refusedBase64')]
    public function test_base64_that_is_not_a_card_is_refused(string $data): void
    {
        try {
            app(CardIntelStorageService::class)->storeFromBase64($data, $this->user->id);
            $this->fail('It was accepted');
        } catch (\InvalidArgumentException) {
            $this->assertSame([], $this->stored());
        }
    }

    public static function refusedBase64(): array
    {
        return [
            'script' => [base64_encode(self::content('script'))],
            'page' => [base64_encode(self::content('html'))],
            'unrecognised content' => [base64_encode(self::content('unknown'))],
            'not base64' => ['<not base64>'],
        ];
    }

    // ---- Media library ------------------------------------------------------------

    public static function mediaFiles(): array
    {
        return [
            'jpeg' => ['jpeg', 'photo.jpeg', 'jpg'],
            'png' => ['png', 'photo.png', 'png'],
            'gif' => ['gif', 'photo.gif', 'gif'],
            'webp' => ['webp', 'photo.webp', 'webp'],
            'svg logo' => ['svg', 'logo.svg', 'svg'],
            'pdf' => ['pdf', 'offer.pdf', 'pdf'],
            'no extension' => ['png', 'photo', 'png'],
            'image named .html' => ['jpeg', 'photo.html', 'jpg'],
            'image named .svg' => ['png', 'photo.svg', 'png'],
        ];
    }

    #[DataProvider('mediaFiles')]
    public function test_a_media_file_is_stored_under_the_extension_of_its_content(string $type, string $name, string $extension): void
    {
        $this->postJson(route('media.store'), ['file' => $this->file($type, $name)])->assertOk();

        $this->assertStoredAs($extension, Media::sole()->stored_path);
        $this->assertSame($name, Media::sole()->original_name);
    }

    #[DataProvider('mediaFiles')]
    public function test_media_files_uploaded_together_are_stored_under_the_extension_of_their_content(string $type, string $name, string $extension): void
    {
        $this->postJson(route('media.bulk-store'), ['files' => [$this->file($type, $name)]])->assertOk();

        $this->assertStoredAs($extension, Media::sole()->stored_path);
        $this->assertSame($name, Media::sole()->original_name);
    }

    public static function refusedMedia(): array
    {
        return [
            'image named .php' => ['jpeg', 'photo.php'],
            'page with an image name' => ['html', 'photo.png'],
            'script with an image name' => ['script', 'photo.jpg'],
        ];
    }

    #[DataProvider('refusedMedia')]
    public function test_a_media_file_of_another_type_is_refused_and_not_kept(string $type, string $name): void
    {
        $this->postJson(route('media.store'), ['file' => $this->file($type, $name, 'image/jpeg')])->assertStatus(422);
        $this->postJson(route('media.bulk-store'), ['files' => [$this->file($type, $name, 'image/jpeg')]])->assertStatus(422);

        $this->assertSame([], $this->stored());
        $this->assertSame(0, Media::count());
    }

    // ---- Template builder ---------------------------------------------------------

    public static function templateImages(): array
    {
        return [
            'jpeg' => ['jpeg', 'header.jpeg', 'jpg'],
            'png' => ['png', 'header.png', 'png'],
            'gif' => ['gif', 'header.gif', 'gif'],
            'webp' => ['webp', 'header.webp', 'webp'],
            'image named .html' => ['jpeg', 'header.html', 'jpg'],
        ];
    }

    #[DataProvider('templateImages')]
    public function test_a_template_image_is_stored_under_the_extension_of_its_content(string $type, string $name, string $extension): void
    {
        $response = $this->postJson(route('api.templates.upload-image'), ['image' => $this->file($type, $name)])->assertOk();

        $this->assertStoredAs($extension, $response->json('path'));
        $this->assertStringEndsWith('/storage/'.$response->json('path'), $response->json('url'));
    }

    #[DataProvider('templateImages')]
    public function test_a_template_thumbnail_is_stored_under_the_extension_of_its_content(string $type, string $name, string $extension): void
    {
        $template = Template::create(['user_id' => $this->user->id, 'name' => 'Welcome']);

        $this->postJson(route('api.templates.upload-thumbnail'), ['template_id' => $template->id, 'thumbnail' => $this->file($type, $name)])->assertOk();

        $this->assertStoredAs($extension, substr($template->fresh()->thumbnail, strlen('/storage/')));
    }

    #[DataProvider('refusedMedia')]
    public function test_a_template_image_of_another_type_is_refused_and_not_kept(string $type, string $name): void
    {
        $template = Template::create(['user_id' => $this->user->id, 'name' => 'Welcome']);

        $this->postJson(route('api.templates.upload-image'), ['image' => $this->file($type, $name, 'image/jpeg')])->assertStatus(422);
        $this->postJson(route('api.templates.upload-thumbnail'), ['template_id' => $template->id, 'thumbnail' => $this->file($type, $name, 'image/jpeg')])->assertStatus(422);

        $this->assertSame([], $this->stored());
    }
}

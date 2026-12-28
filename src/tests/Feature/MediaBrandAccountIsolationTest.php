<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Media;
use App\Models\MediaFolder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * A media file is filed under a brand and a folder, and a brand takes a media file as
 * its logo. Each id must name a row of the signed-in user. Both accounts hold the same
 * rows; the other account's are the older ones.
 */
class MediaBrandAccountIsolationTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Brand $theirBrand;

    private MediaFolder $theirFolder;

    private Media $theirMedia;

    private Brand $myBrand;

    private MediaFolder $myFolder;

    private Media $myMedia;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');

        $other = User::factory()->create();
        $this->theirBrand = Brand::create(['user_id' => $other->id, 'name' => 'Acme']);
        $this->theirFolder = MediaFolder::create(['user_id' => $other->id, 'name' => 'Logos']);
        $this->theirMedia = $this->media($other);

        $this->owner = User::factory()->create();
        $this->myBrand = Brand::create(['user_id' => $this->owner->id, 'name' => 'Acme']);
        $this->myFolder = MediaFolder::create(['user_id' => $this->owner->id, 'name' => 'Logos']);
        $this->myMedia = $this->media($this->owner);
    }

    private function media(User $user): Media
    {
        return Media::create([
            'user_id' => $user->id,
            'original_name' => 'logo.png',
            'stored_path' => 'media/' . $user->id . '/logo.png',
            'mime_type' => 'image/png',
            'size' => 100,
            'type' => 'image',
        ]);
    }

    public function test_an_upload_cannot_be_filed_under_another_accounts_brand_or_folder(): void
    {
        $this->actingAs($this->owner)
            ->postJson(route('media.store'), [
                'file' => UploadedFile::fake()->image('photo.png'),
                'brand_id' => $this->theirBrand->id,
                'folder_id' => $this->theirFolder->id,
            ])
            ->assertJsonValidationErrors(['brand_id', 'folder_id']);

        $this->actingAs($this->owner)
            ->postJson(route('media.bulk-store'), [
                'files' => [UploadedFile::fake()->image('photo.png')],
                'brand_id' => $this->theirBrand->id,
                'folder_id' => $this->theirFolder->id,
            ])
            ->assertJsonValidationErrors(['brand_id', 'folder_id']);

        $this->assertSame(2, Media::count());
    }

    public function test_an_upload_is_filed_under_the_users_own_brand_and_folder(): void
    {
        $this->actingAs($this->owner)
            ->postJson(route('media.store'), [
                'file' => UploadedFile::fake()->image('photo.png'),
                'brand_id' => $this->myBrand->id,
                'folder_id' => $this->myFolder->id,
            ])
            ->assertJsonMissingValidationErrors(['brand_id', 'folder_id']);

        $uploaded = Media::where('original_name', 'photo.png')->sole();
        $this->assertSame($this->myBrand->id, $uploaded->brand_id);
        $this->assertSame($this->myFolder->id, $uploaded->folder_id);
        $this->assertSame($this->owner->id, $uploaded->user_id);
    }

    public function test_a_media_file_cannot_be_moved_to_another_accounts_brand_or_folder(): void
    {
        $this->actingAs($this->owner)
            ->putJson(route('media.update', $this->myMedia), [
                'brand_id' => $this->theirBrand->id,
                'folder_id' => $this->theirFolder->id,
            ])
            ->assertJsonValidationErrors(['brand_id', 'folder_id']);

        $this->actingAs($this->owner)
            ->postJson(route('media.move', $this->myMedia), ['folder_id' => $this->theirFolder->id])
            ->assertJsonValidationErrors(['folder_id']);

        $this->myMedia->refresh();
        $this->assertNull($this->myMedia->brand_id);
        $this->assertNull($this->myMedia->folder_id);
    }

    public function test_a_media_file_is_moved_to_the_users_own_brand_and_folder(): void
    {
        $this->actingAs($this->owner)
            ->putJson(route('media.update', $this->myMedia), ['brand_id' => $this->myBrand->id])
            ->assertOk();

        $this->actingAs($this->owner)
            ->postJson(route('media.move', $this->myMedia), ['folder_id' => $this->myFolder->id])
            ->assertOk();

        $this->myMedia->refresh();
        $this->assertSame($this->myBrand->id, $this->myMedia->brand_id);
        $this->assertSame($this->myFolder->id, $this->myMedia->folder_id);
    }

    public function test_another_accounts_media_file_cannot_become_a_brands_logo(): void
    {
        $this->actingAs($this->owner)
            ->post(route('brands.store'), ['name' => 'New', 'logo_media_id' => $this->theirMedia->id])
            ->assertSessionHasErrors('logo_media_id');

        $this->actingAs($this->owner)
            ->put(route('brands.update', $this->myBrand), ['name' => 'Acme', 'logo_media_id' => $this->theirMedia->id])
            ->assertSessionHasErrors('logo_media_id');

        $this->assertSame(1, Brand::where('user_id', $this->owner->id)->count());
        $this->assertNull($this->myBrand->refresh()->logo_media_id);
    }

    public function test_the_users_own_media_file_becomes_a_brands_logo(): void
    {
        $this->actingAs($this->owner)
            ->put(route('brands.update', $this->myBrand), ['name' => 'Acme', 'logo_media_id' => $this->myMedia->id])
            ->assertSessionHasNoErrors();

        $this->assertSame($this->myMedia->id, $this->myBrand->refresh()->logo_media_id);
    }
}

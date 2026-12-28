<?php

namespace Tests\Feature;

use App\Models\CrmCompany;
use App\Models\CrmContact;
use App\Models\Subscriber;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * CRM → Import: the preview stores the uploaded file, the import reads it back.
 *
 * The import looked for the file in storage/app while the preview puts it on the "local"
 * disk (storage/app/private), so it always answered that the file had expired. The path came
 * from the form unchecked and the file under it was deleted at the end.
 *
 * The tests run on a storage folder of their own with the application's real layout, not on
 * Storage::fake(): where the disk's root is was the first defect, and a path that leaves the
 * folder must have a harmless file to reach.
 */
class CrmImportTest extends TestCase
{
    use RefreshDatabase;

    private const EXPIRED = 'Plik tymczasowy wygasł. Proszę przesłać plik ponownie.';

    private const CSV = "Email,Imię,Nazwisko,Firma\nanna@example.com,Anna,Nowak,Alfa\njan@example.com,Jan,Kowalski,Alfa\n";

    private const MAPPING = ['Email' => 'email', 'Imię' => 'first_name', 'Nazwisko' => 'last_name', 'Firma' => 'company_name'];

    private string $sandbox;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sandbox = sys_get_temp_dir().'/netsendo-crm-import-'.Str::random(12);
        File::makeDirectory($this->sandbox.'/storage/app/private', 0755, true);
        $this->app->useStoragePath($this->sandbox.'/storage');
        config(['filesystems.disks.local.root' => storage_path('app/private')]);
        Storage::forgetDisk('local');

        $this->user = User::factory()->create();
        $this->actingAs($this->user);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->sandbox);

        parent::tearDown();
    }

    /** Uploads a real file, as the browser does, and returns the path the preview answers with. */
    private function upload(string $csv = self::CSV): string
    {
        $source = $this->sandbox.'/kontakty.csv';
        File::put($source, $csv);

        return $this->post(route('crm.import.preview'), ['file' => new UploadedFile($source, 'kontakty.csv', null, null, true)])
            ->assertOk()
            ->json('tempPath');
    }

    private function import(string $tempPath, array $data = []): TestResponse
    {
        return $this->from(route('crm.import.index'))->post(route('crm.import.store'), $data + [
            'temp_path' => $tempPath,
            'mapping' => self::MAPPING,
            'duplicate_action' => 'skip',
            'default_status' => 'prospect',
        ]);
    }

    private function assertRefusedAsExpired(TestResponse $response): void
    {
        $response->assertRedirect(route('crm.import.index'))->assertSessionHas('error', self::EXPIRED);
        $this->assertSame(0, CrmContact::count());
        $this->assertSame(0, Subscriber::count());
    }

    public function test_the_uploaded_file_is_imported(): void
    {
        $tempPath = $this->upload();
        Storage::disk('local')->assertExists($tempPath);

        $this->import($tempPath)
            ->assertRedirect(route('crm.contacts.index'))
            ->assertSessionHas('success', 'Import zakończony: 2 dodanych, 0 zaktualizowanych, 0 pominiętych.');

        $company = CrmCompany::sole();
        $this->assertSame([$this->user->id, 'Alfa'], [$company->user_id, $company->name]);

        $contacts = CrmContact::with('subscriber')->orderBy('id')->get();
        $this->assertSame(['anna@example.com', 'jan@example.com'], $contacts->pluck('subscriber.email')->all());
        $this->assertSame(['Anna', 'Jan'], $contacts->pluck('subscriber.first_name')->all());
        $this->assertSame([$this->user->id], $contacts->pluck('user_id')->unique()->all());
        $this->assertSame([$company->id], $contacts->pluck('crm_company_id')->unique()->all());
        $this->assertSame(['prospect'], $contacts->pluck('status')->unique()->all());

        Storage::disk('local')->assertMissing($tempPath);
    }

    public function test_a_contact_that_exists_is_updated_when_asked(): void
    {
        $this->import($this->upload());

        $this->import($this->upload("Email,Imię,Nazwisko,Firma\nanna@example.com,Anna,Zielińska,Beta\n"), ['duplicate_action' => 'update'])
            ->assertSessionHas('success', 'Import zakończony: 0 dodanych, 1 zaktualizowanych, 0 pominiętych.');

        $anna = Subscriber::where('email', 'anna@example.com')->sole();
        $this->assertSame('Zielińska', $anna->last_name);
        $this->assertSame('Beta', CrmContact::where('subscriber_id', $anna->id)->sole()->company->name);
    }

    public function test_a_team_member_imports_their_file_into_the_account(): void
    {
        $member = User::factory()->create(['admin_user_id' => $this->user->id]);
        $this->actingAs($member);

        $this->import($this->upload())->assertRedirect(route('crm.contacts.index'));

        $this->assertSame([$this->user->id], CrmContact::pluck('user_id')->unique()->all());
        $this->assertSame([$member->id], CrmContact::pluck('owner_id')->unique()->all());
    }

    public function test_a_mapping_without_the_email_can_be_corrected_without_a_new_upload(): void
    {
        $tempPath = $this->upload();

        $this->import($tempPath, ['mapping' => ['Email' => 'skip'] + self::MAPPING])
            ->assertSessionHas('error', 'Mapowanie musi zawierać pole email.');

        $this->import($tempPath)->assertRedirect(route('crm.contacts.index'));
        $this->assertSame(2, CrmContact::count());
    }

    public function test_a_path_leading_out_of_the_storage_folder_is_neither_read_nor_deleted(): void
    {
        $outside = $this->sandbox.'/outside.csv';
        File::put($outside, self::CSV);
        $this->upload();

        foreach ([
            '../../outside.csv',
            '../../../outside.csv',
            "crm-imports/{$this->user->id}/../../../../../outside.csv",
            $outside,
        ] as $path) {
            $this->assertRefusedAsExpired($this->import($path));
            $this->assertStringEqualsFile($outside, self::CSV, $path);
        }
    }

    public function test_another_file_of_the_application_is_neither_read_nor_deleted(): void
    {
        $this->upload();
        $disk = Storage::disk('local');
        $disk->put('attachments/lista.csv', self::CSV);
        $disk->put('crm-imports/lista.csv', self::CSV);

        foreach ([
            'attachments/lista.csv',
            'private/attachments/lista.csv',
            'crm-imports/lista.csv',
            "crm-imports/{$this->user->id}/../lista.csv",
            "crm-imports/{$this->user->id}/../../attachments/lista.csv",
        ] as $path) {
            $this->assertRefusedAsExpired($this->import($path));
            $this->assertSame(self::CSV, $disk->get('attachments/lista.csv'), $path);
            $this->assertSame(self::CSV, $disk->get('crm-imports/lista.csv'), $path);
        }
    }

    public function test_a_folder_is_not_taken_for_a_file(): void
    {
        $own = $this->upload();

        foreach (['.', '..', 'crm-imports', "crm-imports/{$this->user->id}", "crm-imports/{$this->user->id}/", "crm-imports/{$this->user->id}/.."] as $path) {
            $this->assertRefusedAsExpired($this->import($path));
        }

        Storage::disk('local')->assertExists($own);
    }

    public function test_the_file_of_another_account_is_neither_read_nor_deleted(): void
    {
        $this->assertFileOfAnotherUserIsRefused(User::factory()->create());
    }

    public function test_the_file_of_another_user_of_the_same_account_is_neither_read_nor_deleted(): void
    {
        $this->assertFileOfAnotherUserIsRefused(User::factory()->create(['admin_user_id' => $this->user->id]));
    }

    private function assertFileOfAnotherUserIsRefused(User $other): void
    {
        $this->actingAs($other);
        $foreign = $this->upload();

        $this->actingAs($this->user);
        $this->upload();

        foreach ([$foreign, 'private/'.$foreign, "crm-imports/{$this->user->id}/../{$other->id}/".basename($foreign)] as $path) {
            $this->assertRefusedAsExpired($this->import($path));
            $this->assertSame(self::CSV, Storage::disk('local')->get($foreign), $path);
        }

        // the owner of the file still imports it
        $this->actingAs($other);
        $this->import($foreign)->assertRedirect(route('crm.contacts.index'));
        $this->assertSame(2, CrmContact::count());
    }

    public function test_a_file_that_is_gone_has_expired(): void
    {
        $tempPath = $this->upload();
        Storage::disk('local')->delete($tempPath);

        $this->assertRefusedAsExpired($this->import($tempPath));
    }

    public function test_a_file_is_imported_once(): void
    {
        $tempPath = $this->upload();
        $this->import($tempPath)->assertRedirect(route('crm.contacts.index'));

        $this->import($tempPath)->assertSessionHas('error', self::EXPIRED);
        $this->assertSame(2, CrmContact::count());
    }

    public function test_an_upload_removes_the_files_nobody_imported_for_a_day(): void
    {
        $disk = Storage::disk('local');
        $disk->put('crm-imports/from-an-older-version.csv', self::CSV);
        $disk->put('crm-imports/987654/abandoned.csv', self::CSV);
        $disk->put('crm-imports/987654/in-use.csv', self::CSV);
        $disk->put('attachments/old.csv', self::CSV);
        foreach (['crm-imports/from-an-older-version.csv', 'crm-imports/987654/abandoned.csv', 'attachments/old.csv'] as $path) {
            touch($disk->path($path), now()->subHours(25)->getTimestamp());
        }
        touch($disk->path('crm-imports/987654/in-use.csv'), now()->subHours(23)->getTimestamp());

        $tempPath = $this->upload();

        $disk->assertMissing(['crm-imports/from-an-older-version.csv', 'crm-imports/987654/abandoned.csv']);
        $disk->assertExists(['crm-imports/987654/in-use.csv', 'attachments/old.csv', $tempPath]);
    }
}

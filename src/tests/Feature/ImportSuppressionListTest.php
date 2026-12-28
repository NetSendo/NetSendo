<?php

namespace Tests\Feature;

use App\Models\ContactList;
use App\Models\CrmContact;
use App\Models\Subscriber;
use App\Models\SuppressionList;
use App\Models\User;
use App\Services\SubscriberErasureService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * An erased person must not come back with a file: the panel import and the CRM import skip
 * the addresses on the suppression list. Another account erased somebody too, its rows are the
 * older ones, and its list decides nothing here.
 */
class ImportSuppressionListTest extends TestCase
{
    use RefreshDatabase;

    private const EMAIL = 'anna@example.com';

    /** On the list of the other account only */
    private const THEIRS = 'ewa@example.com';

    private User $other;

    private User $owner;

    private User $member;

    private ?string $crmFile = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->other = User::factory()->create();
        app(SubscriberErasureService::class)->eraseAddress($this->other->id, self::THEIRS);

        $this->owner = User::factory()->create();
        $this->member = User::factory()->create(['admin_user_id' => $this->owner->id]);
    }

    protected function tearDown(): void
    {
        if ($this->crmFile) {
            File::delete($this->crmFile);
        }

        parent::tearDown();
    }

    private function erase(string $email): void
    {
        app(SubscriberErasureService::class)->eraseAddress($this->owner->id, $email);
    }

    private function list(User $user, string $type = 'email'): ContactList
    {
        return ContactList::create(['user_id' => $user->id, 'name' => 'Newsletter', 'type' => $type]);
    }

    private function upload(string $route, ContactList $list, string $csv): TestResponse
    {
        $path = tempnam(sys_get_temp_dir(), 'imp');
        File::put($path, $csv);

        return $this->actingAs($list->user)->post(route($route), [
            'file' => new UploadedFile($path, 'people.csv', 'text/csv', null, true),
            'contact_list_id' => $list->id,
        ]);
    }

    private function preview(ContactList $list, string $csv): array
    {
        return $this->upload('subscribers.import.preview', $list, $csv)->assertOk()->json();
    }

    /** What the import reports to the page it leads to */
    private function import(ContactList $list, string $csv): array
    {
        return $this->upload('subscribers.import.store', $list, $csv)
            ->assertSessionHasNoErrors()
            ->assertRedirect()
            ->getSession()
            ->get('import_result');
    }

    private function crmImport(User $user, string $csv): TestResponse
    {
        $name = 'crm-imports/' . uniqid('test-') . '.csv';
        $this->crmFile = storage_path("app/{$name}");
        File::ensureDirectoryExists(dirname($this->crmFile));
        File::put($this->crmFile, $csv);

        return $this->actingAs($user)->post(route('crm.import.store'), [
            'temp_path' => $name,
            'mapping' => ['email' => 'email', 'name' => 'first_name'],
            'duplicate_action' => 'update',
            'default_status' => 'lead',
        ]);
    }

    /** @return array<int, string> the addresses the user has */
    private function addressesOf(User $user): array
    {
        return Subscriber::withTrashed()->where('user_id', $user->id)->orderBy('email')->pluck('email')->all();
    }

    // ---- The panel import --------------------------------------------------------

    public function test_the_preview_names_the_rows_on_the_suppression_list(): void
    {
        $this->erase(self::EMAIL);

        $preview = $this->preview($this->list($this->owner), "email\nAnna@Example.com\njan@example.com\nanna@example.com\n");

        $this->assertSame(1, $preview['summary']['create']);
        $this->assertSame(2, $preview['summary']['invalid']);
        $this->assertSame(['jan@example.com'], array_column($preview['sample'], 'email'));
        $this->assertSame([self::EMAIL, self::EMAIL], array_column($preview['problem_rows'], 'email'));
        $this->assertSame(['suppressed', 'suppressed'], array_column($preview['problem_rows'], 'reason'));
    }

    public function test_the_import_does_not_bring_an_erased_person_back(): void
    {
        $this->erase(self::EMAIL);
        // The rule is the list, not the reason; the member's own list, because the rows become theirs
        SuppressionList::suppress($this->member->id, 'bounced@example.com', 'bounce');
        $queries = 0;
        DB::listen(function (QueryExecuted $query) use (&$queries) {
            $queries += str_contains($query->sql, 'suppression_list') ? 1 : 0;
        });

        $result = $this->import(
            $this->list($this->member),
            "email\nANNA@example.com\nbounced@example.com\njan@example.com\n" . self::THEIRS . "\n",
        );

        $this->assertSame([self::THEIRS, 'jan@example.com'], $this->addressesOf($this->member));
        $this->assertSame(2, $result['created']);
        $this->assertSame(2, $result['invalid']);
        $this->assertSame(['suppressed', 'suppressed'], array_column($result['errors'], 'reason'));
        $this->assertSame(1, $queries, 'the list is read once, not for every row');
        $this->assertTrue(SuppressionList::isSuppressed($this->member->id, self::EMAIL), 'the address stays on the list');
    }

    public function test_a_contact_cannot_be_renamed_to_an_erased_address_with_a_file(): void
    {
        $this->erase(self::EMAIL);
        $list = $this->list($this->owner);
        $jan = Subscriber::factory()->create(['user_id' => $this->owner->id, 'email' => 'jan@example.com']);

        $result = $this->import($list, "netsendo_id,email\n{$jan->id}," . self::EMAIL . "\n");

        $this->assertSame('jan@example.com', $jan->fresh()->email);
        $this->assertSame('suppressed', $result['errors'][0]['reason']);
    }

    public function test_an_sms_list_skips_a_row_with_an_erased_address(): void
    {
        $this->erase(self::EMAIL);
        $list = $this->list($this->owner, 'sms');
        $csv = "phone,email\n+48600100200," . self::EMAIL . "\n+48600100201,jan@example.com\n";

        $this->assertSame(['suppressed'], array_column($this->preview($list, $csv)['problem_rows'], 'reason'));
        $this->assertSame(1, $this->import($list, $csv)['invalid']);
        $this->assertSame(['jan@example.com'], $this->addressesOf($this->owner));
    }

    public function test_an_address_that_differs_only_by_an_accent_is_imported(): void
    {
        $this->erase('josé@example.com');
        $this->erase('rene@example.com');

        // An email list takes no accents in an address, an SMS list does not check it
        $this->assertSame(1, $this->import($this->list($this->owner), "email\njose@example.com\n")['created']);
        $this->assertSame(1, $this->import($this->list($this->owner, 'sms'), "phone,email\n+48600100200,rené@example.com\n")['created']);

        $this->assertSame(['jose@example.com', 'rené@example.com'], $this->addressesOf($this->owner));
    }

    public function test_the_reason_has_a_text_in_every_language(): void
    {
        $texts = array_map(
            fn (string $locale) => data_get(
                json_decode(File::get(resource_path("js/locales/{$locale}.json")), true),
                'subscribers.import.preview.reasons.suppressed',
            ),
            ['pl', 'en', 'de', 'es'],
        );

        $this->assertSame([
            'adres na liście blokad',
            'address on the suppression list',
            'Adresse auf der Sperrliste',
            'dirección en la lista de supresión',
        ], $texts);
    }

    // ---- The CRM import ----------------------------------------------------------

    public function test_the_crm_import_skips_addresses_on_the_owners_suppression_list(): void
    {
        SuppressionList::suppress($this->owner->id, self::EMAIL);
        SuppressionList::suppress($this->owner->id, 'josé@example.com');
        // The contacts are created for the account owner, so the member's own list is not asked
        SuppressionList::suppress($this->member->id, 'jan@example.com');

        $this->crmImport($this->member, "email,name\nAnna@Example.com,Anna\njan@example.com,Jan\njose@example.com,Jose\n" . self::THEIRS . ",Ewa\n")
            ->assertRedirect(route('crm.contacts.index'))
            ->assertSessionHas('success', 'Import zakończony: 3 dodanych, 0 zaktualizowanych, 1 pominiętych.');

        $this->assertSame([self::THEIRS, 'jan@example.com', 'jose@example.com'], $this->addressesOf($this->owner));
        $this->assertSame(3, CrmContact::where('user_id', $this->owner->id)->count());
        $this->assertSame([], $this->addressesOf($this->other));
    }
}

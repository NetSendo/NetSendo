<?php

namespace Tests\Feature;

use App\Services\Erasure\ContentSweep;
use App\Services\Erasure\ErasureScope;
use App\Services\Erasure\PersonalDataMap;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Every table says what an erasure does with it, so a new one cannot be forgotten.
 */
class PersonalDataMapTest extends TestCase
{
    use RefreshDatabase;

    private const LISTS = ['ERASED', 'SWEPT', 'KEPT', 'NOT_SEARCHED', 'NOT_ABOUT_CONTACTS', 'NO_PERSONAL_DATA'];

    private const REASONS = ['KEPT', 'NOT_SEARCHED', 'NOT_ABOUT_CONTACTS'];

    private const PEOPLE = ['subscribers', 'crm_contacts', 'webinar_registrations', 'subscriber_devices'];

    private const PEOPLE_KEYS = ['subscriber_id', 'crm_contact_id', 'registration_id', 'subscriber_device_id'];

    private const LOOKS_PERSONAL = '/(^|_)(e?mails?|phone|ip|ip_address|fingerprint|invitee|attendee)(_|$)'
        .'|attendees_data|first_name|last_name|sender_name|visitor_token|user_agent/';

    private const HOW_TO_CHOOSE = 'Choose the list by what the table holds: rows of a contact that go are ERASED,'
        .' logs that only mention one are SWEPT, sales and billing records are KEPT, and a table with'
        .' nothing about contacts is NOT_ABOUT_CONTACTS or NO_PERSONAL_DATA.';

    /** @return array<int, string> */
    private function tables(): array
    {
        return collect(Schema::getTables(Schema::getCurrentSchemaName()))
            ->pluck('name')
            ->reject(fn (string $table) => $table === 'migrations' || str_starts_with($table, 'sqlite_'))
            ->sort()
            ->values()
            ->all();
    }

    /** @return array<int, string> the tables named on one list */
    private function listed(string $list): array
    {
        $entries = constant(PersonalDataMap::class.'::'.$list);

        return $list === 'NO_PERSONAL_DATA' ? $entries : array_keys($entries);
    }

    public function test_every_table_is_on_exactly_one_list(): void
    {
        $listed = array_merge(...array_map($this->listed(...), self::LISTS));
        $tables = $this->tables();

        $this->assertSame([], array_values(array_diff($tables, $listed)), 'Add these tables to a list in'
            .' app/Services/Erasure/PersonalDataMap.php. '.self::HOW_TO_CHOOSE);
        $this->assertSame([], array_values(array_diff($listed, $tables)),
            'app/Services/Erasure/PersonalDataMap.php names tables that do not exist.');
        $this->assertSame([], array_keys(array_filter(array_count_values($listed), fn (int $times) => $times > 1)),
            'A table stands on one list of app/Services/Erasure/PersonalDataMap.php.');
    }

    public function test_a_table_without_personal_data_has_no_column_that_looks_personal(): void
    {
        $suspects = [];

        foreach (PersonalDataMap::NO_PERSONAL_DATA as $table) {
            foreach (Schema::getColumnListing($table) as $column) {
                // A key to another row holds a number, whatever it is called
                if (! str_ends_with($column, '_id') && preg_match(self::LOOKS_PERSONAL, $column)) {
                    $suspects[] = "{$table}.{$column}";
                }
            }
        }

        $this->assertSame([], $suspects, 'These columns look like personal data, so their tables cannot be on'
            .' NO_PERSONAL_DATA in app/Services/Erasure/PersonalDataMap.php. '.self::HOW_TO_CHOOSE);
    }

    public function test_a_table_that_points_at_a_person_is_erased_swept_or_kept(): void
    {
        $handled = array_merge($this->listed('ERASED'), $this->listed('SWEPT'), $this->listed('KEPT'));
        $pointing = array_filter($this->tables(), function (string $table) {
            $keys = collect(Schema::getForeignKeys($table))->pluck('foreign_table');

            return $keys->intersect(self::PEOPLE)->isNotEmpty()
                || array_intersect(Schema::getColumnListing($table), self::PEOPLE_KEYS);
        });

        $this->assertNotEmpty($pointing);
        $this->assertSame([], array_values(array_diff($pointing, $handled)), 'These tables point at a contact, so'
            .' app/Services/Erasure/PersonalDataMap.php has to say ERASED, SWEPT or KEPT.');
    }

    public function test_a_cascade_entry_really_has_a_cascading_key(): void
    {
        foreach (PersonalDataMap::ERASED as $table => $how) {
            if (! str_starts_with($how, 'cascade:')) {
                $this->assertContains($how, ErasureScope::AREAS, $table);

                continue;
            }

            $parent = substr($how, strlen('cascade:'));
            $cascades = collect(Schema::getForeignKeys($table))->contains(
                fn (array $key) => $key['foreign_table'] === $parent && $key['on_delete'] === 'cascade',
            );

            $this->assertTrue($cascades, "{$table} has no cascading key to {$parent}.");
            $this->assertArrayHasKey($parent, PersonalDataMap::ERASED, "{$table} goes with {$parent}, which stays.");
        }
    }

    public function test_the_lists_name_every_table_the_clean_up_sweeps(): void
    {
        $swept = ContentSweep::tables();

        $this->assertSame([], array_values(array_diff($this->listed('SWEPT'), $swept)),
            'On SWEPT, but ContentSweep has no step for them.');
        // Some hold the person's own rows too, so they stand on ERASED
        $this->assertSame([], array_values(array_diff($swept, $this->listed('SWEPT'), $this->listed('ERASED'))),
            'Swept by ContentSweep, but on neither SWEPT nor ERASED.');
    }

    public function test_every_reason_is_a_sentence(): void
    {
        foreach (self::REASONS as $list) {
            foreach (constant(PersonalDataMap::class.'::'.$list) as $table => $reason) {
                $this->assertMatchesRegularExpression('/^[A-Z].+ .+\.$/', $reason, "{$list}: {$table}");
            }
        }
    }
}

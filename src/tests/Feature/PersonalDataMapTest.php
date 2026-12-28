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

    private const PEOPLE_KEYS = [
        'subscriber_id', 'crm_contact_id', 'registration_id', 'subscriber_device_id', 'contact_id', 'recipient_id',
        'affected_id',
    ];

    private const LOOKS_PERSONAL = '/(^|_)(e?mails?|phone|ip|ip_address|fingerprint|invitee|attendee|address|mobile'
        .'|recipient|payload|referrer)(_|$)'
        .'|attendees_data|first_name|last_name|full_name|customer_name|contact_name|sender_name|visitor_token'
        .'|user_agent|last_error|landing_url/';

    /** `table.column` that matches the pattern or points at an erased row, and why that is harmless */
    private const HARMLESS = [
        'ab_tests.message_id' => 'A test belongs to a campaign, which no contact owns.',
        'contact_list_message.message_id' => 'It names the lists a campaign goes to.',
        'excluded_contact_list_message.message_id' => 'It names the lists a campaign leaves out.',
        'funnel_steps.message_id' => 'It names the mail a step of a funnel sends to everybody.',
        'funnel_steps.retry_message_id' => 'It names the mail a step of a funnel sends again.',
        'inbox_simulations.message_id' => 'It names the tested message, and the database unlinks it.',
        'message_field_filters.message_id' => 'It names the conditions of a campaign.',
    ];

    private const HOW_TO_CHOOSE = 'Choose the list by what the table holds. ERASED: rows of a contact, which go.'
        .' SWEPT: rows that can mention a contact, like logs, which stay or go by what they say.'
        .' KEPT: sales, billing and the registers that have to stay. NOT_SEARCHED: may mention a contact and is'
        .' left as it is. NOT_ABOUT_CONTACTS: personal data of other people, like panel users.'
        .' NO_PERSONAL_DATA: nothing about anybody. ERASED also needs code in ErasureScope (or a cascading key),'
        .' and SWEPT needs a step in ContentSweep.';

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
                if (! str_ends_with($column, '_id') && preg_match(self::LOOKS_PERSONAL, $column)
                    && ! isset(self::HARMLESS["{$table}.{$column}"])) {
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
        $erased = $this->listed('ERASED');
        $pointing = [];

        foreach ($this->tables() as $table) {
            $keys = collect(Schema::getForeignKeys($table))
                ->filter(fn (array $key) => in_array($key['foreign_table'], $erased, true))
                ->flatMap(fn (array $key) => $key['columns'])
                ->merge(array_intersect(Schema::getColumnListing($table), self::PEOPLE_KEYS))
                ->reject(fn (string $column) => isset(self::HARMLESS["{$table}.{$column}"]));

            if ($keys->isNotEmpty()) {
                $pointing[] = $table;
            }
        }

        $this->assertNotEmpty($pointing);
        $this->assertSame([], array_values(array_diff($pointing, $handled)), 'These tables point at rows that an'
            .' erasure deletes, so app/Services/Erasure/PersonalDataMap.php has to say ERASED, SWEPT or KEPT, or'
            .' this test has to name the column as harmless. '.self::HOW_TO_CHOOSE);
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

    public function test_every_exception_names_a_column_that_exists(): void
    {
        foreach (self::HARMLESS as $name => $reason) {
            [$table, $column] = explode('.', $name);

            $this->assertTrue(Schema::hasColumn($table, $column), $name);
            $this->assertMatchesRegularExpression('/^[A-Z].+ .+\.$/', $reason, $name);
        }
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

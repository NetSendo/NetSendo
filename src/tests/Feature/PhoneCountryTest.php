<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Phone\PhoneCountry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Where an account's default country for phone numbers comes from: its own setting,
 * otherwise the country of its time zone. Never a country written into the code.
 */
class PhoneCountryTest extends TestCase
{
    use RefreshDatabase;

    private function owner(?string $timezone = null, ?string $country = null): User
    {
        return User::factory()->create(array_filter([
            'timezone' => $timezone,
            'settings' => $country === null ? null : ['default_phone_country' => $country],
        ], fn ($value) => $value !== null));
    }

    public static function timezones(): array
    {
        return [
            'Poland' => ['Europe/Warsaw', 'PL'],
            'Brazil' => ['America/Sao_Paulo', 'BR'],
            'Germany' => ['Europe/Berlin', 'DE'],
            'Spain' => ['Europe/Madrid', 'ES'],
            'a zone that shares its clock with a neighbour' => ['Europe/Bratislava', 'SK'],
        ];
    }

    #[DataProvider('timezones')]
    public function test_the_time_zone_of_the_account_names_the_country(string $timezone, string $country): void
    {
        $this->assertSame($country, PhoneCountry::forUser($this->owner($timezone)));
    }

    public static function timezonesWithoutACountry(): array
    {
        return [
            'the default of a new account' => ['UTC'],
            'an offset' => ['Etc/GMT+3'],
            'not a time zone' => ['Middle/Earth'],
        ];
    }

    #[DataProvider('timezonesWithoutACountry')]
    public function test_a_time_zone_that_names_no_country_leaves_the_country_unknown(string $timezone): void
    {
        $this->assertNull(PhoneCountry::forUser($this->owner($timezone)));
    }

    public function test_an_account_that_set_nothing_has_no_country(): void
    {
        $this->assertNull(PhoneCountry::forUser(User::factory()->create()));
    }

    public function test_the_setting_wins_over_the_time_zone(): void
    {
        $this->assertSame('BR', PhoneCountry::forUser($this->owner('Europe/Warsaw', 'BR')));
    }

    public function test_the_setting_is_enough_without_a_time_zone(): void
    {
        $this->assertSame('PL', PhoneCountry::forUser($this->owner(null, 'PL')));
    }

    public function test_a_stored_value_that_is_no_country_is_passed_over(): void
    {
        $this->assertSame('DE', PhoneCountry::forUser($this->owner('Europe/Berlin', 'Atlantis')));
    }

    public function test_a_team_member_writes_numbers_as_the_account_does(): void
    {
        $owner = $this->owner('America/Sao_Paulo');
        $member = User::factory()->create([
            'admin_user_id' => $owner->id,
            'timezone' => 'Europe/Warsaw',
            'settings' => ['default_phone_country' => 'DE'],
        ]);

        $this->assertSame('BR', PhoneCountry::forUser($member));
    }

    public function test_the_country_is_found_by_the_id_of_a_user(): void
    {
        $owner = $this->owner('Europe/Madrid');

        $this->assertSame('ES', PhoneCountry::forUserId($owner->id));
        $this->assertNull(PhoneCountry::forUserId($owner->id + 1000));
        $this->assertNull(PhoneCountry::forUserId(null));
    }

    public function test_nobody_has_no_country(): void
    {
        $this->assertNull(PhoneCountry::forUser(null));
    }
}

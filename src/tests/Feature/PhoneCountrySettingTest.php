<?php

namespace Tests\Feature;

use App\Models\Subscriber;
use App\Models\User;
use App\Services\Phone\PhoneCountry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The country a number without a country code belongs to is a setting of the account:
 * chosen in the profile, taken from the browser's time zone at the first sign-up, given
 * to netsendo:bootstrap, and written once for the accounts that existed while the code
 * assumed Poland for everybody.
 */
class PhoneCountrySettingTest extends TestCase
{
    use RefreshDatabase;

    private function owner(array $attributes = []): User
    {
        return User::factory()->create($attributes);
    }

    private function saveProfile(User $user, array $fields)
    {
        return $this->actingAs($user)->patch('/profile', $fields + ['name' => $user->name, 'email' => $user->email]);
    }

    private function chosen(User $user): mixed
    {
        return $user->refresh()->settings[PhoneCountry::SETTING] ?? null;
    }

    // ===== Profile =====

    public function test_the_account_owner_chooses_the_country_in_the_profile(): void
    {
        $owner = $this->owner(['timezone' => 'Europe/Warsaw', 'settings' => ['default_currency' => 'PLN']]);

        $this->saveProfile($owner, ['default_phone_country' => 'br'])->assertSessionHasNoErrors();

        $this->assertSame('BR', $this->chosen($owner));
        $this->assertSame('BR', PhoneCountry::forUser($owner));
        $this->assertSame('PLN', $owner->settings['default_currency']);
    }

    public function test_choosing_no_country_goes_back_to_the_time_zone(): void
    {
        $owner = $this->owner(['timezone' => 'Europe/Warsaw', 'settings' => [PhoneCountry::SETTING => 'BR']]);

        $this->saveProfile($owner, ['default_phone_country' => null])->assertSessionHasNoErrors();

        $this->assertNull($this->chosen($owner));
        $this->assertSame('PL', PhoneCountry::forUser($owner));
    }

    public function test_a_profile_saved_without_the_field_keeps_the_country(): void
    {
        $owner = $this->owner(['settings' => [PhoneCountry::SETTING => 'BR']]);

        $this->saveProfile($owner, ['timezone' => 'Europe/Warsaw'])->assertSessionHasNoErrors();

        $this->assertSame('BR', $this->chosen($owner));
    }

    #[DataProvider('notCountries')]
    public function test_what_is_not_a_country_is_refused(string $value): void
    {
        $owner = $this->owner(['settings' => [PhoneCountry::SETTING => 'BR']]);

        $this->saveProfile($owner, ['default_phone_country' => $value])->assertSessionHasErrors('default_phone_country');

        $this->assertSame('BR', $this->chosen($owner));
    }

    public static function notCountries(): array
    {
        return ['no such code' => ['XX'], 'a name' => ['Poland'], 'a dial code' => ['48']];
    }

    public function test_a_team_member_cannot_change_the_accounts_country(): void
    {
        $owner = $this->owner(['settings' => [PhoneCountry::SETTING => 'BR']]);
        $member = $this->owner(['admin_user_id' => $owner->id]);

        $this->saveProfile($member, ['default_phone_country' => 'PL'])->assertSessionHasNoErrors();

        $this->assertNull($this->chosen($member));
        $this->assertSame('BR', $this->chosen($owner));
        $this->assertSame('BR', PhoneCountry::forUser($member));
    }

    public function test_the_profile_page_offers_the_countries_to_the_owner_only(): void
    {
        $owner = $this->owner(['timezone' => 'Europe/Berlin', 'settings' => [PhoneCountry::SETTING => 'BR']]);
        $member = $this->owner(['admin_user_id' => $owner->id]);

        $this->actingAs($owner)->get('/profile')->assertInertia(fn ($page) => $page
            ->where('phoneCountrySetting.editable', true)
            ->where('phoneCountrySetting.chosen', 'BR')
            ->where('phoneCountrySetting.fromTimezone', 'DE')
            ->where('phoneCountrySetting.options', fn ($options) => collect($options)->contains(['code' => 'PL', 'dial' => '+48'])
                && collect($options)->contains(['code' => 'BR', 'dial' => '+55'])
                && collect($options)->pluck('code')->unique()->count() === count($options)));

        $this->actingAs($member)->get('/profile')->assertInertia(fn ($page) => $page
            ->where('phoneCountrySetting.editable', false));
    }

    // ===== What every page of the panel is told =====

    public function test_every_page_knows_the_accounts_country_and_its_dial_code(): void
    {
        $polish = $this->owner(['timezone' => 'Europe/Warsaw']);
        $brazilian = $this->owner(['settings' => [PhoneCountry::SETTING => 'BR']]);
        $member = $this->owner(['admin_user_id' => $brazilian->id]);
        $unknown = $this->owner();

        $this->actingAs($polish)->get('/profile')->assertInertia(fn ($page) => $page
            ->where('phoneCountry.code', 'PL')->where('phoneCountry.dial', '+48'));
        $this->actingAs($brazilian)->get('/profile')->assertInertia(fn ($page) => $page
            ->where('phoneCountry.code', 'BR')->where('phoneCountry.dial', '+55'));
        $this->actingAs($member)->get('/profile')->assertInertia(fn ($page) => $page
            ->where('phoneCountry.code', 'BR')->where('phoneCountry.dial', '+55'));
        $this->actingAs($unknown)->get('/profile')->assertInertia(fn ($page) => $page
            ->where('phoneCountry.code', null)->where('phoneCountry.dial', null));
    }

    // ===== First sign-up =====

    private function register(array $fields = []): User
    {
        $this->post('/register', $fields + [
            'name' => 'Owner',
            'email' => 'owner@example.com',
            'password' => 'Secret-password-123',
            'password_confirmation' => 'Secret-password-123',
        ])->assertSessionHasNoErrors();

        return User::where('email', 'owner@example.com')->firstOrFail();
    }

    public function test_the_first_account_takes_its_country_from_the_browsers_time_zone(): void
    {
        $owner = $this->register(['timezone' => 'America/Sao_Paulo']);

        $this->assertSame('BR', $this->chosen($owner));
        // The time zone the panel shows times in stays the owner's to choose
        $this->assertSame('UTC', $owner->timezone);
    }

    #[DataProvider('timeZonesWithoutACountry')]
    public function test_a_time_zone_that_names_no_country_leaves_the_country_open(?string $timezone): void
    {
        $owner = $this->register(array_filter(['timezone' => $timezone]));

        $this->assertNull($this->chosen($owner));
        $this->assertNull(PhoneCountry::forUser($owner));
    }

    public static function timeZonesWithoutACountry(): array
    {
        return ['none sent' => [null], 'UTC' => ['UTC'], 'not a time zone' => ['Middle/Earth']];
    }

    // ===== netsendo:bootstrap =====

    private function bootstrap(array $options): User
    {
        Http::fake(['*' => Http::response(['newPassword' => 'Mailed-Password-123'])]);

        $this->artisan('netsendo:bootstrap', $options + ['--admin-email' => 'owner@example.com'])->assertSuccessful();

        return User::where('email', 'owner@example.com')->firstOrFail();
    }

    public function test_bootstrap_sets_the_country_it_is_given(): void
    {
        $this->assertSame('BR', $this->chosen($this->bootstrap(['--phone-country' => 'br', '--locale' => 'pl'])));
    }

    public function test_bootstrap_takes_poland_for_a_polish_administrator(): void
    {
        $this->assertSame('PL', $this->chosen($this->bootstrap(['--locale' => 'pl'])));
    }

    #[DataProvider('languagesOfSeveralCountries')]
    public function test_bootstrap_leaves_the_country_open_for_a_language_of_several_countries(?string $locale): void
    {
        $this->assertNull($this->chosen($this->bootstrap(array_filter(['--locale' => $locale]))));
    }

    public static function languagesOfSeveralCountries(): array
    {
        return ['English' => ['en'], 'German' => ['de'], 'Spanish' => ['es'], 'none' => [null]];
    }

    public function test_bootstrap_refuses_what_is_not_a_country(): void
    {
        $this->artisan('netsendo:bootstrap', ['--admin-email' => 'owner@example.com', '--phone-country' => 'Poland'])
            ->expectsOutputToContain('--phone-country')
            ->assertExitCode(2);

        $this->assertSame(0, User::count());
    }

    // ===== Accounts from before the setting existed =====

    private function migrateExistingAccounts(): void
    {
        (require database_path('migrations/2026_12_31_100000_set_default_phone_country_for_existing_accounts.php'))->up();
    }

    private function subscriberWithPhone(User $user, string $phone): void
    {
        Subscriber::factory()->create(['user_id' => $user->id, 'phone' => $phone]);
    }

    public function test_an_existing_account_without_a_time_zone_keeps_poland(): void
    {
        $utc = $this->owner(['settings' => ['default_currency' => 'EUR']]);
        $none = $this->owner();
        DB::table('users')->where('id', $none->id)->update(['timezone' => null]);

        $this->migrateExistingAccounts();

        $this->assertSame('PL', $this->chosen($utc));
        $this->assertSame('PL', $this->chosen($none));
        $this->assertSame('EUR', $utc->settings['default_currency']);
    }

    public function test_an_existing_polish_account_keeps_poland_even_if_its_time_zone_changes_later(): void
    {
        $owner = $this->owner(['timezone' => 'Europe/Warsaw']);

        $this->migrateExistingAccounts();
        $owner->refresh()->update(['timezone' => 'Europe/Berlin']);

        $this->assertSame('PL', PhoneCountry::forUser($owner->refresh()));
    }

    public function test_an_existing_account_in_another_countrys_time_zone_takes_that_country(): void
    {
        $owner = $this->owner(['timezone' => 'America/Sao_Paulo']);
        $this->subscriberWithPhone($owner, '+48 600 100 200');
        $this->subscriberWithPhone($owner, '11912345678');

        $this->migrateExistingAccounts();

        $this->assertNull($this->chosen($owner));
        $this->assertSame('BR', PhoneCountry::forUser($owner));
    }

    #[DataProvider('nineDigitNumbers')]
    public function test_an_existing_account_abroad_that_holds_nine_digit_numbers_keeps_poland(string $phone): void
    {
        // Until now these went out as +48…: the account relies on the Polish reading
        $owner = $this->owner(['timezone' => 'Europe/Berlin']);
        $this->subscriberWithPhone($owner, '+49 151 12345678');
        $this->subscriberWithPhone($owner, $phone);

        $this->migrateExistingAccounts();

        $this->assertSame('PL', $this->chosen($owner));
    }

    public static function nineDigitNumbers(): array
    {
        return ['plain' => ['600100200'], 'spaces' => ['600 100 200'], 'dashes' => ['600-100-200']];
    }

    public function test_a_team_members_nine_digit_numbers_count_for_the_account(): void
    {
        $owner = $this->owner(['timezone' => 'Europe/Berlin']);
        $member = $this->owner(['admin_user_id' => $owner->id, 'timezone' => 'Europe/Berlin']);
        $this->subscriberWithPhone($member, '600100200');

        $this->migrateExistingAccounts();

        $this->assertSame('PL', $this->chosen($owner));
        $this->assertNull($this->chosen($member));
    }

    public function test_another_accounts_numbers_do_not_count(): void
    {
        $german = $this->owner(['timezone' => 'Europe/Berlin']);
        $polish = $this->owner(['timezone' => 'Europe/Warsaw']);
        $this->subscriberWithPhone($polish, '600100200');

        $this->migrateExistingAccounts();

        $this->assertNull($this->chosen($german));
        $this->assertSame('DE', PhoneCountry::forUser($german));
    }

    public function test_a_country_already_chosen_is_left_alone_and_a_broken_value_is_replaced(): void
    {
        $chosen = $this->owner(['settings' => [PhoneCountry::SETTING => 'BR']]);
        $broken = $this->owner(['settings' => [PhoneCountry::SETTING => 'Brazil']]);

        $this->migrateExistingAccounts();
        $this->migrateExistingAccounts();

        $this->assertSame('BR', $this->chosen($chosen));
        $this->assertSame('PL', $this->chosen($broken));
    }
}

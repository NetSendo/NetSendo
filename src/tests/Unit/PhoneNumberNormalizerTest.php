<?php

namespace Tests\Unit;

use App\Services\Phone\PhoneNumberNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * One way to turn a stored or typed phone number into E.164. Before, each SMS provider
 * guessed on its own: nine digits got the Polish country code whatever the account's
 * country, anything else a bare plus.
 */
class PhoneNumberNormalizerTest extends TestCase
{
    public static function numbersOfAPolishAccount(): array
    {
        return [
            'nine digits, a mobile' => ['600100200', '+48600100200'],
            'nine digits with spaces' => ['600 100 200', '+48600100200'],
            'nine digits with dashes' => ['600-100-200', '+48600100200'],
            'nine digits, a landline' => ['12 345 67 89', '+48123456789'],
            // 48 is also the area code of Radom: the number keeps all nine digits
            'a landline of the area code 48' => ['481234567', '+48481234567'],
            'a landline that would also read as a short number behind +48' => ['481219026', '+48481219026'],
            'the country code without the plus' => ['48600100200', '+48600100200'],
            'the country code without the plus, spaced' => ['48 600 100 200', '+48600100200'],
            // Stored numbers of other countries worked without the plus and still do
            'a German number with its country code, no plus' => ['4915112345678', '+4915112345678'],
            'a Ukrainian number with its country code, no plus' => ['380501234567', '+380501234567'],
        ];
    }

    #[DataProvider('numbersOfAPolishAccount')]
    public function test_a_polish_account_keeps_its_numbers(string $typed, string $e164): void
    {
        $this->assertSame($e164, PhoneNumberNormalizer::toE164($typed, 'PL'));
    }

    public static function nationalNumbersOfOtherCountries(): array
    {
        return [
            'Brazil, area code and mobile' => ['11912345678', 'BR', '+5511912345678'],
            'Brazil, as people write it' => ['(11) 91234-5678', 'BR', '+5511912345678'],
            'Brazil, with the trunk zero' => ['011 91234-5678', 'BR', '+5511912345678'],
            'Brazil, country code without the plus' => ['5511912345678', 'BR', '+5511912345678'],
            // 55 is also the area code of Santa Maria: the number keeps all eleven digits
            'Brazil, a mobile of the area code 55' => ['55991234567', 'BR', '+5555991234567'],
            'Germany, with the trunk zero' => ['0151 12345678', 'DE', '+4915112345678'],
            'Germany, with a slash' => ['0151/12345678', 'DE', '+4915112345678'],
            'Germany, the trunk zero lost in a spreadsheet' => ['15112345678', 'DE', '+4915112345678'],
            // German landline patterns are loose enough to fit almost any digits; a number
            // that is a mobile behind its own country code is that mobile
            'Germany, country code without the plus' => ['4915112345678', 'DE', '+4915112345678'],
            'Germany, a Polish mobile with its country code, no plus' => ['48600100200', 'DE', '+48600100200'],
            'Spain, nine digits' => ['612 345 678', 'ES', '+34612345678'],
            'Spain, country code without the plus' => ['34612345678', 'ES', '+34612345678'],
            'France, with the trunk zero' => ['06 12 34 56 78', 'FR', '+33612345678'],
            'Italy, a landline keeps its zero' => ['06 1234 5678', 'IT', '+390612345678'],
            'Italy, a mobile that starts with the country code' => ['3905440084', 'IT', '+393905440084'],
            'United Kingdom, with the trunk zero' => ['07400 123456', 'GB', '+447400123456'],
            'United States' => ['(212) 555-1234', 'US', '+12125551234'],
            'United States, with the leading 1' => ['1 212 555 1234', 'US', '+12125551234'],
            'a lower-case country' => ['600100200', 'pl', '+48600100200'],
        ];
    }

    #[DataProvider('nationalNumbersOfOtherCountries')]
    public function test_a_national_number_gets_the_country_code_of_the_account(string $typed, string $country, string $e164): void
    {
        $this->assertSame($e164, PhoneNumberNormalizer::toE164($typed, $country));
    }

    public static function numbersWithACountryCode(): array
    {
        return [
            'plus' => ['+48600100200', '+48600100200'],
            'plus, spaces' => ['+48 600 100 200', '+48600100200'],
            'plus, dashes and brackets' => ['+1 (212) 555-1234', '+12125551234'],
            'plus in brackets' => ['(+48) 600 100 200', '+48600100200'],
            'double zero' => ['0048600100200', '+48600100200'],
            'double zero, spaces and dashes' => ['0048 600-100-200', '+48600100200'],
            'a zero in brackets is not dialled from abroad' => ['+49 (0) 151 12345678', '+4915112345678'],
            // Not a valid number today by the numbering plan; it is sent as written all the same
            'a range the numbering plan does not list' => ['+48 999 999 999', '+48999999999'],
            'surrounding spaces' => ['  +48 600 100 200 ', '+48600100200'],
        ];
    }

    public static function countries(): array
    {
        return ['Poland' => ['PL'], 'Brazil' => ['BR'], 'Germany' => ['DE'], 'unknown' => [null]];
    }

    /**
     * Every number with a country code against every account country, the unknown one too.
     */
    public static function numbersWithACountryCodeInEveryAccount(): array
    {
        $cases = [];
        foreach (self::numbersWithACountryCode() as $name => [$typed, $e164]) {
            foreach (self::countries() as $account => [$country]) {
                $cases["{$name}, account: {$account}"] = [$typed, $country, $e164];
            }
        }

        return $cases;
    }

    #[DataProvider('numbersWithACountryCodeInEveryAccount')]
    public function test_a_number_with_a_country_code_does_not_depend_on_the_account(string $typed, ?string $country, string $e164): void
    {
        $this->assertSame($e164, PhoneNumberNormalizer::toE164($typed, $country));
    }

    /**
     * The panel's phone field saves the chosen country code followed by what was typed, and
     * in many countries people type the prefix they dial at home.
     */
    public static function numbersWithACountryCodeAndTheHomeDiallingPrefix(): array
    {
        return [
            'Germany' => ['+49 0151 23456789', '+4915123456789'],
            'Germany, double zero' => ['0049 0151 23456789', '+4915123456789'],
            'United Kingdom' => ['+44 07911 123456', '+447911123456'],
            'France' => ['+33 06 12 34 56 78', '+33612345678'],
            'Argentina, a mobile written the home way' => ['+54 11 15 2345 6789', '+5491123456789'],
        ];
    }

    #[DataProvider('numbersWithACountryCodeAndTheHomeDiallingPrefix')]
    public function test_the_home_dialling_prefix_after_a_country_code_is_left_out(string $typed, string $e164): void
    {
        foreach (self::countries() as [$country]) {
            $this->assertSame($e164, PhoneNumberNormalizer::toE164($typed, $country));
        }
    }

    public function test_a_zero_that_belongs_to_the_number_stays(): void
    {
        // Italian numbers keep their leading zero behind the country code
        $this->assertSame('+390612345678', PhoneNumberNormalizer::toE164('+39 06 1234 5678', null));
    }

    public function test_a_number_the_numbering_plan_does_not_know_keeps_every_digit(): void
    {
        // Poland has no home dialling prefix, so nothing tells this zero from a digit of the number
        $this->assertSame('+480600100200', PhoneNumberNormalizer::toE164('+48 0600 100 200', 'PL'));
        // The 1 that Mexican mobiles had behind the country code until 2019
        $this->assertSame('+5215512345678', PhoneNumberNormalizer::toE164('+52 1 55 1234 5678', null));
    }

    public static function numbersWithoutACountryCode(): array
    {
        return [
            'nine digits' => ['600100200'],
            'nine digits, spaced' => ['600 100 200'],
            'eleven digits that could be a country code and a number' => ['48600100200'],
            // Read behind a plus this Polish mobile is a valid number of Saint Pierre and Miquelon
            'nine digits that are a valid number of another country behind a plus' => ['508412345'],
            'a Brazilian national number' => ['(11) 91234-5678'],
        ];
    }

    #[DataProvider('numbersWithoutACountryCode')]
    public function test_without_a_country_a_number_without_a_country_code_is_not_guessed(string $typed): void
    {
        $this->assertNull(PhoneNumberNormalizer::toE164($typed, null));
    }

    public function test_a_country_that_does_not_exist_is_no_country(): void
    {
        $this->assertNull(PhoneNumberNormalizer::toE164('600100200', 'XX'));
        $this->assertSame('+48600100200', PhoneNumberNormalizer::toE164('+48 600 100 200', 'XX'));
    }

    public static function numbersThatFitNoReading(): array
    {
        return [
            // The case from Brazil: a mobile without its area code has nine digits, as a Polish one has
            'Brazil, a mobile without its area code' => ['912345678', 'BR'],
            'Poland, an old trunk zero' => ['0600100200', 'PL'],
            'Poland, a range that does not exist' => ['999999999', 'PL'],
            'Poland, too short' => ['60010020', 'PL'],
            'Poland, a Brazilian national number' => ['11912345678', 'PL'],
            'United Kingdom, a Polish national number' => ['600100200', 'GB'],
            'no digits' => ['abc', 'PL'],
            'empty' => ['', 'PL'],
            'spaces only' => ['   ', 'PL'],
            'a lone plus' => ['+', 'PL'],
            'a plus and too few digits' => ['+48 600', 'PL'],
            'a plus and too many digits' => ['+48 600 100 200 300 400', 'PL'],
            'a plus and a leading zero' => ['+0 600 100 200', 'PL'],
        ];
    }

    #[DataProvider('numbersThatFitNoReading')]
    public function test_a_number_that_fits_no_reading_is_refused(string $typed, string $country): void
    {
        $this->assertNull(PhoneNumberNormalizer::toE164($typed, $country));
    }

    public function test_no_number_is_no_number(): void
    {
        $this->assertNull(PhoneNumberNormalizer::toE164(null, 'PL'));
    }

    public function test_it_tells_whether_a_number_carries_its_country_code(): void
    {
        foreach (['+48 600 100 200', '0048600100200', ' (+48) 600 100 200', '+12'] as $written) {
            $this->assertTrue(PhoneNumberNormalizer::hasCountryCode($written), $written);
        }

        foreach (['600 100 200', '48600100200', '0600100200', '', null] as $bare) {
            $this->assertFalse(PhoneNumberNormalizer::hasCountryCode($bare), (string) $bare);
        }
    }
}

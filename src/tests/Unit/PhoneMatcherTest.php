<?php

namespace Tests\Unit;

use App\Services\Erasure\PhoneMatcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PhoneMatcherTest extends TestCase
{
    public static function textsWithTheNumber(): array
    {
        return [
            'as stored' => ['48600100200'],
            'spaces' => ['+48 600 100 200'],
            'query string written by http_build_query' => ['?fname=Anna&phone=%2B48+600+100+200'],
            'the same without the country code' => ['?phone=600+100+200'],
            'two spaces' => ['?phone=%2B48++600+100+200'],
            'brackets' => ['?phone=%28600%29+100-200'],
            'one of two numbers' => ['600100200+600100201'],
        ];
    }

    #[DataProvider('textsWithTheNumber')]
    public function test_finds_the_number(string $text): void
    {
        $this->assertTrue((new PhoneMatcher(['48600100200']))->mentionedIn($text));
    }

    public static function textsWithoutTheNumber(): array
    {
        return [
            'a digit before' => ['1600+100+200'],
            'a digit after' => ['600+100+2000'],
            'across two numbers' => ['200600100+200300400'],
            'a sum of prices' => ['total=1600+100+200.50'],
        ];
    }

    #[DataProvider('textsWithoutTheNumber')]
    public function test_does_not_read_another_number_into_it(string $text): void
    {
        $this->assertFalse((new PhoneMatcher(['48600100200']))->mentionedIn($text));
    }

    public static function countryCodeWithoutPlus(): array
    {
        return [
            'two digits, no plus' => ['48600700800', true],
            'two digits behind 00' => ['0048600700800', true],
            'one digit, as in a Unix time' => ['1600700800', false],
            'a Unix time in milliseconds' => ['1600700800123', false],
            'four digits' => ['9948600700800', false],
        ];
    }

    #[DataProvider('countryCodeWithoutPlus')]
    public function test_reads_a_country_code_without_a_plus(string $text, bool $mentioned): void
    {
        $this->assertSame($mentioned, (new PhoneMatcher(['600700800']))->mentionedIn($text));
    }

    public static function storedAndSent(): array
    {
        return [
            'stored with spaces, sent normalised' => ['+48 600 100 200', 'To +48600100200 refused', 'To [phone] refused'],
            'stored with a plus, sent without' => ['+48600100200', 'To 48600100200 refused', 'To [phone] refused'],
            'stored without a country code, one added' => ['600100200', 'To 48600100200 refused', 'To [phone] refused'],
            'written into a page address' => ['600 100 200', 'GET /sms?to=%2B48600100200', 'GET /sms?to=[phone]'],
            'another number' => ['600100200', 'To 600100201 refused', 'To 600100201 refused'],
            'no number stored' => ['', 'Code 21211', 'Code 21211'],
        ];
    }

    #[DataProvider('storedAndSent')]
    public function test_hides_the_number(string $stored, string $text, string $expected): void
    {
        $this->assertSame($expected, PhoneMatcher::hide($text, $stored));
    }
}

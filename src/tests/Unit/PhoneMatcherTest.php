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
}

<?php

namespace Tests\Unit\Helpers;

use App\Helpers\DatabaseText;
use PHPUnit\Framework\TestCase;

class DatabaseTextTest extends TestCase
{
    public function test_text_is_cut_by_letters_not_by_bytes(): void
    {
        // 'a' + two-byte letters: byte 10 falls in the middle of a letter.
        $this->assertSame('aąąąąąąąąą', DatabaseText::fit('a' . str_repeat('ą', 50), 10));
    }

    public function test_four_byte_characters_are_kept_whole(): void
    {
        $this->assertSame('x🎉🎉', DatabaseText::fit('x🎉🎉🎉', 3));
    }

    public function test_shorter_text_is_kept_as_it_is(): void
    {
        $this->assertSame("Zażółć\ngęślą jaźń", DatabaseText::fit("Zażółć\ngęślą jaźń", 1000));
        $this->assertSame('', DatabaseText::fit('', 1000));
        $this->assertNull(DatabaseText::fit(null, 1000));
    }

    public function test_bytes_that_are_not_utf8_are_replaced_and_the_rest_stays_readable(): void
    {
        $latin2 = mb_convert_encoding('Zamówienie przyjęte', 'ISO-8859-2', 'UTF-8');

        $this->assertSame('Zam?wienie przyj?te', DatabaseText::fit($latin2, 1000));
    }

    public function test_a_letter_already_cut_in_half_does_not_survive(): void
    {
        $this->assertSame('przyj?', DatabaseText::fit(substr('przyję', 0, 6), 1000));
    }
}

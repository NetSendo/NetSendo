<?php

namespace Tests\Unit;

use App\Services\Erasure\AddressMatcher;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class AddressMatcherTest extends TestCase
{
    private const EMAIL = 'anna@example.com';

    public static function textsWithTheAddress(): array
    {
        return [
            'alone' => ['anna@example.com'],
            'other letter case' => ['Anna@Example.COM'],
            'angle brackets' => ['<anna@example.com>'],
            'query string' => ['?search=anna%40example.com&x=1'],
            'JSON' => ['{"email":"anna@example.com"}'],
            'end of a sentence' => ['Napisz do anna@example.com.'],
            'path' => ['/subscribers/anna@example.com'],
            'after a JSON new line' => ['"Hello\nanna@example.com"'],
            'after a JSON return' => ['"Hello\ranna@example.com"'],
            'after a JSON tab' => ['"Hello\tanna@example.com"'],
            'after a JSON backspace' => ['"Hello\banna@example.com"'],
            'after a JSON form feed' => ['"Hello\fanna@example.com"'],
            'JSON inside a JSON string' => ['"{\"email\":\"anna@example.com\"}"'],
            'JSON escaped slashes' => ['"https:\/\/x.test\/u\/anna@example.com"'],
            'after an encoded new line' => ['body=Hello%0Aanna%40example.com'],
            'after a JSON new line, encoded twice' => ['"Hello\\\\nanna@example.com"'],
            'quoted' => ["'anna@example.com'"],
            'quoted attribute' => ["<a data-email='anna@example.com'>"],
        ];
    }

    public static function textsWithoutTheAddress(): array
    {
        return [
            'longer local part' => ['joanna@example.com'],
            'longer domain' => ['anna@example.com.pl'],
            'plus before' => ['x+anna@example.com'],
            'dot before' => ['anna.anna@example.com'],
            'underscore before' => ['x_anna@example.com'],
            'dash before' => ['x-anna@example.com'],
            'digit before' => ['1anna@example.com'],
            'letter of another script before' => ['żanna@example.com'],
            'longer ending' => ['anna@example.community'],
            'shorter ending' => ['anna@example.co'],
            'dash after' => ['anna@example.com-x.test'],
            'accented letter after' => ['anna@example.comé'],
            'encoded dot after' => ['anna%40example.com%2Epl'],
            'escaped letter before' => ['"jo\u0073anna@example.com"'],
            'apostrophe inside a name' => ["o'anna@example.com"],
            'apostrophe after another letter' => ["d'anna@example.com"],
            'empty' => [''],
            'null' => [null],
        ];
    }

    #[DataProvider('textsWithTheAddress')]
    public function test_the_address_is_found(string $text): void
    {
        $this->assertTrue((new AddressMatcher(self::EMAIL))->mentionedIn($text));
    }

    #[DataProvider('textsWithoutTheAddress')]
    public function test_a_similar_address_is_not_taken_for_it(?string $text): void
    {
        $this->assertFalse((new AddressMatcher(self::EMAIL))->mentionedIn($text));
    }

    public function test_an_address_with_an_accent_is_found_in_escaped_json(): void
    {
        $json = '{"e":"jos\u00e9@example.com"}';

        $this->assertTrue((new AddressMatcher('josé@example.com'))->mentionedIn($json));
        $this->assertFalse((new AddressMatcher('jose@example.com'))->mentionedIn($json));
    }

    public static function encodedSlashes(): array
    {
        return [
            'JSON' => [json_encode(['e' => 'a/b@example.com'])],
            'JSON inside a JSON string' => [json_encode(['raw' => json_encode(['e' => 'a/b@example.com'])])],
            'URL encoded' => ['?email=a%2Fb%40example.com'],
            'plain' => ['a/b@example.com'],
        ];
    }

    #[DataProvider('encodedSlashes')]
    public function test_an_encoded_slash_is_a_candidate_and_is_confirmed(string $text): void
    {
        $this->assertCandidateAndConfirmed('a/b@example.com', $text);
    }

    public static function encodedAccents(): array
    {
        return [
            'URL encoded capital' => ['JOS%C3%89%40example.com'],
            'escaped capital' => ['{"e":"jos\u00c9@example.com"}'],
            'escaped twice' => ['{"raw":"{\"e\":\"jos\\\\u00e9@example.com\"}"}'],
            'plain' => ['josé@example.com'],
        ];
    }

    #[DataProvider('encodedAccents')]
    public function test_an_encoded_accent_is_a_candidate_and_is_confirmed(string $text): void
    {
        $this->assertCandidateAndConfirmed('josé@example.com', $text);
    }

    /** A LIKE pattern finds the text, then mentionedIn() agrees. */
    private function assertCandidateAndConfirmed(string $email, string $text): void
    {
        $matcher = new AddressMatcher($email);
        $query = (new PDO('sqlite::memory:'))->prepare('select lower(?) like ?');

        $hits = array_filter($matcher->likePatterns(), function (string $pattern) use ($query, $text) {
            $query->execute([$text, $pattern]);

            return (bool) $query->fetchColumn();
        });

        $this->assertNotEmpty($hits);
        $this->assertTrue($matcher->mentionedIn($text));
    }

    public function test_an_address_with_a_plus_is_found_url_encoded(): void
    {
        $matcher = new AddressMatcher('anna+x@example.com');

        $this->assertTrue($matcher->mentionedIn('?email=anna%2Bx%40example.com'));
        $this->assertTrue($matcher->mentionedIn('?email=anna+x%40example.com'));
    }

    public function test_bytes_that_are_not_utf8_do_not_hide_the_address(): void
    {
        $this->assertTrue((new AddressMatcher(self::EMAIL))->mentionedIn('?n=%E9&email=anna%40example.com'));
    }

    public function test_the_like_patterns_are_plain_and_url_encoded_with_wildcards_for_non_ascii_and_slashes(): void
    {
        $this->assertSame(
            ['%anna@example.com%', '%anna%40example.com%'],
            (new AddressMatcher(self::EMAIL))->likePatterns(),
        );
        $this->assertSame(
            ['%anna+x@example.com%', '%anna+x%40example.com%', '%anna%2bx%40example.com%'],
            (new AddressMatcher('Anna+X@example.com'))->likePatterns(),
        );
        $this->assertSame(
            ['%jos%@example.com%', '%jos%%40example.com%'],
            (new AddressMatcher('josé@example.com'))->likePatterns(),
        );
    }

    public function test_cutting_removes_the_person_and_keeps_the_other_guests(): void
    {
        $matcher = new AddressMatcher(self::EMAIL);

        $this->assertSame(['jan@example.com'], $matcher->cutFrom(['anna@example.com', 'jan@example.com']));
        $this->assertSame(
            [['email' => 'jan@example.com']],
            $matcher->cutFrom([['email' => ' Anna@Example.com '], ['email' => 'jan@example.com']]),
        );
    }

    public function test_cutting_works_at_any_depth_and_leaves_other_keys_alone(): void
    {
        $json = [
            'title' => 'Demo',
            'organiser' => 'anna@example.com',
            'host' => ['email' => 'anna@example.com'],
            'days' => [
                ['guests' => ['anna@example.com', 'joanna@example.com']],
            ],
        ];

        $this->assertSame(
            [
                'title' => 'Demo',
                'organiser' => 'anna@example.com',
                'days' => [['guests' => ['joanna@example.com']]],
            ],
            (new AddressMatcher(self::EMAIL))->cutFrom($json),
        );
    }
}

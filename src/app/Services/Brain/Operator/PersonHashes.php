<?php

namespace App\Services\Brain\Operator;

use App\Services\Erasure\AddressMatcher;
use App\Services\SubscriberErasureService;

/**
 * Keyed hashes of the e-mail addresses in the content of the operator. The content is
 * encrypted, so an erasure finds what names a person by these.
 */
final class PersonHashes
{
    /**
     * Every address, from each place where one can begin. The boundary is that of
     * AddressMatcher, so an address it would find in the text is among the hashes.
     */
    private const ADDRESSES = '/(?<![\p{L}\p{N}._+\-])(?<![\p{L}\p{N}]\')'
        .'(?=([\p{L}\p{N}!#$%&\'*+\-\/=?^_`{|}~.]{1,64}+@[\p{L}\p{N}\-]+(?:\.[\p{L}\p{N}\-]+)+))/u';

    public static function of(string $email): string
    {
        return hash_hmac('sha256', SubscriberErasureService::normaliseAddress($email), config('app.key'));
    }

    /** @return array<int, string> without repeats */
    public static function in(string $text): array
    {
        preg_match_all(self::ADDRESSES, mb_strtolower(AddressMatcher::decode($text)), $found);

        return array_map(self::of(...), array_values(array_unique($found[1])));
    }
}

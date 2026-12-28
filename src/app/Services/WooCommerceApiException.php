<?php

namespace App\Services;

use RuntimeException;

/**
 * A WooCommerce shop could not be read, and why.
 *
 * Built only from what is safe to show and to log: the reason, the HTTP status and the error
 * code of the shop, the address a redirect pointed to. Never the keys of the shop, the address
 * of the request, the message of the HTTP client or the raw answer of the shop.
 */
class WooCommerceApiException extends RuntimeException
{
    /** The key or the secret is not stored, or the stored secret cannot be decrypted. */
    public const MISSING_CREDENTIALS = 'missing_credentials';

    /** No connection: unknown host, refused, TLS failure, an address that is not one. */
    public const UNREACHABLE = 'unreachable';

    /** The shop did not answer in time. */
    public const TIMEOUT = 'timeout';

    /** The address redirects to another site; the key was not sent there. */
    public const REDIRECTED = 'redirected';

    /** Nothing answers as the WooCommerce REST API at this address. */
    public const NOT_FOUND = 'not_found';

    /** WooCommerce took the request for an anonymous one: it saw no key it knows. */
    public const NOT_AUTHENTICATED = 'not_authenticated';

    /** WooCommerce knows the key and rejects it: wrong secret, or a key without read permission. */
    public const KEY_REJECTED = 'key_rejected';

    /** WooCommerce accepted the key, but the user it belongs to may not read this. */
    public const NO_PERMISSION = 'no_permission';

    /** Refused before WooCommerce: a firewall, a security plugin, password protection of the site. */
    public const BLOCKED = 'blocked';

    /** The shop answered with an error of its own. */
    public const SHOP_ERROR = 'shop_error';

    /** The shop answered, but not with data. */
    public const INVALID_RESPONSE = 'invalid_response';

    public function __construct(
        public readonly string $reason,
        public readonly ?int $shopStatus = null,
        public readonly ?string $shopCode = null,
        public readonly ?string $redirectTarget = null,
    ) {
        parent::__construct('WooCommerce API: ' . $reason . $this->shopAnswer());
    }

    /**
     * What to tell the person, in their language. The status and the error code of the shop
     * follow in brackets: they are the same in every language and are what support asks for.
     */
    public function userMessage(): string
    {
        return __('settings.woocommerce.errors.' . $this->reason, [
            'target' => $this->redirectTarget ?? '',
        ]) . $this->shopAnswer();
    }

    /**
     * The status of our own answer. A refusal, a wrong address or a wrong key is for the person
     * to correct (422); a shop that is down or slow is a failed upstream (502, 504). Never 500:
     * nothing is wrong on this side.
     */
    public function httpStatus(): int
    {
        return match ($this->reason) {
            self::TIMEOUT => 504,
            self::UNREACHABLE, self::SHOP_ERROR => 502,
            default => 422,
        };
    }

    /** May be gone by the next attempt, so it says nothing about the key or the address. */
    public function isTransient(): bool
    {
        return in_array($this->reason, [self::TIMEOUT, self::UNREACHABLE, self::SHOP_ERROR], true);
    }

    /** The shop itself answers and says it has no such product, category or variation. */
    public function isMissingResource(): bool
    {
        return $this->shopStatus === 404 && $this->reason !== self::NOT_FOUND;
    }

    private function shopAnswer(): string
    {
        if ($this->shopStatus === null) {
            return '';
        }

        return ' (HTTP ' . $this->shopStatus . ($this->shopCode !== null ? ', ' . $this->shopCode : '') . ')';
    }
}

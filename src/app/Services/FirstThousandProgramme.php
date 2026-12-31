<?php

namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * The "First Thousand" programme of netsendo.com, as far as the panel shows it: while the
 * programme takes new installations, GOLD costs 0 USD there (GOLD at once for a trial, kept
 * with no end date after an opinion), so the places that name the GOLD price say so.
 *
 * Whether the programme is open is asked from the store's public `/api/programme/status` and
 * kept for a few hours. Anything but a clear "open" means no offer: closed, not announced
 * (404), unreachable, slow or unreadable, the panel shows the regular price as before. An
 * answer is never used past TTL_SECONDS, so after the programme closes a panel shows the offer
 * at most that long.
 *
 * This only changes what the panel says. The order still goes through
 * GoldPurchaseService::checkoutUrl(), where the store decides what the installation gets, and
 * licences are checked and activated as before.
 */
class FirstThousandProgramme
{
    public const CACHE_KEY = 'netsendo:first-thousand';

    /** How long an answer of the website is used */
    public const TTL_SECONDS = 3 * 3600;

    /** After a failed request the website is not asked again for this long */
    public const FAILURE_TTL_SECONDS = 15 * 60;

    /** A page of the panel waits for the website at most this long */
    public const CONNECT_TIMEOUT_SECONDS = 2;
    public const TIMEOUT_SECONDS = 3;

    /** Path of the programme page with the rules, after the language */
    private const RULES_PATH = 'first-thousand';

    public function __construct(private LicenseService $license)
    {
    }

    /**
     * The offer to show instead of the GOLD price, or null when there is none for this
     * installation right now.
     *
     * @return array{price: int, regular_price: int, trial_days: int, review_days: int, closes_on: ?string, rules_url: string}|null
     */
    public function offer(?string $locale = null): ?array
    {
        $store = rtrim((string) config('netsendo.store_url'), '/');

        // No store, no order page to send anybody to. An installation with GOLD is not asked
        // to take it, and does not ask the website either.
        if ($store === '' || $this->license->getCurrentPlan() === 'GOLD') {
            return null;
        }

        $status = $this->status($store);

        if (! $status['open']) {
            return null;
        }

        // The website closes the programme the day after this date (UTC)
        if ($status['closes_on'] !== null && Carbon::now('UTC')->toDateString() > $status['closes_on']) {
            return null;
        }

        return [
            'price' => (int) config('netsendo.first_thousand.price', 0),
            'regular_price' => (int) config('netsendo.plans.GOLD.price'),
            'trial_days' => $status['trial_days'] ?? (int) config('netsendo.first_thousand.trial_days', 30),
            'review_days' => $status['review_days'] ?? (int) config('netsendo.first_thousand.review_days', 3),
            'closes_on' => $status['closes_on'],
            'rules_url' => $store . '/' . GoldPurchaseService::storeLanguage((string) $locale) . '/' . self::RULES_PATH,
        ];
    }

    /**
     * What the website said last, at most TTL_SECONDS ago; a failed request counts as "not
     * open" and is repeated after FAILURE_TTL_SECONDS.
     *
     * @return array{checked_at: int, failed: bool, open: bool, closes_on: ?string, trial_days: ?int, review_days: ?int}
     */
    private function status(string $store): array
    {
        $kept = Cache::get(self::CACHE_KEY);

        // The age is checked here as well: an entry is only as fresh as it says, whatever the
        // cache store did with its lifetime
        if (is_array($kept) && isset($kept['checked_at'], $kept['failed'], $kept['open'])) {
            $age = Carbon::now()->getTimestamp() - (int) $kept['checked_at'];
            $lifetime = $kept['failed'] ? self::FAILURE_TTL_SECONDS : self::TTL_SECONDS;

            if ($age >= 0 && $age < $lifetime) {
                return $kept;
            }
        }

        $status = $this->ask($store);
        Cache::put(self::CACHE_KEY, $status, $status['failed'] ? self::FAILURE_TTL_SECONDS : self::TTL_SECONDS);

        return $status;
    }

    private function ask(string $store): array
    {
        $status = [
            'checked_at' => Carbon::now()->getTimestamp(),
            'failed' => true,
            'open' => false,
            'closes_on' => null,
            'trial_days' => null,
            'review_days' => null,
        ];

        try {
            $response = Http::connectTimeout(self::CONNECT_TIMEOUT_SECONDS)
                ->timeout(self::TIMEOUT_SECONDS)
                ->acceptJson()
                ->withUserAgent('NetSendo/' . config('netsendo.version'))
                ->get($store . '/api/programme/status');

            $answer = $response->status() === 200 ? $response->json() : null;
        } catch (\Throwable) {
            return $status;
        }

        // Only a plain true or false is an answer
        if (! is_array($answer) || ! is_bool($answer['open'] ?? null)) {
            return $status;
        }

        $closesOn = $answer['closesOn'] ?? null;

        return array_merge($status, [
            'failed' => false,
            'open' => $answer['open'],
            'closes_on' => is_string($closesOn) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $closesOn) ? $closesOn : null,
            'trial_days' => $this->days($answer['trialDays'] ?? null),
            'review_days' => $this->days($answer['reviewDays'] ?? null),
        ]);
    }

    private function days(mixed $value): ?int
    {
        return is_int($value) && $value > 0 && $value <= 3650 ? $value : null;
    }
}

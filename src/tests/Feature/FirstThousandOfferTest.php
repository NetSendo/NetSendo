<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\User;
use App\Services\FirstThousandProgramme;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The "First Thousand" programme of netsendo.com in the panel: while the website says the
 * programme is open, an installation without GOLD is shown GOLD for 0 USD (shared prop
 * `license.offer`, used by the licence page and the other places that name the GOLD price).
 * Closed, not announced, unreachable or unreadable all mean "no offer": the panel shows the
 * regular price, as it did before.
 */
class FirstThousandOfferTest extends TestCase
{
    use RefreshDatabase;

    private const STORE = 'https://store.test';
    private const STATUS_URL = self::STORE . '/api/programme/status';
    private const GOLD_KEY = 'Z29sZA==-1234567890-1234567890123-a1b2c3d4e5a1b2c3d4e5a1b2c3d4e5a1b2c3d4e5';
    private const SILVER_KEY = 'c2lsdmVy-1234567890-1234567890123-f1e2d3c4b5f1e2d3c4b5f1e2d3c4b5f1e2d3c4b5';

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        config(['netsendo.store_url' => self::STORE]);
        $this->user = User::factory()->create(['locale' => 'en']);
    }

    /** What the website answers while the programme takes new installations. */
    private function open(array $overrides = []): array
    {
        return array_merge([
            'open' => true,
            'count' => 24,
            'limit' => 1000,
            'closesOn' => null,
            'trialDays' => 30,
            'reviewDays' => 3,
        ], $overrides);
    }

    private function websiteAnswers(mixed $body, int $status = 200): void
    {
        Http::fake([self::STATUS_URL => Http::response($body, $status)]);
    }

    private function storeLicence(string $plan, string $key, ?string $expiresAt = null): void
    {
        Setting::create(['key' => 'license_plan', 'value' => $plan]);
        Setting::create(['key' => 'license_key', 'value' => $key]);
        if ($expiresAt) {
            Setting::create(['key' => 'license_expires_at', 'value' => $expiresAt]);
        }
    }

    private function offer(string $locale = 'en'): ?array
    {
        return app(FirstThousandProgramme::class)->offer($locale);
    }

    /** The offer as the licence page receives it. */
    private function offerOnLicencePage(): mixed
    {
        $offer = 'not set';
        $this->actingAs($this->user)->get(route('license.index'))
            ->assertOk()
            ->assertInertia(function ($page) use (&$offer) {
                $page->component('License/Activate');
                $offer = $page->toArray()['props']['license']['offer'];
            });

        return $offer;
    }

    public function test_the_licence_page_gets_the_offer_while_the_programme_is_open(): void
    {
        $this->storeLicence('SILVER', self::SILVER_KEY);
        $this->websiteAnswers($this->open());

        $this->assertSame([
            'price' => 0,
            'regular_price' => 97,
            'trial_days' => 30,
            'review_days' => 3,
            'closes_on' => null,
            'rules_url' => 'https://store.test/en/first-thousand',
        ], $this->offerOnLicencePage());
    }

    public function test_an_installation_without_any_licence_gets_the_offer_too(): void
    {
        $this->websiteAnswers($this->open());

        $this->assertSame(0, $this->offerOnLicencePage()['price']);
    }

    public function test_there_is_no_offer_while_the_programme_is_closed(): void
    {
        $this->storeLicence('SILVER', self::SILVER_KEY);
        $this->websiteAnswers($this->open(['open' => false]));

        $this->assertNull($this->offerOnLicencePage());
    }

    public function test_there_is_no_offer_when_the_website_cannot_be_reached(): void
    {
        Http::fake([self::STATUS_URL => fn () => throw new ConnectionException('timed out')]);

        $this->assertNull($this->offerOnLicencePage());
    }

    public static function unusableAnswers(): array
    {
        return [
            'server error' => [['open' => true], 500],
            'not announced (404)' => [['error' => 'not_found'], 404],
            'not JSON' => ['<html>Maintenance</html>', 200],
            'a JSON list' => [[true], 200],
            'no open field' => [['count' => 24, 'limit' => 1000], 200],
            'open as a word' => [['open' => 'true'], 200],
            'open as a number' => [['open' => 1], 200],
            'open is null' => [['open' => null], 200],
        ];
    }

    #[DataProvider('unusableAnswers')]
    public function test_there_is_no_offer_when_the_answer_is_not_usable(mixed $body, int $status): void
    {
        $this->websiteAnswers($body, $status);

        $this->assertNull($this->offer());
    }

    public function test_an_installation_with_gold_sees_no_offer_and_does_not_ask_the_website(): void
    {
        $this->storeLicence('GOLD', self::GOLD_KEY, now()->addDays(20)->toIso8601String());
        $this->websiteAnswers($this->open());

        $this->assertNull($this->offerOnLicencePage());
        Http::assertNothingSent();
    }

    public function test_gold_without_an_end_date_sees_no_offer(): void
    {
        $this->storeLicence('GOLD', self::GOLD_KEY);
        $this->websiteAnswers($this->open());

        $this->assertNull($this->offer());
    }

    public function test_an_expired_gold_works_as_silver_and_gets_the_offer(): void
    {
        $this->storeLicence('GOLD', self::GOLD_KEY, now()->subDay()->toIso8601String());
        $this->websiteAnswers($this->open());

        $this->assertSame(0, $this->offer()['price']);
    }

    public function test_there_is_no_offer_when_gold_cannot_be_ordered_from_this_installation(): void
    {
        config(['netsendo.store_url' => '']);
        Http::fake();

        $this->assertNull($this->offer());
        Http::assertNothingSent();
    }

    public function test_a_guest_page_does_not_ask_the_website(): void
    {
        $this->websiteAnswers($this->open());

        $this->get(route('login'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('license.offer', null));
        Http::assertNothingSent();
    }

    public function test_the_answer_is_kept_so_pages_do_not_ask_the_website_each_time(): void
    {
        $this->websiteAnswers($this->open());

        $this->assertNotNull($this->offer());
        $this->travel(FirstThousandProgramme::TTL_SECONDS - 60)->seconds();
        $this->assertNotNull($this->offer());

        Http::assertSentCount(1);
    }

    public function test_a_closed_programme_stops_being_offered_once_the_kept_answer_runs_out(): void
    {
        Http::fake([self::STATUS_URL => Http::sequence()
            ->push($this->open())
            ->push($this->open(['open' => false]))]);

        $this->assertNotNull($this->offer());

        $this->travel(FirstThousandProgramme::TTL_SECONDS + 1)->seconds();

        $this->assertNull($this->offer());
        Http::assertSentCount(2);
    }

    public function test_an_open_answer_is_not_used_longer_when_the_website_stops_answering(): void
    {
        $calls = 0;
        Http::fake([self::STATUS_URL => function () use (&$calls) {
            return ++$calls === 1 ? Http::response($this->open()) : throw new ConnectionException('timed out');
        }]);

        $this->assertNotNull($this->offer());

        $this->travel(FirstThousandProgramme::TTL_SECONDS + 1)->seconds();

        $this->assertNull($this->offer());
    }

    public function test_an_answer_kept_too_long_by_the_cache_store_is_not_used(): void
    {
        Http::fake([self::STATUS_URL => Http::sequence()
            ->push($this->open())
            ->push($this->open(['open' => false]))]);
        $this->assertNotNull($this->offer());

        // A cache store that keeps the entry past its lifetime: the entry is as old as it says
        $kept = Cache::get(FirstThousandProgramme::CACHE_KEY);
        $this->travel(FirstThousandProgramme::TTL_SECONDS + 1)->seconds();
        Cache::forever(FirstThousandProgramme::CACHE_KEY, $kept);

        $this->assertNull($this->offer());
        Http::assertSentCount(2);
    }

    public function test_a_failed_request_is_not_repeated_on_every_page(): void
    {
        $calls = 0;
        Http::fake([self::STATUS_URL => function () use (&$calls) {
            return ++$calls === 1 ? throw new ConnectionException('timed out') : Http::response($this->open());
        }]);

        $this->assertNull($this->offer());
        $this->assertNull($this->offer());
        $this->assertSame(1, $calls);

        // ...and is tried again after a while, so a short outage does not hide the offer for hours
        $this->travel(FirstThousandProgramme::FAILURE_TTL_SECONDS + 1)->seconds();

        $this->assertNotNull($this->offer());
        $this->assertSame(2, $calls);
    }

    public function test_the_offer_ends_with_the_announced_closing_day_even_inside_the_kept_answer(): void
    {
        $this->travelTo('2027-03-31 23:30:00');
        $this->websiteAnswers($this->open(['closesOn' => '2027-03-31']));

        $this->assertSame('2027-03-31', $this->offer()['closes_on']);

        // half an hour into the next day (UTC): the website would say "closed" now
        $this->travelTo('2027-04-01 00:30:00');

        $this->assertNull($this->offer());
        Http::assertSentCount(1);
    }

    public function test_an_unreadable_closing_day_is_left_out(): void
    {
        $this->websiteAnswers($this->open(['closesOn' => 'soon']));

        $offer = $this->offer();

        $this->assertNotNull($offer);
        $this->assertNull($offer['closes_on']);
    }

    public function test_the_numbers_of_the_rules_come_from_the_website(): void
    {
        $this->websiteAnswers($this->open(['trialDays' => 14, 'reviewDays' => 5]));

        $offer = $this->offer();

        $this->assertSame(14, $offer['trial_days']);
        $this->assertSame(5, $offer['review_days']);
    }

    public function test_without_numbers_from_the_website_the_configured_ones_are_used(): void
    {
        config(['netsendo.first_thousand.trial_days' => 30, 'netsendo.first_thousand.review_days' => 3]);
        $this->websiteAnswers(['open' => true, 'count' => 24, 'limit' => 1000, 'closesOn' => null, 'trialDays' => 'many', 'reviewDays' => -1]);

        $offer = $this->offer();

        $this->assertSame(30, $offer['trial_days']);
        $this->assertSame(3, $offer['review_days']);
    }

    public function test_the_regular_price_is_the_configured_gold_price(): void
    {
        config(['netsendo.plans.GOLD.price' => 120]);
        $this->websiteAnswers($this->open());

        $this->assertSame(120, $this->offer()['regular_price']);
    }

    public function test_the_rules_link_follows_the_panel_language(): void
    {
        $this->websiteAnswers($this->open());

        $this->assertSame('https://store.test/pl/first-thousand', $this->offer('pl')['rules_url']);
        $this->assertSame('https://store.test/de/first-thousand', $this->offer('de_DE')['rules_url']);
        $this->assertSame('https://store.test/es/first-thousand', $this->offer('es')['rules_url']);
        // a language the website does not have
        $this->assertSame('https://store.test/en/first-thousand', $this->offer('fr')['rules_url']);
    }

    public function test_the_website_is_asked_with_a_short_timeout(): void
    {
        $this->websiteAnswers($this->open());

        $this->offer();

        Http::assertSent(fn (Request $request) => $request->method() === 'GET' && $request->url() === self::STATUS_URL);
        $this->assertLessThanOrEqual(5, FirstThousandProgramme::TIMEOUT_SECONDS);
    }

    /** The offer texts of the panel, per language: license.first_thousand.* */
    private function offerTexts(): array
    {
        $texts = [];
        foreach (['en', 'pl', 'de', 'es'] as $locale) {
            $all = json_decode(File::get(resource_path("js/locales/{$locale}.json")), true, flags: JSON_THROW_ON_ERROR);
            $texts[$locale] = $all['license']['first_thousand'] ?? [];
        }

        return $texts;
    }

    public function test_every_offer_text_the_panel_uses_exists_in_all_four_languages(): void
    {
        // The purchase status texts are picked by name (purchaseText() on the licence page)
        $used = ['waiting', 'pending', 'later', 'cancelled'];
        foreach ([
            'js/Components/License/GoldOfferNote.vue',
            'js/Components/License/UpgradeModal.vue',
            'js/Pages/License/Activate.vue',
        ] as $path) {
            preg_match_all('/license\.first_thousand\.([a-z_]+)/', File::get(resource_path($path)), $matches);
            $used = array_merge($used, $matches[1]);
        }
        $used = array_values(array_unique($used));
        sort($used);

        $this->assertContains('on', $used);
        $this->assertContains('keep', $used);

        foreach ($this->offerTexts() as $locale => $texts) {
            $keys = array_keys($texts);
            sort($keys);

            $this->assertSame($used, $keys, "license.first_thousand in {$locale}.json");
        }
    }

    public function test_offer_texts_take_their_amounts_and_day_counts_from_parameters(): void
    {
        $texts = $this->offerTexts();

        foreach ($texts as $locale => $entries) {
            foreach ($entries as $key => $text) {
                // No price and no number of days written into a text
                $this->assertDoesNotMatchRegularExpression('/\d/', $text, "{$locale}: license.first_thousand.{$key}");

                preg_match_all('/\{([a-z_]+)\}/', $text, $found);
                preg_match_all('/\{([a-z_]+)\}/', $texts['en'][$key], $expected);
                $this->assertEqualsCanonicalizing(
                    array_unique($expected[1]),
                    array_unique($found[1]),
                    "{$locale}: placeholders of license.first_thousand.{$key}"
                );
            }
        }

        $this->assertStringContainsString('{price}', $texts['en']['price']);
        $this->assertStringContainsString('{regular}', $texts['en']['regular']);
    }

    public function test_the_order_link_is_the_same_with_the_offer_as_without_it(): void
    {
        $this->websiteAnswers($this->open());

        $url = $this->actingAs($this->user)->postJson(route('license.buy-gold'))->assertOk()->json('url');
        parse_str(parse_url($url, PHP_URL_QUERY), $query);

        $this->assertStringStartsWith('https://store.test/en/checkout?', $url);
        $this->assertSame(['plan', 'source', 'email', 'domain', 'claim', 'return'], array_keys($query));
        $this->assertSame('gold', $query['plan']);
        $this->assertSame('app', $query['source']);
    }
}

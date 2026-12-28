<?php

namespace Tests\Feature;

use App\Models\Affiliate;
use App\Models\AffiliateClick;
use App\Models\AffiliateLink;
use App\Models\AffiliateOffer;
use App\Models\AffiliateProgram;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The address a visitor came from was cut at 500 bytes. A cut in the middle of
 * a letter made MySQL refuse the click, and the visitor of an affiliate link
 * got a server error instead of the offer.
 */
class AffiliateClickTextTest extends TestCase
{
    use RefreshDatabase;

    private function affiliateLink(): AffiliateLink
    {
        $program = AffiliateProgram::create([
            'user_id' => User::factory()->create()->id,
            'name' => 'Partners',
            'status' => 'active',
        ]);
        $offer = AffiliateOffer::create([
            'program_id' => $program->id,
            'name' => 'Offer',
            'type' => 'external',
            'external_url' => 'https://shop.example.com/offer',
            'is_active' => true,
        ]);
        $affiliate = Affiliate::create([
            'program_id' => $program->id,
            'email' => 'partner@example.com',
            'name' => 'Partner',
            'password' => 'secret-password',
            'status' => 'approved',
        ]);

        return AffiliateLink::create(['affiliate_id' => $affiliate->id, 'offer_id' => $offer->id]);
    }

    public function test_a_long_referrer_with_polish_letters_is_cut_by_letters(): void
    {
        $referrer = 'https://blog.example.com/' . str_repeat('ą', 600);

        $this->get(route('affiliate.redirect', $this->affiliateLink()->code), ['Referer' => $referrer])
            ->assertRedirectContains('https://shop.example.com/offer');

        $this->assertSame(mb_substr($referrer, 0, 500), AffiliateClick::sole()->referrer);
    }

    public function test_a_referrer_that_is_not_utf8_does_not_stop_the_visitor(): void
    {
        $referrer = mb_convert_encoding('https://blog.example.com/błędy', 'ISO-8859-2', 'UTF-8');

        $this->get(route('affiliate.redirect', $this->affiliateLink()->code), ['Referer' => $referrer])
            ->assertRedirectContains('https://shop.example.com/offer');

        $this->assertSame('https://blog.example.com/b??dy', AffiliateClick::sole()->referrer);
    }

    public function test_a_long_landing_address_is_cut_to_the_column(): void
    {
        $this->get(route('affiliate.redirect', $this->affiliateLink()->code) . '?utm_term=' . str_repeat('t', 600))
            ->assertRedirectContains('https://shop.example.com/offer');

        $this->assertSame(500, mb_strlen(AffiliateClick::sole()->landing_url));
    }
}

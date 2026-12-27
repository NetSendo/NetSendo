<?php

namespace Tests\Feature;

use App\Models\Affiliate;
use App\Models\AffiliateCommission;
use App\Models\AffiliateConversion;
use App\Models\AffiliateOffer;
use App\Models\AffiliateProgram;
use App\Models\StripeProduct;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The affiliate panel approves commissions by id and links an offer to a product, funnel
 * or page by id. Both took any account's row. Both accounts hold the same rows; the
 * other account's are the older ones.
 */
class AffiliateAccountIsolationTest extends TestCase
{
    use RefreshDatabase;

    private User $other;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();

        $this->other = User::factory()->create();
        $this->owner = User::factory()->create();
    }

    private function program(User $user): AffiliateProgram
    {
        return AffiliateProgram::create([
            'user_id' => $user->id,
            'name' => 'Partners',
            'slug' => 'partners-' . $user->id,
            'status' => 'active',
        ]);
    }

    private function offer(AffiliateProgram $program): AffiliateOffer
    {
        return AffiliateOffer::create([
            'program_id' => $program->id,
            'name' => 'Course',
            'type' => 'external',
            'external_url' => 'https://shop.example/course',
            'commission_type' => 'percent',
            'commission_value' => 20,
        ]);
    }

    /** A pending commission of a partner of the given program. */
    private function pendingCommission(AffiliateProgram $program): AffiliateCommission
    {
        $offer = $this->offer($program);

        $affiliate = Affiliate::create([
            'program_id' => $program->id,
            'email' => 'partner@example.com',
            'name' => 'Partner',
            'password' => 'secret-password',
            'status' => 'approved',
            'referral_code' => 'REF' . $program->id,
        ]);

        $conversion = AffiliateConversion::create([
            'affiliate_id' => $affiliate->id,
            'offer_id' => $offer->id,
            'type' => 'purchase',
            'amount' => 500,
        ]);

        return AffiliateCommission::create([
            'conversion_id' => $conversion->id,
            'affiliate_id' => $affiliate->id,
            'offer_id' => $offer->id,
            'commission_amount' => 100,
            'status' => 'pending',
        ]);
    }

    private function stripeProduct(User $user): StripeProduct
    {
        return StripeProduct::create([
            'user_id' => $user->id,
            'stripe_product_id' => 'prod_' . $user->id,
            'stripe_price_id' => 'price_' . $user->id,
            'name' => 'Course',
            'price' => 10000,
            'currency' => 'PLN',
            'type' => 'one_time',
            'is_active' => true,
        ]);
    }

    private function offerData(array $overrides): array
    {
        return $overrides + [
            'name' => 'Course',
            'type' => 'stripe_product',
            'commission_type' => 'percent',
            'commission_value' => 20,
        ];
    }

    public function test_bulk_approval_leaves_another_accounts_commissions_pending(): void
    {
        $theirs = $this->pendingCommission($this->program($this->other));
        $mine = $this->pendingCommission($this->program($this->owner));

        $this->actingAs($this->owner)
            ->post(route('affiliate.commissions.bulk-approve'), ['ids' => [$theirs->id, $mine->id]])
            ->assertSessionHasNoErrors();

        $this->assertSame('pending', $theirs->fresh()->status);
        $this->assertNull($theirs->fresh()->approved_at);
        $this->assertSame('approved', $mine->fresh()->status);
    }

    public function test_an_offer_cannot_be_linked_to_another_accounts_product(): void
    {
        $theirs = $this->stripeProduct($this->other);
        $this->stripeProduct($this->owner);
        $this->program($this->other);
        $program = $this->program($this->owner);

        $this->actingAs($this->owner)
            ->post(route('affiliate.offers.store'), $this->offerData(['entity_id' => $theirs->id]))
            ->assertSessionHasErrors('entity_id');

        $this->assertSame(0, AffiliateOffer::count());

        $offer = $this->offer($program);

        $this->actingAs($this->owner)
            ->put(route('affiliate.offers.update', $offer), $this->offerData(['entity_id' => $theirs->id]))
            ->assertSessionHasErrors('entity_id');

        $this->assertNull($offer->fresh()->entity_id);
    }

    public function test_an_offer_is_linked_to_the_users_own_product(): void
    {
        $this->stripeProduct($this->other);
        $mine = $this->stripeProduct($this->owner);
        $this->program($this->other);
        $program = $this->program($this->owner);

        $this->actingAs($this->owner)
            ->post(route('affiliate.offers.store'), $this->offerData(['entity_id' => $mine->id]))
            ->assertSessionHasNoErrors();

        $offer = AffiliateOffer::sole();
        $this->assertSame($program->id, $offer->program_id);
        $this->assertSame($mine->id, $offer->entity_id);

        // An offer with a link of its own names no row
        $this->actingAs($this->owner)
            ->put(route('affiliate.offers.update', $offer), $this->offerData([
                'type' => 'external',
                'external_url' => 'https://shop.example/course',
                'entity_id' => null,
            ]))
            ->assertSessionHasNoErrors();

        $this->assertNull($offer->fresh()->entity_id);
    }
}

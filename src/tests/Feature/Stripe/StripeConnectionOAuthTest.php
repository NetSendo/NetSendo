<?php

namespace Tests\Feature\Stripe;

use App\Jobs\ImportStripeHistory;
use App\Models\Setting;
use App\Models\StripeConnection;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Stripe\Concerns\TalksToStripe;
use Tests\TestCase;

/**
 * "Sign in with Stripe": the owner leaves for Stripe and comes back with a code
 * that is exchanged for access to the account.
 */
class StripeConnectionOAuthTest extends TestCase
{
    use RefreshDatabase;
    use TalksToStripe;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.stripe' => []]);
        Bus::fake([ImportStripeHistory::class]);
        $this->owner = User::factory()->create();
        Setting::create(['key' => 'stripe_client_id', 'value' => 'ca_1']);
        Setting::create(['key' => 'stripe_platform_secret_key', 'value' => Crypt::encryptString('sk_test_platform')]);
    }

    public function test_owner_is_sent_to_stripe_with_a_state(): void
    {
        $address = $this->signIn()->assertRedirectContains('https://connect.stripe.com/oauth/authorize?')->headers->get('Location');

        parse_str(parse_url($address, PHP_URL_QUERY), $query);
        $this->assertSame(40, strlen($query['state']));
        unset($query['state']);
        $this->assertEquals([
            'response_type' => 'code',
            'client_id' => 'ca_1',
            'scope' => 'read_write',
            'redirect_uri' => route('settings.stripe.oauth.callback'),
        ], $query);
    }

    public function test_callback_with_a_wrong_state_stores_nothing(): void
    {
        $this->signIn();

        $this->comeBack(['code' => 'ac_1', 'state' => 'forged'])
            ->assertRedirect(route('settings.stripe.index'))
            ->assertSessionHas('error', __('stripe.oauth_state_invalid'));
        // Nor without a sign-in that was started here
        $this->comeBack(['code' => 'ac_1'])->assertSessionHas('error', __('stripe.oauth_state_invalid'));

        $this->assertSame(0, StripeConnection::count());
    }

    public function test_callback_creates_a_connection(): void
    {
        $this->stripeSignsIn();
        $state = $this->stateOf($this->signIn('Shop'));

        $this->comeBack(['code' => 'ac_1', 'state' => $state])
            ->assertRedirect(route('settings.stripe.index'))
            ->assertSessionHas('success', __('stripe.oauth_connected'));

        $connection = StripeConnection::sole();
        $this->assertSame($this->owner->id, $connection->user_id);
        $this->assertSame('Shop', $connection->name);
        $this->assertSame('oauth', $connection->mode);
        $this->assertSame('acct_1', $connection->stripe_account_id);
        $this->assertSame('sk_test_access', $connection->secret_key);
        $this->assertSame('rt_1', $connection->refresh_token);
        $this->assertSame('pk_test_1', $connection->publishable_key);
        $this->assertFalse($connection->livemode);

        $request = $this->stripeRequests[0];
        $this->assertSame('https://connect.stripe.com/oauth/token', $request['url']);
        $this->assertSame('ac_1', $request['params']['code']);
        $this->assertSame('sk_test_platform', $request['params']['client_secret']);

        // The state is good for one return
        $this->comeBack(['code' => 'ac_1', 'state' => $state])->assertSessionHas('error', __('stripe.oauth_state_invalid'));
    }

    public function test_connecting_the_same_account_again_refreshes_it(): void
    {
        $connection = $this->stripeConnection([
            'user_id' => $this->owner->id,
            'mode' => 'oauth',
            'stripe_account_id' => 'acct_1',
            'secret_key' => 'sk_test_old',
        ]);
        $this->stripeSignsIn();

        $this->comeBack(['code' => 'ac_1', 'state' => $this->stateOf($this->signIn())])->assertSessionHas('success');

        $refreshed = StripeConnection::sole();
        $this->assertSame($connection->id, $refreshed->id);
        $this->assertSame('sk_test_access', $refreshed->secret_key);
        $this->assertSame('whsec_test', $refreshed->webhook_secret);

        $refreshed->update(['disconnected_at' => now(), 'secret_key' => null]);
        $this->comeBack(['code' => 'ac_2', 'state' => $this->stateOf($this->signIn())])->assertSessionHas('success');

        $this->assertTrue(StripeConnection::sole()->isActive());
    }

    public function test_account_connected_by_another_netsendo_account_is_refused(): void
    {
        $theirs = $this->stripeConnection(['stripe_account_id' => 'acct_1']);
        $this->stripeSignsIn();

        $this->comeBack(['code' => 'ac_1', 'state' => $this->stateOf($this->signIn())])
            ->assertSessionHas('error', __('stripe.connection_duplicate'));

        $this->assertSame($theirs->id, StripeConnection::sole()->id);
    }

    public function test_refusal_at_stripe_stores_nothing(): void
    {
        $this->comeBack(['error' => 'access_denied', 'error_description' => 'Told by the address', 'state' => $this->stateOf($this->signIn())])
            ->assertSessionHas('error', __('stripe.oauth_error'));

        $this->stripeAnswers(fn () => [json_encode(['error' => 'invalid_grant', 'error_description' => 'Expired']), 400, []]);
        $this->comeBack(['code' => 'ac_1', 'state' => $this->stateOf($this->signIn())])
            ->assertSessionHas('error', __('stripe.oauth_error'));

        $this->assertSame(0, StripeConnection::count());
    }

    public function test_without_a_platform_key_the_owner_is_told_what_is_missing(): void
    {
        Setting::where('key', 'stripe_platform_secret_key')->delete();
        $this->signIn()->assertRedirect(route('settings.stripe.index'))
            ->assertSessionHas('error', __('stripe.oauth_platform_key_missing'));

        Setting::where('key', 'stripe_client_id')->delete();
        $this->signIn()->assertRedirect(route('settings.stripe.index'))
            ->assertSessionHas('error', __('stripe.oauth_client_id_missing'));
    }

    public function test_platform_key_removed_on_the_way_is_told_too(): void
    {
        $state = $this->stateOf($this->signIn());
        Setting::where('key', 'stripe_platform_secret_key')->delete();

        $this->comeBack(['code' => 'ac_1', 'state' => $state])
            ->assertSessionHas('error', __('stripe.oauth_platform_key_missing'));
    }

    public function test_team_member_cannot_sign_in(): void
    {
        $member = User::factory()->create(['admin_user_id' => $this->owner->id]);

        $this->actingAs($member)->get(route('settings.stripe.oauth.authorize', ['name' => 'Shop']))->assertForbidden();
        $this->actingAs($member)->get(route('settings.stripe.oauth.callback', ['code' => 'ac_1']))->assertForbidden();
    }

    private function signIn(string $name = 'Stripe'): TestResponse
    {
        return $this->actingAs($this->owner)->get(route('settings.stripe.oauth.authorize', ['name' => $name]));
    }

    private function comeBack(array $query): TestResponse
    {
        return $this->actingAs($this->owner)->get(route('settings.stripe.oauth.callback', $query));
    }

    private function stateOf(TestResponse $signIn): string
    {
        parse_str(parse_url($signIn->headers->get('Location'), PHP_URL_QUERY), $query);

        return $query['state'];
    }

    private function stripeSignsIn(): void
    {
        $this->stripeAnswers(fn () => [json_encode([
            'access_token' => 'sk_test_access',
            'refresh_token' => 'rt_1',
            'stripe_user_id' => 'acct_1',
            'stripe_publishable_key' => 'pk_test_1',
            'livemode' => false,
            'scope' => 'read_write',
            'token_type' => 'bearer',
        ]), 200, []]);
    }
}

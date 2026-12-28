<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Services\PolarService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Tests\TestCase;

/**
 * Polar signs every delivery the Standard Webhooks way
 * (https://polar.sh/docs/integrate/webhooks/delivery, "Custom validation"): the headers
 * webhook-id, webhook-timestamp and webhook-signature, the last one "v1," followed by the
 * base64 HMAC-SHA256 of "{webhook-id}.{webhook-timestamp}.{body}". The key depends on when the
 * endpoint's secret was generated: from 8 September 2026 the base64-decoded part after
 * "whsec_", before that the bytes of the whole secret string. A timestamp more than five
 * minutes from the server's clock is refused.
 *
 * The signatures below were computed with openssl, not with the code under test. The first one
 * is the example published with the Standard Webhooks specification.
 */
class PolarWebhookSignatureTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw';

    private const ID = 'msg_p5jXN8AQM9LWM0D4loKWxJek';

    private const SENT_AT = 1614265330;

    private const BODY = '{"test": 2432232314}';

    /** Key: the base64-decoded part after "whsec_" (secrets generated from 8 September 2026) */
    private const STANDARD_SIGNATURE = 'g0hM9SsE+OTPJTGt/tmIKtSyZlE3uFJELVlNIOLJ1OE=';

    /** Key: the bytes of the whole "whsec_…" string (older secrets) */
    private const ORIGINAL_SIGNATURE = 'TcxlhK9b6UD6iVI1ZU2tTqp8PEVfYRseNNfa6b+LcUg=';

    protected function setUp(): void
    {
        parent::setUp();

        $this->saveSecret(self::SECRET);
        $this->travelTo(Carbon::createFromTimestamp(self::SENT_AT));
    }

    private function saveSecret(string $secret): void
    {
        Setting::updateOrCreate(
            ['key' => 'polar_webhook_secret'],
            ['value' => Crypt::encryptString($secret)],
        );
    }

    private function accepted(
        string $signatures,
        string $body = self::BODY,
        string $id = self::ID,
        string $timestamp = '1614265330',
    ): bool {
        return app(PolarService::class)->verifyWebhookSignature($body, $id, $timestamp, $signatures);
    }

    public function test_a_signature_made_with_a_standard_webhooks_secret_is_accepted(): void
    {
        $this->assertTrue($this->accepted('v1,' . self::STANDARD_SIGNATURE));
    }

    public function test_a_signature_made_with_an_original_polar_secret_is_accepted(): void
    {
        $this->assertTrue($this->accepted('v1,' . self::ORIGINAL_SIGNATURE));
    }

    public function test_a_secret_without_the_whsec_prefix_signs_with_its_own_bytes(): void
    {
        // printf '%s' 'msg_p5jXN8AQM9LWM0D4loKWxJek.1614265330.{"test": 2432232314}' \
        //   | openssl dgst -sha256 -hmac 'polar_whs_old_secret' -binary | base64
        $this->saveSecret('polar_whs_old_secret');

        $this->assertTrue($this->accepted('v1,rTM6OB7AkJyk7gaMss+B7OmY+58gA56sGxHG5bP3th8='));
    }

    public function test_one_matching_signature_among_several_is_enough(): void
    {
        $this->assertTrue($this->accepted(
            'v1,AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA= v1,' . self::STANDARD_SIGNATURE
        ));
    }

    public function test_a_signature_that_is_right_only_at_its_start_is_refused(): void
    {
        $this->assertFalse($this->accepted('v1,g0hM9SsE+OTPJTGt/tmIKtSyZlE3uFJELVlNIOLJ1OA='));
        $this->assertFalse($this->accepted('v1,g0hM9SsE'));
    }

    public function test_a_changed_body_is_refused(): void
    {
        $this->assertFalse($this->accepted('v1,' . self::STANDARD_SIGNATURE, body: '{"test": 2432232315}'));
    }

    public function test_the_signature_of_another_delivery_is_refused(): void
    {
        $this->assertFalse($this->accepted('v1,' . self::STANDARD_SIGNATURE, id: 'msg_another'));
    }

    public function test_the_signature_of_another_moment_is_refused(): void
    {
        $this->assertFalse($this->accepted('v1,' . self::STANDARD_SIGNATURE, timestamp: '1614265331'));
    }

    public function test_a_delivery_five_minutes_old_is_still_accepted(): void
    {
        $this->travelTo(Carbon::createFromTimestamp(self::SENT_AT + 300));

        $this->assertTrue($this->accepted('v1,' . self::STANDARD_SIGNATURE));
    }

    public function test_a_delivery_older_than_five_minutes_is_refused(): void
    {
        $this->travelTo(Carbon::createFromTimestamp(self::SENT_AT + 301));

        $this->assertFalse($this->accepted('v1,' . self::STANDARD_SIGNATURE));
    }

    public function test_a_delivery_dated_more_than_five_minutes_ahead_is_refused(): void
    {
        $this->travelTo(Carbon::createFromTimestamp(self::SENT_AT - 301));

        $this->assertFalse($this->accepted('v1,' . self::STANDARD_SIGNATURE));
    }

    public function test_a_timestamp_that_is_not_a_number_is_refused(): void
    {
        $this->assertFalse($this->accepted('v1,' . self::STANDARD_SIGNATURE, timestamp: 'yesterday'));
    }

    public function test_a_signature_without_the_v1_marker_is_refused(): void
    {
        $this->assertFalse($this->accepted(self::STANDARD_SIGNATURE));
        $this->assertFalse($this->accepted('v2,' . self::STANDARD_SIGNATURE));
    }

    public function test_the_hex_signature_of_the_body_alone_is_refused(): void
    {
        // What NetSendo accepted before: hash_hmac('sha256', body, secret) in hex
        $this->assertFalse($this->accepted(hash_hmac('sha256', self::BODY, self::SECRET)));
    }

    public function test_nothing_is_accepted_while_no_secret_is_saved(): void
    {
        Setting::where('key', 'polar_webhook_secret')->delete();

        $this->assertFalse($this->accepted('v1,' . self::STANDARD_SIGNATURE));
        // The signature an empty key would produce must not open the door either
        $this->assertFalse($this->accepted('v1,' . base64_encode(
            hash_hmac('sha256', self::ID . '.' . self::SENT_AT . '.' . self::BODY, '', true)
        )));
    }
}

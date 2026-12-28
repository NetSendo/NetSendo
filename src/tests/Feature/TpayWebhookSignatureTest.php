<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\TpayProduct;
use App\Models\TpayTransaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A Tpay payment notification counts only when it carries Tpay's JWS signature
 * over its body and the md5 sum made with the account's security code. The
 * signature used to be checked only when it was sent.
 */
class TpayWebhookSignatureTest extends TestCase
{
    use RefreshDatabase;

    private const SECURITY_CODE = 'security-code-1';

    private const CERT_URL = 'https://secure.tpay.com/x509/notifications-jws.pem';

    private const CA_URL = 'https://secure.tpay.com/x509/tpay-jws-root.pem';

    private const SANDBOX_CERT_URL = 'https://secure.sandbox.tpay.com/x509/notifications-jws.pem';

    private const SANDBOX_CA_URL = 'https://secure.sandbox.tpay.com/x509/tpay-jws-root.pem';

    /** Stand-ins for Tpay's root CA and signing certificate, made once per run. */
    private static array $pki = [];

    private TpayTransaction $transaction;

    /** What the fake certificate hosts serve, by URL; anything else answers 404. */
    private array $served = [];

    /** @var list<string> Every URL the application fetched. */
    private array $fetched = [];

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            $this->fetched[] = $request->url();

            return array_key_exists($request->url(), $this->served)
                ? Http::response($this->served[$request->url()])
                : Http::response('Not found', 404);
        });
        $this->served = [
            self::CERT_URL => self::pki()['signer']['pem'],
            self::CA_URL => self::pki()['root']['pem'],
        ];

        Setting::create(['key' => 'tpay_security_code', 'value' => Crypt::encryptString(self::SECURITY_CODE)]);

        $owner = User::factory()->create();
        $product = TpayProduct::create([
            'user_id' => $owner->id,
            'name' => 'Course',
            'price' => 9900,
            'currency' => 'PLN',
            'type' => 'one_time',
            'is_active' => true,
        ]);
        $this->transaction = TpayTransaction::create([
            'user_id' => $owner->id,
            'tpay_product_id' => $product->id,
            'tpay_transaction_id' => '01JG7TPAYTRANSACTION000001',
            'tpay_title' => 'TR-ABC-1234567',
            'customer_email' => 'buyer@example.com',
            'customer_name' => 'Anna Nowak',
            'amount' => 9900,
            'currency' => 'PLN',
            'status' => 'pending',
            'tr_crc' => 'ns_crc_1',
        ]);
    }

    /**
     * A root CA with a signing certificate issued by it, the same pair for the
     * sandbox, and a self-signed certificate of somebody else: each with its
     * private key.
     */
    private static function pki(): array
    {
        if (self::$pki === []) {
            $issue = function (string $name, ?array $issuer = null): array {
                $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
                $request = openssl_csr_new(['commonName' => $name], $key, ['digest_alg' => 'sha256']);
                $certificate = openssl_csr_sign($request, $issuer['pem'] ?? null, $issuer['key'] ?? $key, 30, ['digest_alg' => 'sha256']);
                openssl_x509_export($certificate, $pem);

                return ['key' => $key, 'pem' => $pem];
            };

            $root = $issue('Test root CA');
            $sandboxRoot = $issue('Test sandbox root CA');
            self::$pki = [
                'root' => $root,
                'signer' => $issue('Test notifications', $root),
                'sandboxRoot' => $sandboxRoot,
                'sandboxSigner' => $issue('Test sandbox notifications', $sandboxRoot),
                'stranger' => $issue('Somebody else'),
            ];
        }

        return self::$pki;
    }

    /**
     * A detached JWS over the body, as Tpay sends it: base64url(header) . '..' . base64url(signature).
     */
    private function jws(string $body, string $signedBy = 'signer', string $x5u = self::CERT_URL): string
    {
        $base64Url = fn (string $value): string => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');

        $header = $base64Url(json_encode(['alg' => 'RS256', 'x5u' => $x5u]));
        openssl_sign($header . '.' . $base64Url($body), $signature, self::pki()[$signedBy]['key'], OPENSSL_ALGO_SHA256);

        return $header . '..' . $base64Url($signature);
    }

    /**
     * The fields of a payment notification for the pending transaction, as
     * Tpay posts them. A null value leaves the field out.
     */
    private function notification(array $overrides = []): array
    {
        $fields = array_merge([
            'id' => '12345',
            'tr_id' => 'TR-ABC-1234567',
            'tr_date' => '2026-12-27 10:00:00',
            'tr_crc' => 'ns_crc_1',
            'tr_amount' => '99.00',
            'tr_paid' => '99.00',
            'tr_desc' => 'Course',
            'tr_status' => 'TRUE',
            'tr_error' => 'none',
            'tr_email' => 'buyer@example.com',
            'test_mode' => '0',
        ], $overrides);

        if (! array_key_exists('md5sum', $fields)) {
            // Tpay's formula: md5(id . tr_id . tr_amount . tr_crc . security code)
            $fields['md5sum'] = md5($fields['id'] . $fields['tr_id'] . $fields['tr_amount'] . $fields['tr_crc'] . self::SECURITY_CODE);
        }

        return array_filter($fields, fn ($value) => $value !== null);
    }

    /**
     * Post a notification the way Tpay does: a form-encoded body, the
     * signature (when there is one) in the X-JWS-Signature header.
     */
    private function send(array $fields, ?string $jws = null, array $query = []): TestResponse
    {
        $server = ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'];
        if ($jws !== null) {
            $server['HTTP_X_JWS_SIGNATURE'] = $jws;
        }

        $url = route('webhooks.tpay') . ($query === [] ? '' : '?' . http_build_query($query));

        return $this->call('POST', $url, $fields, [], [], $server, http_build_query($fields));
    }

    /** Post a notification signed over exactly the body that is sent. */
    private function sendSigned(array $fields, string $signedBy = 'signer', string $x5u = self::CERT_URL): TestResponse
    {
        return $this->send($fields, $this->jws(http_build_query($fields), $signedBy, $x5u));
    }

    private function assertCompleted(TestResponse $response): void
    {
        $response->assertOk();
        $this->assertSame('TRUE', $response->getContent());
        $this->assertSame('completed', $this->transaction->refresh()->status);
    }

    private function assertRefused(TestResponse $response): void
    {
        $response->assertStatus(400);
        $this->assertSame('FALSE', $response->getContent());

        $this->transaction->refresh();
        $this->assertSame('pending', $this->transaction->status);
        $this->assertNull($this->transaction->metadata, 'a refused notification must leave no trace on the transaction');
    }

    public function test_a_notification_without_any_signature_is_refused(): void
    {
        Log::spy();

        $response = $this->send($this->notification(['md5sum' => null]));

        $this->assertRefused($response);
        Log::shouldHaveReceived('warning')->once();
    }

    public function test_a_correct_md5_sum_does_not_replace_the_signature(): void
    {
        $response = $this->send($this->notification());

        $this->assertRefused($response);
    }

    public function test_a_notification_signed_by_tpay_completes_the_transaction(): void
    {
        $response = $this->sendSigned($this->notification());

        $this->assertCompleted($response);
    }

    public function test_a_signed_notification_with_a_wrong_md5_sum_is_refused(): void
    {
        $response = $this->sendSigned($this->notification(['md5sum' => md5('12345TR-ABC-123456799.00ns_crc_1another-code')]));

        $this->assertRefused($response);
    }

    public function test_a_signed_notification_without_an_md5_sum_is_refused(): void
    {
        $response = $this->sendSigned($this->notification(['md5sum' => null]));

        $this->assertRefused($response);
    }

    public function test_a_signed_notification_is_refused_when_no_security_code_is_set(): void
    {
        Setting::where('key', 'tpay_security_code')->delete();

        $response = $this->sendSigned($this->notification());

        $this->assertRefused($response);
    }

    public function test_fields_outside_the_signed_body_are_ignored(): void
    {
        // Signed by Tpay, but not a payment notification; the payment fields
        // ride in the query string, which the signature does not cover.
        $signed = ['type' => 'something-else'];

        $response = $this->send($signed, $this->jws(http_build_query($signed)), $this->notification());

        $this->assertRefused($response);
    }

    public function test_a_signature_made_over_another_body_is_refused(): void
    {
        $signature = $this->jws(http_build_query($this->notification(['tr_status' => 'FALSE'])));

        $response = $this->send($this->notification(), $signature);

        $this->assertRefused($response);
    }

    public function test_a_certificate_not_issued_by_the_tpay_root_is_refused(): void
    {
        $this->served[self::CERT_URL] = self::pki()['stranger']['pem'];

        $response = $this->sendSigned($this->notification(), 'stranger');

        $this->assertRefused($response);
    }

    public static function certificateAddressesOutsideTpay(): array
    {
        return [
            "a host that only starts like Tpay's" => ['https://secure.tpay.com.example.org/x509/notifications-jws.pem'],
            "Tpay's host as the user part" => ['https://secure.tpay.com@example.org/x509/notifications-jws.pem'],
            'another host' => ['https://example.org/x509/notifications-jws.pem'],
            'plain http' => ['http://secure.tpay.com/x509/notifications-jws.pem'],
            "another folder on Tpay's host" => ['https://secure.tpay.com/files/notifications-jws.pem'],
            'the sandbox, while the account is live' => [self::SANDBOX_CERT_URL],
        ];
    }

    #[DataProvider('certificateAddressesOutsideTpay')]
    public function test_a_signing_certificate_is_never_taken_from_outside_tpay(string $x5u): void
    {
        // Even a certificate that would verify is not fetched from there
        $this->served[$x5u] = self::pki()['signer']['pem'];

        $response = $this->sendSigned($this->notification(), 'signer', $x5u);

        $this->assertRefused($response);
        $this->assertSame([], $this->fetched, 'nothing may be downloaded for such a signature');
    }

    public static function malformedSignatures(): array
    {
        return [
            'not a JWS' => ['signed-by-tpay'],
            'no signature part' => [rtrim(strtr(base64_encode('{"alg":"RS256","x5u":"' . self::CERT_URL . '"}'), '+/', '-_'), '=') . '.'],
            'no certificate address' => [rtrim(strtr(base64_encode('{"alg":"RS256"}'), '+/', '-_'), '=') . '..c2lnbmF0dXJl'],
        ];
    }

    #[DataProvider('malformedSignatures')]
    public function test_a_malformed_signature_is_refused(string $signature): void
    {
        $response = $this->send($this->notification(), $signature);

        $this->assertRefused($response);
    }

    public function test_a_notification_is_refused_when_the_signing_certificate_cannot_be_downloaded(): void
    {
        unset($this->served[self::CERT_URL]);

        $response = $this->sendSigned($this->notification());

        $this->assertRefused($response);
    }

    public static function failedRootDownloads(): array
    {
        return [
            'the address answers 404' => [null],
            'the address answers with a page, not a certificate' => ['<html><body>Maintenance</body></html>'],
        ];
    }

    #[DataProvider('failedRootDownloads')]
    public function test_a_failed_download_of_the_root_certificate_is_not_remembered(?string $answer): void
    {
        if ($answer === null) {
            unset($this->served[self::CA_URL]);
        } else {
            $this->served[self::CA_URL] = $answer;
        }
        $this->assertRefused($this->sendSigned($this->notification()));

        $this->served[self::CA_URL] = self::pki()['root']['pem'];
        $this->assertCompleted($this->sendSigned($this->notification()));
    }

    public function test_in_sandbox_mode_a_notification_signed_by_the_tpay_sandbox_completes_the_transaction(): void
    {
        Setting::create(['key' => 'tpay_sandbox_mode', 'value' => '1']);
        $this->served = [
            self::SANDBOX_CERT_URL => self::pki()['sandboxSigner']['pem'],
            self::SANDBOX_CA_URL => self::pki()['sandboxRoot']['pem'],
        ];

        $response = $this->sendSigned($this->notification(), 'sandboxSigner', self::SANDBOX_CERT_URL);

        $this->assertCompleted($response);
    }
}

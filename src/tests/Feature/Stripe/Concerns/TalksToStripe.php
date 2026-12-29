<?php

namespace Tests\Feature\Stripe\Concerns;

use App\Models\StripeConnection;
use App\Models\User;
use Closure;
use Illuminate\Testing\TestResponse;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;

/**
 * Stands in for Stripe: answers the requests of the Stripe library and delivers
 * signed events. A test never reaches the network, and a request it did not
 * expect makes it fail.
 */
trait TalksToStripe
{
    /** @var list<array{method: string, url: string, params: array, headers: list<string>}> */
    protected array $stripeRequests = [];

    /** @var list<string> Requests made while none was expected. */
    private array $unexpectedStripeRequests = [];

    protected function setUpTalksToStripe(): void
    {
        $this->noStripeCalls();
    }

    protected function tearDownTalksToStripe(): void
    {
        // Static in the Stripe library, so it would reach other tests
        ApiRequestor::setHttpClient(null);
    }

    // Checked here too: the code under test may catch what the request threw
    protected function assertPostConditions(): void
    {
        parent::assertPostConditions();

        $this->assertSame([], $this->unexpectedStripeRequests, 'Stripe was asked for something');
    }

    protected function stripeConnection(array $attributes = []): StripeConnection
    {
        $attributes['user_id'] ??= User::factory()->create()->id;

        return StripeConnection::create($attributes + [
            'name' => 'Stripe',
            'secret_key' => 'sk_test_1',
            'webhook_secret' => 'whsec_test',
            'livemode' => false,
        ]);
    }

    /**
     * Sends an event signed as Stripe signs it: to the address of the
     * connection, or without one to the old address.
     */
    protected function deliver(array $event, ?StripeConnection $to = null, ?string $secret = null): TestResponse
    {
        $payload = json_encode($event);
        $time = time();
        $signature = hash_hmac('sha256', "{$time}.{$payload}", $secret ?? $to?->webhook_secret ?? 'whsec_test');
        $url = $to ? route('webhooks.stripe.connection', $to->webhook_key) : '/webhooks/stripe';

        return $this->call('POST', $url, server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => "t={$time},v1={$signature}",
        ], content: $payload);
    }

    protected function event(string $id, string $type, array $object, ?int $created = null): array
    {
        return [
            'id' => $id,
            'object' => 'event',
            'type' => $type,
            'created' => $created ?? time(),
            'livemode' => false,
            'data' => ['object' => $object],
        ];
    }

    /**
     * @param Closure $answer gets the method, the URL, the parameters and the headers
     *                        of a request and returns [body, status, headers]
     */
    protected function stripeAnswers(Closure $answer): void
    {
        $record = function (string $method, string $url, array $params, array $headers) use ($answer) {
            $this->stripeRequests[] = compact('method', 'url', 'params', 'headers');

            return $answer($method, $url, $params, $headers);
        };

        ApiRequestor::setHttpClient(new class($record) implements ClientInterface {
            public function __construct(private Closure $record)
            {
            }

            public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
            {
                return ($this->record)($method, $absUrl, $params ?? [], $headers);
            }
        });
    }

    protected function noStripeCalls(): void
    {
        $this->stripeAnswers(function (string $method, string $url) {
            $this->unexpectedStripeRequests[] = strtoupper($method) . ' ' . $url;
            $this->fail('Stripe was asked for something: ' . strtoupper($method) . ' ' . $url);
        });
    }

    protected function stripeList(array $items, bool $hasMore = false): array
    {
        return [json_encode(['object' => 'list', 'data' => $items, 'has_more' => $hasMore]), 200, []];
    }

    protected function stripeError(int $status): array
    {
        return [json_encode(['error' => ['message' => 'Refused']]), $status, []];
    }
}

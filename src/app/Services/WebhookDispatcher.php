<?php

namespace App\Services;

use App\Helpers\DatabaseText;
use App\Jobs\DispatchListWebhookJob;
use App\Jobs\DispatchWebhookJob;
use App\Models\ContactList;
use App\Models\Webhook;
use App\Models\WebhookLog;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class WebhookDispatcher
{
    /**
     * Dispatch an event to all registered webhooks
     *
     * @param int $userId User ID
     * @param string $event Event name
     * @param array $data Event data
     * @param bool $async If true, dispatch via queue (default). If false, send synchronously.
     */
    public function dispatch(int $userId, string $event, array $data, bool $async = true): void
    {
        $webhooks = Webhook::where('user_id', $userId)
            ->active()
            ->forEvent($event)
            ->get();

        foreach ($webhooks as $webhook) {
            if ($async) {
                // Dispatch to queue for async processing
                DispatchWebhookJob::dispatch($webhook->id, $event, $data);
            } else {
                // Send synchronously (for testing or specific cases)
                $this->send($webhook, $event, $data);
            }
        }
    }


    /**
     * Send webhook payload
     */
    public function send(Webhook $webhook, string $event, array $data): bool
    {
        $payload = [
            'event' => $event,
            'timestamp' => now()->toISOString(),
            'data' => $data,
        ];

        $jsonPayload = json_encode($payload);
        $signature = $webhook->sign($jsonPayload);

        $startTime = microtime(true);
        $logEntry = [
            'user_id' => $webhook->user_id,
            'webhook_id' => $webhook->id,
            'event' => $event,
            'url' => $webhook->url,
            'payload' => $payload,
        ];

        try {
            $response = Http::timeout(10)
                ->withHeaders([
                    'Content-Type' => 'application/json',
                    'X-NetSendo-Signature' => $signature,
                    'X-NetSendo-Event' => $event,
                    'User-Agent' => 'NetSendo-Webhook/1.0',
                ])
                ->withBody($jsonPayload, 'application/json')
                ->post($webhook->url);
        } catch (\Exception $e) {
            $durationMs = $this->elapsedMs($startTime);

            $this->record(
                fn () => $webhook->incrementFailure(),
                fn () => $this->writeLog($logEntry, $durationMs, error: $e->getMessage()),
                fn () => Log::error('Webhook dispatch error', [
                    'webhook_id' => $webhook->id,
                    'event' => $event,
                    'url' => $webhook->url,
                    'error' => $e->getMessage(),
                ]),
            );

            return false;
        }

        $durationMs = $this->elapsedMs($startTime);

        if ($response->successful()) {
            $this->record(
                fn () => $webhook->markTriggered(),
                fn () => $this->writeLog($logEntry, $durationMs, $response),
                fn () => Log::info('Webhook dispatched successfully', [
                    'webhook_id' => $webhook->id,
                    'event' => $event,
                    'url' => $webhook->url,
                    'status' => $response->status(),
                ]),
            );

            return true;
        }

        $this->record(
            fn () => $webhook->incrementFailure(),
            fn () => $this->writeLog($logEntry, $durationMs, $response, 'Non-success HTTP status'),
            fn () => Log::warning('Webhook failed with non-success status', [
                'webhook_id' => $webhook->id,
                'event' => $event,
                'url' => $webhook->url,
                'status' => $response->status(),
                'body' => $response->body(),
            ]),
        );

        return false;
    }

    /**
     * Dispatch an event to a specific list's configured webhook_url.
     *
     * Bridges the per-list webhook (list settings → Integration) into the
     * event-driven pipeline so it fires on every real subscriber event and is
     * recorded in webhook_logs — not only on the handful of inline
     * 'subscribe'/'unsubscribe' entry points it used to cover (GitHub #20).
     */
    public function dispatchToList(ContactList $list, string $event, array $data, bool $async = true): void
    {
        if (empty($list->webhook_url) || !$list->subscribedToWebhookEvent($event)) {
            return;
        }

        if ($async) {
            DispatchListWebhookJob::dispatch($list->id, $event, $data);
        } else {
            $this->sendToList($list, $event, $data);
        }
    }

    /**
     * Send a per-list webhook payload and record the delivery in webhook_logs.
     *
     * Unlike registered webhooks, a list's webhook_url has no stored secret,
     * so the payload is delivered unsigned (matching the pre-existing per-list
     * behaviour) and logged with a null webhook_id.
     */
    public function sendToList(ContactList $list, string $event, array $data): bool
    {
        if (empty($list->webhook_url)) {
            return false;
        }

        $payload = [
            'event' => $event,
            'list_id' => $list->id,
            'list_name' => $list->name,
            'timestamp' => now()->toISOString(),
            'data' => $data,
        ];

        $jsonPayload = json_encode($payload);
        $startTime = microtime(true);

        $logEntry = [
            'user_id' => $list->user_id,
            'webhook_id' => null,
            'event' => $event,
            'url' => $list->webhook_url,
            'payload' => $payload,
        ];

        try {
            $response = Http::timeout(10)
                ->withHeaders([
                    'Content-Type' => 'application/json',
                    'X-NetSendo-Event' => $event,
                    'User-Agent' => 'NetSendo-Webhook/1.0',
                ])
                ->withBody($jsonPayload, 'application/json')
                ->post($list->webhook_url);
        } catch (\Exception $e) {
            $durationMs = $this->elapsedMs($startTime);

            $this->record(
                fn () => $this->writeLog($logEntry, $durationMs, error: $e->getMessage()),
                fn () => Log::error('List webhook dispatch error', [
                    'list_id' => $list->id,
                    'event' => $event,
                    'url' => $list->webhook_url,
                    'error' => $e->getMessage(),
                ]),
            );

            return false;
        }

        $durationMs = $this->elapsedMs($startTime);

        if ($response->successful()) {
            $this->record(fn () => $this->writeLog($logEntry, $durationMs, $response));

            return true;
        }

        $this->record(
            fn () => $this->writeLog($logEntry, $durationMs, $response, 'Non-success HTTP status'),
            fn () => Log::warning('List webhook failed with non-success status', [
                'list_id' => $list->id,
                'event' => $event,
                'url' => $list->webhook_url,
                'status' => $response->status(),
            ]),
        );

        return false;
    }

    /**
     * Record the outcome of a request that has already been sent.
     *
     * Each step runs on its own and a failing one is only reported: an
     * exception that left here would reach the job, and the queue would send
     * an event the endpoint has already accepted once more.
     */
    private function record(\Closure ...$steps): void
    {
        foreach ($steps as $step) {
            try {
                $step();
            } catch (\Throwable $e) {
                // A QueryException quotes the whole row, with the subscriber's
                // data in the payload; the driver's own message does not.
                $reason = $e instanceof QueryException ? $e->getPrevious() : $e;

                rescue(fn () => Log::error('Webhook delivery could not be recorded', [
                    'error' => $reason->getMessage(),
                ]), report: false);
            }
        }
    }

    /**
     * Write the delivery to webhook_logs.
     *
     * @param Response|null $response The endpoint's answer, null when the request itself failed
     * @param string|null $error Why the delivery failed, null when it succeeded
     */
    private function writeLog(array $entry, int $durationMs, ?Response $response = null, ?string $error = null): void
    {
        WebhookLog::create(array_merge($entry, [
            // An account webhook's address may be longer than the log's column
            'url' => DatabaseText::fit($entry['url'], 500),
            'status' => $error === null ? 'success' : 'failed',
            'response_code' => $response?->status(),
            'response_body' => DatabaseText::fit($response?->body(), 1000),
            'error_message' => DatabaseText::fit($error, 1000),
            'duration_ms' => $durationMs,
            'created_at' => now(),
        ]));
    }

    private function elapsedMs(float $startTime): int
    {
        return (int)((microtime(true) - $startTime) * 1000);
    }

    /**
     * Send a test webhook
     */
    public function sendTest(Webhook $webhook): array
    {
        $testData = [
            'test' => true,
            'message' => 'This is a test webhook from NetSendo',
            'subscriber' => [
                'id' => 0,
                'email' => 'test@example.com',
                'first_name' => 'Test',
                'last_name' => 'User',
            ],
        ];

        $success = $this->send($webhook, 'webhook.test', $testData);

        return [
            'success' => $success,
            'message' => $success
                ? 'Test webhook sent successfully'
                : 'Failed to send test webhook',
        ];
    }
}

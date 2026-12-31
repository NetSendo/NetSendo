<?php

namespace App\Services\Sms\Providers;

use App\Services\Erasure\PhoneMatcher;
use App\Services\Sms\SmsProviderInterface;
use App\Services\Sms\SmsRecipient;
use App\Services\Sms\SmsResult;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class MessageBirdProvider implements SmsProviderInterface
{
    private const API_URL = 'https://rest.messagebird.com/messages';
    private const BALANCE_URL = 'https://rest.messagebird.com/balance';

    public function __construct(
        private string $accessKey,
        private ?string $defaultFrom = null,
        private ?string $defaultCountry = null
    ) {}

    public function send(string $to, string $content, ?string $from = null): SmsResult
    {
        $sender = $from ?? $this->defaultFrom ?? 'NetSendo';
        $recipient = SmsRecipient::e164($to, $this->defaultCountry);

        if ($recipient === null) {
            return SmsRecipient::refusal($to, $this->defaultCountry);
        }

        try {
            $response = Http::withHeaders([
                'Authorization' => 'AccessKey ' . $this->accessKey,
                'Content-Type' => 'application/json',
            ])->post(self::API_URL, [
                'originator' => $sender,
                'recipients' => [$recipient],
                'body' => $content,
            ]);

            if ($response->successful()) {
                $data = $response->json();
                $recipient = $data['recipients']['items'][0] ?? [];

                return SmsResult::success(
                    messageId: $data['id'] ?? null,
                    metadata: [
                        'recipient_status' => $recipient['status'] ?? null,
                        'message_parts' => $recipient['messagePartCount'] ?? 1,
                    ]
                );
            }

            $error = $response->json();
            return SmsResult::failure(
                $error['errors'][0]['description'] ?? 'MessageBird error',
                (string) ($error['errors'][0]['code'] ?? 'UNKNOWN')
            );
        } catch (\Exception $e) {
            Log::error('MessageBird SMS send failed', [
                'error' => PhoneMatcher::hide($e, $to),
            ]);

            return SmsResult::failure($e->getMessage(), 'EXCEPTION');
        }
    }

    public function sendBatch(array $recipients, string $content, ?string $from = null): array
    {
        $sender = $from ?? $this->defaultFrom ?? 'NetSendo';
        [$readable, $refused] = SmsRecipient::sort($recipients, $this->defaultCountry);

        if ($readable === []) {
            return $refused;
        }

        try {
            // MessageBird supports batch sending natively
            $response = Http::withHeaders([
                'Authorization' => 'AccessKey ' . $this->accessKey,
                'Content-Type' => 'application/json',
            ])->post(self::API_URL, [
                'originator' => $sender,
                'recipients' => array_values($readable),
                'body' => $content,
            ]);

            $results = $refused;
            if ($response->successful()) {
                $data = $response->json();
                foreach ($data['recipients']['items'] ?? [] as $item) {
                    $phone = $item['recipient'] ?? '';
                    $results[$phone] = SmsResult::success($data['id'] ?? null);
                }
            } else {
                $error = $response->json();
                $errorMsg = $error['errors'][0]['description'] ?? 'MessageBird batch error';
                foreach (array_keys($readable) as $recipient) {
                    $results[$recipient] = SmsResult::failure($errorMsg, 'BATCH_ERROR');
                }
            }

            return $results;
        } catch (\Exception $e) {
            $results = $refused;
            foreach (array_keys($readable) as $recipient) {
                $results[$recipient] = SmsResult::failure($e->getMessage(), 'EXCEPTION');
            }
            return $results;
        }
    }

    public function testConnection(): array
    {
        try {
            $response = Http::withHeaders([
                'Authorization' => 'AccessKey ' . $this->accessKey,
            ])->get(self::BALANCE_URL);

            if ($response->successful()) {
                $data = $response->json();
                return [
                    'success' => true,
                    'message' => 'Połączenie z MessageBird udane. Saldo: ' .
                        ($data['amount'] ?? 0) . ' ' . ($data['type'] ?? 'credits'),
                    'balance' => $data['amount'] ?? null,
                ];
            }

            $error = $response->json();
            return [
                'success' => false,
                'message' => $error['errors'][0]['description'] ?? 'Błąd połączenia z MessageBird',
            ];
        } catch (\Exception $e) {
            return [
                'success' => false,
                'message' => 'Błąd: ' . $e->getMessage(),
            ];
        }
    }

    public function getBalance(): ?float
    {
        try {
            $response = Http::withHeaders([
                'Authorization' => 'AccessKey ' . $this->accessKey,
            ])->get(self::BALANCE_URL);

            if ($response->successful()) {
                $data = $response->json();
                return $data['amount'] ?? null;
            }

            return null;
        } catch (\Exception $e) {
            return null;
        }
    }

    public function getProviderName(): string
    {
        return 'messagebird';
    }
}

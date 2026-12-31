<?php

namespace App\Jobs;

use App\Services\Erasure\PhoneMatcher;
use App\Jobs\Concerns\DispatchesSmsWebhooks;
use App\Jobs\Concerns\SendsSmsOnce;
use App\Models\Subscriber;
use App\Services\PlaceholderService;
use App\Services\Sms\SmsProviderService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Send the text of a funnel SMS step. Unlike SendSmsJob it needs no message
 * record: the step carries its own text, and a message per step would show up
 * among the account's SMS campaigns.
 */
class SendFunnelSmsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;
    use DispatchesSmsWebhooks;
    use SendsSmsOnce;

    public $tries = 3;
    public $backoff = [60, 300, 900];

    /** An erased person's waiting send disappears instead of failing */
    public $deleteWhenMissingModels = true;

    public function __construct(
        public Subscriber $subscriber,
        public string $content,
        public int $userId,
        public ?int $stepId = null
    ) {}

    public function handle(SmsProviderService $smsProviderService, PlaceholderService $placeholderService): void
    {
        $context = ['subscriber_id' => $this->subscriber->id, 'funnel_step_id' => $this->stepId];

        if (blank($this->subscriber->phone)) {
            Log::warning('Funnel SMS not sent: subscriber has no phone number', $context);
            $this->dispatchSmsFailed(null, 'Subscriber has no phone number', 'NO_PHONE');
            return;
        }

        $provider = $smsProviderService->getBestProvider($this->userId);

        if (!$provider) {
            Log::warning('Funnel SMS not sent: no active SMS provider', $context);
            $this->dispatchSmsFailed(null, 'No active SMS provider', 'NO_PROVIDER');
            return;
        }

        if ($provider->hasReachedDailyLimit()) {
            Log::warning('Funnel SMS not sent: the provider reached its daily limit', $context);
            $this->dispatchSmsFailed($provider, 'The provider reached its daily limit', 'DAILY_LIMIT');
            return;
        }

        // Nothing has been asked of the provider yet, so an exception here may be retried.
        $content = $placeholderService->replacePlaceholders($this->content, $this->subscriber);
        $driver = $smsProviderService->getProvider($provider);

        $result = $this->askProviderOnce($driver, (string) $this->subscriber->phone, $content);

        // The provider has been asked. From here on nothing may fail the job: the queue
        // would run it again and the SMS would go out a second time (see SendsSmsOnce).
        if (!$result->success) {
            $this->withoutRetry('report the failed funnel SMS', function () use ($context, $provider, $result) {
                Log::warning('Funnel SMS sending failed', $context + [
                    'reason' => PhoneMatcher::hide($result->errorMessage ?? 'Unknown error', (string) $this->subscriber->phone),
                    'code' => $result->errorCode,
                ]);
                $this->dispatchSmsFailed($provider, $result->errorMessage ?? 'Unknown error', $result->errorCode);
            });

            return;
        }

        $this->withoutRetry('count the SMS for the provider', fn () => $provider->incrementSentCount());
        $this->withoutRetry('report sms.sent', fn () => $this->dispatchSmsSent($provider, $content, $result));
        $this->withoutRetry('log the sent funnel SMS', fn () => Log::info('Funnel SMS sent', $context + [
            'sms_message_id' => $result->messageId,
        ]));
    }

    /**
     * An exception before the provider is asked is retried; after the last attempt
     * the SMS is not sent.
     */
    public function failed(\Throwable $exception): void
    {
        Log::error('Funnel SMS permanently failed', [
            'subscriber_id' => $this->subscriber->id,
            'funnel_step_id' => $this->stepId,
            'error' => PhoneMatcher::hide($exception, (string) $this->subscriber->phone),
        ]);

        try {
            $provider = app(SmsProviderService::class)->getBestProvider($this->userId);
        } catch (\Throwable) {
            $provider = null;
        }

        $this->dispatchSmsFailed($provider, $exception->getMessage(), 'EXCEPTION');
    }

    protected function smsWebhookOrigin(): array
    {
        return [
            'user_id' => $this->userId,
            'message_id' => null,
            'funnel_step_id' => $this->stepId,
        ];
    }
}

<?php

namespace App\Jobs\Concerns;

use App\Services\Erasure\PhoneMatcher;
use App\Services\Sms\SmsProviderInterface;
use App\Services\Sms\SmsResult;
use Illuminate\Support\Facades\Log;

/**
 * An SMS is asked of the provider once. The queue runs a job that failed again,
 * and a second run sends a second text, so from the moment the request may have
 * left nothing is allowed to fail the job: what breaks is recorded and the job ends.
 *
 * Only what goes wrong before the provider is asked may be retried.
 *
 * Expects the job to have a public `$subscriber`.
 */
trait SendsSmsOnce
{
    /** The code of an SMS of which nobody can tell whether the provider accepted it. */
    public const UNCONFIRMED = 'UNCONFIRMED';

    /**
     * Ask the provider to send. A driver that breaks instead of answering leaves it
     * open whether the provider has the SMS: that is a failure with the code
     * UNCONFIRMED, never an exception.
     */
    protected function askProviderOnce(SmsProviderInterface $driver, string $phone, string $content): SmsResult
    {
        try {
            return $driver->send($phone, $content);
        } catch (\Throwable $e) {
            $this->logWithoutFailing('SMS driver broke while sending; the SMS is not sent again', [
                'exception' => $e::class,
                'error' => PhoneMatcher::hide($e, $phone),
            ]);

            return SmsResult::failure(
                'Sending broke before the answer of the SMS provider could be read, so it is not known '
                    .'whether the SMS went out. It was not sent again. ('.class_basename($e).': '.$e->getMessage().')',
                self::UNCONFIRMED
            );
        }
    }

    /**
     * One step of the bookkeeping after the provider was asked. A step that breaks
     * is logged and the next one still runs.
     */
    protected function withoutRetry(string $step, \Closure $do): void
    {
        try {
            $do();
        } catch (\Throwable $e) {
            $this->logWithoutFailing('The SMS provider was already asked; a step after it failed and the SMS is not sent again', [
                'step' => $step,
                'exception' => $e::class,
                'error' => PhoneMatcher::hide($e, (string) $this->subscriber->phone),
            ]);
        }
    }

    /**
     * A log that cannot be written (a full disk, a file of another user) must not
     * get the SMS sent again either.
     */
    private function logWithoutFailing(string $message, array $context): void
    {
        try {
            Log::error($message, ['subscriber_id' => $this->subscriber->id] + $context);
        } catch (\Throwable) {
        }
    }
}

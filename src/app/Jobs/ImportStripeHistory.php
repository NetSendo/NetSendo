<?php

namespace App\Jobs;

use App\Models\StripeConnection;
use App\Services\Stripe\StripeAccountConnectedTwice;
use App\Services\Stripe\StripeHistoryImport;
use App\Services\Stripe\StripeRequestFailed;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use PDOException;
use Stripe\Exception\ExceptionInterface;
use Stripe\Exception\RateLimitException;
use Throwable;

/**
 * Imports the history of a Stripe connection, one at a time for a connection.
 *
 * One run stays under the queue's retry_after (90 s by default) and queues the
 * next one while there is more to read.
 */
class ImportStripeHistory implements ShouldQueue, ShouldBeUnique
{
    use Queueable;

    private const RATE_LIMIT_WAIT_SECONDS = 60;

    /** Only waiting for Stripe's rate limit gets this far: an error counts in maxExceptions. */
    public $tries = 100;

    public $maxExceptions = 3;

    public $backoff = 60;

    public $timeout = 85;

    /** A worker that died does not block the import for longer. */
    public $uniqueFor = 3600;

    public function __construct(
        public int $connectionId,
    ) {}

    public function uniqueId(): string
    {
        return (string) $this->connectionId;
    }

    public function handle(StripeHistoryImport $import): void
    {
        $connection = StripeConnection::active()->find($this->connectionId);
        if (!$connection) {
            return;
        }

        try {
            $finished = $import->run($connection);
        } catch (RateLimitException) {
            $this->release(self::RATE_LIMIT_WAIT_SECONDS);

            return;
        } catch (StripeAccountConnectedTwice $e) {
            // Stays so until the owner disconnects one of the two
            $this->fail($e);

            return;
        } catch (ExceptionInterface $e) {
            throw StripeRequestFailed::from($e);
        } catch (PDOException $e) {
            // The queue logs what it gets, and a database error quotes the values, the buyer's address among them
            throw new PDOException("The history of Stripe connection {$this->connectionId} could not be stored (SQLSTATE {$e->getCode()}).");
        }

        if (!$finished) {
            // A chained job is queued after this one gave its unique lock back
            $this->prependToChain(new self($this->connectionId));
        }
    }

    public function failed(?Throwable $e): void
    {
        $error = $e instanceof StripeRequestFailed ? $e->error : ($e ? class_basename($e) : null);

        // Past the model, like the import itself does it. Another run may have finished meanwhile
        StripeConnection::active()
            ->historyUnfinished()
            ->whereKey($this->connectionId)
            ->toBase()
            ->update([
                'history_state' => StripeConnection::HISTORY_FAILED,
                // The class only: a message can quote the buyer's address
                'history_error' => $error === null ? null : mb_substr($error, 0, 60),
            ]);
    }
}

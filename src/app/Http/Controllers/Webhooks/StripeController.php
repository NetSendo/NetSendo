<?php

namespace App\Http\Controllers\Webhooks;

use App\Http\Controllers\Controller;
use App\Models\StripeConnection;
use App\Models\StripeEvent;
use App\Models\StripeTransaction;
use App\Services\Stripe\EventOutcome;
use App\Services\Stripe\StripeAttention;
use App\Services\Stripe\StripeConnections;
use App\Services\Stripe\StripeDisputes;
use App\Services\Stripe\StripeEventJournal;
use App\Services\Stripe\StripeEventTypes;
use App\Services\Stripe\StripePayments;
use App\Services\Stripe\StripeServices;
use App\Services\Stripe\StripeSideEffects;
use App\Services\Stripe\StripeSubscriptions;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class StripeController extends Controller
{
    /**
     * Handle incoming Stripe webhook sent to the old address, which belongs to
     * one connection.
     */
    public function handle(Request $request, StripeConnections $connections, StripeServices $services): Response
    {
        $connection = $connections->legacy();
        if (!$connection) {
            return response('Not found', 404);
        }

        return $this->receive(
            $request,
            $connection,
            $services,
            fn () => $connection->legacy_webhook_secret ?: $connection->webhook_secret
        );
    }

    /**
     * Handle incoming Stripe webhook sent to the address of a connection.
     */
    public function handleConnection(
        Request $request,
        StripeConnections $connections,
        StripeServices $services,
        string $webhookKey
    ): Response {
        $connection = $connections->byWebhookKey($webhookKey);
        if (!$connection?->isActive()) {
            return response('Not found', 404);
        }

        return $this->receive($request, $connection, $services, fn () => $connection->webhook_secret);
    }

    /**
     * Check the signature and handle the event for the connection.
     *
     * @param \Closure(): ?string $secret read only here, where an unreadable value is caught
     */
    private function receive(
        Request $request,
        StripeConnection $connection,
        StripeServices $services,
        \Closure $secret
    ): Response {
        $stripe = $services->for($connection);
        $payload = $request->getContent();
        $sigHeader = $request->header('Stripe-Signature');

        if (!$sigHeader) {
            Log::warning('Stripe webhook: missing signature header', [
                'connection_id' => $connection->id,
            ]);
            return response('Missing signature', 400);
        }

        try {
            $event = $stripe->verifyWebhookSignature($payload, $sigHeader, $secret());
        } catch (\Stripe\Exception\SignatureVerificationException $e) {
            Log::warning('Stripe webhook: invalid signature', [
                'connection_id' => $connection->id,
                'error' => $e->getMessage(),
            ]);
            return response('Invalid signature', 400);
        } catch (\Exception $e) {
            Log::error('Stripe webhook: verification failed', [
                'connection_id' => $connection->id,
                'error' => $e->getMessage(),
            ]);
            return response('Verification failed', 400);
        }

        Log::info('Stripe webhook received', [
            'connection_id' => $connection->id,
            'type' => $event->type,
            'id' => $event->id,
        ]);

        try {
            $this->noteEvent($connection);
            app(StripeEventJournal::class)->run(
                $connection,
                $event,
                fn () => $this->processEvent($connection, $event)
            );
        } catch (LockTimeoutException) {
            Log::warning('Stripe webhook: connection is busy', [
                'connection_id' => $connection->id,
                'type' => $event->type,
                'id' => $event->id,
            ]);

            // Stripe delivers the event again later
            return response('Busy', 503);
        } catch (\Throwable $e) {
            Log::error('Stripe webhook: processing failed', [
                'connection_id' => $connection->id,
                'type' => $event->type,
                'id' => $event->id,
                ...$this->describe($e),
            ]);

            // Not done: an error makes Stripe deliver the event again
            return response('Processing failed', 500);
        }

        return response('OK', 200);
    }

    /**
     * Keep when the connection last got an event, written at most once a minute.
     */
    private function noteEvent(StripeConnection $connection): void
    {
        if ($connection->last_event_at?->gt(now()->subMinute())) {
            return;
        }

        // Past the model: nothing else of the row changes, "updated_at" included
        StripeConnection::whereKey($connection->id)->toBase()->update(['last_event_at' => now()]);
    }

    /**
     * Process the Stripe event of a connection and say what became of it.
     */
    private function processEvent(StripeConnection $connection, \Stripe\Event $event): EventOutcome
    {
        $payments = app(StripePayments::class);
        $announceLater = null;
        $object = $event->data->object;
        $objectId = $object->id ?? null;

        if (!in_array($event->type, StripeEventTypes::HANDLED, true)) {
            Log::info('Stripe webhook: unhandled event type', [
                'connection_id' => $connection->id,
                'type' => $event->type,
            ]);

            return EventOutcome::skipped(StripeEvent::REASON_NOT_HANDLED, $objectId);
        }

        switch (true) {
            case in_array($event->type, StripeEventTypes::PAID_SESSIONS, true):
                $transaction = $payments->recordCheckoutSession($connection, $object);
                if ($transaction?->firstSeenSession) {
                    app(StripeSideEffects::class)->afterPurchase($transaction, $object);
                }
                break;

            case in_array($event->type, StripeEventTypes::CHARGES, true):
                $transaction = $payments->recordCharge($connection, $object, apiVersion: $event->api_version ?? null);
                if ($transaction?->wasChanged('amount_refunded')) {
                    app(StripeSideEffects::class)->afterRefund($transaction);
                } elseif ($event->type === 'charge.refunded' && $transaction?->hasRefundToAnnounce()) {
                    $announceLater = fn () => $this->announceRefund($payments, $transaction);
                }
                break;

            case in_array($event->type, StripeEventTypes::ATTENTION, true):
                return app(StripeAttention::class)->record($connection, $event);

            case in_array($event->type, StripeEventTypes::DISPUTES, true):
                return app(StripeDisputes::class)->record($connection, $object, $event->created ?? null);

            case in_array($event->type, StripeEventTypes::SUBSCRIPTIONS, true):
                return app(StripeSubscriptions::class)->record(
                    $connection,
                    $object,
                    Carbon::createFromTimestamp($event->created ?? time()),
                    $event->data->previous_attributes ?? null
                );
        }

        // A payment counted as a shop order is stored, but it is no sale of its own
        $reason = $payments->lastSkipReason();

        $outcome = $transaction && $reason === null
            ? EventOutcome::accepted($objectId)
            : EventOutcome::skipped($reason ?? StripeEvent::REASON_NOT_HANDLED, $objectId);

        return $announceLater ? $outcome->storedWith($announceLater) : $outcome;
    }

    /**
     * Announce a refund that was read from a list before its event came. Its mark goes
     * together with the event, and the announcement follows when both are stored: a
     * delivery that fails before that leaves it to the next one.
     */
    private function announceRefund(StripePayments $payments, StripeTransaction $transaction): void
    {
        if ($payments->takeRefundToAnnounce($transaction)) {
            DB::afterCommit(fn () => app(StripeSideEffects::class)->afterRefund($transaction, $transaction->isRefunded()));
        }
    }

    /**
     * An error for the log, without the message of a database error: it quotes
     * the values, the buyer's address among them.
     */
    private function describe(\Throwable $e): array
    {
        return [
            'exception' => $e::class,
            'code' => $e->getCode(),
            'error' => $e instanceof \PDOException ? null : $e->getMessage(),
        ];
    }
}

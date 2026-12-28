<?php

namespace App\Http\Controllers\Webhooks;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessCalendlyWebhook;
use App\Services\CalendlyService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class CalendlyController extends Controller
{
    public function __construct(
        private CalendlyService $calendlyService
    ) {}

    /**
     * Handle incoming Calendly webhook.
     *
     * The address is public: only the signature proves that a delivery comes from Calendly, and
     * the key that made it says whose it is. Only the signed body is read, not the query string.
     */
    public function handle(Request $request): Response
    {
        $payload = $request->json()->all();
        $createdBy = $payload['created_by'] ?? null;
        $createdBy = is_string($createdBy) ? $createdBy : null;

        $integration = $this->calendlyService->findIntegrationForDelivery(
            $request->getContent(),
            (string) $request->header('Calendly-Webhook-Signature'),
            $createdBy
        );

        if (!$integration) {
            // One answer for every reason, so that it does not tell who is connected
            Log::warning('Calendly webhook refused: no active connection has a key matching its signature', [
                'created_by' => $createdBy ? Str::limit($createdBy, 200) : null,
            ]);

            return response('Invalid signature', 401);
        }

        if (empty($payload['event']) || !is_string($payload['event'])) {
            Log::warning('Calendly webhook: missing event type', ['integration_id' => $integration->id]);

            return response('Missing event type', 400);
        }

        // Dispatch job for async processing
        ProcessCalendlyWebhook::dispatch($payload, $integration->id);

        Log::info('Calendly webhook queued for processing', [
            'integration_id' => $integration->id,
            'event' => $payload['event'],
        ]);

        // Return 200 OK immediately to acknowledge receipt
        return response('OK', 200);
    }
}

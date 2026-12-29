<?php

namespace App\Http\Controllers;

use App\Models\AiIntegration;
use App\Services\AI\ChatGptPlan\PlanLogin;
use App\Services\AI\ChatGptPlan\PlanModels;
use App\Services\AI\ChatGptPlan\PlanRefused;
use App\Services\AI\ChatGptPlan\PlanTokens;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Connects and disconnects the installation's ChatGPT plan; the settings page calls it. */
class ChatGptPlanController extends Controller
{
    public function __construct(private readonly PlanLogin $login)
    {
    }

    /** Asks for a code to type on OpenAI's page. */
    public function start(Request $request): JsonResponse
    {
        $this->authorizePlan($request);

        try {
            return response()->json($this->login->start($request->user()));
        } catch (PlanRefused $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /** Whether the code has been typed: pending, connected, expired or failed. */
    public function poll(Request $request, PlanModels $models): JsonResponse
    {
        $this->authorizePlan($request);

        $status = $this->login->poll($request->user());

        if ($status === 'connected' && $plan = AiIntegration::chatGptPlan()) {
            try {
                $models->sync($plan);
            } catch (Throwable $e) {
                // The plan is connected all the same; "Test connection" reads the list again
                Log::warning('ChatGPT plan: the model list could not be stored.', ['problem' => $e::class]);
            }
        }

        return response()->json(['status' => $status]);
    }

    /** Gives up the sign-in under way; a connected plan stays. */
    public function cancel(Request $request): JsonResponse
    {
        $this->authorizePlan($request);

        $this->login->cancel($request->user());

        return response()->json(['ok' => true]);
    }

    public function disconnect(Request $request, PlanTokens $tokens): JsonResponse
    {
        $this->authorizePlan($request);

        if ($plan = AiIntegration::chatGptPlan()) {
            $tokens->disconnect($plan);
        }

        return response()->json(['ok' => true]);
    }

    private function authorizePlan(Request $request): void
    {
        abort_unless(AiIntegration::chatGptPlanEnabled(), 404);
        abort_unless($request->user()->isAdmin(), 403);
    }
}

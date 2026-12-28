<?php

namespace App\Http\Controllers\Public;

use App\Models\FunnelTask;
use App\Models\Funnel;
use App\Models\Subscriber;
use App\Models\FunnelSubscriber;
use App\Services\Funnels\FunnelRetryService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Log;

class FunnelTaskController extends Controller
{
    public function __construct(
        protected FunnelRetryService $retryService
    ) {}

    /**
     * Mark a task as completed for a subscriber.
     *
     * This endpoint is used by external systems (quiz platforms, forms, etc.)
     * to notify NetSendo that a subscriber has completed a task.
     *
     * POST /funnel/task/complete
     */
    public function complete(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'task_id' => 'required|string|max:255',
            'subscriber_email' => 'required|email',
            'funnel_id' => 'nullable|integer',
            'funnel_slug' => 'nullable|string',
            'metadata' => 'nullable|array',
        ]);

        // The same address can be a subscriber of several accounts
        $subscribers = Subscriber::where('email', $validated['subscriber_email'])->get();

        if ($subscribers->isEmpty()) {
            Log::warning('Task completion attempted for unknown subscriber', ['task_id' => $validated['task_id']]);
            return $this->subscriberNotFound();
        }

        // Pairs of a funnel and the subscriber of the account that owns it
        $targets = collect();

        if (!empty($validated['funnel_id']) || !empty($validated['funnel_slug'])) {
            $funnel = !empty($validated['funnel_id'])
                ? Funnel::find($validated['funnel_id'])
                : Funnel::where('slug', $validated['funnel_slug'])->first();

            if ($funnel) {
                $subscriber = $subscribers->firstWhere('user_id', $funnel->user_id);

                if (!$subscriber) {
                    return $this->subscriberNotFound();
                }

                $targets->push([$funnel->id, $subscriber->id]);
            }
        } else {
            // Every active funnel the address is enrolled in, each with its own subscriber
            $targets = FunnelSubscriber::whereIn('subscriber_id', $subscribers->pluck('id'))
                ->whereIn('status', [
                    FunnelSubscriber::STATUS_ACTIVE,
                    FunnelSubscriber::STATUS_WAITING,
                    FunnelSubscriber::STATUS_WAITING_CONDITION,
                ])
                ->whereHas('funnel')
                ->get()
                ->map(fn (FunnelSubscriber $enrollment) => [$enrollment->funnel_id, $enrollment->subscriber_id]);
        }

        if ($targets->isEmpty()) {
            return response()->json([
                'success' => false,
                'error' => 'no_active_funnels',
                'message' => 'No active funnels found for this subscriber',
            ], 404);
        }

        $completedCount = 0;

        foreach ($targets as [$funnelId, $subscriberId]) {
            // Mark task as completed
            FunnelTask::markCompleted(
                $funnelId,
                $subscriberId,
                $validated['task_id'],
                $validated['metadata'] ?? []
            );

            $completedCount++;

            Log::info("Task '{$validated['task_id']}' marked as completed for subscriber {$subscriberId} in funnel {$funnelId}");
        }

        return response()->json([
            'success' => true,
            'message' => "Task marked as completed in {$completedCount} funnel(s)",
            'data' => [
                'task_id' => $validated['task_id'],
                'subscriber_email' => $validated['subscriber_email'],
                'funnels_affected' => $completedCount,
            ],
        ]);
    }

    private function subscriberNotFound(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'error' => 'subscriber_not_found',
            'message' => 'Subscriber not found',
        ], 404);
    }

    /**
     * Check task completion status.
     *
     * GET /funnel/task/status
     */
    public function status(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'task_id' => 'required|string',
            'subscriber_email' => 'required|email',
            'funnel_id' => 'nullable|integer',
        ]);

        // The same address can be a subscriber of several accounts
        $subscribers = Subscriber::where('email', $validated['subscriber_email'])->get();

        if ($subscribers->isEmpty()) {
            return response()->json([
                'success' => false,
                'error' => 'subscriber_not_found',
            ], 404);
        }

        $query = FunnelTask::forTask($validated['task_id'])->latest('completed_at');

        if (!empty($validated['funnel_id'])) {
            // A funnel is asked about its owner's subscriber
            $ownerId = Funnel::whereKey($validated['funnel_id'])->value('user_id');

            $query->forFunnel($validated['funnel_id'])
                ->whereIn('subscriber_id', $subscribers->where('user_id', $ownerId)->pluck('id'));
        } else {
            $query->whereIn('subscriber_id', $subscribers->pluck('id'));
        }

        $task = $query->first();

        return response()->json([
            'success' => true,
            'data' => [
                'completed' => $task !== null,
                'completed_at' => $task?->completed_at?->toIso8601String(),
                'metadata' => $task?->metadata,
            ],
        ]);
    }
}

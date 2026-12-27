<?php

namespace App\Http\Controllers;

use App\Models\Webinar;
use App\Models\WebinarChatMessage;
use App\Models\WebinarSession;
use App\Services\Webinar\WebinarChatService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

class WebinarChatController extends Controller
{
    public function __construct(protected WebinarChatService $chatService) {}

    public function index(Request $request, Webinar $webinar): JsonResponse
    {
        $this->authorize('view', $webinar);

        $session = $request->session_id
            ? WebinarSession::find($request->session_id)
            : null;

        $messages = $this->chatService->getMessages(
            $webinar,
            $session,
            $request->get('limit', 100),
            $request->get('after_id')
        );

        return response()->json([
            'messages' => $messages->map(fn($m) => $m->toBroadcast()),
            'pinned' => $this->chatService->getPinnedMessage($webinar)?->toBroadcast(),
        ]);
    }

    public function send(Request $request, Webinar $webinar): JsonResponse
    {
        $this->authorize('update', $webinar);

        $validated = $request->validate([
            'message' => 'required|string|max:1000',
            'session_id' => ['nullable', 'integer', \Illuminate\Validation\Rule::exists('webinar_sessions', 'id')->where('webinar_id', $webinar->id)],
            'is_moderator' => 'boolean',
        ]);

        $session = $validated['session_id']
            ? WebinarSession::find($validated['session_id'])
            : null;

        $message = $this->chatService->sendHostMessage(
            $webinar,
            $validated['message'],
            $session,
            $validated['is_moderator'] ?? false
        );

        return response()->json([
            'message' => $message->toBroadcast(),
        ]);
    }

    public function pin(Webinar $webinar, WebinarChatMessage $message): JsonResponse
    {
        $this->authorize('update', $webinar);
        $this->ensureMessageOf($webinar, $message);

        $this->chatService->pinMessage($message);

        return response()->json(['success' => true]);
    }

    public function unpin(Webinar $webinar, WebinarChatMessage $message): JsonResponse
    {
        $this->authorize('update', $webinar);
        $this->ensureMessageOf($webinar, $message);

        $this->chatService->unpinMessage($message);

        return response()->json(['success' => true]);
    }

    public function delete(Webinar $webinar, WebinarChatMessage $message): JsonResponse
    {
        $this->authorize('update', $webinar);
        $this->ensureMessageOf($webinar, $message);

        $this->chatService->deleteMessage($message);

        return response()->json(['success' => true]);
    }

    public function highlight(Webinar $webinar, WebinarChatMessage $message): JsonResponse
    {
        $this->authorize('update', $webinar);
        $this->ensureMessageOf($webinar, $message);

        $this->chatService->highlightMessage($message);

        return response()->json(['success' => true]);
    }

    public function questions(Request $request, Webinar $webinar): JsonResponse
    {
        $this->authorize('view', $webinar);

        $questions = $this->chatService->getQuestions(
            $webinar,
            null,
            $request->boolean('unanswered_only')
        );

        return response()->json([
            'questions' => $questions->map(fn($q) => $q->toBroadcast()),
        ]);
    }

    public function answer(Request $request, Webinar $webinar, WebinarChatMessage $question): JsonResponse
    {
        $this->authorize('update', $webinar);
        $this->ensureMessageOf($webinar, $question);

        $validated = $request->validate([
            'answer' => 'required|string|max:1000',
        ]);

        $answer = $this->chatService->answerQuestion(
            $question,
            $validated['answer'],
            $webinar
        );

        return response()->json([
            'answer' => $answer->toBroadcast(),
        ]);
    }

    public function pending(Webinar $webinar): JsonResponse
    {
        $this->authorize('update', $webinar);

        $pending = $this->chatService->getPendingMessages($webinar);

        return response()->json([
            'messages' => $pending->map(fn($m) => $m->toBroadcast()),
        ]);
    }

    public function approve(Webinar $webinar, WebinarChatMessage $message): JsonResponse
    {
        $this->authorize('update', $webinar);
        $this->ensureMessageOf($webinar, $message);

        $this->chatService->approveMessage($message);

        return response()->json(['success' => true]);
    }

    /**
     * Add a reaction to the webinar.
     */
    public function addReaction(Request $request, Webinar $webinar): JsonResponse
    {
        // The host panel's reaction bar; viewers of the public room have no session here
        $this->authorize('view', $webinar);

        $validated = $request->validate([
            'type' => 'required|string|in:heart,thumbs_up,fire,clap,wow,laugh,think',
            'session_id' => ['nullable', 'integer', \Illuminate\Validation\Rule::exists('webinar_sessions', 'id')->where('webinar_id', $webinar->id)],
            'registration_token' => 'nullable|string',
        ]);

        // Check if reactions are enabled
        if (!$webinar->areReactionsEnabled()) {
            return response()->json([
                'error' => 'Reactions are disabled for this webinar',
            ], 403);
        }

        $registration = null;
        if ($validated['registration_token'] ?? null) {
            $registration = \App\Models\WebinarRegistration::where('access_token', $validated['registration_token'])
                ->where('webinar_id', $webinar->id)
                ->first();
        }

        $reaction = \App\Models\WebinarChatReaction::create([
            'webinar_id' => $webinar->id,
            'webinar_session_id' => $validated['session_id'] ?? null,
            'registration_id' => $registration?->id,
            'type' => $validated['type'],
            'is_simulated' => false,
            'position_x' => rand(10, 90),
        ]);

        // Broadcast to all viewers
        broadcast(new \App\Events\WebinarReactionSent($reaction))->toOthers();

        return response()->json([
            'success' => true,
            'reaction' => $reaction->toBroadcast(),
        ]);
    }

    /**
     * Get reaction statistics.
     */
    public function reactionStats(Request $request, Webinar $webinar): JsonResponse
    {
        $this->authorize('view', $webinar);

        $sessionId = $request->session_id;
        $recentSeconds = $request->get('seconds', 60);

        return response()->json([
            'counts' => \App\Models\WebinarChatReaction::getCountByType(
                $webinar->id,
                $sessionId,
                $recentSeconds
            ),
            'total' => \App\Models\WebinarChatReaction::getTotalCount(
                $webinar->id,
                $sessionId,
                $recentSeconds
            ),
            'types' => \App\Models\WebinarChatReaction::getTypes(),
        ]);
    }

    /**
     * Like a message.
     */
    public function like(Webinar $webinar, WebinarChatMessage $message): JsonResponse
    {
        $this->authorize('view', $webinar);
        $this->ensureMessageOf($webinar, $message);

        $this->chatService->likeMessage($message);

        return response()->json([
            'success' => true,
            'likes_count' => $message->fresh()->likes_count,
        ]);
    }

    /**
     * The message named in the address belongs to the webinar named next to it. Route
     * binding finds any account's message, and only the webinar is authorised.
     */
    private function ensureMessageOf(Webinar $webinar, WebinarChatMessage $message): void
    {
        abort_unless((int) $message->webinar_id === (int) $webinar->id, 404);
    }
}

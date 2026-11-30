<?php

namespace Tests\Feature;

use App\Models\AiConversation;
use App\Models\AiConversationMessage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The history sent to the AI must end with the newest message.
 *
 * AiConversation::messages() is ordered oldest first, and getRecentMessages()
 * added a newest-first order behind it: SQL kept the first order, so the query
 * took the OLDEST messages and reverse() then put the first question last.
 * Every reply in a conversation answered its first question again
 * (reported over POST /api/v1/brain/chat, 2026-11-29).
 */
class BrainConversationHistoryTest extends TestCase
{
    use RefreshDatabase;

    private AiConversation $conversation;

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::factory()->create();
        $this->conversation = AiConversation::create(['user_id' => $user->id, 'channel' => 'api', 'status' => 'active']);
    }

    private function say(string $role, string $content, string $at): void
    {
        $message = AiConversationMessage::create([
            'ai_conversation_id' => $this->conversation->id,
            'role' => $role,
            'content' => $content,
        ]);
        $message->forceFill(['created_at' => Carbon::parse($at)])->save();
    }

    public function test_history_for_the_ai_is_oldest_first_and_ends_with_the_newest_message(): void
    {
        $this->say('user', 'How many days are in a week?', '2026-11-29 21:00:00');
        $this->say('assistant', '7', '2026-11-29 21:00:05');
        $this->say('user', 'What colour is the sky?', '2026-11-29 21:01:00');

        $history = $this->conversation->buildAiMessages();

        $this->assertSame(
            ['How many days are in a week?', '7', 'What colour is the sky?'],
            array_column($history, 'content'),
        );
    }

    public function test_a_long_conversation_keeps_the_newest_messages_not_the_oldest(): void
    {
        for ($i = 1; $i <= 30; $i++) {
            $this->say($i % 2 ? 'user' : 'assistant', "message {$i}", sprintf('2026-11-29 21:%02d:00', $i));
        }

        $recent = $this->conversation->getRecentMessages(5)->pluck('content')->all();

        $this->assertSame(['message 26', 'message 27', 'message 28', 'message 29', 'message 30'], $recent);
    }

    public function test_a_short_yes_follows_up_the_latest_assistant_question_not_the_first_reply(): void
    {
        $this->say('user', 'Hello', '2026-11-29 21:00:00');
        $this->say('assistant', 'Hello, I am Brain.', '2026-11-29 21:00:05');
        $this->say('user', 'Prepare a campaign', '2026-11-29 21:01:00');
        $this->say('assistant', 'Want me to schedule it for tomorrow?', '2026-11-29 21:01:05');

        $orchestrator = app(\App\Services\Brain\AgentOrchestrator::class);
        $isFollowUp = (new \ReflectionMethod($orchestrator, 'isFollowUpMessage'))
            ->invoke($orchestrator, 'yes', $this->conversation->fresh());

        $this->assertTrue($isFollowUp);
    }
}

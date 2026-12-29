<?php

namespace Tests\Feature\Brain;

use App\Models\AiBrainSettings;
use App\Models\User;
use App\Services\Brain\Telegram\TelegramBotService;
use App\Services\Brain\WeeklyDigestService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The weekly digest is delivered to the Telegram chat connected to the account.
 */
class WeeklyDigestTelegramTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    /** Payloads of the sendMessage calls made to the fake Telegram API, in order. */
    private array $sent = [];

    /** What the fake Telegram API answers with: 200 takes the message, anything else refuses it. */
    private int $telegramStatus = 200;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        AiBrainSettings::getForUser($this->user->id)->update([
            'telegram_chat_id' => '555000111',
            'telegram_linked_at' => now(),
            'telegram_bot_token' => '123456:TEST-TOKEN',
        ]);

        Http::fake([
            'api.telegram.org/*' => function (Request $request) {
                if ($this->telegramStatus !== 200) {
                    return Http::response(['ok' => false, 'description' => 'Bad Gateway'], $this->telegramStatus);
                }

                $this->sent[] = $request->data();

                return Http::response(['ok' => true, 'result' => ['message_id' => count($this->sent)]]);
            },
            '*' => Http::response('unexpected request', 500),
        ]);
    }

    private function service(): WeeklyDigestService
    {
        return app(WeeklyDigestService::class);
    }

    public function test_the_digest_reaches_the_connected_chat(): void
    {
        // No AI integration: the digest carries the report built from the numbers alone
        $digest = $this->service()->generateDigest($this->user);

        $this->assertTrue($this->service()->sendViaTelegram($this->user, $digest));

        $this->assertCount(1, $this->sent);
        $this->assertSame('555000111', $this->sent[0]['chat_id']);
        $this->assertStringContainsString('Brain Weekly Digest', $this->sent[0]['text']);
        $this->assertStringContainsString('Performance Digest', $this->sent[0]['text']);
        $this->assertArrayNotHasKey('reply_markup', $this->sent[0]);
    }

    public function test_a_long_digest_is_sent_in_parts(): void
    {
        $digest = $this->service()->generateDigest($this->user);
        $digest['top_campaigns'] = array_map(fn (int $i) => [
            'title' => "Campaign {$i} " . str_repeat('with a long title ', 8),
            'open_rate' => 40.0,
            'click_rate' => 5.0,
            'above_average' => true,
        ], range(1, 40));

        $this->assertTrue($this->service()->sendViaTelegram($this->user, $digest));

        $this->assertGreaterThan(1, count($this->sent));
        foreach ($this->sent as $part) {
            $this->assertSame('555000111', $part['chat_id']);
            $this->assertLessThanOrEqual(4096, mb_strlen($part['text']));
            $this->assertArrayNotHasKey('reply_markup', $part);
        }
        $this->assertStringContainsString('Campaign 40 ', implode('', array_column($this->sent, 'text')));
    }

    public function test_a_long_digest_with_two_byte_letters_arrives_whole(): void
    {
        // Counted in bytes, a cut lands inside a letter for at least one of the two paddings,
        // and a part with half a letter in it cannot be sent at all
        foreach (['', 'x'] as $padding) {
            $this->sent = [];

            $digest = $this->service()->generateDigest($this->user);
            $digest['ai_report'] = '';
            $digest['top_campaigns'] = array_map(fn (int $i) => [
                'title' => 'Kampania ' . $i . ($i === 1 ? $padding : '') . ' ' . str_repeat('ż', 150),
                'open_rate' => 40.0,
                'click_rate' => 5.0,
                'above_average' => true,
            ], range(1, 40));

            $this->assertTrue($this->service()->sendViaTelegram($this->user, $digest), "padding '{$padding}'");

            $this->assertGreaterThan(1, count($this->sent));
            foreach ($this->sent as $part) {
                $this->assertTrue(mb_check_encoding($part['text'], 'UTF-8'));
                $this->assertLessThanOrEqual(4096, mb_strlen($part['text']));
            }
            $this->assertSame(
                40 * 150,
                mb_substr_count(implode("\n", array_column($this->sent, 'text')), 'ż'),
                "padding '{$padding}'"
            );
        }
    }

    public function test_a_digest_telegram_refuses_is_reported_as_not_delivered(): void
    {
        $this->telegramStatus = 502;
        $digest = $this->service()->generateDigest($this->user);

        $this->assertFalse($this->service()->sendViaTelegram($this->user, $digest));
        $this->assertSame([], $this->sent);
    }

    public function test_a_send_that_breaks_is_reported_as_not_delivered(): void
    {
        $digest = $this->service()->generateDigest($this->user);

        // An Error, not an Exception: what a wrong argument type raises
        $this->mock(TelegramBotService::class)
            ->shouldReceive('sendMessage')
            ->andThrow(new \TypeError('sendMessage(): Argument #3 must be of type ?array'));

        $this->assertFalse($this->service()->sendViaTelegram($this->user, $digest));
    }
}

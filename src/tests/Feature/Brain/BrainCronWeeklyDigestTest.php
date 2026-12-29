<?php

namespace Tests\Feature\Brain;

use App\Models\AiBrainActivityLog;
use App\Models\AiBrainSettings;
use App\Models\ContactList;
use App\Models\Subscriber;
use App\Models\User;
use App\Services\Brain\WeeklyDigestService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Concerns\ActivatesGold;
use Tests\TestCase;

/**
 * The weekly digest as part of Brain's scheduled run (`brain:run-cron`): every account whose
 * digest is due gets it, and one account's digest cannot end the run for the others.
 */
class BrainCronWeeklyDigestTest extends TestCase
{
    use RefreshDatabase;
    use ActivatesGold;

    /** Payloads of the sendMessage calls made to the fake Telegram API, in order. */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->activateGold();

        Http::fake([
            'api.telegram.org/*' => function (Request $request) {
                $this->sent[] = $request->data();

                return Http::response(['ok' => true, 'result' => ['message_id' => count($this->sent)]]);
            },
            '*' => Http::response('unexpected request', 500),
        ]);
    }

    /**
     * An account with Brain's schedule on and a Telegram chat connected. Twenty subscribers
     * are enough for the run to find a task to suggest; in manual mode it only lists it.
     */
    private function account(string $chatId, int $subscribers = 0): User
    {
        $user = User::factory()->create();
        AiBrainSettings::getForUser($user->id)->update([
            'work_mode' => 'manual',
            'cron_enabled' => true,
            'cron_interval_minutes' => 60,
            'telegram_chat_id' => $chatId,
            'telegram_linked_at' => now(),
            'telegram_bot_token' => '123456:TEST-TOKEN',
        ]);

        if ($subscribers > 0) {
            $list = ContactList::create(['user_id' => $user->id, 'name' => 'Newsletter', 'type' => 'email']);
            foreach (range(1, $subscribers) as $i) {
                Subscriber::create([
                    'user_id' => $user->id, 'email' => "reader{$i}-{$user->id}@example.com",
                    'status' => 'active', 'is_active_global' => true,
                ])->contactLists()->attach($list->id, ['status' => 'active', 'subscribed_at' => now()]);
            }
        }

        return $user;
    }

    private function digestsSentTo(string $chatId): array
    {
        return array_values(array_filter(
            $this->sent,
            fn (array $message) => $message['chat_id'] === $chatId && str_contains($message['text'], 'Brain Weekly Digest'),
        ));
    }

    private function ranFor(User $user): bool
    {
        return AiBrainSettings::getForUser($user->id)->last_cron_run_at !== null;
    }

    public function test_every_account_gets_its_digest_in_one_run(): void
    {
        $first = $this->account('111', subscribers: 20);
        $second = $this->account('222', subscribers: 20);

        $this->artisan('brain:run-cron')->assertSuccessful();

        $this->assertTrue($this->ranFor($first));
        $this->assertTrue($this->ranFor($second));
        $this->assertCount(1, $this->digestsSentTo('111'));
        $this->assertCount(1, $this->digestsSentTo('222'));
    }

    public function test_the_digest_goes_out_on_a_run_that_finds_no_tasks(): void
    {
        // No subscribers, no CRM, no AI integration: the run has nothing to suggest
        $user = $this->account('333');

        $this->artisan('brain:run-cron')->assertSuccessful();

        $run = AiBrainActivityLog::where('user_id', $user->id)->where('event_type', 'cron_run')->sole();
        $this->assertSame(0, $run->metadata['eligible_count']);

        // The run still reports the cycle, and the week's digest is due all the same
        $this->assertCount(1, array_filter($this->sent, fn (array $message) => str_contains($message['text'], 'Brain CRON Report')));
        $this->assertCount(1, $this->digestsSentTo('333'));
        $this->assertSame(1, AiBrainActivityLog::where('user_id', $user->id)->where('event_type', 'weekly_digest')->count());
    }

    public function test_a_digest_that_breaks_for_one_account_does_not_stop_the_run(): void
    {
        $first = $this->account('111', subscribers: 20);
        $second = $this->account('222', subscribers: 20);

        // An Error, not an Exception: what a wrong argument type or a missing method raises
        $this->mock(WeeklyDigestService::class, function ($digest) {
            $digest->shouldReceive('shouldSendDigest')->andReturn(true);
            $digest->shouldReceive('generateDigest')->andThrow(new \TypeError('digest broke'));
        });

        $this->artisan('brain:run-cron')->assertSuccessful();

        $this->assertTrue($this->ranFor($first));
        $this->assertTrue($this->ranFor($second));
        $this->assertSame(2, AiBrainActivityLog::where('event_type', 'cron_task_skipped')->distinct()->count('user_id'));
    }
}

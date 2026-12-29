<?php

namespace Tests\Feature\Brain\Attachments;

use App\Jobs\ProcessTelegramAlbum;
use App\Models\AiBrainSettings;
use App\Models\BrainAttachment;
use App\Models\Setting;
use App\Models\User;
use App\Services\Brain\AgentOrchestrator;
use App\Services\Brain\Telegram\TelegramBotService;
use App\Services\Brain\VoiceTranscriptionService;
use ArrayObject;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Support\Facades\Storage;
use Mockery;
use RuntimeException;
use Tests\Feature\Concerns\ActivatesGold;
use Tests\TestCase;

/** The Telegram bot takes photos, PDF documents and albums. */
class TelegramFilesTest extends TestCase
{
    use ActivatesGold;
    use RefreshDatabase;

    private const BOT = '111:shared-bot-token';

    private const CHAT = '1001';

    private const FAILURE = '❌ An error occurred. Please try again.';

    private User $user;

    /** @var list<Request> requests to the fake Telegram */
    private array $sent = [];

    /** @var array<string, string> file id => the bytes the file host answers */
    private array $files = [];

    /** @var ?string how the download fails: a status of the file host or of getFile, or a lost connection */
    private ?string $broken = null;

    /** @var list<array{message: string, channel: string, forceNew: bool, ids: list<int>}> what Brain was asked */
    private array $asked = [];

    /** @var list<string> notices of the next answers, as language keys */
    private array $noticeKeys = [];

    /** Whether sendMessage and answerCallbackQuery lose their connection */
    private bool $sendLost = false;

    private int $messageId = 0;

    private string $answer = 'It is a red car.';

    /** @var list<int> statuses of the next sendMessage requests; 200 when there are none left */
    private array $sendStatuses = [];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->activateGold();
        config(['services.telegram.bot_token' => self::BOT, 'netsendo.brain_attachments.enabled' => true]);

        Http::preventStrayRequests();
        Http::fake(fn (Request $request) => $this->telegram($request));

        $this->user = User::factory()->create(['locale' => 'en']);
        $this->speak('en');
        $this->brain();
    }

    public function test_a_photo_with_a_caption_goes_to_brain_with_the_file(): void
    {
        $this->files = ['small' => 'not this one', 'big' => $this->fixture('photo.jpg')];

        $this->receive([
            'photo' => [['file_id' => 'small', 'file_size' => 100], ['file_id' => 'big', 'file_size' => 900]],
            'caption' => 'What is this?',
        ]);

        $file = BrainAttachment::sole();
        $this->assertSame([$this->user->id, 'telegram', 'image', 'photo.jpg'], [$file->user_id, $file->channel, $file->kind, $file->original_name]);
        $this->assertSame([['message' => 'What is this?', 'channel' => 'telegram', 'forceNew' => false, 'ids' => [$file->id]]], $this->asked);
        $this->assertSame(['It is a red car.'], $this->texts());
        $this->assertSame(['typing'], array_unique($this->actions()));
    }

    public function test_a_photo_without_a_caption_is_not_dropped(): void
    {
        $this->files = ['a' => $this->fixture('photo.jpg')];

        $this->receive($this->photo('a'));

        $this->assertSame([''], array_column($this->asked, 'message'));
        $this->assertSame(['It is a red car.'], $this->texts());
    }

    public function test_a_pdf_document_is_read(): void
    {
        $this->files = ['doc' => $this->fixture('three-pages.pdf')];

        $this->receive($this->document('doc', 'offer.pdf', 'application/pdf'));

        $file = BrainAttachment::sole();
        $this->assertSame(['pdf', 'offer.pdf', 3], [$file->kind, $file->original_name, $file->pages]);
        $this->assertSame([[$file->id]], array_column($this->asked, 'ids'));
    }

    public function test_a_picture_sent_as_a_file_is_read(): void
    {
        $this->files = ['doc' => $this->fixture('alpha.png')];

        $this->receive($this->document('doc', 'logo.png', 'image/png'));

        $this->assertSame(['image'], BrainAttachment::pluck('kind')->all());
        $this->assertCount(1, $this->asked);
    }

    public function test_a_document_that_only_claims_to_be_a_pdf_is_refused(): void
    {
        $this->files = ['doc' => $this->fixture('page.html')];
        $before = $this->temporaryFiles();

        $this->receive($this->document('doc', 'offer.pdf', 'application/pdf'));

        $this->assertSame([__('brain.attachments.rejected.unsupported')], $this->texts());
        $this->assertSame(0, BrainAttachment::count());
        $this->assertSame([], $this->asked);
        $this->assertSame([], array_diff($this->temporaryFiles(), $before));
    }

    public function test_a_document_of_another_type_is_refused_without_download(): void
    {
        $this->receive($this->document('doc', 'offer.zip', 'application/zip'));

        $this->assertSame([__('brain.attachments.rejected.unsupported')], $this->texts());
        $this->assertSame([], $this->downloads());
    }

    public function test_what_the_store_refuses_is_answered_with_its_sentence(): void
    {
        config(['netsendo.brain_attachments.enabled' => false]);
        $this->files = ['a' => $this->fixture('photo.jpg')];

        $this->receive($this->photo('a'));

        $this->assertSame([__('brain.attachments.rejected.disabled')], $this->texts());
        $this->assertSame([], $this->asked);
    }

    public function test_a_file_over_twenty_megabytes_is_answered_without_download(): void
    {
        $this->receive($this->document('doc', 'big.pdf', 'application/pdf', 20 * 1024 * 1024 + 1));

        $this->assertSame([__('brain.attachments.telegram_too_large')], $this->texts());
        $this->assertSame([], $this->downloads());
    }

    public function test_what_arrives_is_measured_too(): void
    {
        $this->files = ['a' => '%PDF-'.str_repeat('0', 20 * 1024 * 1024)];
        $before = $this->temporaryFiles();

        $this->receive($this->document('a', 'big.pdf', 'application/pdf', 100));

        $this->assertSame([__('brain.attachments.telegram_too_large')], $this->texts());
        $this->assertSame(0, BrainAttachment::count());
        $this->assertSame([], array_diff($this->temporaryFiles(), $before));
    }

    public function test_other_kinds_get_a_short_answer(): void
    {
        $this->receive(['sticker' => ['file_id' => 's']]);
        $this->receive(['video' => ['file_id' => 'v'], 'caption' => 'look']);
        // Telegram describes a GIF as a document too
        $this->receive(['animation' => ['file_id' => 'g']] + $this->document('g', 'g.mp4', 'video/mp4'));
        $this->receive(['location' => ['latitude' => 1, 'longitude' => 2]]);

        $this->assertSame(array_fill(0, 4, __('brain.attachments.telegram_unsupported')), $this->texts());
        $this->assertSame([], $this->downloads());
        $this->assertSame([], $this->asked);
    }

    public function test_an_unlinked_chat_gets_the_same_answer_and_nothing_is_downloaded(): void
    {
        $this->receive($this->photo('a'), '9999');

        $this->assertStringContainsString('Your Telegram account is not linked to NetSendo', $this->texts('9999')[0]);
        $this->assertSame([], $this->downloads());
    }

    public function test_without_gold_the_bot_still_only_sends_the_notice(): void
    {
        Setting::whereIn('key', ['license_key', 'license_plan'])->delete();

        $this->receive($this->photo('a'));

        $this->assertCount(1, $this->texts());
        $this->assertStringContainsString('GOLD', $this->texts()[0]);
        $this->assertSame([], $this->downloads());
        $this->assertSame([], $this->actions());
        $this->assertSame(0, BrainAttachment::count());
    }

    public function test_an_album_becomes_one_message(): void
    {
        Queue::fake();
        $this->files = ['a' => $this->fixture('photo.jpg'), 'b' => $this->fixture('alpha.png'), 'c' => $this->fixture('picture.webp')];

        $this->receive($this->photo('a') + ['media_group_id' => 'g1']);
        $this->receive($this->photo('b') + ['media_group_id' => 'g1', 'caption' => 'Compare them']);
        $this->receive($this->photo('c') + ['media_group_id' => 'g1', 'caption' => 'A later caption']);

        Queue::assertPushed(ProcessTelegramAlbum::class, 1);
        Queue::assertPushed(fn (ProcessTelegramAlbum $job) => $job->delay !== null && $job->tries === 1 && $job->timeout === 300);
        $this->assertSame([], $this->asked);
        $this->assertSame([], $this->texts());

        $this->runAlbum('g1');
        $this->runAlbum('g1');

        $this->assertCount(1, $this->asked);
        $this->assertSame('Compare them', $this->asked[0]['message']);
        $this->assertSame(BrainAttachment::orderBy('id')->pluck('id')->all(), $this->asked[0]['ids']);
        $this->assertSame(['It is a red car.'], $this->texts());

        // A part that comes after the album was taken starts a new one
        $this->receive($this->photo('a') + ['media_group_id' => 'g1']);
        Queue::assertPushed(ProcessTelegramAlbum::class, 2);
    }

    public function test_a_refused_part_keeps_the_albums_caption(): void
    {
        Queue::fake();
        $this->files = ['a' => $this->fixture('photo.jpg'), 'bad' => $this->fixture('page.html')];

        $this->receive($this->document('bad', 'x.pdf', 'application/pdf') + ['media_group_id' => 'g8', 'caption' => 'What do you think?']);
        Queue::assertNothingPushed();
        $this->receive($this->photo('a') + ['media_group_id' => 'g8']);
        Queue::assertPushed(ProcessTelegramAlbum::class, 1);
        $this->runAlbum('g8');

        $this->assertSame(['What do you think?'], array_column($this->asked, 'message'));
        $this->assertSame([[BrainAttachment::sole()->id]], array_column($this->asked, 'ids'));
    }

    public function test_the_caption_of_an_unreadable_part_is_kept_too(): void
    {
        config(['queue.default' => 'sync']);
        $this->files = ['a' => $this->fixture('photo.jpg')];

        $this->receive(['video' => ['file_id' => 'v'], 'media_group_id' => 'g9', 'caption' => 'And these?']);
        $this->receive($this->photo('a') + ['media_group_id' => 'g9']);

        $this->assertSame(['And these?'], array_column($this->asked, 'message'));
    }

    public function test_an_album_with_every_part_refused_asks_brain_nothing(): void
    {
        Queue::fake();
        $this->files = ['bad' => $this->fixture('page.html')];

        $this->receive($this->document('bad', 'x.pdf', 'application/pdf') + ['media_group_id' => 'g10', 'caption' => 'Read it']);
        $this->receive($this->document('bad', 'y.pdf', 'application/pdf') + ['media_group_id' => 'g10']);
        $this->runAlbum('g10');

        Queue::assertNothingPushed();
        $this->assertSame([], $this->asked);
        $this->assertSame(array_fill(0, 2, __('brain.attachments.rejected.unsupported')), $this->texts());
    }

    public function test_a_part_that_cannot_be_collected_is_answered(): void
    {
        Queue::fake();
        $this->freezeTime();
        Sleep::fake(syncWithCarbon: true);
        $this->files = ['a' => $this->fixture('photo.jpg')];
        Cache::lock('brain:tg-album:'.self::CHAT.':g11:lock', 60)->get();

        $this->receive($this->photo('a') + ['media_group_id' => 'g11']);

        $this->assertSame([self::FAILURE], $this->texts());
        Queue::assertNothingPushed();
    }

    public function test_an_album_that_cannot_be_queued_is_answered_and_forgotten(): void
    {
        config(['queue.default' => 'no-such-connection']);
        $this->files = ['a' => $this->fixture('photo.jpg')];

        $this->receive($this->photo('a') + ['media_group_id' => 'g12']);

        $this->assertSame([self::FAILURE], $this->texts());
        $this->assertNull(Cache::get('brain:tg-album:'.self::CHAT.':g12'));

        Queue::fake();
        $this->receive($this->photo('a') + ['media_group_id' => 'g12']);
        Queue::assertPushed(ProcessTelegramAlbum::class, 1);
    }

    public function test_an_album_over_the_limit_takes_the_first_five_and_says_so(): void
    {
        Queue::fake();
        $this->files = ['a' => $this->fixture('photo.jpg')];

        foreach (range(1, 6) as $part) {
            $this->receive($this->photo('a') + ['media_group_id' => 'g2']);
        }
        $this->runAlbum('g2');

        $this->assertSame(BrainAttachment::orderBy('id')->limit(5)->pluck('id')->all(), $this->asked[0]['ids']);
        $this->assertSame(['It is a red car.'."\n".__('brain.attachments.rejected.too_many_files', ['max' => 5])], $this->texts());
    }

    public function test_a_refused_part_of_an_album_is_answered_and_the_rest_goes_through(): void
    {
        Queue::fake();
        $this->files = ['a' => $this->fixture('photo.jpg'), 'bad' => $this->fixture('page.html')];

        $this->receive($this->document('bad', 'x.pdf', 'application/pdf') + ['media_group_id' => 'g3']);
        $this->receive($this->photo('a') + ['media_group_id' => 'g3']);

        $this->assertSame([__('brain.attachments.rejected.unsupported')], $this->texts());

        $this->runAlbum('g3');

        $this->assertSame([[BrainAttachment::sole()->id]], array_column($this->asked, 'ids'));
    }

    public function test_an_album_on_a_queue_that_ignores_delays_loses_nothing(): void
    {
        config(['queue.default' => 'sync']);
        $this->files = ['a' => $this->fixture('photo.jpg')];

        $this->receive($this->photo('a') + ['media_group_id' => 'g4']);
        $this->receive($this->photo('a') + ['media_group_id' => 'g4']);

        $this->assertSame(BrainAttachment::orderBy('id')->pluck('id')->all(), array_merge(...array_column($this->asked, 'ids')));
        $this->assertCount(2, $this->asked);
        $this->assertCount(2, $this->texts());
        $this->assertNull(Cache::get('brain:tg-album:'.self::CHAT.':g4'));
    }

    public function test_the_album_job_speaks_the_users_language(): void
    {
        Queue::fake();
        $this->speak('pl');
        $this->noticeKeys = ['brain.attachments.notice_no_pictures'];
        $this->files = ['a' => $this->fixture('photo.jpg'), 'bad' => $this->fixture('page.html')];

        $this->receive($this->photo('a') + ['media_group_id' => 'g5']);
        App::setLocale('en');
        $this->runAlbum('g5');

        $this->assertSame(["It is a red car.\n".__('brain.attachments.notice_no_pictures', [], 'pl')], $this->texts());
        $this->assertSame('en', App::getLocale());

        $this->receive($this->document('bad', 'x.pdf', 'application/pdf'));
        $this->assertSame(__('brain.attachments.rejected.unsupported', [], 'pl'), last($this->texts()));
    }

    public function test_the_same_update_twice_is_worked_on_once(): void
    {
        $this->files = ['a' => $this->fixture('photo.jpg')];
        $message = $this->photo('a') + ['message_id' => 77];

        $this->receive($message);
        $this->receive($message);

        $this->assertCount(1, $this->asked);
        $this->assertCount(1, $this->texts());
        $this->assertSame(1, BrainAttachment::count());
    }

    public function test_notices_follow_the_answer(): void
    {
        $this->noticeKeys = ['brain.attachments.notice_no_pictures', 'brain.attachments.notice_file_missing'];
        $this->files = ['a' => $this->fixture('photo.jpg')];

        $this->receive($this->photo('a'));

        // A file name must not break Telegram's Markdown
        $this->assertSame([implode("\n", [
            'It is a red car.',
            __('brain.attachments.notice_no_pictures'),
            'my\_new\*file.pdf is no longer available.',
        ])], $this->texts());
    }

    public function test_a_new_conversation_is_started_when_it_was_asked_for(): void
    {
        Cache::put('telegram_force_new:'.self::CHAT, true, 60);
        $this->files = ['a' => $this->fixture('photo.jpg')];

        $this->receive($this->photo('a'));

        $this->assertTrue($this->asked[0]['forceNew']);
        $this->assertSame(['🆕 '.__('brain.telegram_new_conversation_started'), 'It is a red car.'], $this->texts());
    }

    public function test_a_failure_of_brain_is_answered_as_for_a_text_message(): void
    {
        $this->app->instance(AgentOrchestrator::class, Mockery::mock(AgentOrchestrator::class, function ($mock) {
            $mock->shouldReceive('processMessage')->andThrow(new RuntimeException('boom'));
        }));
        $this->files = ['a' => $this->fixture('photo.jpg')];

        $this->receive($this->photo('a'));
        config(['queue.default' => 'sync']);
        $this->receive($this->photo('a') + ['media_group_id' => 'g6']);

        $this->assertSame([self::FAILURE, self::FAILURE], $this->texts());
        $this->assertSame(2, BrainAttachment::count());
    }

    public function test_an_album_job_that_ran_out_of_time_is_answered(): void
    {
        $job = new ProcessTelegramAlbum(self::CHAT, 'g7');

        // A second worker may give up on a job the first one is still working on
        $job->failed(new MaxAttemptsExceededException);
        $this->assertSame([], $this->texts());

        $job->failed(new TimeoutExceededException);
        $this->assertSame([self::FAILURE], $this->texts());
    }

    public function test_the_download_address_is_not_logged(): void
    {
        $logged = [];
        Event::listen(function (MessageLogged $log) use (&$logged) {
            $logged[] = $log->message.' '.json_encode($log->context);
        });
        $before = $this->temporaryFiles();

        foreach (['404', 'lost', 'getFile lost'] as $broken) {
            $this->broken = $broken;
            $this->receive($this->photo('a'));
        }

        $this->assertSame(array_fill(0, 3, __('brain.attachments.telegram_download_failed')), $this->texts());
        $this->assertNotSame([], $logged);
        $this->assertStringNotContainsString(self::BOT, implode("\n", $logged));
        $this->assertStringNotContainsString(self::BOT, implode("\n", $this->texts()));
        $this->assertSame(0, BrainAttachment::count());
        $this->assertSame([], array_diff($this->temporaryFiles(), $before));
    }

    public function test_an_answer_without_notices_is_sent_as_it_is(): void
    {
        $this->receive(['text' => 'Hello']);

        $this->assertSame(['It is a red car.'], $this->texts());
        $this->assertSame(['chat_id', 'text', 'disable_web_page_preview', 'parse_mode', 'reply_markup'], array_keys(last($this->sent)->data()));
    }

    public function test_a_long_answer_comes_in_parts(): void
    {
        // Lines of 90 characters: a line break is never far from the end of a part
        $lines = array_map(fn (int $line) => mb_str_pad("Line {$line}", 89, ' ż'), range(1, 100));
        $this->answer = implode("\n", $lines);

        $this->receive(['text' => 'Hello']);

        $parts = $this->texts();
        $this->assertCount(3, $parts);
        $this->assertLessThanOrEqual(4000, max(array_map(mb_strlen(...), $parts)));
        $this->assertSame($this->answer, implode("\n", $parts));
        $messages = $this->messages();
        $this->assertSame([false, false, true], array_map(fn (Request $request) => isset($request['reply_markup']), $messages));
        $this->assertSame(['Markdown'], array_values(array_unique(array_map(fn (Request $request) => $request['parse_mode'], $messages))));
    }

    public function test_a_long_answer_without_line_breaks_is_cut_at_a_space_or_anywhere(): void
    {
        $this->answer = str_repeat('word ', 1000).'end';
        $this->receive(['text' => 'Hello']);
        $this->assertSame([799 * 5 + 4, 5003 - 4000], array_map(mb_strlen(...), $this->texts()));
        $this->assertSame($this->answer, implode(' ', $this->texts()));

        $this->sent = [];
        $this->answer = str_repeat('ż', 4001);
        $this->receive(['text' => 'Hello']);
        $this->assertSame([str_repeat('ż', 4000), 'ż'], $this->texts());

        $this->sent = [];
        $this->answer = str_repeat('ż', 4000);
        $this->receive(['text' => 'Hello']);
        $this->assertSame([$this->answer], $this->texts());
    }

    public function test_an_answer_telegram_cannot_parse_is_sent_as_plain_text(): void
    {
        $logged = $this->recordLog();
        $this->answer = 'The total of Faktura_VAT.pdf is 120.';
        $this->noticeKeys = ['brain.attachments.notice_file_missing'];
        $this->sendStatuses = [400];

        $this->receive(['text' => 'How much is it?']);

        [$first, $second] = $this->messages();
        $this->assertSame("The total of Faktura_VAT.pdf is 120.\nmy\_new\*file.pdf is no longer available.", $first['text']);
        $this->assertSame("The total of Faktura_VAT.pdf is 120.\nmy_new*file.pdf is no longer available.", $second['text']);
        $this->assertArrayNotHasKey('parse_mode', $second->data());
        $this->assertSame($first['reply_markup'], $second['reply_markup']);
        $this->assertCount(2, $this->messages());
        $this->assertStringNotContainsString('sendMessage failed', implode("\n", $logged->getArrayCopy()));
    }

    public function test_only_a_refusal_is_sent_again_and_only_once(): void
    {
        $logged = $this->recordLog();

        $this->sendStatuses = [400, 400];
        $this->receive(['text' => 'Hello']);
        $this->assertCount(2, $this->messages());
        $this->assertStringContainsString('Telegram sendMessage failed', implode("\n", $logged->getArrayCopy()));

        foreach ([429, 500] as $status) {
            $this->sent = [];
            $this->sendStatuses = [$status];
            $this->receive(['text' => 'Hello']);
            $this->assertCount(1, $this->messages());
        }

        // A text without a parse mode has nothing to leave out
        $this->sent = [];
        $this->sendStatuses = [400];
        app(TelegramBotService::class)->sendMessage(self::CHAT, 'Hello', parseMode: null);
        $this->assertCount(1, $this->messages());
    }

    public function test_notices_follow_the_answer_to_a_text(): void
    {
        $this->noticeKeys = ['brain.attachments.notice_file_missing'];

        $this->receive(['text' => 'And the second page?']);

        $this->assertSame(["It is a red car.\nmy\_new\*file.pdf is no longer available."], $this->texts());
    }

    public function test_notices_follow_the_answer_to_a_voice_message(): void
    {
        $this->noticeKeys = ['brain.attachments.notice_no_pictures'];
        $this->mock(VoiceTranscriptionService::class)->shouldReceive('transcribeFromUrl')->andReturn('And the second page?');

        $this->receive(['voice' => ['file_id' => 'v']]);

        $this->assertSame("It is a red car.\n".__('brain.attachments.notice_no_pictures'), last($this->texts()));
    }

    public function test_a_failed_voice_download_does_not_log_the_address(): void
    {
        $logged = $this->recordLog();
        $this->broken = 'lost';

        $this->receive(['voice' => ['file_id' => 'v']]);

        $this->assertStringContainsString('Telegram voice message processing failed', implode("\n", $logged->getArrayCopy()));
        $this->assertStringNotContainsString(self::BOT, implode("\n", $logged->getArrayCopy()));
        $this->assertSame('❌ Could not transcribe the voice message. Make sure OpenAI integration is configured.', last($this->texts()));
    }

    public function test_a_lost_connection_to_the_api_does_not_log_the_address(): void
    {
        $logged = $this->recordLog();
        $this->sendLost = true;
        $this->broken = 'getFile lost';

        $this->receive($this->photo('a'));
        $this->postJson('/api/telegram/webhook', ['update_id' => 2, 'callback_query' => [
            'id' => 'cb', 'data' => 'new_conversation', 'message' => ['chat' => ['id' => (int) self::CHAT]],
        ]], [TelegramBotService::SECRET_HEADER => TelegramBotService::webhookSecret(self::BOT)])->assertOk();
        $answer = app(TelegramBotService::class)->setWebhook('https://mail.example.com', $this->user);

        $all = implode("\n", $logged->getArrayCopy());
        $this->assertStringContainsString('Telegram API error', $all);
        $this->assertStringContainsString('Telegram getFile failed', $all);
        $this->assertStringNotContainsString(self::BOT, $all);
        $this->assertFalse($answer['ok']);
        $this->assertStringNotContainsString(self::BOT, json_encode($answer));
    }

    private function recordLog(): ArrayObject
    {
        $logged = new ArrayObject;
        Event::listen(function (MessageLogged $log) use ($logged) {
            $logged[] = $log->message.' '.json_encode($log->context);
        });

        return $logged;
    }

    private function telegram(Request $request)
    {
        $this->sent[] = $request;
        $url = $request->url();

        if (str_contains($url, '/getFile')) {
            if ($this->broken === 'getFile lost') {
                throw new ConnectionException("cURL error 28: timed out for {$url}");
            }

            return Http::response(['ok' => true, 'result' => ['file_path' => 'files/'.$request['file_id']]]);
        }

        if ($this->sendLost) {
            throw new ConnectionException("cURL error 7: no connection to {$url}");
        }

        if (str_contains($url, '/file/bot')) {
            if ($this->broken === 'lost') {
                throw new ConnectionException("cURL error 28: timed out for {$url}");
            }

            return $this->broken === '404'
                ? Http::response('Not Found', 404)
                : Http::response($this->files[basename($url)] ?? '');
        }

        if (str_ends_with($url, '/sendMessage') && ($status = array_shift($this->sendStatuses) ?? 200) !== 200) {
            return Http::response(['ok' => false, 'error_code' => $status, 'description' => 'Refused'], $status);
        }

        return Http::response(['ok' => true, 'result' => true]);
    }

    /** Brain answers without a model and remembers what it was asked */
    private function brain(): void
    {
        $this->app->instance(AgentOrchestrator::class, Mockery::mock(AgentOrchestrator::class, function ($mock) {
            $mock->shouldReceive('processMessage')->andReturnUsing(
                function (string $message, User $user, string $channel = 'web', ?int $conversationId = null, bool $forceNew = false, array $attachmentIds = []) {
                    $this->asked[] = ['message' => $message, 'channel' => $channel, 'forceNew' => $forceNew, 'ids' => $attachmentIds];

                    return [
                        'type' => 'message',
                        'message' => $this->answer,
                        'notices' => array_map(fn (string $key) => __($key, ['name' => 'my_new*file.pdf']), $this->noticeKeys),
                    ];
                }
            );
        }));
    }

    private function speak(string $language): void
    {
        AiBrainSettings::getForUser($this->user->id)->update([
            'telegram_chat_id' => self::CHAT, 'telegram_linked_at' => now(), 'preferred_language' => $language,
        ]);
    }

    private function photo(string $fileId): array
    {
        return ['photo' => [['file_id' => $fileId, 'file_size' => 100]]];
    }

    private function document(string $fileId, string $name, string $type, int $size = 100): array
    {
        return ['document' => ['file_id' => $fileId, 'file_name' => $name, 'mime_type' => $type, 'file_size' => $size]];
    }

    private function receive(array $message, string $chatId = self::CHAT): void
    {
        $message += ['message_id' => ++$this->messageId, 'chat' => ['id' => (int) $chatId]];

        $this->postJson('/api/telegram/webhook', ['update_id' => 1, 'message' => $message], [
            TelegramBotService::SECRET_HEADER => TelegramBotService::webhookSecret(self::BOT),
        ])->assertOk();
    }

    private function runAlbum(string $group): void
    {
        (new ProcessTelegramAlbum(self::CHAT, $group))->handle(app(TelegramBotService::class));
    }

    /** @return list<string> texts the bot sent to a chat */
    private function texts(string $chatId = self::CHAT): array
    {
        return collect($this->sent)
            ->filter(fn (Request $r) => str_ends_with($r->url(), '/sendMessage') && (string) $r['chat_id'] === $chatId)
            ->map(fn (Request $r) => $r['text'])->values()->all();
    }

    /** @return list<Request> */
    private function messages(): array
    {
        return array_values(array_filter($this->sent, fn (Request $request) => str_ends_with($request->url(), '/sendMessage')));
    }

    private function actions(): array
    {
        return collect($this->sent)
            ->filter(fn (Request $r) => str_ends_with($r->url(), '/sendChatAction'))
            ->map(fn (Request $r) => $r['action'])->values()->all();
    }

    private function downloads(): array
    {
        return array_values(array_filter($this->sent, fn (Request $r) => str_contains($r->url(), '/getFile') || str_contains($r->url(), '/file/bot')));
    }

    private function temporaryFiles(): array
    {
        return glob(sys_get_temp_dir().'/tg-file-*');
    }

    private function fixture(string $name): string
    {
        return file_get_contents(base_path('tests/Fixtures/brain-attachments/'.$name));
    }
}

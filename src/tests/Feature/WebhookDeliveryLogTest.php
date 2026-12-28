<?php

namespace Tests\Feature;

use App\Jobs\DispatchListWebhookJob;
use App\Jobs\DispatchWebhookJob;
use App\Models\ContactList;
use App\Models\User;
use App\Models\Webhook;
use App\Models\WebhookLog;
use App\Services\WebhookDispatcher;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/**
 * The endpoint's answer was cut at 1000 bytes, which can split a letter. MySQL
 * refused the log row, the delivery counted as failed, the second log row was
 * refused too, and the exception made the queue send the event again.
 *
 * SQLite stores broken text without a word, so these tests check what is
 * written and refuse the row themselves where a refusal matters. The file also
 * passes with DB_CONNECTION=mysql.
 */
class WebhookDeliveryLogTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://hooks.example.com/netsendo';

    private User $user;

    private ?Webhook $webhook = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
    }

    public static function senders(): array
    {
        return [
            'account webhook' => ['account'],
            'list webhook' => ['list'],
        ];
    }

    /**
     * Runs the queued job once, as a worker does. An exception that leaves it
     * is what makes the queue send the event again.
     */
    private function deliver(string $sender, string $url = self::URL): void
    {
        if ($sender === 'account') {
            $this->webhook = Webhook::create([
                'user_id' => $this->user->id,
                'name' => 'Hook',
                'url' => $url,
                'events' => ['subscriber.created'],
                'is_active' => true,
            ]);
            $job = new DispatchWebhookJob($this->webhook->id, 'subscriber.created', ['id' => 7]);
        } else {
            $list = ContactList::factory()->create([
                'user_id' => $this->user->id,
                'webhook_url' => $url,
                'webhook_events' => ['subscriber.created'],
            ]);
            $job = new DispatchListWebhookJob($list->id, 'subscriber.created', ['id' => 7]);
        }

        $job->handle(app(WebhookDispatcher::class));
    }

    /** A text whose 1000th byte falls in the middle of a letter */
    private function longPolishAnswer(): string
    {
        $answer = 'Przyjęto. ' . str_repeat('Zażółć gęślą jaźń. ', 200);
        while (mb_check_encoding(substr($answer, 0, 1000), 'UTF-8')) {
            $answer = '.' . $answer;
        }

        return $answer;
    }

    private function refuseLogRows(): void
    {
        WebhookLog::creating(fn () => throw new RuntimeException('the row was refused'));
    }

    private function assertAccountWebhook(int $failures, bool $triggered): void
    {
        if ($this->webhook) {
            $this->webhook->refresh();
            $this->assertSame($failures, $this->webhook->failure_count);
            $this->assertSame($triggered, $this->webhook->last_triggered_at !== null);
        }
    }

    // ===== what the log holds =====

    #[DataProvider('senders')]
    public function test_a_long_polish_answer_is_logged_as_a_success_with_whole_letters(string $sender): void
    {
        $answer = $this->longPolishAnswer();
        Http::fake(['*' => Http::response($answer)]);

        $this->deliver($sender);

        Http::assertSentCount(1);
        $log = WebhookLog::sole();
        $this->assertSame('success', $log->status);
        $this->assertSame(200, $log->response_code);
        $this->assertNull($log->error_message);
        $this->assertSame(mb_substr($answer, 0, 1000), $log->response_body);
        $this->assertAccountWebhook(failures: 0, triggered: true);
    }

    #[DataProvider('senders')]
    public function test_a_failed_delivery_keeps_the_start_of_a_long_polish_answer(string $sender): void
    {
        $answer = $this->longPolishAnswer();
        Http::fake(['*' => Http::response($answer, 500)]);

        $this->deliver($sender);

        Http::assertSentCount(1);
        $log = WebhookLog::sole();
        $this->assertSame('failed', $log->status);
        $this->assertSame(500, $log->response_code);
        $this->assertSame('Non-success HTTP status', $log->error_message);
        $this->assertSame(mb_substr($answer, 0, 1000), $log->response_body);
        $this->assertAccountWebhook(failures: 1, triggered: false);
    }

    #[DataProvider('senders')]
    public function test_an_answer_that_is_not_utf8_is_logged_readably(string $sender): void
    {
        Http::fake(['*' => Http::response(mb_convert_encoding('Zamówienie przyjęte', 'ISO-8859-2', 'UTF-8'))]);

        $this->deliver($sender);

        Http::assertSentCount(1);
        $log = WebhookLog::sole();
        $this->assertSame('success', $log->status);
        $this->assertSame('Zam?wienie przyj?te', $log->response_body);
    }

    #[DataProvider('senders')]
    public function test_a_connection_error_is_logged_without_broken_bytes(string $sender): void
    {
        Http::fake(fn () => throw new ConnectionException('Could not connect: ' . substr('połą', 0, 5)));

        $this->deliver($sender);

        $log = WebhookLog::sole();
        $this->assertSame('failed', $log->status);
        $this->assertSame('Could not connect: poł?', $log->error_message);
        $this->assertAccountWebhook(failures: 1, triggered: false);
    }

    /**
     * An account webhook's address may have 2048 characters, the log's 500.
     */
    public function test_an_address_longer_than_the_log_holds_is_cut_in_the_log_only(): void
    {
        Http::fake(['*' => Http::response('ok')]);
        $url = self::URL . '?token=' . str_repeat('t', 800);

        $this->deliver('account', $url);

        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->url() === $url);
        $log = WebhookLog::sole();
        $this->assertSame('success', $log->status);
        $this->assertSame(substr($url, 0, 500), $log->url);
    }

    // ===== a log that cannot be written =====

    #[DataProvider('senders')]
    public function test_a_delivered_webhook_stays_delivered_when_the_log_row_is_refused(string $sender): void
    {
        Http::fake(['*' => Http::response('ok')]);
        $this->refuseLogRows();

        $this->deliver($sender);

        Http::assertSentCount(1);
        $this->assertAccountWebhook(failures: 0, triggered: true);
    }

    #[DataProvider('senders')]
    public function test_a_failed_webhook_counts_once_when_the_log_row_is_refused(string $sender): void
    {
        Http::fake(['*' => Http::response('no', 500)]);
        $this->refuseLogRows();

        $this->deliver($sender);

        Http::assertSentCount(1);
        $this->assertAccountWebhook(failures: 1, triggered: false);
    }

    #[DataProvider('senders')]
    public function test_a_connection_error_does_not_leave_the_job_when_the_log_row_is_refused(string $sender): void
    {
        Http::fake(fn () => throw new ConnectionException('Could not connect'));
        $this->refuseLogRows();

        $this->deliver($sender);

        $this->assertSame(0, WebhookLog::count());
        $this->assertAccountWebhook(failures: 1, triggered: false);
    }

    /**
     * The database's message quotes the refused row, payload included.
     */
    #[DataProvider('senders')]
    public function test_a_refused_log_row_is_reported_without_the_subscribers_data(string $sender): void
    {
        Http::fake(['*' => Http::response('ok')]);
        WebhookLog::creating(fn () => throw new QueryException(
            'mysql',
            'insert into `webhook_logs` (`payload`) values (?)',
            ['{"email":"jan@example.com"}'],
            new RuntimeException('1406 Data too long'),
        ));
        Log::spy();

        $this->deliver($sender);

        Log::shouldHaveReceived('error')
            ->once()
            ->with('Webhook delivery could not be recorded', ['error' => '1406 Data too long']);
    }

    /**
     * Two workers that deliver to the same webhook can deadlock on its row.
     */
    public function test_a_delivered_webhook_is_logged_as_a_success_when_its_own_row_cannot_be_updated(): void
    {
        Http::fake(['*' => Http::response('ok')]);
        Webhook::updating(fn () => throw new RuntimeException('deadlock'));

        $this->deliver('account');

        Http::assertSentCount(1);
        $this->assertSame('success', WebhookLog::sole()->status);
    }

    public function test_the_panel_reports_a_delivered_test_webhook_as_sent_when_the_log_row_is_refused(): void
    {
        Http::fake(['*' => Http::response('ok')]);
        $this->deliver('account');
        $this->refuseLogRows();

        $this->assertTrue(app(WebhookDispatcher::class)->sendTest($this->webhook)['success']);
    }
}

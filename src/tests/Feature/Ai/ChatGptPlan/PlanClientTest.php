<?php

namespace Tests\Feature\Ai\ChatGptPlan;

use App\Models\AiIntegration;
use App\Models\Notification;
use App\Models\User;
use App\Services\AI\ChatGptPlan\PlanClient;
use App\Services\AI\ChatGptPlan\PlanException;
use App\Services\AI\ChatGptPlan\PlanLimitReached;
use App\Services\AI\ChatGptPlan\PlanModels;
use App\Services\AI\ChatGptPlan\PlanRefused;
use App\Services\AI\ChatGptPlan\PlanSignInRequired;
use App\Services\AI\ChatGptPlan\PlanTokens;
use App\Services\AI\ChatGptPlan\SlicedStreamFactory;
use GuzzleHttp\Psr7\Exception\TimeoutException;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\PumpStream;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
use Tests\Feature\Ai\ChatGptPlan\Concerns\FakesChatGptPlan;
use Tests\TestCase;

/** Asking the ChatGPT plan: the request, the answer stream, the refusals and the model list. */
class PlanClientTest extends TestCase
{
    use FakesChatGptPlan;
    use RefreshDatabase;

    private const TOKEN = 'https://auth.openai.com/oauth/token';

    private const RESPONSES = 'https://chatgpt.com/backend-api/codex/responses';

    private const MODELS = 'https://chatgpt.com/backend-api/codex/models*';

    private const DELTA = ['type' => 'response.output_text.delta', 'delta' => 'Hel'];

    private const COMPLETED = ['type' => 'response.completed', 'response' => ['model' => 'gpt-5.5']];

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeSecond();
        Http::preventStrayRequests();
        $this->admin = User::factory()->create(['locale' => 'en', 'timezone' => 'Europe/Warsaw']);
    }

    private function client(): PlanClient
    {
        return app(PlanClient::class);
    }

    /** @return list<array<string, mixed>> */
    private function ask(AiIntegration $plan, array $body = ['model' => 'gpt-5.5']): array
    {
        return iterator_to_array($this->client()->events($plan, $body, 'session-1'), false);
    }

    /**
     * @param  class-string<PlanException>  $class
     * @param  ?list<array<string, mixed>>  $seen  filled with the events that came before the refusal
     */
    private function refusal(string $class, AiIntegration $plan, ?array &$seen = null, array $body = ['model' => 'gpt-5.5']): PlanException
    {
        $seen = [];

        try {
            foreach ($this->client()->events($plan, $body, 'session-1') as $event) {
                $seen[] = $event;
            }
        } catch (PlanException $e) {
            $this->assertInstanceOf($class, $e);
            $this->assertNull($e->getPrevious());

            return $e;
        }

        $this->fail("{$class} was not thrown.");
    }

    private function assertRefused(string $reason, int $status, AiIntegration $plan): PlanRefused
    {
        $e = $this->refusal(PlanRefused::class, $plan);

        $this->assertSame([$reason, $status], [$e->reason, $e->status]);
        // These two say something about the plan itself, so it rests; the others change nothing
        [$state, $because] = match ($reason) {
            'not_included' => [AiIntegration::PLAN_SIGN_IN, 'not_included'],
            'blocked' => [AiIntegration::PLAN_LIMITED, 'blocked'],
            default => [AiIntegration::PLAN_CONNECTED, null],
        };
        $this->assertSame([$state, $because], [$plan->fresh()->plan_status, $plan->fresh()->plan_reason]);
        $this->assertSame($because === null ? 0 : 1, Notification::count());

        return $e;
    }

    /** @return list<array<string, mixed>> */
    private function decode(array $chunks): array
    {
        return iterator_to_array(PlanClient::decode($chunks), false);
    }

    public function test_the_request_introduces_netsendo_and_carries_the_account(): void
    {
        $plan = $this->plan();
        $body = ['model' => 'gpt-5.5', 'stream' => true, 'tools' => [['parameters' => new \stdClass]], 'instructions' => 'Zażółć'];
        $options = null;
        Http::fake([self::RESPONSES => function (Request $request, array $given) use (&$options) {
            $options = $given;

            return Http::response($this->sse(self::COMPLETED));
        }]);

        $this->ask($plan, $body);

        Http::assertSentCount(1);
        Http::assertSent(function (Request $request) use ($plan, $body) {
            $this->assertSame('POST', $request->method());
            $this->assertSame(config('netsendo.ai.chatgpt_plan.api_url').'/responses', $request->url());
            $this->assertEquals(json_decode(json_encode($body)), json_decode($request->body()));

            foreach ([
                'Authorization' => 'Bearer '.$plan->oauth_access_token,
                'ChatGPT-Account-ID' => 'acc-test',
                'originator' => 'netsendo',
                'User-Agent' => 'NetSendo/'.config('netsendo.version'),
                'Accept' => 'text/event-stream',
                'Content-Type' => 'application/json',
                'session_id' => 'session-1',
                'x-client-request-id' => 'session-1',
            ] as $name => $value) {
                $this->assertSame([$value], $request->header($name), $name);
            }

            return ! $request->hasHeader('x-openai-internal-codex-residency');
        });
        $this->assertTrue($options['stream']);
        $this->assertFalse($options['allow_redirects']);
        $this->assertSame(240, $options['timeout']);
        // Also for the headers, so not the short time of a single read
        $this->assertSame(240, $options['read_timeout']);
    }

    public function test_the_residency_header_is_sent_when_the_account_has_one(): void
    {
        $plan = $this->plan(['oauth_residency' => 'eu']);
        $timeout = null;
        Http::fake([self::RESPONSES => function (Request $request, array $options) use (&$timeout) {
            $timeout = $options['timeout'];

            return Http::response($this->sse(self::COMPLETED));
        }]);

        iterator_to_array($this->client()->events($plan, [], 'session-1', 20), false);

        Http::assertSent(fn (Request $request) => $request->hasHeader('x-openai-internal-codex-residency', 'eu'));
        $this->assertSame(20, $timeout);
    }

    public function test_only_sound_events_come_out_in_their_order(): void
    {
        $unknown = ['type' => 'response.brand_new', 'x' => 1];
        Http::fake([self::RESPONSES => Http::response(
            "event: x\n\n: ping\n\ndata: [DONE]\n\ndata: {broken\n\ndata: 7\n\ndata: {\"no\":\"type\"}\n\ndata:\n\n"
            .$this->sse($unknown, self::DELTA, self::COMPLETED, ['type' => 'after.the.end'])
        )]);

        $this->assertSame([$unknown, self::DELTA, self::COMPLETED], $this->ask($this->plan()));
    }

    public function test_lines_are_put_together_from_any_chunks(): void
    {
        $text = "data: {\"type\":\"a\",\"t\":\"zażółć\"}\r\n\r\nevent: x\r\ndata:{\"type\":\"b\"}\n\ndata: {\"type\":\"c\"}";
        $expected = [['type' => 'a', 't' => 'zażółć'], ['type' => 'b'], ['type' => 'c']];

        foreach ([1, 2, 7, 40, 1000] as $size) {
            $this->assertSame($expected, $this->decode(str_split($text, $size)), "Chunks of {$size}");
        }

        $this->assertSame([], $this->decode([]));
        $this->assertSame([], $this->decode(['data: {"type":"cut']));
    }

    public function test_events_come_out_while_the_answer_is_still_arriving(): void
    {
        $parts = [$this->sse(self::DELTA), $this->sse(self::DELTA), $this->sse(self::COMPLETED)];
        $sent = 0;
        // Padded to the size of a read: the stream asks for more until a read is full
        $body = new PumpStream(function () use ($parts, &$sent) {
            return isset($parts[$sent]) ? str_pad($parts[$sent++], 8192, "\n") : false;
        });
        Http::fake([self::RESPONSES => Http::response($body)]);

        $events = $this->client()->events($this->plan(), [], 'session-1');

        $this->assertSame(self::DELTA, $events->current());
        $this->assertSame(1, $sent);

        $events->next();
        $this->assertSame(2, $sent);
    }

    public function test_an_incomplete_answer_ends_the_stream_as_an_event(): void
    {
        $cut = ['type' => 'response.incomplete', 'response' => ['incomplete_details' => ['reason' => 'max_output_tokens']]];
        Http::fake([self::RESPONSES => Http::response($this->sse(self::DELTA, $cut))]);

        $this->assertSame([self::DELTA, $cut], $this->ask($this->plan()));
    }

    public function test_after_a_401_the_token_is_renewed_and_the_call_repeated(): void
    {
        $plan = $this->plan();
        $old = $plan->oauth_access_token;
        $new = $this->jwt(['chatgpt_plan_type' => 'pro']);
        Http::fakeSequence()
            ->push(['detail' => 'expired'], 401)
            ->push(['access_token' => $new, 'refresh_token' => 'refresh-new'])
            ->push($this->sse(self::DELTA, self::COMPLETED));

        $this->assertSame([self::DELTA, self::COMPLETED], $this->ask($plan));

        $sent = Http::recorded()->map(fn (array $pair) => [$pair[0]->url(), $pair[0]->header('Authorization')[0] ?? null])->all();
        $this->assertSame([[self::RESPONSES, "Bearer {$old}"], [self::TOKEN, null], [self::RESPONSES, "Bearer {$new}"]], $sent);
        $this->assertSame(AiIntegration::PLAN_CONNECTED, $plan->fresh()->plan_status);
    }

    public function test_a_second_401_means_a_new_sign_in(): void
    {
        $plan = $this->plan(['connected_by' => $this->admin->id]);
        Http::fakeSequence()
            ->push([], 401)
            ->push(['access_token' => $this->jwt(['chatgpt_plan_type' => 'pro']), 'refresh_token' => 'refresh-new'])
            ->push([], 401);

        $this->refusal(PlanSignInRequired::class, $plan);

        Http::assertSentCount(3);
        $this->assertSame(AiIntegration::PLAN_SIGN_IN, $plan->fresh()->plan_status);
        $this->assertSame(1, Notification::count());
    }

    public function test_without_an_account_nothing_is_sent(): void
    {
        // Also about to run out: not even a renewal goes out
        $plan = $this->plan(['oauth_account_id' => null, 'oauth_expires_at' => now(), 'connected_by' => $this->admin->id]);

        $this->refusal(PlanSignInRequired::class, $plan);
        $this->assertSame([], $this->client()->models($plan));

        Http::assertNothingSent();
        $this->assertSame(AiIntegration::PLAN_SIGN_IN, $plan->fresh()->plan_status);
        $this->assertSame(1, Notification::count());
    }

    /** @return array<string, array{array<string, mixed>, int}> */
    public static function limitAnswers(): array
    {
        $error = ['type' => 'usage_limit_reached', 'plan_type' => 'plus', 'resets_at' => '{at}'];
        $failed = fn (array $error) => ['type' => 'response.failed', 'response' => ['error' => $error]];

        return [
            'status 429' => [['error' => $error], 429],
            'response.failed' => [$failed(['code' => 'usage_limit_reached', 'resets_at' => '{at}']), 200],
            'error event, nested' => [['type' => 'error', 'error' => $error], 200],
            'error event, flat' => [['type' => 'error', 'code' => 'insufficient_quota', 'resets_at' => '{at}'], 200],
        ];
    }

    #[DataProvider('limitAnswers')]
    public function test_a_used_up_limit_is_reported_once(array $answer, int $status): void
    {
        $plan = $this->plan(['connected_by' => $this->admin->id]);
        $until = now()->addHours(2);
        array_walk_recursive($answer, function (&$value) use ($until) {
            $value = $value === '{at}' ? $until->getTimestamp() : $value;
        });
        Http::fake([self::RESPONSES => fn () => $status === 200
            ? Http::response($this->sse(self::DELTA, $answer))
            : Http::response($answer, $status)]);

        foreach ([1, 2] as $call) {
            $e = $this->refusal(PlanLimitReached::class, $plan);

            $this->assertSame($until->getTimestamp(), $e->until->getTimestamp());
            $this->assertSame(AiIntegration::PLAN_LIMITED, $plan->fresh()->plan_status);
            $this->assertSame($until->getTimestamp(), $plan->fresh()->plan_limited_until->getTimestamp());
            $this->assertSame(1, Notification::count(), "After call {$call}");
        }
    }

    #[DataProvider('unusableTimes')]
    public function test_a_limit_without_a_usable_time_is_tried_again_in_a_while(mixed $resetsAt): void
    {
        $plan = $this->plan();
        Http::fake([self::RESPONSES => Http::response(['error' => ['type' => 'usage_limit_reached', 'resets_at' => $resetsAt]], 429)]);

        $e = $this->refusal(PlanLimitReached::class, $plan);

        $this->assertNull($e->until);
        $this->assertSame(now()->addMinutes(15)->getTimestamp(), $plan->fresh()->plan_limited_until->getTimestamp());
    }

    public static function unusableTimes(): array
    {
        return ['missing' => [null], 'past' => [1000], 'milliseconds' => [4102444800000], 'text' => ['soon']];
    }

    /** @return array<string, array{mixed, int, array<string, string>, string, 5?: string}> */
    public static function refusals(): array
    {
        return [
            'plan without the access' => [['error' => ['type' => 'usage_not_included']], 429, [], 'not_included'],
            'too many requests' => [['error' => ['type' => 'rate_limit']], 429, ['Retry-After' => '5'], 'temporary'],
            'too many requests, no JSON' => ['slow down', 429, [], 'temporary'],
            'outage' => ['', 503, [], 'temporary'],
            'bot wall by its page' => ["\n<!DOCTYPE html><html>wall</html>", 403, [], 'blocked'],
            'bot wall by its header' => ['', 403, ['cf-mitigated' => 'challenge'], 'blocked'],
            'forbidden without a wall' => [['error' => ['message' => 'Not yours']], 403, [], 'refused', 'Not yours'],
            'detail' => [['detail' => 'Bad model'], 400, [], 'refused', 'Bad model'],
            'message' => [['error' => ['message' => 'Bad input']], 400, [], 'refused', 'Bad input'],
            'redirect' => ['', 302, ['Location' => 'https://elsewhere.example'], 'refused'],
        ];
    }

    #[DataProvider('refusals')]
    public function test_a_refusal_is_told_apart_by_its_status(mixed $body, int $status, array $headers, string $reason, ?string $detail = null): void
    {
        Http::fake([self::RESPONSES => Http::response($body, $status, $headers)]);

        $e = $this->assertRefused($reason, $status, $this->plan());

        $sentence = $reason === 'refused'
            ? __('ai.chatgpt_plan.errors.refused_code', ['code' => $status])
            : __("ai.chatgpt_plan.errors.{$reason}");
        $this->assertSame($sentence.($detail === null ? '' : " {$detail}"), $e->getMessage());
        Http::assertSentCount(1);
    }

    /** @return array<string, array{array<string, mixed>, string, 2?: string}> */
    public static function failures(): array
    {
        $failed = fn (array $error) => ['type' => 'response.failed', 'response' => ['error' => $error]];

        return [
            'too long' => [$failed(['code' => 'context_length_exceeded', 'message' => 'Too long.']), 'refused', 'Too long.'],
            'overloaded' => [$failed(['code' => 'server_is_overloaded', 'message' => 'Busy.']), 'temporary'],
            'slow down' => [$failed(['code' => 'slow_down']), 'temporary'],
            'rate limit' => [['type' => 'error', 'code' => 'rate_limit_exceeded'], 'temporary'],
            'not included' => [$failed(['code' => 'usage_not_included']), 'not_included'],
            'flat error' => [['type' => 'error', 'code' => 'invalid_prompt', 'message' => 'Bad prompt.'], 'refused', 'Bad prompt.'],
            'nested error' => [['type' => 'error', 'error' => ['message' => 'Bad prompt.']], 'refused', 'Bad prompt.'],
            'nothing said' => [['type' => 'response.failed'], 'refused'],
        ];
    }

    #[DataProvider('failures')]
    public function test_a_failure_in_the_stream_is_never_an_answer(array $failure, string $reason, ?string $detail = null): void
    {
        $plan = $this->plan();
        Http::fake([self::RESPONSES => fn () => Http::response($this->sse(self::DELTA, $failure, self::COMPLETED))]);

        $e = $this->assertRefused($reason, 200, $plan);
        $this->assertSame(__("ai.chatgpt_plan.errors.{$reason}").($detail === null ? '' : " {$detail}"), $e->getMessage());

        $this->refusal(PlanRefused::class, $this->plan(), $seen);
        $this->assertSame([self::DELTA], $seen);
    }

    public function test_a_stream_without_an_end_is_not_an_answer(): void
    {
        $plan = $this->plan();
        Http::fake([self::RESPONSES => fn () => Http::response($this->sse(self::DELTA))]);

        $this->assertRefused('incomplete', 200, $plan);
        $this->refusal(PlanRefused::class, $plan, $seen);
        $this->assertSame([self::DELTA], $seen);
    }

    public function test_a_connection_lost_while_reading_is_an_answer_cut_off(): void
    {
        $plan = $this->plan();
        $start = str_pad($this->sse(self::DELTA), 8192, "\n");
        Http::fake([self::RESPONSES => fn () => Http::response(new PumpStream(function () use (&$start, $plan) {
            [$part, $start] = [$start, null];

            return $part ?? throw new RuntimeException("Lost {$plan->oauth_access_token}");
        }))]);

        $e = $this->assertRefused('incomplete', 200, $plan);
        $this->assertStringNotContainsString($plan->oauth_access_token, (string) $e);
    }

    public function test_a_lost_connection_is_temporary_and_says_nothing_of_the_request(): void
    {
        $plan = $this->plan();
        Http::fake([self::RESPONSES => Http::failedConnection("Bearer {$plan->oauth_access_token}")]);

        $e = $this->assertRefused('temporary', 0, $plan);
        $this->assertStringNotContainsString($plan->oauth_access_token, (string) $e);
    }

    public function test_nothing_like_a_token_comes_out_of_a_refusal(): void
    {
        $plan = $this->plan(['connected_by' => $this->admin->id]);
        $opaque = 'Zk3vQ9_xT-7bLmN2pR8sWcYd';
        $secrets = [
            $plan->oauth_access_token, 'refresh-test', $this->jwt(['chatgpt_plan_type' => 'pro']),
            'sk-proj-abc', 'short-bearer', 'short-value', $opaque, str_repeat('abcdefgh', 6),
        ];
        $message = "Bad {$secrets[0]} or {$secrets[1]}, {$secrets[2]}; {$secrets[3]} Bearer {$secrets[4]} "
            ."{\"access_token\": \"{$secrets[5]}\"} ({$secrets[6]}) {$secrets[7]} for model gpt-5.5.";
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $log) use (&$logged) {
            $logged[] = $log->message.json_encode($log->context);
        });

        foreach ([
            fn () => Http::response(['detail' => $message], 400),
            fn () => Http::response(['error' => ['message' => $message]], 422),
            fn () => Http::response($this->sse(['type' => 'response.failed', 'response' => ['error' => ['message' => $message]]])),
        ] as $answer) {
            Http::swap(new Factory);
            Http::fake([self::RESPONSES => $answer]);

            $e = $this->refusal(PlanRefused::class, $plan);

            foreach ($secrets as $secret) {
                $this->assertStringNotContainsString($secret, (string) $e);
            }
            $this->assertStringContainsString(' Bad […] or […], […]', $e->getMessage());
            $this->assertStringEndsWith('for model gpt-5.5.', $e->getMessage());
        }

        // Once each, by reason and status alone
        $this->assertSame(array_map(
            fn (int $status) => 'ChatGPT plan: a request was not answered.'.json_encode(['reason' => 'refused', 'status' => $status]),
            [400, 422, 200],
        ), $logged);
        $this->assertSame(0, Notification::count());
    }

    /**
     * A connection that delivers its parts one read at a time. A number is a read that ended after
     * so many seconds without data, on the clock of the test.
     *
     * @param  list<string|int>  $parts
     */
    private function connection(array $parts): StreamInterface
    {
        return FnStream::decorate(Utils::streamFor(''), [
            'eof' => function () use (&$parts) {
                return $parts === [];
            },
            'read' => function () use (&$parts) {
                $part = array_shift($parts);

                if (is_int($part)) {
                    $this->travel($part)->seconds();

                    throw new TimeoutException('Unable to read from stream: timed out');
                }

                return $part;
            },
        ]);
    }

    public function test_a_pause_is_not_the_end_of_an_answer(): void
    {
        $this->freezeSecond();
        $delta = $this->sse(self::DELTA);
        Http::fake([self::RESPONSES => Http::sequence()
            ->push($this->connection([$delta, 3, 3, 3, $delta, 3, 3, 3, $this->sse(self::COMPLETED)]))
            // Silent for as long as is allowed
            ->push($this->connection([$delta, 3, 3, 3, 3, $delta]))
            // Never silent for long, but without an end
            ->push($this->connection([$delta, 6, $delta, 6, $delta, 6, $delta, 6, $this->sse(self::COMPLETED)]))]);
        $plan = $this->plan();
        $ask = fn () => iterator_to_array($this->client()->events($plan, [], 'session-1', 10, 20), false);

        $this->assertSame([self::DELTA, self::DELTA, self::COMPLETED], $ask());

        foreach ([12, 24] as $seconds) {
            $start = now();
            try {
                $ask();
                $this->fail('The answer passed for a whole one.');
            } catch (PlanRefused $e) {
                $this->assertSame('incomplete', $e->reason);
                $this->assertEquals($seconds, $start->diffInSeconds(now()));
            }
        }
    }

    /** The same on a real socket: what a timed-out read does there is decided by PHP and Guzzle. */
    public function test_a_pause_on_a_real_socket_is_not_the_end_of_an_answer(): void
    {
        [$ours, $theirs] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        fwrite($theirs, $this->sse(self::DELTA));

        $stream = (new SlicedStreamFactory(1))->createStreamFromResource($ours);
        $pauses = 0;
        $body = FnStream::decorate($stream, ['read' => function (int $length) use ($stream, $theirs, &$pauses) {
            try {
                return $stream->read($length);
            } catch (TimeoutException $e) {
                // The other side goes on only after a whole slice without a word, and hangs up
                $pauses++;
                fwrite($theirs, $this->sse(self::DELTA, self::COMPLETED));
                fclose($theirs);

                throw $e;
            }
        }]);
        Http::fake([self::RESPONSES => Http::response($body)]);

        $events = iterator_to_array($this->client()->events($this->plan(), [], 'session-1', 10, 20), false);

        $this->assertSame([self::DELTA, self::DELTA, self::COMPLETED], $events);
        $this->assertSame(1, $pauses);
        $this->assertTrue($stream->eof());
    }

    public function test_a_line_may_be_long_but_not_endless(): void
    {
        $long = ['type' => 'response.output_item.done', 'item' => ['text' => str_repeat('x', 1024 * 1024)]];
        $this->assertSame([$long, self::COMPLETED], iterator_to_array(
            PlanClient::decode(str_split($this->sse($long, self::COMPLETED), 8192)), false,
        ));

        $read = 0;
        $endless = (function () use (&$read) {
            while (true) {
                $read += 65536;
                yield str_repeat('x', 65536);
            }
        })();
        $this->assertSame([], iterator_to_array(PlanClient::decode($endless), false));
        $this->assertLessThan(5 * 1024 * 1024, $read);
    }

    public function test_a_request_that_cannot_be_written_down_is_refused_and_not_sent(): void
    {
        $e = $this->refusal(PlanRefused::class, $this->plan(), body: ['input' => INF]);

        $this->assertSame(['refused', 0], [$e->reason, $e->status]);
        $this->assertSame(__('ai.chatgpt_plan.errors.refused'), $e->getMessage());
        Http::assertNothingSent();
    }

    public function test_a_long_sentence_is_cut_after_the_tokens_are_out(): void
    {
        // The cut falls inside the token: what is left of it must not slip through
        $message = str_repeat('ż ', 145).'eyJhbGciOiJub25lIn0.eyJzdWIiOiIxIn0.signature '.str_repeat('word ', 50);
        Http::fake([self::RESPONSES => Http::response(['detail' => $message], 400)]);

        $e = $this->refusal(PlanRefused::class, $this->plan());

        $detail = substr($e->getMessage(), strlen(__('ai.chatgpt_plan.errors.refused_code', ['code' => 400])) + 1);
        $this->assertSame(300, mb_strlen($detail));
        $this->assertStringNotContainsString('eyJ', $detail);
    }

    public function test_an_answer_ends_a_limit_whose_time_has_passed(): void
    {
        $plan = $this->plan([
            'plan_status' => AiIntegration::PLAN_LIMITED,
            'plan_limited_until' => now()->subMinute(),
            'connected_by' => $this->admin->id,
        ]);
        Http::fake([self::RESPONSES => fn () => Http::response($this->sse(self::DELTA, self::COMPLETED))]);

        // The reader may stop at the last event: the state has to be right by then
        foreach ($this->client()->events($plan, [], 'session-1') as $event) {
            if ($event === self::DELTA) {
                $this->assertSame(AiIntegration::PLAN_LIMITED, $plan->fresh()->plan_status);
            }
            if ($event === self::COMPLETED) {
                break;
            }
        }

        $this->assertSame(AiIntegration::PLAN_CONNECTED, $plan->fresh()->plan_status);
        $this->assertSame(__('ai.chatgpt_plan.notifications.working_title', [], 'en'), Notification::sole()->title);

        $this->ask($plan);
        $this->assertSame(1, Notification::count());
    }

    public function test_a_late_answer_does_not_lift_a_limit_another_call_has_just_met(): void
    {
        $plan = $this->plan();
        Http::fake([self::RESPONSES => function () use ($plan) {
            AiIntegration::whereKey($plan->id)->update(['plan_status' => AiIntegration::PLAN_LIMITED, 'plan_limited_until' => now()->addHour()]);

            return Http::response($this->sse(self::COMPLETED));
        }]);

        $this->ask($plan);

        $this->assertSame(AiIntegration::PLAN_LIMITED, $plan->fresh()->plan_status);
    }

    public function test_the_model_list_has_the_offered_ones_by_priority(): void
    {
        $plan = $this->plan();
        Http::fake([self::MODELS => Http::response(['models' => [
            ['slug' => 'second', 'display_name' => 'Second', 'visibility' => 'list', 'priority' => 2],
            ['slug' => 'first', 'visibility' => 'list', 'priority' => 1],
            ['slug' => 'hidden', 'display_name' => 'Hidden', 'visibility' => 'hide', 'priority' => 0],
            ['slug' => 'second', 'display_name' => 'Again', 'visibility' => 'list', 'priority' => 3],
            ['visibility' => 'list'],
            'junk',
        ]])]);

        $this->assertSame([
            ['model_id' => 'first', 'display_name' => 'first'],
            ['model_id' => 'second', 'display_name' => 'Second'],
        ], $this->client()->models($plan));

        Http::assertSent(fn (Request $request) => $request->method() === 'GET'
            && $request->url() === config('netsendo.ai.chatgpt_plan.api_url').'/models?client_version=99.0.0'
            && $request->hasHeader('Authorization', 'Bearer '.$plan->oauth_access_token)
            && $request->hasHeader('ChatGPT-Account-ID', 'acc-test')
            && $request->hasHeader('originator', 'netsendo')
            && $request->header('Accept') === ['application/json']
            && ! $request->hasHeader('session_id'));
    }

    public function test_a_model_list_that_cannot_be_had_is_empty(): void
    {
        $plan = $this->plan();
        Http::fake([self::MODELS => Http::sequence()
            ->push('', 500)
            ->push('<html></html>')
            ->push(['models' => 'none'])
            ->push(['error' => ['type' => 'usage_limit_reached']], 429)
            ->pushFailedConnection()]);

        foreach (range(1, 5) as $ignored) {
            $this->assertSame([], $this->client()->models($plan));
        }

        Http::assertSentCount(5);
        $this->assertSame(AiIntegration::PLAN_CONNECTED, $plan->fresh()->plan_status);
    }

    public function test_the_model_list_renews_a_refused_token_too(): void
    {
        Http::fakeSequence()
            ->push([], 401)
            ->push(['access_token' => $this->jwt(['chatgpt_plan_type' => 'pro'])])
            ->push(['models' => [['slug' => 'a', 'display_name' => 'A', 'visibility' => 'list', 'priority' => 1]]]);

        $this->assertSame([['model_id' => 'a', 'display_name' => 'A']], $this->client()->models($this->plan()));
    }

    /** A plan with an old listed model and two of the user's own. */
    private function planWithModels(string $default): AiIntegration
    {
        $plan = $this->plan(['default_model' => $default]);
        $plan->models()->create(['model_id' => 'old', 'display_name' => 'Old', 'is_custom' => false]);
        $plan->models()->create(['model_id' => 'mine', 'display_name' => 'Mine', 'is_custom' => true]);
        $plan->models()->create(['model_id' => 'b', 'display_name' => 'My B', 'is_custom' => true]);

        return $plan;
    }

    private function fakeModels(string ...$slugs): void
    {
        Http::fake([self::MODELS => Http::response(['models' => array_map(fn (string $slug, int $i) => [
            'slug' => $slug, 'display_name' => strtoupper($slug), 'visibility' => 'list', 'priority' => $i,
        ], $slugs, array_keys($slugs))])]);
    }

    /** @return array<string, string> */
    private function names(AiIntegration $plan): array
    {
        return $plan->models()->orderBy('id')->pluck('display_name', 'model_id')->all();
    }

    public function test_sync_replaces_the_listed_models_and_leaves_the_users_own(): void
    {
        $plan = $this->planWithModels('old');
        $this->fakeModels('a', 'b', 'c');

        app(PlanModels::class)->sync($plan);

        // The user already has a "b": there can be only one, and it stays theirs
        $this->assertSame(['mine' => 'Mine', 'b' => 'My B', 'a' => 'A', 'c' => 'C'], $this->names($plan));
        $this->assertSame(['mine', 'b'], $plan->models()->where('is_custom', true)->orderBy('id')->pluck('model_id')->all());
        $this->assertSame('a', $plan->fresh()->default_model);
    }

    #[DataProvider('keptDefaults')]
    public function test_sync_keeps_a_default_model_that_is_still_there(string $default): void
    {
        $plan = $this->planWithModels($default);
        $this->fakeModels('a', 'b', 'c');

        app(PlanModels::class)->sync($plan);

        $this->assertSame($default, $plan->fresh()->default_model);
    }

    public static function keptDefaults(): array
    {
        return ['listed' => ['c'], 'the user\'s own' => ['mine']];
    }

    #[DataProvider('missingLists')]
    public function test_without_the_list_of_the_account_the_stored_one_stays(mixed $body, int $status): void
    {
        $plan = $this->planWithModels('old');
        $rows = $plan->models()->orderBy('id')->get()->toArray();
        Http::fake([self::MODELS => Http::response($body, $status)]);

        app(PlanModels::class)->sync($plan);

        Http::assertSentCount(1);
        $this->assertSame($rows, $plan->models()->orderBy('id')->get()->toArray());
        $this->assertSame('old', $plan->fresh()->default_model);
    }

    public static function missingLists(): array
    {
        return ['failed' => ['', 500], 'empty' => [['models' => []], 200]];
    }

    public function test_without_any_list_nothing_is_stored(): void
    {
        $plan = $this->planWithModels('old');
        $plan->models()->where('is_custom', false)->delete();
        Http::fake([self::MODELS => Http::response('', 500)]);

        $this->assertFalse(app(PlanModels::class)->sync($plan));

        $this->assertSame(['mine', 'b'], $plan->models()->orderBy('id')->pluck('model_id')->all());
        $this->assertSame('old', $plan->fresh()->default_model);
    }

    public function test_names_the_database_would_refuse_do_not_stop_the_list(): void
    {
        $plan = $this->planWithModels('GPT-X');
        Http::fake([self::MODELS => Http::response(['models' => [
            ['slug' => str_repeat('x', 256), 'display_name' => 'Too long', 'visibility' => 'list', 'priority' => 0],
            ['slug' => 'B ', 'display_name' => 'The same as my own', 'visibility' => 'list', 'priority' => 1],
            ['slug' => 'gpt-x', 'display_name' => str_repeat('ż', 300), 'visibility' => 'list', 'priority' => 2],
            ['slug' => 'GPT-X', 'display_name' => 'Again', 'visibility' => 'list', 'priority' => 3],
        ]])]);

        $this->assertTrue(app(PlanModels::class)->sync($plan));

        $this->assertSame(['mine' => 'Mine', 'b' => 'My B', 'gpt-x' => str_repeat('ż', 255)], $this->names($plan));
        $this->assertSame('GPT-X', $plan->fresh()->default_model);
    }

    public function test_with_the_switch_off_nothing_is_sent(): void
    {
        $plan = $this->plan(['connected_by' => $this->admin->id]);
        config(['netsendo.ai.chatgpt_plan.enabled' => false]);

        $e = $this->assertRefused('switched_off', 0, $plan);
        $this->assertSame(__('ai.chatgpt_plan.errors.switched_off'), $e->getMessage());
        $this->assertSame([], $this->client()->models($plan));

        // Nor is a sign-in that has run out renewed
        $plan->forceFill(['oauth_expires_at' => now()->subHour()])->save();
        try {
            app(PlanTokens::class)->fresh($plan);
            $this->fail('The sign-in was renewed.');
        } catch (PlanRefused $e) {
            $this->assertSame('switched_off', $e->reason);
        }

        Http::assertNothingSent();
    }
}

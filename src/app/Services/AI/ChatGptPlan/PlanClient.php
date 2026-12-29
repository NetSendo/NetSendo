<?php

namespace App\Services\AI\ChatGptPlan;

use App\Models\AiIntegration;
use Carbon\CarbonInterface;
use Closure;
use Generator;
use GuzzleHttp\Psr7\Exception\TimeoutException;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use JsonException;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
use Throwable;

/**
 * Sends requests on the ChatGPT plan and reads the answers. A refusal comes out as a
 * PlanException, after the state of the plan has been changed where it says something about it.
 */
final class PlanClient
{
    /** Seconds; a model call has its own time in the configuration */
    private const LIST_TIMEOUT = 15;

    /** The longest single read of a live answer; between reads the clocks are looked at */
    private const SLICE = 3;

    /** Bytes */
    private const CHUNK = 8192;

    /** One line of a stream; a longer one is no event, only a way to fill the memory */
    private const MAX_LINE = 4 * 1024 * 1024;

    private const MAX_ERROR_BODY = 65536;

    /** Characters of OpenAI's own sentence that reach the user */
    private const MAX_DETAIL = 300;

    /** Characters that fit the columns of a model */
    private const MAX_NAME = 255;

    /** The last moment a TIMESTAMP column can hold. */
    private const MAX_TIMESTAMP = 2147483647;

    private const LIMIT_CODES = ['usage_limit_reached', 'insufficient_quota'];

    private const TEMPORARY_CODES = ['rate_limit_exceeded', 'slow_down', 'server_is_overloaded'];

    /** Things that look like a token, whoever it belongs to */
    private const SECRETS = [
        '/\bBearer\s+\S+/iu',
        '/\b(?:eyJ|sk-|sess-|rt[_.])[\w.~+\/=-]+/u',
        // A name and its value: "access_token": "...", api_key=...
        '/["\']?\b\w*(?:token|secret|verifier|authorization_code|api_key)["\']?\s*[:=]\s*["\']?[^\s"\',;]+/iu',
        '/(?=[\w.~+\/=-]*\d)[\w.~+\/=-]{24,}|[\w.~+\/=-]{40,}/u',
    ];

    public function __construct(
        private readonly PlanTokens $tokens,
        private readonly PlanState $state,
    ) {
    }

    /**
     * Asks a model and yields the events of the answer as they arrive, unknown types too. The
     * last one is response.completed or response.incomplete; an answer that fails or stops
     * before that ends with an exception. Nothing is sent until the first event is asked for.
     *
     * @param  array<string, mixed>  $body
     * @param  string  $session  a UUID that names the conversation
     * @param  ?int  $silence  seconds without a word, request_timeout from the configuration when null
     * @param  ?int  $total  seconds for the whole answer, request_deadline from the configuration when null
     * @return Generator<int, array<string, mixed>>
     *
     * @throws PlanSignInRequired|PlanLimitReached|PlanRefused
     */
    public function events(AiIntegration $plan, array $body, string $session, ?int $silence = null, ?int $total = null): Generator
    {
        try {
            yield from $this->ask($plan, $body, $session, $silence, $total);
        } catch (PlanException $e) {
            throw self::logged($e);
        }
    }

    /** Leaves a refusal in the log, without its message: that may repeat what OpenAI said. */
    public static function logged(PlanException $refusal): PlanException
    {
        Log::warning('ChatGPT plan: a request was not answered.', ['reason' => $refusal->reason(), 'status' => $refusal->status]);

        return $refusal;
    }

    /**
     * @param  array<string, mixed>  $body
     * @return Generator<int, array<string, mixed>>
     *
     * @throws PlanException
     */
    private function ask(AiIntegration $plan, array $body, string $session, ?int $silence, ?int $total): Generator
    {
        $silence ??= (int) config('netsendo.ai.chatgpt_plan.request_timeout');
        $until = now()->addSeconds($total ?? (int) config('netsendo.ai.chatgpt_plan.request_deadline'));
        // As it was before the call: a limit that another call meets meanwhile is not over
        $wasLimited = $plan->plan_status === AiIntegration::PLAN_LIMITED;

        try {
            $json = json_encode($body, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } catch (JsonException) {
            throw new PlanRefused('refused');
        }

        // Asked for again before a repeated request: the first one has used some of the time
        $timeout = fn (): int => max(1, min($silence, (int) ceil(now()->diffInSeconds($until))));

        $response = $this->call($plan, $timeout, fn (PendingRequest $request) => $request
            ->withHeaders([
                'Accept' => 'text/event-stream',
                'session_id' => $session,
                'x-client-request-id' => $session,
            ])
            ->withOptions([
                'stream' => true,
                // For the wait for the headers: without it a model that thinks for over a minute would be cut off
                'read_timeout' => $timeout(),
                'stream_factory' => new SlicedStreamFactory(min(self::SLICE, $timeout())),
            ])
            ->withBody($json, 'application/json')
            ->post(PlanHttp::api('/responses')));

        if ($response->status() !== 200) {
            throw $this->refusal($plan, $response);
        }

        foreach (self::decode($this->chunks($response->toPsrResponse()->getBody(), $silence, $until)) as $event) {
            if ($event['type'] === 'response.failed' || $event['type'] === 'error') {
                throw $this->failure($plan, $event);
            }

            $completed = $event['type'] === 'response.completed';

            // Before the event goes out: the reader may stop at the last one
            if ($completed && $wasLimited) {
                $this->state->working($plan);
            }

            yield $event;

            if ($completed || $event['type'] === 'response.incomplete') {
                return;
            }
        }

        throw new PlanRefused('incomplete', $response->status());
    }

    /**
     * The models OpenAI offers to this account, the most important first. Empty when the list
     * cannot be had, for whatever reason.
     *
     * @return list<array{model_id: string, display_name: string}>
     */
    public function models(AiIntegration $plan): array
    {
        try {
            $response = $this->call($plan, self::LIST_TIMEOUT, fn (PendingRequest $request) => $request
                ->acceptJson()
                ->get(PlanHttp::api('/models'), ['client_version' => config('netsendo.ai.chatgpt_plan.client_version')]));
            $models = $response->status() === 200 ? $response->json('models') : null;

            if (is_array($models)) {
                return $this->offered($models);
            }

            $problem = "status {$response->status()}";
        } catch (Throwable $e) {
            // Its message may repeat what was sent or answered
            $problem = $e::class;
        }

        Log::warning('ChatGPT plan: the model list could not be read.', ['problem' => $problem]);

        return [];
    }

    /**
     * Puts the lines of an event stream together from chunks cut anywhere and yields the JSON
     * objects with a type; every other line is skipped. A line without an end is the end.
     *
     * @internal public for its test
     *
     * @param  iterable<string>  $chunks
     * @return Generator<int, array<string, mixed>>
     */
    public static function decode(iterable $chunks): Generator
    {
        $rest = '';

        foreach ($chunks as $chunk) {
            $lines = explode("\n", $chunk);
            $lines[0] = $rest.$lines[0];
            $rest = array_pop($lines);

            if (strlen($rest) > self::MAX_LINE) {
                return;
            }

            foreach ($lines as $line) {
                if (($event = self::event($line)) !== null) {
                    yield $event;
                }
            }
        }

        if (($event = self::event($rest)) !== null) {
            yield $event;
        }
    }

    /** @return ?array<string, mixed> */
    private static function event(string $line): ?array
    {
        $event = str_starts_with($line, 'data:') ? json_decode(substr($line, 5), true) : null;

        return is_array($event) && is_string($event['type'] ?? null) ? $event : null;
    }

    /**
     * The body as it arrives. A connection that breaks, goes silent or takes too long ends it like
     * any other end: whether the answer was whole shows in its events.
     *
     * @param  int  $silence  seconds
     * @return Generator<int, string>
     */
    private function chunks(StreamInterface $body, int $silence, CarbonInterface $until): Generator
    {
        $heard = now();

        while (now()->lt($until)) {
            try {
                $chunk = $body->eof() ? '' : $body->read(self::CHUNK);
            } catch (TimeoutException) {
                // Only this read has ended, the connection is still there
                if ($heard->diffInSeconds(now()) >= $silence) {
                    return;
                }

                continue;
            } catch (RuntimeException) {
                return;
            }

            if ($chunk === '') {
                return;
            }

            yield $chunk;
            // Only now: what the reader did with the chunk is not silence
            $heard = now();
        }
    }

    /**
     * Sends a request with the sign-in of the plan. An access token that is not accepted is
     * renewed once and the request repeated once.
     *
     * @param  int|Closure(): int  $timeout  seconds
     * @param  Closure(PendingRequest): Response  $send
     *
     * @throws PlanSignInRequired|PlanRefused
     */
    private function call(AiIntegration $plan, int|Closure $timeout, Closure $send): Response
    {
        if (! AiIntegration::chatGptPlanEnabled()) {
            throw new PlanRefused('switched_off');
        }

        if (blank($plan->oauth_account_id)) {
            throw $this->signInAgain($plan);
        }

        try {
            $token = $this->tokens->fresh($plan);
            $response = $send($this->request($plan, $token, value($timeout)));

            if ($response->status() === 401) {
                $token = $this->tokens->renewAfterRefusal($plan, $token);
                $response = $send($this->request($plan, $token, value($timeout)));
            }
        } catch (HttpClientException) {
            // Not passed on: its message can carry the address and the answer
            throw new PlanRefused('temporary');
        }

        return $response->status() === 401 ? throw $this->signInAgain($plan, 401) : $response;
    }

    private function request(AiIntegration $plan, #[\SensitiveParameter] string $token, int $timeout): PendingRequest
    {
        return PlanHttp::request($timeout)->withToken($token)->withHeaders([
            'ChatGPT-Account-ID' => $plan->oauth_account_id,
            'originator' => config('netsendo.ai.chatgpt_plan.originator'),
            ...(filled($plan->oauth_residency) ? ['x-openai-internal-codex-residency' => $plan->oauth_residency] : []),
        ]);
    }

    private function signInAgain(AiIntegration $plan, int $status = 0): PlanSignInRequired
    {
        $this->state->signInAgain($plan);

        return new PlanSignInRequired($status);
    }

    /** What an answer with a status other than 200 (and 401) means. */
    private function refusal(AiIntegration $plan, Response $response): PlanException
    {
        $status = $response->status();
        $text = '';

        foreach ($this->chunks($response->toPsrResponse()->getBody(), self::LIST_TIMEOUT, now()->addSeconds(self::LIST_TIMEOUT)) as $chunk) {
            $text .= $chunk;

            if (strlen($text) >= self::MAX_ERROR_BODY) {
                break;
            }
        }

        $body = json_decode($text, true);
        $body = is_array($body) ? $body : [];
        $error = is_array($body['error'] ?? null) ? $body['error'] : [];
        $wall = $response->hasHeader('cf-mitigated') || ($status === 403 && str_starts_with(ltrim($text), '<'));

        return match (true) {
            $wall => $this->blocked($plan, $status),
            $status === 429 => $this->planRefusal($plan, $error, $status) ?? new PlanRefused('temporary', $status),
            $status >= 500 => new PlanRefused('temporary', $status),
            default => new PlanRefused('refused', $status, $this->detail($plan, $error['message'] ?? $body['detail'] ?? null)),
        };
    }

    /**
     * What a response.failed or error event means.
     *
     * @param  array<string, mixed>  $event
     */
    private function failure(AiIntegration $plan, array $event): PlanException
    {
        $error = $event['type'] === 'error' ? ($event['error'] ?? null) : ($event['response']['error'] ?? null);

        if (! is_array($error)) {
            // The type of the event itself says nothing about the error
            $error = $event['type'] === 'error' ? array_diff_key($event, ['type' => true]) : [];
        }

        return $this->planRefusal($plan, $error, 200)
            ?? ($this->says($error, self::TEMPORARY_CODES)
                ? new PlanRefused('temporary', 200)
                : new PlanRefused('refused', 200, $this->detail($plan, $error['message'] ?? null)));
    }

    /**
     * An error about the plan itself: its limit is used up, or it does not include the access.
     *
     * @param  array<string, mixed>  $error
     */
    private function planRefusal(AiIntegration $plan, array $error, int $status): ?PlanException
    {
        if ($this->says($error, self::LIMIT_CODES)) {
            $until = $this->time($error['resets_at'] ?? null);
            $this->state->limited($plan, $until);

            return new PlanLimitReached($until, $status);
        }

        if ($this->says($error, ['usage_not_included'])) {
            $this->state->notIncluded($plan);

            return new PlanRefused(AiIntegration::PLAN_NOT_INCLUDED, $status);
        }

        return null;
    }

    private function blocked(AiIntegration $plan, int $status): PlanRefused
    {
        $this->state->blocked($plan);

        return new PlanRefused(AiIntegration::PLAN_BLOCKED, $status);
    }

    /**
     * Errors carry their code under "type" or "code", depending on where they come from.
     *
     * @param  array<string, mixed>  $error
     * @param  list<string>  $codes
     */
    private function says(array $error, array $codes): bool
    {
        return in_array($error['type'] ?? null, $codes, true) || in_array($error['code'] ?? null, $codes, true);
    }

    /** A moment in the future given in epoch seconds, else null. */
    private function time(mixed $seconds): ?Carbon
    {
        return is_numeric($seconds) && $seconds > now()->getTimestamp() && $seconds <= self::MAX_TIMESTAMP
            ? Carbon::createFromTimestamp((int) $seconds, config('app.timezone'))
            : null;
    }

    /** OpenAI's own sentence, fit to be shown: without anything like a token, on one line and short. */
    private function detail(AiIntegration $plan, mixed $sentence): ?string
    {
        if (! is_string($sentence)) {
            return null;
        }

        $own = array_filter([$plan->oauth_access_token, $plan->oauth_refresh_token, $plan->oauth_account_id]);
        $clean = preg_replace('/[\s\p{C}]+/u', ' ', str_replace($own, '[…]', $sentence));
        $clean = $clean === null ? null : preg_replace(self::SECRETS, '[…]', $clean);

        // Null when a pattern could not be applied: then nothing is known to be clean
        return $clean === null ? null : mb_substr(trim($clean), 0, self::MAX_DETAIL);
    }

    /**
     * @param  array<mixed>  $models
     * @return list<array{model_id: string, display_name: string}>
     */
    private function offered(array $models): array
    {
        return collect($models)
            ->filter(fn ($model) => is_array($model)
                && ($model['visibility'] ?? null) === 'list'
                && is_string($model['slug'] ?? null)
                // A name too long for its column is left out: cut, it would be another model
                && $model['slug'] !== '' && mb_strlen($model['slug']) <= self::MAX_NAME)
            ->sortBy(fn (array $model) => $model['priority'] ?? PHP_INT_MAX)
            ->unique('slug')
            ->map(fn (array $model) => [
                'model_id' => $model['slug'],
                'display_name' => is_string($model['display_name'] ?? null) && $model['display_name'] !== ''
                    ? mb_substr($model['display_name'], 0, self::MAX_NAME)
                    : $model['slug'],
            ])
            ->values()
            ->all();
    }
}

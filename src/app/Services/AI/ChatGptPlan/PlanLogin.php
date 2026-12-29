<?php

namespace App\Services\AI\ChatGptPlan;

use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Signs in to a ChatGPT plan with a one-time code: the person types the code on OpenAI's page
 * while NetSendo asks whether that has happened. The attempt lives in the cache for as long as
 * the code; authorization codes and tokens are never put there.
 */
final class PlanLogin
{
    /** Seconds */
    private const REQUEST_TIMEOUT = 10;

    /** Longer than a question, the exchange of its answer and the storing can take together */
    private const POLL_LOCK_LIFE = 90;

    private const MIN_INTERVAL = 3;

    private const MAX_INTERVAL = 30;

    private const DEFAULT_INTERVAL = 5;

    private const CODE_LIFE_MINUTES = 15;

    /** Questions in a row that OpenAI may leave without a proper answer before the attempt ends */
    private const MAX_MISSES = 3;

    public function __construct(private readonly PlanTokens $tokens)
    {
    }

    /**
     * Asks for a code. An earlier attempt of the same user is replaced.
     *
     * @return array{user_code: string, page: string, interval: int, expires_at: string}
     *
     * @throws PlanRefused
     */
    public function start(User $user): array
    {
        try {
            $response = $this->request()->asJson()->post(PlanHttp::auth('/api/accounts/deviceauth/usercode'), [
                'client_id' => config('netsendo.ai.chatgpt_plan.client_id'),
            ]);
        } catch (ConnectionException $e) {
            $this->log('code', $e::class);

            throw new PlanRefused('temporary');
        }

        if (! $response->successful()) {
            $this->log('code', "status {$response->status()}");

            throw new PlanRefused(match (true) {
                $response->tooManyRequests() => 'throttled',
                $response->serverError() => 'temporary',
                default => 'refused',
            }, $response->status());
        }

        $device = $response->json('device_auth_id');
        $code = $response->json('user_code') ?? $response->json('usercode');

        if (! is_string($device) || ! is_string($code) || $device === '' || $code === '') {
            $this->log('code', 'answer without a code');

            throw new PlanRefused('temporary', $response->status());
        }

        $interval = min(self::MAX_INTERVAL, max(self::MIN_INTERVAL, (int) $response->json('interval') ?: self::DEFAULT_INTERVAL));
        $expires = $this->expiry($response->json('expires_at'));

        Cache::put($this->key($user), [
            'device_auth_id' => $device,
            'user_code' => $code,
            'interval' => $interval,
            'next_poll_at' => now()->getTimestamp() + $interval,
            'expires_at' => $expires->getTimestamp(),
            'misses' => 0,
        ], $expires);

        return [
            'user_code' => $code,
            'page' => config('netsendo.ai.chatgpt_plan.device_page'),
            'interval' => $interval,
            'expires_at' => $expires->toIso8601String(),
        ];
    }

    /**
     * Asks whether the code has been typed and, once it has, connects the plan.
     *
     * @return 'pending'|'connected'|'expired'|'failed'
     */
    public function poll(User $user): string
    {
        $attempt = $this->attempt($user);

        if ($attempt === null) {
            return 'expired';
        }

        if (! $this->isDue($attempt)) {
            return 'pending';
        }

        return Cache::lock("chatgpt-plan-login-poll:{$user->id}", self::POLL_LOCK_LIFE)
            ->get(function () use ($user): string {
                // Another poll may have finished or asked just before this one got the lock
                $attempt = $this->attempt($user);

                return match (true) {
                    $attempt === null => 'expired',
                    ! $this->isDue($attempt) => 'pending',
                    default => $this->ask($user, $attempt),
                };
            }) ?: 'pending';
    }

    public function cancel(User $user): void
    {
        Cache::forget($this->key($user));
    }

    /**
     * @param  array<string, mixed>  $attempt
     * @return 'pending'|'connected'|'expired'|'failed'
     */
    private function ask(User $user, array $attempt): string
    {
        // Before the request, so that an attempt cancelled during it does not come back
        $attempt['next_poll_at'] = now()->getTimestamp() + $attempt['interval'];
        $this->remember($user, $attempt);

        try {
            $response = $this->request()->asJson()->post(PlanHttp::auth('/api/accounts/deviceauth/token'), [
                'device_auth_id' => $attempt['device_auth_id'],
                'user_code' => $attempt['user_code'],
            ]);
            $missed = $response->tooManyRequests() || $response->serverError() ? "status {$response->status()}" : null;
        } catch (ConnectionException $e) {
            $response = null;
            $missed = $e::class;
        }

        if ($missed !== null) {
            return $this->missed($user, $attempt, $missed);
        }

        if ($response->forbidden() || $response->notFound()) {
            if ($attempt['misses'] > 0 && $this->isCurrent($user, $attempt)) {
                $this->remember($user, ['misses' => 0] + $attempt);
            }

            return 'pending';
        }

        // Cancelled, or replaced by a new code, while OpenAI was answering
        if ($response->ok() && ! $this->isCurrent($user, $attempt)) {
            return 'expired';
        }

        try {
            $problem = $response->ok() ? $this->connect($user, $response->json()) : ['answer', "status {$response->status()}"];
        } catch (PlanException $e) {
            $problem = ['storing', $e->reason()];
        } catch (Throwable $e) {
            $this->end($user, $attempt);
            $this->log('storing', $e::class);

            throw $e;
        }

        $this->end($user, $attempt);

        if ($problem !== null) {
            $this->log(...$problem);
        }

        return $problem === null ? 'connected' : 'failed';
    }

    /**
     * No proper answer: the code may still be typed, so the attempt goes on for a few questions.
     *
     * @param  array<string, mixed>  $attempt
     * @return 'pending'|'failed'
     */
    private function missed(User $user, array $attempt, string $problem): string
    {
        $attempt['misses']++;

        if ($attempt['misses'] >= self::MAX_MISSES) {
            $this->end($user, $attempt);
            $this->log('answer', $problem);

            return 'failed';
        }

        if ($this->isCurrent($user, $attempt)) {
            $this->remember($user, $attempt);
        }

        return 'pending';
    }

    /**
     * Exchanges the approval for tokens and hands them over.
     *
     * @return ?array{string, string} the step that failed and what happened there, null when connected
     *
     * @throws PlanException
     */
    private function connect(User $user, #[\SensitiveParameter] mixed $approval): ?array
    {
        $code = is_array($approval) ? ($approval['authorization_code'] ?? null) : null;
        $verifier = is_array($approval) ? ($approval['code_verifier'] ?? null) : null;

        if (! is_string($code) || ! is_string($verifier)) {
            return ['answer', 'incomplete'];
        }

        try {
            $response = $this->exchange($code, $verifier);
        } catch (ConnectionException $e) {
            return ['exchange', $e::class];
        }

        $tokens = $response->ok() ? $response->json() : null;

        if (! is_array($tokens)) {
            return ['exchange', "status {$response->status()}"];
        }

        $this->tokens->accept($tokens, $user);

        return null;
    }

    /**
     * The person has already approved, so a lost connection or a failure at OpenAI is worth one
     * more try.
     *
     * @throws ConnectionException
     */
    private function exchange(#[\SensitiveParameter] string $code, #[\SensitiveParameter] string $verifier): Response
    {
        $send = fn (): Response => $this->request()->asForm()->post(PlanHttp::auth('/oauth/token'), [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'code_verifier' => $verifier,
            'client_id' => config('netsendo.ai.chatgpt_plan.client_id'),
            'redirect_uri' => PlanHttp::auth('/deviceauth/callback'),
        ]);

        try {
            $response = $send();
        } catch (ConnectionException) {
            return $send();
        }

        return $response->serverError() ? $send() : $response;
    }

    /** Only the step and a status, a reason or a class: a message may repeat what was sent or answered. */
    private function log(string $step, string $problem): void
    {
        Log::warning('ChatGPT plan: the sign-in failed.', ['step' => $step, 'problem' => $problem]);
    }

    /** @param  array<string, mixed>  $attempt */
    private function remember(User $user, array $attempt): void
    {
        Cache::put($this->key($user), $attempt, Carbon::createFromTimestamp($attempt['expires_at']));
    }

    /** @return ?array<string, mixed> */
    private function attempt(User $user): ?array
    {
        $attempt = Cache::get($this->key($user));

        return is_array($attempt) && $attempt['expires_at'] > now()->getTimestamp() ? $attempt : null;
    }

    /** @param  array<string, mixed>  $attempt */
    private function isDue(array $attempt): bool
    {
        return $attempt['next_poll_at'] <= now()->getTimestamp();
    }

    /** @param  array<string, mixed>  $attempt */
    private function isCurrent(User $user, array $attempt): bool
    {
        return ($this->attempt($user)['device_auth_id'] ?? null) === $attempt['device_auth_id'];
    }

    /**
     * Forgets the attempt, but not a newer one that has taken its place.
     *
     * @param  array<string, mixed>  $attempt
     */
    private function end(User $user, array $attempt): void
    {
        if ($this->isCurrent($user, $attempt)) {
            $this->cancel($user);
        }
    }

    /** When the code stops working: what OpenAI says, but at most fifteen minutes from now. */
    private function expiry(mixed $stated): Carbon
    {
        $latest = now()->addMinutes(self::CODE_LIFE_MINUTES);

        try {
            $expires = is_string($stated) ? Carbon::parse($stated) : $latest;
        } catch (Throwable) {
            return $latest;
        }

        return $expires->isFuture() && $expires->lt($latest) ? $expires : $latest;
    }

    private function key(User $user): string
    {
        return "chatgpt-plan-login:{$user->id}";
    }

    private function request(): PendingRequest
    {
        return PlanHttp::request(self::REQUEST_TIMEOUT)->acceptJson();
    }
}

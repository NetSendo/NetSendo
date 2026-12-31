<?php

namespace App\Services\AI\ChatGptPlan;

use App\Models\AiBrainSettings;
use App\Models\AiIntegration;
use App\Models\User;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Stores the tokens of the ChatGPT plan and keeps the access token valid. */
final class PlanTokens
{
    /** The claim of OpenAI's tokens that describes the account. */
    private const ACCOUNT_CLAIM = 'https://api.openai.com/auth';

    /** Errors that mean the sign-in is gone; anything else is worth another try later. */
    private const SIGN_IN_GONE = ['invalid_grant', 'refresh_token_reused', 'invalid_token', 'invalid_request'];

    /** Seconds; shorter than the wait for the lock, and that shorter than the lock's life. */
    private const REQUEST_TIMEOUT = 15;

    private const LOCK_WAIT = 20;

    private const LOCK_LIFE = 60;

    /** The last moment a TIMESTAMP column can hold. */
    private const MAX_TIMESTAMP = 2147483647;

    public function __construct(private readonly PlanState $state)
    {
    }

    /**
     * Saves the tokens of a new sign-in, the first or a repeated one, in the installation's
     * single plan row. The first one makes the plan what Brain uses for the person who signed in;
     * after a repeated one Brain's settings stay as they are.
     *
     * @param  array<string, mixed>  $tokens  OpenAI's answer to the token exchange
     *
     * @throws PlanRefused
     */
    public function accept(#[\SensitiveParameter] array $tokens, User $by): AiIntegration
    {
        if ($this->text($tokens, 'access_token') === null || $this->text($tokens, 'refresh_token') === null) {
            throw new PlanRefused('refused');
        }

        // Without the account no request can be made, so the plan would only seem connected
        if (! isset($this->columns($tokens)['oauth_account_id'])) {
            throw new PlanRefused('refused');
        }

        // Two first sign-ins at once must not make two rows
        $plan = $this->locked('chatgpt-plan-accept', function () use ($tokens, $by): AiIntegration {
            $existing = AiIntegration::chatGptPlan();

            return $existing === null
                ? $this->store($tokens, $by)
                // A renewal under way must not end by judging or replacing the new tokens
                : $this->locked($this->renewalLock($existing), fn () => $this->store($tokens, $by));
        });

        if ($plan->wasRecentlyCreated) {
            $this->moveBrainTo($plan, $by);
        }

        return $plan;
    }

    /**
     * A first connection moves Brain to the plan for everybody: the Brain model and the models
     * assigned to kinds of work. A model assigned to a kind of work wins over the Brain model, so
     * leaving those would keep Brain on the other provider. Each can be set again afterwards.
     */
    private function moveBrainTo(AiIntegration $plan, User $by): void
    {
        // The administrator may not have opened Brain yet
        AiBrainSettings::getForUser($by->id);

        AiBrainSettings::query()->update([
            'preferred_integration_id' => $plan->id,
            'preferred_model' => null,
            'model_routing' => null,
        ]);
    }

    /**
     * An access token with at least renew_before_seconds left, renewed when needed.
     *
     * @throws PlanSignInRequired|PlanRefused
     */
    public function fresh(AiIntegration $plan): string
    {
        return $this->validToken($plan) ?? $this->renewed($plan, fn () => $this->validToken($plan));
    }

    /**
     * An access token to repeat a call with after OpenAI answered 401 to $refused. When another
     * process has already stored a different one, that one is returned.
     *
     * @throws PlanSignInRequired|PlanRefused
     */
    public function renewAfterRefusal(AiIntegration $plan, #[\SensitiveParameter] string $refused): string
    {
        return $this->renewed(
            $plan,
            fn () => $plan->oauth_access_token === $refused ? null : ($plan->oauth_access_token ?: null),
        );
    }

    /**
     * What a token says about the account and its expiry, under the token's own keys. The
     * signature is not checked: the values only fill headers. Empty for an unreadable token.
     *
     * @return array{exp?: int, 'https://api.openai.com/auth'?: array<string, mixed>}
     */
    public function claims(#[\SensitiveParameter] string $jwt): array
    {
        $payload = json_decode((string) base64_decode(strtr(explode('.', $jwt)[1] ?? '', '-_', '+/')), true);

        if (! is_array($payload)) {
            return [];
        }

        return array_filter([
            'exp' => is_numeric($payload['exp'] ?? null) ? (int) $payload['exp'] : null,
            self::ACCOUNT_CLAIM => is_array($payload[self::ACCOUNT_CLAIM] ?? null) ? $payload[self::ACCOUNT_CLAIM] : null,
        ], fn ($claim) => $claim !== null);
    }

    /** Tells OpenAI that the sign-in is no longer used. Never throws: a failure is only logged. */
    public function revoke(AiIntegration $plan): void
    {
        try {
            // The stored token: a renewal may have replaced the one in memory
            $token = ($plan->fresh() ?? $plan)->oauth_refresh_token;

            if (blank($token)) {
                return;
            }

            $response = $this->request()->post(PlanHttp::auth('/oauth/revoke'), [
                'token' => $token,
                'token_type_hint' => 'refresh_token',
                'client_id' => config('netsendo.ai.chatgpt_plan.client_id'),
            ]);
            $problem = $response->successful() ? null : "status {$response->status()}";
        } catch (Throwable $e) {
            // Its message may repeat what was sent or answered
            $problem = $e::class;
        }

        if ($problem !== null) {
            Log::warning('ChatGPT plan: the sign-in could not be revoked.', ['problem' => $problem]);
        }
    }

    /**
     * Revokes the sign-in and deletes the plan, together with what Brain's settings say about it.
     * Under the renewal lock, so that a renewal under way cannot leave a new sign-in alive at
     * OpenAI. When the lock is not to be had, the plan is disconnected all the same.
     */
    public function disconnect(AiIntegration $plan): void
    {
        $disconnect = function () use ($plan): void {
            $this->revoke($plan);

            DB::transaction(function () use ($plan): void {
                // The foreign key would clear the integration but leave the model
                AiBrainSettings::where('preferred_integration_id', $plan->id)
                    ->update(['preferred_integration_id' => null, 'preferred_model' => null]);
                $plan->delete();
            });
        };

        try {
            $this->locked($this->renewalLock($plan), $disconnect);
        } catch (PlanRefused) {
            $disconnect();
        }
    }

    /** The access token in the model, if it may be used for a while yet. */
    private function validToken(AiIntegration $plan): ?string
    {
        $until = $plan->oauth_expires_at;
        $needed = now()->addSeconds((int) config('netsendo.ai.chatgpt_plan.renew_before_seconds'));

        return $plan->plan_status !== AiIntegration::PLAN_SIGN_IN && $until !== null && $until->gte($needed)
            ? ($plan->oauth_access_token ?: null)
            : null;
    }

    /**
     * One process renews at a time: a refresh token works once, and using a spent one makes
     * OpenAI drop the sign-in. Whoever waited reads the row again and takes what is there.
     *
     * @param  Closure(): ?string  $stored  the token in the re-read row, when it will do
     *
     * @throws PlanSignInRequired|PlanRefused
     */
    private function renewed(AiIntegration $plan, Closure $stored): string
    {
        if (! AiIntegration::chatGptPlanEnabled()) {
            throw new PlanRefused('switched_off');
        }

        return $this->locked($this->renewalLock($plan), function () use ($plan, $stored): string {
            try {
                $plan->refresh();
            } catch (ModelNotFoundException) {
                throw new PlanSignInRequired; // disconnected in the meantime
            }

            if ($plan->plan_status === AiIntegration::PLAN_SIGN_IN || blank($plan->oauth_refresh_token)) {
                throw PlanState::obstacle() ?? new PlanSignInRequired;
            }

            return $stored() ?? $this->renew($plan);
        });
    }

    /** @throws PlanSignInRequired|PlanRefused */
    private function renew(AiIntegration $plan): string
    {
        try {
            $response = $this->request()->post(PlanHttp::auth('/oauth/token'), [
                'grant_type' => 'refresh_token',
                'refresh_token' => $plan->oauth_refresh_token,
                'client_id' => config('netsendo.ai.chatgpt_plan.client_id'),
            ]);
        } catch (ConnectionException) {
            throw new PlanRefused('temporary');
        }

        if ($this->signInGone($response)) {
            $this->state->signInAgain($plan);

            throw new PlanSignInRequired;
        }

        $tokens = $response->successful() ? $response->json() : null;

        if (! is_array($tokens) || $this->text($tokens, 'access_token') === null) {
            throw new PlanRefused('temporary', $response->status());
        }

        $plan->forceFill($this->columns($tokens))->save();

        return $plan->oauth_access_token;
    }

    private function signInGone(Response $response): bool
    {
        if ($response->successful() || $response->tooManyRequests() || $response->serverError()) {
            return false;
        }

        $error = $response->json('error');

        return $response->unauthorized()
            || in_array(is_array($error) ? ($error['code'] ?? null) : $error, self::SIGN_IN_GONE, true);
    }

    private function store(#[\SensitiveParameter] array $tokens, User $by): AiIntegration
    {
        $plan = AiIntegration::chatGptPlan()
            ?? (new AiIntegration)->forceFill(['provider' => AiIntegration::CHATGPT_PLAN, 'name' => 'ChatGPT']);
        $account = $plan->oauth_account_id;

        $plan->forceFill([
            // A new sign-in may be of another account: nothing of the old one stays
            'oauth_account_id' => null,
            'oauth_residency' => null,
            'plan_type' => null,
            ...$this->columns($tokens),
            'is_active' => true,
            'connected_by' => $by->id,
            'plan_status' => AiIntegration::PLAN_CONNECTED,
            'plan_reason' => null,
            'plan_limited_until' => null,
            'default_model' => $plan->default_model ?: config('netsendo.ai.chatgpt_plan.models.0.model_id'),
        ])->save();

        // Another account may offer other models; its own list is read after the sign-in
        if ($account !== null && $account !== $plan->oauth_account_id) {
            $plan->models()->where('is_custom', false)->delete();
            $plan->unsetRelation('models');
        }

        return $plan;
    }

    /**
     * The columns an answer with tokens fills. What it does not say is left out, so a renewal
     * keeps the old refresh token and account.
     *
     * @return array<string, mixed>
     */
    private function columns(#[\SensitiveParameter] array $tokens): array
    {
        $claims = $this->claims($tokens['access_token']);
        $account = $claims[self::ACCOUNT_CLAIM]
            ?? $this->claims($this->text($tokens, 'id_token') ?? '')[self::ACCOUNT_CLAIM]
            ?? null;

        $expires = $claims['exp']
            ?? now()->getTimestamp() + (is_numeric($tokens['expires_in'] ?? null) ? (int) $tokens['expires_in'] : 3600);

        $columns = [
            'oauth_access_token' => $tokens['access_token'],
            'oauth_expires_at' => Carbon::createFromTimestamp(min($expires, self::MAX_TIMESTAMP), config('app.timezone')),
        ];

        if (($refresh = $this->text($tokens, 'refresh_token')) !== null) {
            $columns['oauth_refresh_token'] = $refresh;
        }

        if (($id = $this->text($account ?? [], 'chatgpt_account_id', 255)) !== null) {
            $columns['oauth_account_id'] = $id;
            $columns['oauth_residency'] = $this->text($account, 'chatgpt_data_residency', 64)
                ?? $this->text($account, 'chatgpt_compute_residency', 64);
            $columns['plan_type'] = $this->text($account, 'chatgpt_plan_type', 64);
        }

        return $columns;
    }

    /** A non-empty text under $key that fits its column, else null. */
    private function text(#[\SensitiveParameter] array $values, string $key, int $max = PHP_INT_MAX): ?string
    {
        $value = $values[$key] ?? null;

        return is_string($value) && $value !== '' && mb_strlen($value) <= $max ? $value : null;
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     *
     * @throws PlanRefused
     */
    private function locked(string $name, Closure $work): mixed
    {
        try {
            return Cache::lock($name, self::LOCK_LIFE)->block(self::LOCK_WAIT, $work);
        } catch (LockTimeoutException) {
            throw new PlanRefused('temporary');
        }
    }

    private function renewalLock(AiIntegration $plan): string
    {
        return "chatgpt-plan-renew:{$plan->id}";
    }

    private function request(): PendingRequest
    {
        return PlanHttp::request(self::REQUEST_TIMEOUT)->asForm()->acceptJson();
    }
}

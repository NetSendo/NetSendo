<?php

namespace Tests\Feature\Ai\ChatGptPlan;

use App\Models\AiBrainSettings;
use App\Models\AiIntegration;
use App\Models\Notification;
use App\Models\User;
use App\Services\AI\ChatGptPlan\PlanException;
use App\Services\AI\ChatGptPlan\PlanLimitReached;
use App\Services\AI\ChatGptPlan\PlanRefused;
use App\Services\AI\ChatGptPlan\PlanSignInRequired;
use App\Services\AI\ChatGptPlan\PlanState;
use App\Services\AI\ChatGptPlan\PlanTokens;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Illuminate\Support\Sleep;
use Tests\Feature\Ai\ChatGptPlan\Concerns\FakesChatGptPlan;
use Tests\TestCase;

/** Keeping the sign-in of a ChatGPT plan valid, and telling people when its state changes. */
class PlanTokensTest extends TestCase
{
    use FakesChatGptPlan;
    use RefreshDatabase;

    private const TOKEN = 'https://auth.openai.com/oauth/token';

    private const REVOKE = 'https://auth.openai.com/oauth/revoke';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeSecond();
        Http::preventStrayRequests();
        $this->admin = User::factory()->create(['locale' => 'en', 'timezone' => 'Europe/Warsaw']);
    }

    private function tokens(): PlanTokens
    {
        return app(PlanTokens::class);
    }

    private function state(): PlanState
    {
        return app(PlanState::class);
    }

    /** A plan whose access token runs out in two minutes. */
    private function expiringPlan(array $overrides = []): AiIntegration
    {
        $expires = now()->addMinutes(2);

        return $this->plan(array_merge([
            'oauth_access_token' => $this->jwt([], $expires->getTimestamp()),
            'oauth_expires_at' => $expires,
            'connected_by' => $this->admin->id,
        ], $overrides));
    }

    private function openAi(): AiIntegration
    {
        return AiIntegration::create(['provider' => 'openai', 'name' => 'My OpenAI key', 'api_key' => 'sk-test', 'is_active' => true]);
    }

    /** @param  class-string<PlanException>  $class */
    private function refusal(string $class, callable $call): PlanException
    {
        try {
            $call();
        } catch (PlanException $e) {
            $this->assertInstanceOf($class, $e);

            return $e;
        }

        $this->fail("{$class} was not thrown.");
    }

    private function assertNoSecrets(string $text, AiIntegration $plan): void
    {
        $this->assertStringNotContainsString($plan->oauth_access_token, $text);
        $this->assertStringNotContainsString($plan->oauth_refresh_token, $text);
    }

    public function test_a_token_with_time_left_is_used_as_it_is(): void
    {
        $plan = $this->plan();

        $this->assertSame($plan->oauth_access_token, $this->tokens()->fresh($plan));
        Http::assertNothingSent();
    }

    public function test_a_token_about_to_run_out_is_renewed(): void
    {
        $plan = $this->expiringPlan(['oauth_residency' => 'eu']);
        $expires = now()->addDays(10);
        $new = $this->jwt(['chatgpt_plan_type' => 'pro'], $expires->getTimestamp());
        $lockFree = null;
        Http::fake([self::TOKEN => function () use ($plan, $new, &$lockFree) {
            $lockFree = Cache::lock("chatgpt-plan-renew:{$plan->id}", 5)->get();

            return Http::response(['access_token' => $new, 'refresh_token' => 'refresh-new']);
        }]);

        $this->assertSame($new, $this->tokens()->fresh($plan));

        $this->assertFalse($lockFree, 'The renewal ran without its lock.');
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request->isForm()
            && $request->hasHeader('Accept', 'application/json')
            && $request->hasHeader('User-Agent', 'NetSendo/' . config('netsendo.version'))
            && $request->data() === [
                'grant_type' => 'refresh_token',
                'refresh_token' => 'refresh-test',
                'client_id' => config('netsendo.ai.chatgpt_plan.client_id'),
            ]);
        $stored = $plan->fresh();
        $this->assertSame($new, $stored->oauth_access_token);
        $this->assertSame('refresh-new', $stored->oauth_refresh_token);
        $this->assertSame($expires->getTimestamp(), $stored->oauth_expires_at->getTimestamp());
        $this->assertSame('pro', $stored->plan_type);
        $this->assertNull($stored->oauth_residency);
    }

    public function test_a_renewal_without_a_new_refresh_token_keeps_the_old_one(): void
    {
        $plan = $this->expiringPlan();
        // Not a readable token: its time comes from expires_in, the account stays
        Http::fake([self::TOKEN => Http::response(['access_token' => 'opaque', 'expires_in' => 7200])]);

        $this->assertSame('opaque', $this->tokens()->fresh($plan));

        $stored = $plan->fresh();
        $this->assertSame('refresh-test', $stored->oauth_refresh_token);
        $this->assertSame(now()->addSeconds(7200)->getTimestamp(), $stored->oauth_expires_at->getTimestamp());
        $this->assertSame('acc-test', $stored->oauth_account_id);
    }

    public function test_a_token_another_process_renewed_is_taken_without_a_request(): void
    {
        $stale = $this->expiringPlan();
        $new = $this->jwt(['chatgpt_plan_type' => 'pro']);
        AiIntegration::find($stale->id)->forceFill([
            'oauth_access_token' => $new,
            'oauth_refresh_token' => 'refresh-new',
            'oauth_expires_at' => now()->addHours(8),
        ])->save();

        $this->assertSame($new, $this->tokens()->fresh($stale));
        Http::assertNothingSent();
    }

    #[DataProvider('goneSignIns')]
    public function test_a_sign_in_that_is_gone_is_reported_once(mixed $body, int $status): void
    {
        $plan = $this->expiringPlan();
        Http::fake([self::TOKEN => Http::response($body, $status)]);

        $e = $this->refusal(PlanSignInRequired::class, fn () => $this->tokens()->fresh($plan));

        $this->assertNoSecrets((string) $e, $plan);
        $this->assertSame(AiIntegration::PLAN_SIGN_IN, $plan->fresh()->plan_status);
        $notification = Notification::sole();
        $this->assertSame($this->admin->id, $notification->user_id);
        $this->assertSame(Notification::TYPE_WARNING, $notification->type);
        $this->assertSame('/settings/ai-integrations', $notification->action_url);
        $this->assertNoSecrets($notification->title . $notification->message, $plan);

        $this->refusal(PlanSignInRequired::class, fn () => $this->tokens()->fresh($plan));
        $this->refusal(PlanSignInRequired::class, fn () => $this->tokens()->renewAfterRefusal($plan, $plan->oauth_access_token));
        Http::assertSentCount(1);
        $this->assertSame(1, Notification::count());
    }

    public static function goneSignIns(): array
    {
        return [
            'invalid_grant' => [['error' => 'invalid_grant', 'error_description' => 'refresh-test'], 400],
            'reused' => [['error' => ['code' => 'refresh_token_reused', 'message' => 'refresh-test']], 400],
            'status 401' => [[], 401],
        ];
    }

    #[DataProvider('temporaryTroubles')]
    public function test_a_temporary_trouble_changes_nothing(mixed $body, int $status): void
    {
        $plan = $this->expiringPlan();
        Http::fake([self::TOKEN => Http::response($body, $status)]);

        $e = $this->refusal(PlanRefused::class, fn () => $this->tokens()->fresh($plan));

        $this->assertSame('temporary', $e->reason);
        $this->assertSame($status, $e->status);
        $this->assertNoSecrets((string) $e, $plan);
        $this->assertSame($plan->getRawOriginal(), $plan->fresh()->getRawOriginal());
        $this->assertSame(0, Notification::count());
    }

    public static function temporaryTroubles(): array
    {
        return [
            'too many requests' => [['error' => 'invalid_request'], 429],
            'outage' => [['error' => 'invalid_request'], 503],
            'not JSON' => ['<html>refresh-test</html>', 200],
            'unknown refusal' => [['error' => 'something_else'], 400],
        ];
    }

    public function test_a_lost_connection_is_temporary(): void
    {
        $plan = $this->expiringPlan();
        Http::fake([self::TOKEN => Http::failedConnection('refresh-test')]);

        $e = $this->refusal(PlanRefused::class, fn () => $this->tokens()->fresh($plan));

        $this->assertSame('temporary', $e->reason);
        $this->assertNoSecrets((string) $e, $plan);
        $this->assertSame(AiIntegration::PLAN_CONNECTED, $plan->fresh()->plan_status);
    }

    public function test_a_disconnected_plan_asks_for_a_sign_in(): void
    {
        $plan = $this->expiringPlan();
        AiIntegration::whereKey($plan->id)->delete();

        $this->refusal(PlanSignInRequired::class, fn () => $this->tokens()->fresh($plan));
        Http::assertNothingSent();
    }

    public function test_after_a_refusal_the_stored_token_is_taken_unless_it_is_the_refused_one(): void
    {
        $plan = $this->plan();
        $stored = $plan->oauth_access_token;
        $new = $this->jwt(['chatgpt_plan_type' => 'pro']);
        Http::fake([self::TOKEN => Http::response(['access_token' => $new, 'refresh_token' => 'refresh-new'])]);

        $this->assertSame($stored, $this->tokens()->renewAfterRefusal($plan, 'another-token'));
        Http::assertNothingSent();

        $this->assertSame($new, $this->tokens()->renewAfterRefusal($plan, $stored));
        Http::assertSentCount(1);
        $this->assertSame('refresh-new', $plan->fresh()->oauth_refresh_token);
    }

    public function test_claims_reads_the_account_and_the_expiry(): void
    {
        $this->assertSame([
            'exp' => 1800000000,
            'https://api.openai.com/auth' => ['chatgpt_account_id' => 'acc-test', 'chatgpt_plan_type' => 'plus'],
        ], $this->tokens()->claims($this->jwt(['chatgpt_plan_type' => 'plus'], 1800000000)));

        foreach (['', 'opaque', 'a.b.c', 'a.' . base64_encode('"text"') . '.c'] as $unreadable) {
            $this->assertSame([], $this->tokens()->claims($unreadable));
        }
    }

    public function test_the_account_is_read_from_the_id_token_when_the_access_token_lacks_it(): void
    {
        $plan = $this->tokens()->accept([
            'access_token' => 'opaque',
            'refresh_token' => 'refresh-new',
            'id_token' => $this->jwt(['chatgpt_account_id' => 'acc-id', 'chatgpt_data_residency' => 'eu']),
        ], $this->admin);

        $this->assertSame('acc-id', $plan->oauth_account_id);
        $this->assertSame('eu', $plan->oauth_residency);
        // Neither exp nor expires_in: an hour
        $this->assertSame(now()->addHour()->getTimestamp(), $plan->oauth_expires_at->getTimestamp());
    }

    public function test_the_models_of_another_account_are_forgotten(): void
    {
        $plan = $this->plan();
        $plan->models()->create(['model_id' => 'gpt-9', 'display_name' => 'GPT-9', 'is_custom' => false]);
        $plan->models()->create(['model_id' => 'mine', 'display_name' => 'Mine', 'is_custom' => true]);
        $signIn = function (string $account) use ($plan): array {
            $this->tokens()->accept([
                'access_token' => $this->jwt(['chatgpt_account_id' => $account]), 'refresh_token' => 'refresh-new',
            ], $this->admin);

            return $plan->models()->orderBy('id')->pluck('model_id')->all();
        };

        $this->assertSame(['gpt-9', 'mine'], $signIn('acc-test'));
        $this->assertSame(['mine'], $signIn('acc-other'));
    }

    public function test_revoke_tells_openai(): void
    {
        $plan = $this->plan();
        Http::fake([self::REVOKE => Http::response([])]);

        $this->tokens()->revoke($plan);

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request->isForm() && $request->data() === [
            'token' => 'refresh-test',
            'token_type_hint' => 'refresh_token',
            'client_id' => config('netsendo.ai.chatgpt_plan.client_id'),
        ]);
    }

    public function test_a_failed_revoke_is_only_logged_without_the_token(): void
    {
        $plan = $this->plan();
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $log) use (&$logged) {
            $logged[] = $log->message . json_encode($log->context);
        });
        Http::fake([self::REVOKE => Http::sequence()
            ->push('refresh-test', 500)
            ->pushFailedConnection('refresh-test')]);

        $this->tokens()->revoke($plan);
        $this->tokens()->revoke($plan);

        Http::assertSentCount(2);
        $this->assertCount(2, $logged);
        $this->assertNoSecrets(implode("\n", $logged), $plan);
    }

    public function test_a_limit_is_reported_once_and_names_who_takes_over(): void
    {
        $this->openAi();
        $plan = $this->plan(['connected_by' => $this->admin->id]);
        $until = now()->addHours(2);

        $this->state()->limited($plan, $until);
        $this->state()->limited($plan, $until->copy()->subHour());
        $this->assertSame($until->getTimestamp(), $plan->fresh()->plan_limited_until->getTimestamp());
        $this->state()->limited($plan, $until->copy()->addHour());

        $this->assertSame(AiIntegration::PLAN_LIMITED, $plan->plan_status);
        $this->assertSame($until->copy()->addHour()->getTimestamp(), $plan->plan_limited_until->getTimestamp());
        $notification = Notification::sole();
        $this->assertSame(Notification::TYPE_WARNING, $notification->type);
        $this->assertStringContainsString($until->copy()->setTimezone('Europe/Warsaw')->format('Y-m-d H:i'), $notification->message);
        $this->assertStringEndsWith(__('ai.chatgpt_plan.notifications.taken_over_by', ['name' => 'My OpenAI key'], 'en'), $notification->message);
    }

    public function test_a_limit_without_a_time_gets_one_and_says_nobody_takes_over(): void
    {
        $plan = $this->plan(['connected_by' => $this->admin->id]);

        $this->state()->limited($plan, null);

        $this->assertSame(
            now()->addMinutes(config('netsendo.ai.chatgpt_plan.limit_retry_minutes'))->getTimestamp(),
            $plan->fresh()->plan_limited_until->getTimestamp(),
        );
        $this->assertStringEndsWith(__('ai.chatgpt_plan.notifications.nobody_takes_over', [], 'en'), Notification::sole()->message);
    }

    public function test_the_limit_time_is_stored_in_the_time_zone_of_the_application(): void
    {
        $plan = $this->plan();
        $until = now()->addHours(2);

        $this->state()->limited($plan, $until->copy()->setTimezone('Asia/Tokyo'));

        $this->assertSame($until->getTimestamp(), $plan->fresh()->plan_limited_until->getTimestamp());
    }

    /** @return array<string, array{string, string, string}> */
    public static function rests(): array
    {
        return [
            'no such access' => ['notIncluded', AiIntegration::PLAN_SIGN_IN, 'not_included'],
            'server not accepted' => ['blocked', AiIntegration::PLAN_LIMITED, 'blocked'],
        ];
    }

    #[DataProvider('rests')]
    public function test_a_plan_that_cannot_answer_rests_and_says_why_once(string $report, string $status, string $reason): void
    {
        $this->openAi();
        $plan = $this->plan(['connected_by' => $this->admin->id]);

        $this->state()->{$report}($plan);
        $this->state()->{$report}($plan);

        $this->assertSame([$status, $reason, false], [$plan->plan_status, $plan->plan_reason, $plan->isUsable()]);
        $this->assertEquals($status === AiIntegration::PLAN_LIMITED ? now()->addMinutes(15) : null, $plan->plan_limited_until);
        $text = fn (string $key, array $with = []) => __("ai.chatgpt_plan.notifications.{$key}", $with, 'en');
        $this->assertSame(
            [$text("{$reason}_title"), $text("{$reason}_message").' '.$text('taken_over_by', ['name' => 'My OpenAI key'])],
            [Notification::sole()->title, Notification::sole()->message],
        );

        // Everybody who asks hears the same reason
        $this->assertSame(__("ai.chatgpt_plan.errors.{$reason}"), PlanState::obstacle()->getMessage());

        // A new sign-in starts afresh
        $this->tokens()->accept(['access_token' => $this->jwt(), 'refresh_token' => 'refresh-new'], $this->admin);
        $this->assertSame([AiIntegration::PLAN_CONNECTED, null], [$plan->refresh()->plan_status, $plan->plan_reason]);
    }

    public function test_another_reason_counts_only_when_the_plan_was_tried_again(): void
    {
        $plan = $this->plan(['connected_by' => $this->admin->id]);
        $this->state()->limited($plan, now()->addHours(2));

        // The answer to a request sent before the limit was met
        $this->state()->blocked($plan);
        $this->assertNull($plan->fresh()->plan_reason);
        $this->assertSame(1, Notification::count());

        $this->travel(3)->hours();
        $this->state()->blocked($plan);
        $this->assertSame('blocked', $plan->fresh()->plan_reason);
        $this->assertSame(2, Notification::count());

        $this->travel(16)->minutes();
        $this->state()->blocked($plan);
        $this->assertFalse($plan->fresh()->isUsable());
        $this->assertSame(2, Notification::count());

        $this->travel(16)->minutes();
        $this->state()->working($plan);
        $this->assertSame([AiIntegration::PLAN_CONNECTED, null], [$plan->fresh()->plan_status, $plan->fresh()->plan_reason]);
    }

    public function test_a_sign_in_that_names_no_account_is_refused(): void
    {
        $token = $this->jwt(['chatgpt_account_id' => null]);

        $e = $this->refusal(PlanRefused::class, fn () => $this->tokens()->accept(['access_token' => $token, 'refresh_token' => 'r'], $this->admin));

        $this->assertSame('refused', $e->reason);
        $this->assertSame(0, AiIntegration::count());
        $this->assertNull(AiBrainSettings::getForUser($this->admin->id)->preferred_integration_id);
    }

    public function test_only_the_first_sign_in_changes_what_brain_uses(): void
    {
        $openai = $this->openAi();
        $signIn = fn () => $this->tokens()->accept(['access_token' => $this->jwt(), 'refresh_token' => 'r'], $this->admin);
        $settings = AiBrainSettings::getForUser($this->admin->id);

        $plan = $signIn();
        $this->assertSame($plan->id, (int) $settings->refresh()->preferred_integration_id);

        $settings->update(['preferred_integration_id' => $openai->id, 'preferred_model' => 'gpt-5.2']);
        $signIn();
        $this->assertSame([$openai->id, 'gpt-5.2'], [(int) $settings->refresh()->preferred_integration_id, $settings->preferred_model]);
    }

    public function test_a_renewal_that_never_gets_its_turn_is_temporary(): void
    {
        Sleep::fake(syncWithCarbon: true);
        $plan = $this->expiringPlan();
        Cache::lock("chatgpt-plan-renew:{$plan->id}", 600)->get();

        $e = $this->refusal(PlanRefused::class, fn () => $this->tokens()->fresh($plan));

        $this->assertSame('temporary', $e->reason);
        Http::assertNothingSent();
    }

    public function test_a_late_limit_does_not_hide_that_a_sign_in_is_needed(): void
    {
        $plan = $this->plan(['plan_status' => AiIntegration::PLAN_SIGN_IN]);

        $this->state()->limited($plan, now()->addHour());

        $this->assertSame(AiIntegration::PLAN_SIGN_IN, $plan->fresh()->plan_status);
        $this->assertSame(0, Notification::count());
    }

    public function test_working_ends_a_limit_and_does_nothing_otherwise(): void
    {
        $plan = $this->plan(['connected_by' => $this->admin->id]);

        $this->state()->working($plan);
        $this->assertSame(0, Notification::count());

        $plan->forceFill(['plan_status' => AiIntegration::PLAN_LIMITED, 'plan_limited_until' => now()->subMinute()])->save();
        $this->state()->working($plan);
        $this->state()->working($plan);

        $this->assertSame(AiIntegration::PLAN_CONNECTED, $plan->fresh()->plan_status);
        $this->assertNull($plan->fresh()->plan_limited_until);
        $this->assertSame(Notification::TYPE_INFO, Notification::sole()->type);
    }

    public function test_without_the_person_who_connected_it_every_administrator_is_told_in_their_language(): void
    {
        $polish = User::factory()->create(['locale' => 'pl']);
        User::factory()->create(['admin_user_id' => $this->admin->id]);
        $plan = $this->plan();

        $this->state()->signInAgain($plan);

        $this->assertEqualsCanonicalizing([$this->admin->id, $polish->id], Notification::pluck('user_id')->all());
        $this->assertSame(
            __('ai.chatgpt_plan.notifications.sign_in_title', [], 'pl'),
            Notification::where('user_id', $polish->id)->sole()->title,
        );
    }

    public function test_the_messages_of_the_exceptions_are_in_the_language_of_the_application(): void
    {
        app()->setLocale('pl');

        $this->assertSame(__('ai.chatgpt_plan.errors.sign_in_again', [], 'pl'), (new PlanSignInRequired)->getMessage());
        $this->assertSame(__('ai.chatgpt_plan.errors.limit', [], 'pl'), (new PlanLimitReached)->getMessage());
        $limit = new PlanLimitReached(now()->addHour());
        $this->assertStringContainsString(now()->addHour()->format('Y-m-d H:i'), $limit->getMessage());
        $this->assertSame(now()->addHour()->getTimestamp(), $limit->until->getTimestamp());
        $this->assertStringEndsWith('Bad model', (new PlanRefused('refused', 400, 'Bad model'))->getMessage());
    }

    public function test_the_texts_have_the_same_keys_in_every_language(): void
    {
        $keys = fn (string $locale) => array_keys(Arr::dot(require lang_path("{$locale}/ai.php")));

        foreach (['pl', 'de', 'es'] as $locale) {
            $this->assertSame($keys('en'), $keys($locale), $locale);
        }
    }
}

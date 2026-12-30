<?php

namespace Tests\Feature\Ai\ChatGptPlan;

use App\Models\AiBrainSettings;
use App\Models\AiIntegration;
use App\Models\User;
use App\Services\AI\ChatGptPlan\PlanLogin;
use App\Services\AI\ChatGptPlan\PlanRefused;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Ai\ChatGptPlan\Concerns\FakesChatGptPlan;
use Tests\TestCase;

/** Signing in to a ChatGPT plan with a one-time code. */
class PlanLoginTest extends TestCase
{
    use FakesChatGptPlan;
    use RefreshDatabase;

    private const CODE = 'https://auth.openai.com/api/accounts/deviceauth/usercode';

    private const ASK = 'https://auth.openai.com/api/accounts/deviceauth/token';

    private const EXCHANGE = 'https://auth.openai.com/oauth/token';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeSecond();
        Http::preventStrayRequests();
        $this->admin = User::factory()->create();
    }

    private function login(): PlanLogin
    {
        return app(PlanLogin::class);
    }

    /** Fakes OpenAI's side of a sign-in; only the answer to the code request has a default. */
    private function fakeOpenAi(mixed $ask = null, mixed $exchange = null, array $code = []): void
    {
        Http::fake(array_filter([
            self::CODE => Http::response(array_merge([
                'device_auth_id' => 'device-secret',
                'user_code' => 'ABCD-EFGHI',
                'interval' => 5,
                'expires_at' => now()->addMinutes(15)->toIso8601String(),
            ], $code)),
            self::ASK => $ask,
            self::EXCHANGE => $exchange,
        ]));
    }

    private function approved(): mixed
    {
        return Http::response([
            'authorization_code' => 'auth-code-secret',
            'code_verifier' => 'verifier-secret',
            'code_challenge' => 'challenge',
        ]);
    }

    public function test_start_asks_for_a_code_and_returns_only_what_the_panel_needs(): void
    {
        config(['netsendo.ai.chatgpt_plan.client_id' => 'app_from_config']);
        $this->fakeOpenAi();

        $started = $this->login()->start($this->admin);

        $this->assertSame([
            'user_code' => 'ABCD-EFGHI',
            'page' => config('netsendo.ai.chatgpt_plan.device_page'),
            'interval' => 5,
            'expires_at' => now()->addMinutes(15)->toIso8601String(),
        ], $started);
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request->url() === self::CODE
            && $request->isJson()
            && $request->data() === ['client_id' => 'app_from_config']
            && $request->hasHeader('User-Agent', 'NetSendo/' . config('netsendo.version')));
    }

    public function test_start_accepts_the_other_spelling_of_the_code_and_a_text_interval(): void
    {
        $this->fakeOpenAi(code: ['user_code' => null, 'usercode' => 'WXYZ-12345', 'interval' => '5']);

        $started = $this->login()->start($this->admin);

        $this->assertSame('WXYZ-12345', $started['user_code']);
        $this->assertSame(5, $started['interval']);
    }

    public function test_a_code_lives_at_most_fifteen_minutes_and_is_asked_about_at_most_every_three_seconds(): void
    {
        $this->fakeOpenAi(code: ['interval' => 1, 'expires_at' => now()->addDay()->toIso8601String()]);

        $started = $this->login()->start($this->admin);

        $this->assertSame(3, $started['interval']);
        $this->assertSame(now()->addMinutes(15)->toIso8601String(), $started['expires_at']);
    }

    #[DataProvider('refusedStarts')]
    public function test_a_start_that_is_refused_says_why(mixed $body, int $status, string $reason): void
    {
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $log) use (&$logged) {
            $logged[] = [$log->message, $log->context];
        });
        Http::fake([self::CODE => Http::response($body, $status)]);

        try {
            $this->login()->start($this->admin);
            $this->fail('The sign-in started.');
        } catch (PlanRefused $e) {
            $this->assertSame($reason, $e->reason);
            $this->assertSame($status, $e->status);
            $this->assertSame($reason === 'refused'
                ? __('ai.chatgpt_plan.errors.refused_code', ['code' => $status])
                : __("ai.chatgpt_plan.errors.{$reason}"), $e->getMessage());
        }

        $problem = $status === 200 ? 'answer without a code' : "status {$status}";
        $this->assertSame([['ChatGPT plan: the sign-in failed.', ['step' => 'code', 'problem' => $problem]]], $logged);
    }

    public static function refusedStarts(): array
    {
        return [
            'too many codes' => [[], 429, 'throttled'],
            'outage' => [[], 503, 'temporary'],
            'not JSON' => ['<html>', 200, 'temporary'],
            'no code' => [['device_auth_id' => 'device-secret'], 200, 'temporary'],
            'refusal' => [['error' => 'nope'], 400, 'refused'],
        ];
    }

    public function test_a_start_without_a_connection_is_temporary(): void
    {
        Http::fake([self::CODE => Http::failedConnection()]);

        try {
            $this->login()->start($this->admin);
            $this->fail('The sign-in started.');
        } catch (PlanRefused $e) {
            $this->assertSame('temporary', $e->reason);
        }
    }

    public function test_a_poll_before_its_time_sends_nothing(): void
    {
        $this->fakeOpenAi();
        $this->login()->start($this->admin);

        $this->assertSame('pending', $this->login()->poll($this->admin));
        Http::assertSentCount(1);
    }

    public function test_the_code_not_typed_yet_is_pending(): void
    {
        $this->fakeOpenAi(ask: Http::sequence()->push([], 403)->push([], 404));
        $this->login()->start($this->admin);

        $this->travel(6)->seconds();
        $this->assertSame('pending', $this->login()->poll($this->admin));
        // The next question waits for the interval again
        $this->assertSame('pending', $this->login()->poll($this->admin));
        Http::assertSentCount(2);

        $this->travel(6)->seconds();
        $this->assertSame('pending', $this->login()->poll($this->admin));
        Http::assertSentCount(3);
        Http::assertSent(fn (Request $request) => $request->url() === self::ASK
            && $request->isJson()
            && $request->data() === ['device_auth_id' => 'device-secret', 'user_code' => 'ABCD-EFGHI']);
    }

    public function test_an_approved_code_connects_the_plan(): void
    {
        $expires = now()->addHours(240);
        $access = $this->jwt(['chatgpt_plan_type' => 'pro', 'chatgpt_compute_residency' => 'no_constraint'], $expires->getTimestamp());
        $this->fakeOpenAi($this->approved(), Http::response([
            'access_token' => $access,
            'refresh_token' => 'refresh-new',
            'id_token' => 'x',
            'expires_in' => 60,
        ]));
        AiBrainSettings::getForUser($this->admin->id)->update(['preferred_model' => 'gpt-5.2']);

        $this->login()->start($this->admin);
        $this->travel(6)->seconds();

        $this->assertSame('connected', $this->login()->poll($this->admin));

        Http::assertSent(fn (Request $request) => $request->url() === self::EXCHANGE
            && $request->isForm()
            && $request->hasHeader('User-Agent', 'NetSendo/' . config('netsendo.version'))
            && $request->data() === [
                'grant_type' => 'authorization_code',
                'code' => 'auth-code-secret',
                'code_verifier' => 'verifier-secret',
                'client_id' => config('netsendo.ai.chatgpt_plan.client_id'),
                'redirect_uri' => config('netsendo.ai.chatgpt_plan.auth_url') . '/deviceauth/callback',
            ]);

        $plan = AiIntegration::sole();
        $this->assertSame(AiIntegration::CHATGPT_PLAN, $plan->provider);
        $this->assertSame('ChatGPT', $plan->name);
        $this->assertTrue($plan->is_active);
        $this->assertSame($access, $plan->oauth_access_token);
        $this->assertSame('refresh-new', $plan->oauth_refresh_token);
        $this->assertNotSame('refresh-new', $plan->getRawOriginal('oauth_refresh_token'));
        $this->assertSame($expires->getTimestamp(), $plan->oauth_expires_at->getTimestamp());
        $this->assertSame('acc-test', $plan->oauth_account_id);
        $this->assertSame('no_constraint', $plan->oauth_residency);
        $this->assertSame('pro', $plan->plan_type);
        $this->assertSame($this->admin->id, (int) $plan->connected_by);
        $this->assertSame(AiIntegration::PLAN_CONNECTED, $plan->plan_status);
        $this->assertNull($plan->plan_limited_until);
        $this->assertSame(config('netsendo.ai.chatgpt_plan.models.0.model_id'), $plan->default_model);
        $this->assertTrue($plan->isUsable());

        $settings = AiBrainSettings::getForUser($this->admin->id);
        $this->assertSame($plan->id, (int) $settings->preferred_integration_id);
        $this->assertNull($settings->preferred_model);

        $this->travel(6)->seconds();
        $this->assertSame('expired', $this->login()->poll($this->admin));
        Http::assertSentCount(3);
    }

    public function test_the_first_connection_moves_every_brain_model_setting_to_the_plan(): void
    {
        $openai = AiIntegration::create(['provider' => 'openai', 'name' => 'OpenAI', 'api_key' => 'sk-test', 'default_model' => 'gpt-5.2', 'is_active' => true]);
        $member = User::factory()->create();
        foreach ([$this->admin, $member] as $user) {
            AiBrainSettings::getForUser($user->id)->update([
                'preferred_integration_id' => $openai->id,
                'preferred_model' => 'gpt-5.2',
                'model_routing' => [
                    'conversation' => ['integration_id' => $openai->id, 'model' => 'gpt-5.2'],
                    'crm' => ['integration_id' => null, 'model' => 'gpt-5-mini'],
                ],
            ]);
        }
        $this->assertSame($openai->id, AiBrainSettings::getForUser($this->admin->id)->aiFor('conversation')[0]->id);
        $access = $this->jwt(['chatgpt_plan_type' => 'pro'], now()->addDay()->getTimestamp());
        $this->fakeOpenAi($this->approved(), Http::response(['access_token' => $access, 'refresh_token' => 'refresh-new']));

        $this->login()->start($this->admin);
        $this->travel(6)->seconds();
        $this->assertSame('connected', $this->login()->poll($this->admin));

        $plan = AiIntegration::chatGptPlan();
        foreach ([$this->admin, $member] as $user) {
            $settings = AiBrainSettings::getForUser($user->id);
            $this->assertSame($plan->id, (int) $settings->preferred_integration_id);
            $this->assertNull($settings->preferred_model);
            $this->assertNull($settings->model_routing);
            foreach (array_keys(AiBrainSettings::MODEL_ROUTING_TASKS) as $task) {
                [$integration, $model] = $settings->aiFor($task);
                $this->assertSame($plan->id, $integration->id, $task);
                $this->assertNull($model, $task);
            }
        }

        // What is assigned after the connection is kept
        $settings = AiBrainSettings::getForUser($this->admin->id);
        $settings->update(['model_routing' => ['conversation' => ['integration_id' => $openai->id, 'model' => 'gpt-5.2']]]);
        [$integration, $model] = $settings->fresh()->aiFor('conversation');
        $this->assertSame($openai->id, $integration->id);
        $this->assertSame('gpt-5.2', $model);
    }

    public function test_signing_in_again_keeps_the_single_row_and_its_choices(): void
    {
        $plan = $this->plan([
            'plan_status' => AiIntegration::PLAN_SIGN_IN,
            'name' => 'My plan',
            'default_model' => 'gpt-6-luna',
            'is_active' => false,
        ]);
        $routing = ['conversation' => ['integration_id' => null, 'model' => 'gpt-6-luna']];
        AiBrainSettings::getForUser($this->admin->id)->update(['preferred_model' => 'gpt-6-luna', 'model_routing' => $routing]);
        $access = $this->jwt(['chatgpt_plan_type' => 'plus'], now()->addDay()->getTimestamp());
        $this->fakeOpenAi($this->approved(), Http::response(['access_token' => $access, 'refresh_token' => 'refresh-new']));

        $this->login()->start($this->admin);
        $this->travel(6)->seconds();

        $this->assertSame('connected', $this->login()->poll($this->admin));
        $stored = AiIntegration::sole();
        $this->assertSame($plan->id, $stored->id);
        $this->assertSame(AiIntegration::PLAN_CONNECTED, $stored->plan_status);
        $this->assertSame($access, $stored->oauth_access_token);
        $this->assertSame('refresh-new', $stored->oauth_refresh_token);
        $this->assertTrue($stored->is_active);
        $this->assertSame('My plan', $stored->name);
        $this->assertSame('gpt-6-luna', $stored->default_model);

        $settings = AiBrainSettings::getForUser($this->admin->id);
        $this->assertSame('gpt-6-luna', $settings->preferred_model);
        $this->assertSame($this->byKey($routing), $this->byKey($settings->model_routing));
    }

    public function test_an_attempt_older_than_its_code_is_expired(): void
    {
        $this->fakeOpenAi();
        $this->login()->start($this->admin);

        $this->travel(16)->minutes();

        $this->assertSame('expired', $this->login()->poll($this->admin));
        Http::assertSentCount(1);
    }

    /** MySQL keeps the keys of a JSON object in an order of its own, so the order says nothing. */
    private function byKey(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map($this->byKey(...), $value);
    }

    /** @return list<string> what as many polls in a row say, each after its interval */
    private function polls(int $times): array
    {
        return array_map(function () {
            $this->travel(6)->seconds();

            return $this->login()->poll($this->admin);
        }, range(1, $times));
    }

    public function test_an_outage_while_asking_ends_the_attempt_only_when_it_lasts(): void
    {
        Log::spy();
        $this->fakeOpenAi(Http::sequence()
            ->push([], 500)->push([], 429)->push([], 403)
            ->pushFailedConnection()->push([], 503)->push([], 500));
        $this->login()->start($this->admin);

        // The third answer is a proper one, so the count starts again
        $this->assertSame(['pending', 'pending', 'pending', 'pending', 'pending', 'failed', 'expired'], $this->polls(7));
        Http::assertSentCount(7);
        Log::shouldHaveReceived('warning')->once()
            ->with('ChatGPT plan: the sign-in failed.', ['step' => 'answer', 'problem' => 'status 500']);
    }

    public function test_the_exchange_is_tried_once_more_after_an_outage(): void
    {
        $tokens = ['access_token' => $this->jwt(), 'refresh_token' => 'refresh-new'];
        $this->fakeOpenAi($this->approved(), Http::sequence()->push([], 502)->push($tokens));
        $this->login()->start($this->admin);

        $this->assertSame(['connected'], $this->polls(1));
        Http::assertSentCount(4);
    }

    public function test_an_exchange_that_fails_twice_ends_the_attempt_and_leaves_no_secret_in_the_log(): void
    {
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $log) use (&$logged) {
            $logged[] = $log->message.json_encode($log->context);
        });
        $this->fakeOpenAi($this->approved(), Http::sequence()
            ->pushFailedConnection('auth-code-secret')->pushFailedConnection('verifier-secret'));
        $this->login()->start($this->admin);

        $this->assertSame(['failed', 'expired'], $this->polls(2));
        $this->assertSame(
            ['ChatGPT plan: the sign-in failed.'.json_encode(['step' => 'exchange', 'problem' => ConnectionException::class])],
            $logged,
        );
    }

    public function test_the_time_between_questions_has_an_upper_limit(): void
    {
        $this->fakeOpenAi(code: ['interval' => 3600]);

        $this->assertSame(30, $this->login()->start($this->admin)['interval']);
    }

    #[DataProvider('failedExchanges')]
    public function test_a_failed_exchange_ends_the_attempt_and_connects_nothing(mixed $body, int $status): void
    {
        $this->fakeOpenAi($this->approved(), Http::response($body, $status));
        $this->login()->start($this->admin);
        $this->travel(6)->seconds();

        $this->assertSame('failed', $this->login()->poll($this->admin));
        $this->assertSame(0, AiIntegration::count());
        $this->assertSame('expired', $this->login()->poll($this->admin));
    }

    public static function failedExchanges(): array
    {
        return [
            'refused' => [['error' => 'invalid_grant'], 400],
            'not JSON' => ['<html>', 200],
            'no refresh token' => [['access_token' => 'a.b.c'], 200],
            'no account' => [['access_token' => 'a.b.c', 'refresh_token' => 'r'], 200],
        ];
    }

    public function test_a_poll_under_way_makes_another_one_wait(): void
    {
        $this->fakeOpenAi();
        $this->login()->start($this->admin);
        $this->travel(6)->seconds();
        $lock = Cache::lock("chatgpt-plan-login-poll:{$this->admin->id}", 30);
        $this->assertTrue($lock->get());

        $this->assertSame('pending', $this->login()->poll($this->admin));
        Http::assertSentCount(1);
    }

    public function test_a_cancelled_attempt_is_expired(): void
    {
        $this->fakeOpenAi();
        $this->login()->start($this->admin);

        $this->login()->cancel($this->admin);

        $this->travel(6)->seconds();
        $this->assertSame('expired', $this->login()->poll($this->admin));
        Http::assertSentCount(1);
    }

    public function test_an_attempt_cancelled_while_openai_answers_connects_nothing(): void
    {
        $this->fakeOpenAi(function () {
            $this->login()->cancel($this->admin);

            return $this->approved();
        });
        $this->login()->start($this->admin);
        $this->travel(6)->seconds();

        $this->assertSame('expired', $this->login()->poll($this->admin));
        $this->assertSame(0, AiIntegration::count());
        Http::assertSentCount(2);
    }

    public function test_an_old_attempt_that_fails_leaves_the_new_one_alone(): void
    {
        $asked = 0;
        Http::fake([
            self::CODE => Http::sequence()
                ->push(['device_auth_id' => 'first', 'user_code' => 'AAAA-AAAAA', 'interval' => 5])
                ->push(['device_auth_id' => 'second', 'user_code' => 'BBBB-BBBBB', 'interval' => 5]),
            self::ASK => function () use (&$asked) {
                if (++$asked === 1) {
                    $this->login()->start($this->admin);

                    return Http::response([], 400);
                }

                return Http::response([], 403);
            },
        ]);
        $this->login()->start($this->admin);
        $this->travel(6)->seconds();

        $this->assertSame('failed', $this->login()->poll($this->admin));

        $this->travel(6)->seconds();
        $this->assertSame('pending', $this->login()->poll($this->admin));
        Http::assertSent(fn (Request $request) => $request->url() === self::ASK && $request['device_auth_id'] === 'second');
    }
}

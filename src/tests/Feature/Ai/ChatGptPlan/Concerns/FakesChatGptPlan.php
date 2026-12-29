<?php

namespace Tests\Feature\Ai\ChatGptPlan\Concerns;

use App\Models\AiIntegration;

/**
 * A signed-in ChatGPT plan for tests. The tokens are made up: the access token only has the
 * shape of a JWT and carries no valid signature.
 */
trait FakesChatGptPlan
{
    /** The single plan integration, signed in and working unless overridden. */
    protected function plan(array $overrides = []): AiIntegration
    {
        $expires = now()->addHours(8);

        $plan = new AiIntegration;
        $plan->forceFill(array_merge([
            'provider' => AiIntegration::CHATGPT_PLAN,
            'name' => 'ChatGPT',
            'default_model' => 'gpt-5.5',
            'is_active' => true,
            'oauth_access_token' => $this->jwt([], $expires->getTimestamp()),
            'oauth_refresh_token' => 'refresh-test',
            'oauth_expires_at' => $expires,
            'oauth_account_id' => 'acc-test',
            'plan_status' => AiIntegration::PLAN_CONNECTED,
        ], $overrides))->save();

        return $plan->refresh();
    }

    /** An unsigned JWT-shaped access token; $auth is merged into the account claim. */
    protected function jwt(array $auth = [], ?int $exp = null): string
    {
        $part = fn (array $data) => rtrim(strtr(base64_encode(json_encode($data)), '+/', '-_'), '=');

        return implode('.', [
            $part(['alg' => 'RS256', 'typ' => 'JWT']),
            $part([
                'exp' => $exp ?? now()->addHours(8)->getTimestamp(),
                'https://api.openai.com/auth' => array_merge(['chatgpt_account_id' => 'acc-test'], $auth),
            ]),
            'signature',
        ]);
    }

    /** The text of an answer stream: every event as a data line with an empty line after it. */
    protected function sse(array ...$events): string
    {
        return implode('', array_map(
            fn (array $event) => 'data: '.json_encode($event, JSON_THROW_ON_ERROR)."\n\n",
            $events,
        ));
    }

    /** @return list<array<string, mixed>> what the browser receives of a streamed answer */
    protected function stream(): array
    {
        // The route ends the innermost output buffer, which has to be ours
        $sent = '';
        ob_start(function (string $chunk) use (&$sent) {
            $sent .= $chunk;

            return '';
        });
        ob_start();
        $this->post('/brain/api/chat/stream', ['message' => 'Hello there'])->assertOk()->baseResponse->sendContent();
        ob_end_clean();

        return array_map(fn (string $line) => json_decode(substr($line, 6), true), array_values(array_filter(explode("\n\n", $sent))));
    }
}

<?php

return [
    'chatgpt_plan' => [
        'errors' => [
            'sign_in_again' => 'The ChatGPT plan needs a new sign-in. An administrator can do it in Settings → AI.',
            'limit' => 'The usage limit of the ChatGPT plan has been reached. Try again later.',
            'limit_until' => 'The usage limit of the ChatGPT plan has been reached. It will work again after :time.',
            'not_included' => 'This ChatGPT plan does not include this access.',
            'blocked' => 'OpenAI does not accept connections from this server, so the ChatGPT plan cannot be used here.',
            'temporary' => 'The ChatGPT plan is not responding right now. Try again in a moment.',
            'incomplete' => 'The answer from the ChatGPT plan was cut off. Try again.',
            'refused' => 'OpenAI refused the request.',
            'refused_code' => 'OpenAI refused the request (code :code).',
            'throttled' => 'Too many sign-in attempts. Wait a few minutes and try again.',
            'switched_off' => 'The ChatGPT plan is switched off in this NetSendo.',
        ],
        'notifications' => [
            'limited_title' => 'ChatGPT plan: usage limit reached',
            'limited_message' => 'The usage limit of the ChatGPT plan has been reached. Brain will try the plan again soon.',
            'limited_until_message' => 'The usage limit of the ChatGPT plan has been reached. Brain will return to the plan after :time.',
            'sign_in_title' => 'ChatGPT plan: sign in again',
            'sign_in_message' => 'The sign-in to the ChatGPT plan has expired. Sign in again to keep using it.',
            'not_included_title' => 'ChatGPT plan: this account has no access',
            'not_included_message' => 'This ChatGPT account does not include the access Brain needs. Sign in with another account or disconnect the plan.',
            'blocked_title' => 'ChatGPT plan: this server is not accepted',
            'blocked_message' => 'OpenAI does not accept connections from this server. Brain will try the plan again from time to time; if that does not help, disconnect the plan.',
            'working_title' => 'ChatGPT plan is working again',
            'working_message' => 'Brain can use the ChatGPT plan again.',
            'taken_over_by' => 'Until then Brain uses: :name.',
            'nobody_takes_over' => 'No other AI provider is connected, so Brain will not answer until then.',
        ],
        'test' => [
            'ok' => 'The ChatGPT plan is connected and working.',
            'model_replaced' => 'The ChatGPT plan is connected and working. The default model is no longer available, so it is now :model.',
            'failed' => 'The ChatGPT plan could not be checked. Try again in a moment.',
        ],
    ],
];

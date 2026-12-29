<?php

namespace App\Services\AI\ChatGptPlan;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/** What every request about the ChatGPT plan has in common: the two hosts and how NetSendo calls them. */
final class PlanHttp
{
    /**
     * Redirects are not followed: they could take a code or a token to another host.
     *
     * @param  int  $timeout  seconds
     */
    public static function request(int $timeout): PendingRequest
    {
        return Http::withUserAgent('NetSendo/'.config('netsendo.version'))
            ->withoutRedirecting()
            ->timeout($timeout);
    }

    /** An address of the sign-in service. */
    public static function auth(string $path): string
    {
        return config('netsendo.ai.chatgpt_plan.auth_url').$path;
    }

    /** An address of the service that runs the models. */
    public static function api(string $path): string
    {
        return config('netsendo.ai.chatgpt_plan.api_url').$path;
    }
}

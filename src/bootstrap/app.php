<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
        // NetSendo connector (remote MCP + OAuth): its own file, outside the web and api groups
        then: fn () => Route::group([], __DIR__.'/../routes/connector.php'),
    )
    // Listeners are mapped explicitly in App\Providers\EventServiceProvider.
    // Discovery would register every typed handle*() in app/Listeners again.
    ->withEvents(discover: false)
    ->withMiddleware(function (Middleware $middleware): void {
        // Trust all proxies for HTTPS behind reverse proxy (nginx, Cloudflare, etc.)
        $middleware->trustProxies(at: '*');

        // Add CORS middleware globally for cross-origin pixel tracking
        $middleware->prepend(\Illuminate\Http\Middleware\HandleCors::class);

        // Sleeping Cloud instance (NETSENDO_DORMANT): only unsubscribe links work. Appended,
        // so it runs after TrustProxies and sees the https URL the links were signed with.
        $middleware->append(\App\Http\Middleware\DormantMode::class);

        $middleware->web(append: [
            \App\Http\Middleware\RememberIntendedUrlForNavigationsOnly::class,
            \App\Http\Middleware\SetLocale::class,
            \App\Http\Middleware\HandleInertiaRequests::class,
            // Capped: the message editor preloads ~27 chunks, and the full Link header
            // pushed its response headers past nginx's default 4 KB fastcgi buffer
            // (502 Bad Gateway on a full load of /messages/create). Every chunk is
            // still preloaded by the <link rel="modulepreload"> tags @vite writes.
            \Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets::using(8),
            \App\Http\Middleware\CheckInstallation::class,
        ]);

        // Laravel sorts "auth" ahead of the middleware appended above. This one has to wrap it:
        // it undoes what a refused background request remembered as the intended URL.
        $middleware->prependToPriorityList(
            before: \Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests::class,
            prepend: \App\Http\Middleware\RememberIntendedUrlForNavigationsOnly::class,
        );

        // Register middleware aliases
        $middleware->alias([
            'api.key' => \App\Http\Middleware\ApiKeyAuth::class,
            '2fa' => \App\Http\Middleware\EnsureTwoFactorVerified::class,
            'affiliate.auth' => \App\Http\Middleware\AffiliateAuth::class,
            // GOLD features: ->middleware('licensed:ab_tests') (values of App\Licensing\Feature)
            'licensed' => \App\Http\Middleware\RequireLicensedFeature::class,
            // Brain tool connections: behind BRAIN_TOOLS_ENABLED, for the account owner only
            'brain.tools' => \App\Http\Middleware\EnsureBrainToolsAvailable::class,
        ]);

        // Exclude routes from CSRF verification
        $middleware->preventRequestForgery(except: [
            'api/*',
            'api/cron/webhook',
            'webhooks/bounce/*',
            'webhooks/stripe',
            'webhooks/stripe/*',
            'webhooks/polar',
            'webhooks/tpay',
            'webhooks/woocommerce',
            'webhooks/shopify',
            'webhooks/google-calendar',
            'subscribe/*',
            // RFC 8058 one-click unsubscribe: mailbox providers POST without a
            // session; the signed URL is the authorisation (UnsubscribeController::oneClick)
            'unsubscribe/*',
            't/pixel/*',
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Secrets typed into a form: a refused request must not leave them in the session
        $exceptions->dontFlash(['token', 'client_secret', 'secret_key', 'webhook_secret', 'platform_secret_key']);
    })
    ->booting(function (Application $app): void {
        // Configure API rate limiting
        RateLimiter::for('api', function (Request $request) {
            $apiKey = $request->get('api_key');
            $identifier = $apiKey?->id ?? $request->ip();

            return Limit::perMinute(3000)->by($identifier);
        });

        // Connector (/mcp): per connected app or API key
        RateLimiter::for('connector', function (Request $request) {
            $connection = $request->attributes->get(\App\Http\Middleware\AuthenticateConnector::CONNECTION_ATTRIBUTE);
            $identity = $request->attributes->get(\App\Http\Middleware\AuthenticateConnector::IDENTITY_ATTRIBUTE);
            $identifier = $connection ? 'connection:'.$connection->id : ($identity?->id ? 'key:'.$identity->id : $request->ip());

            return Limit::perMinute((int) config('connector.rate_limit', 120))->by($identifier);
        });

        // Webinar room chat: the page polls every few seconds, so limit per
        // registration token (viewers behind one office IP do not share a budget)
        RateLimiter::for('webinar-chat', function (Request $request) {
            return Limit::perMinute(60)->by('room:'.$request->route('token'));
        });

        RateLimiter::for('webinar-chat-send', function (Request $request) {
            return [
                Limit::perMinute(12)->by('room-send:'.$request->route('token')),
                Limit::perMinute(60)->by('room-send-ip:'.$request->ip()),
            ];
        });

        // Configure Pixel rate limiting (protect against event flooding)
        RateLimiter::for('pixel', function (Request $request) {
            return Limit::perMinute(200)->by($request->ip());
        });
    })
    ->create();


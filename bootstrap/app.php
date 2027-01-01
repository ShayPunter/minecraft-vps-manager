<?php

use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RefuseListInput;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\ThrottleAccountForms;
use App\Http\Middleware\VisitorAddressFromCloudflare;
use App\Http\TooManyTries;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\AuthenticateSession;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Cloudflare's ranges are in config/trustedproxy.php (#5703): $request->ip() is the
        // visitor (or a VPS's log shipper), not a Cloudflare edge, for every per-IP limit.
        // The address is the one Cloudflare names itself (#8379), so this runs before TrustProxies.
        $middleware->prepend(VisitorAddressFromCloudflare::class);
        $middleware->trustProxies(headers: Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO);

        // HSTS, frame-ancestors, nosniff, Referrer-Policy, Permissions-Policy (#5533).
        $middleware->append(SecurityHeaders::class);

        $middleware->encryptCookies(except: ['appearance', 'sidebar_state']);

        $middleware->web(append: [
            // Card 5532: a password change or reset signs out every other
            // session (and remember-me cookie) of that account.
            AuthenticateSession::class,
            // Card 6362: before anything reads the account forms' fields.
            RefuseListInput::class,
            // Card 7182: the password reset forms, which Fortify leaves without a limit.
            ThrottleAccountForms::class,
            HandleAppearance::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
        $exceptions->render(TooManyTries::render(...));
        // Card 7184: with Laravel's own password fields, what a refused form never leaves in the session.
        $exceptions->dontFlash(['api_token', 'private_key', 'webhook_url']);
    })->create();

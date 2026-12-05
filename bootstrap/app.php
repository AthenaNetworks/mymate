<?php

use App\Http\Middleware\EnsureAccountActive;
use App\Http\Middleware\EnsureAdmin;
use App\Http\Middleware\EnsurePasskeyVerified;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    // The live channels' auth route (/broadcasting/auth) is registered here rather than through
    // withRouting(channels:), which gives it the `web` group only: it has to sit behind the same
    // second-factor gate as the API, or a password-only session could join the live map without
    // the passkey the account requires.
    ->withBroadcasting(__DIR__.'/../routes/channels.php', [
        'middleware' => ['web', EnsurePasskeyVerified::class],
    ])
    ->withMiddleware(function (Middleware $middleware): void {
        // Sanctum SPA: the api group is stateful (cookie/session) so the same-origin
        // React app authenticates by session + CSRF.
        $middleware->statefulApi();

        // Trust the reverse proxy in front of us so HTTPS is detected from X-Forwarded-Proto
        // (SSL facility). With TLS terminated upstream - a Cloudflare Tunnel or the operator's
        // reverse proxy (methods 1 & 2) - nginx forwards the header and Laravel needs to
        // honour it, else it generates http URLs and refuses to set the secure session cookie.
        // The only direct client is the local nginx; the operator's edge proxy must strip any
        // client-supplied X-Forwarded-* (standard practice) - see deploy/ssl/README.md.
        $middleware->trustProxies(at: '*', headers: Request::HEADER_X_FORWARDED_FOR
            | Request::HEADER_X_FORWARDED_HOST
            | Request::HEADER_X_FORWARDED_PORT
            | Request::HEADER_X_FORWARDED_PROTO);

        // Baseline security response headers on every request, web + api (
        // hardening - closes the security-checklist.md gap).
        $middleware->append(SecurityHeaders::class);

        // A disabled operator's session ends on any web request - the broadcast-auth route
        // included, so they can't rejoin the live channels. (The API group checks it per route.)
        $middleware->web(append: [EnsureAccountActive::class]);

        // `admin` gates the operator-management write routes.
        $middleware->alias(['admin' => EnsureAdmin::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // JSON errors for the API and for any JSON request (e.g. the SPA's web-group
        // /login, which expects JSON) - otherwise validation 422s become HTML redirects.
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();

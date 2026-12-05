<?php

use App\Http\Middleware\EnsureAccountActive;
use App\Http\Middleware\EnsureAdmin;
use App\Http\Middleware\EnsurePasskeyVerified;
use App\Http\Middleware\IgnoreUntrustedForwardedFor;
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
        // The scheme/host headers are honoured from any peer (an install behind a proxy on
        // another host must keep working without extra setup, and they only describe the
        // sender's own request). The client ADDRESS is different - see below.
        $middleware->trustProxies(at: '*', headers: Request::HEADER_X_FORWARDED_FOR
            | Request::HEADER_X_FORWARDED_HOST
            | Request::HEADER_X_FORWARDED_PORT
            | Request::HEADER_X_FORWARDED_PROTO);

        // X-Forwarded-For names the client the rate limits and the audit log go by, and nginx
        // hands FPM whatever the browser sent. So it only counts when the connection really
        // comes from a proxy listed in MYMATE_TRUSTED_PROXIES (loopback by default); from
        // anyone else it is dropped and the address is the peer's own. See deploy/ssl/README.md.
        $middleware->prepend(IgnoreUntrustedForwardedFor::class);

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

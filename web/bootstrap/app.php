<?php

use App\Exceptions\ApiExceptionRenderer;
use App\Http\Controllers\HealthzController;
use App\Http\Middleware\CloudflareClientAddress;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\ToastKeepsNoSession;
use App\Services\Health\ErrorAlerts;
use App\Support\ServerNames;
use App\Support\SitePricing;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;
use Laravel\Sanctum\Http\Middleware\CheckForAnyAbility;
use League\OAuth2\Server\Exception\OAuthServerException;
use Sentry\Laravel\Integration;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        // Since QA-H10: /healthz for an outside uptime monitor, outside the web middleware (no session, no cookie).
        then: function (): void {
            Route::get('/healthz', HealthzController::class)->middleware('throttle:healthz')->name('healthz');
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'abilities' => CheckAbilities::class,
            'ability' => CheckForAnyAbility::class,
        ]);
        // Only the names in APP_URL and ECHOLEDGER_OTHER_URLS reach the app, without subdomains, so a made-up Host header
        // cannot end up in a link this server emails (the web server's half is in docs/DEPLOY_VPS.md). These are regular
        // expressions, hence the anchors. Laravel skips this in local and in tests; Security/ReleaseReviewTest.php runs
        // it as production does.
        $middleware->trustHosts(fn (): array => array_map(fn (string $host): string => '^'.preg_quote($host).'$', ServerNames::hosts()), subdomains: false);
        // The visitor's address and https only from the proxies in config/trustedproxy.php (none unless TRUSTED_PROXIES is
        // set, Cloudflare's ranges with TRUSTED_PROXIES=cloudflare). Never a forwarded host, port or prefix.
        $middleware->trustProxies(headers: Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO);
        // Before that: from Cloudflare, X-Forwarded-For becomes Cloudflare's own CF-Connecting-IP alone.
        $middleware->prepend(CloudflareClientAddress::class);
        // API clients and the connector's /mcp get 401 JSON; browsers go to the Filament login.
        $middleware->redirectGuestsTo(fn (Request $request) => $request->is('api/*', 'mcp') ? null : route('filament.app.auth.login'));
        // nosniff, Referrer-Policy, framing, HSTS and the console CSP on every answer.
        $middleware->append(SecurityHeaders::class);
        // The answer to a small message that closed sets no session cookie, so one that comes late cannot undo a sign-in.
        // First in the group: outside the three that set the session's cookies.
        $middleware->prependToGroup('web', ToastKeepsNoSession::class);
        // Pricing's currency pick (pkr or usd, nothing else is read): the page's own switch sets it in the browser.
        $middleware->encryptCookies(except: [SitePricing::COOKIE]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => $request->is('api/*', 'mcp') || $request->expectsJson());
        // Device API errors: {"message", "code", ...} with fixed messages (docs/API.md "Error codes").
        $exceptions->render(fn (Throwable $e, Request $request) => (new ApiExceptionRenderer)($e, $request));
        // An expired or wrong token of the connector is an everyday answer (401), not a server error: Passport's guard
        // would otherwise write each one to the log.
        $exceptions->dontReport(OAuthServerException::class);
        // Since QA-H10: an error the app reports is also told off the server when ERROR_ALERT_* is set (rate-limited,
        // without anyone's data); the log keeps it as before.
        $exceptions->report(function (Throwable $e): void {
            ErrorAlerts::exception($e);
        });
        // Errors to Sentry when SENTRY_LARAVEL_DSN is set, cleaned first (config/sentry.php); nothing is sent without it.
        Integration::handles($exceptions);
        // Never put secrets or audio into logs/flash data.
        $exceptions->dontFlash(['current_password', 'password', 'password_confirmation', 'pairing_code', 'token']);
    })->create();

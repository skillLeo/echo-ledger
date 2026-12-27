<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\Accounts\Turnstile;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

/**
 * Baseline security headers for every answer, so they do not depend on the web server configuration.
 *
 * Console pages also get a Content-Security-Policy that only allows this origin. Filament's Alpine.js
 * evaluates its directives with `new Function()`, and Filament renders inline <style>/<script> blocks,
 * so scripts need 'unsafe-inline' and 'unsafe-eval' (Livewire's `csp_safe` build cannot run Filament's
 * expressions); avatars are inline SVG data URIs and the player reads audio from this origin. Since v1.6 the sign-in
 * and sign-up pages also allow Cloudflare Turnstile's script and frame, only while Turnstile is set
 * (App\Services\Accounts\Turnstile): it is the one other origin the console ever loads. Pages outside the console get a
 * stricter one (publicCsp(): no inline script without this answer's nonce, no eval).
 *
 * Pages also keep their window to themselves (Cross-Origin-Opener-Policy: a page another site opened cannot reach
 * back into it; windows this site opens, such as a WhatsApp chat, keep working) and turn off the browser features no
 * page here uses, so a script that got in still could not reach the camera, the microphone, the screen or the
 * location. The voice note on a phone is the phone's own recorder (a file input), not the page's microphone. Passkeys
 * and the clipboard keep the browser's default (this site only), and so does payment, for a payment window. Two pages
 * may use the microphone, of this site only (MICROPHONE_ROUTES, matched by their exact route name): a prep's Get ready
 * page, where a voice note or a spoken answer is recorded on a click, as in the apps, and the one where somebody says
 * what is different on a page after a call; every other page keeps it off.
 * Since 2.0.0-cc a request link's page as a message (MESSAGE_PAGE, set by its controller) records voice notes and
 * screenshots of this site only, and allows Turnstile's script and frame while Turnstile is set.
 */
final class SecurityHeaders
{
    public const CONSOLE_CSP = "default-src 'self'; "
        ."script-src 'self' 'unsafe-inline' 'unsafe-eval'; "
        // Filament's file upload makes its picture previews in a Web Worker started from a blob: address.
        ."worker-src 'self' blob:; "
        ."style-src 'self' 'unsafe-inline'; "
        ."img-src 'self' data: blob:; "
        ."font-src 'self' data:; "
        ."connect-src 'self'; "
        ."media-src 'self' blob:; "
        ."object-src 'none'; "
        ."base-uri 'self'; "
        ."form-action 'self'; "
        ."frame-ancestors 'none'";

    public const PERMISSIONS_POLICY = 'camera=(), microphone=(), display-capture=(), geolocation=(), usb=(), serial=(), hid=(), bluetooth=(), midi=()';

    /** PERMISSIONS_POLICY with the microphone for this site only, on the MICROPHONE_ROUTES. */
    public const MICROPHONE_POLICY = 'camera=(), microphone=(self), display-capture=(), geolocation=(), usb=(), serial=(), hid=(), bluetooth=(), midi=()';

    /**
     * The request attribute a request link's page as a message sets (since 2.0.0-cc): MESSAGE_PLAIN, or MESSAGE_TURNSTILE
     * while it shows the anti-bot check.
     */
    public const MESSAGE_PAGE = 'security.message_page';

    public const MESSAGE_PLAIN = 'plain';

    public const MESSAGE_TURNSTILE = 'turnstile';

    /** PERMISSIONS_POLICY with the microphone (voice notes) and the screen (screenshots) for this site only. */
    public const MESSAGE_PAGE_POLICY = 'camera=(), microphone=(self), display-capture=(self), geolocation=(), usb=(), serial=(), hid=(), bluetooth=(), midi=()';

    /** The pages that record in the browser, by their exact route name: Get ready's voice notes and spoken answers, and what somebody says about a page after a call (AG-08b). */
    public const MICROPHONE_ROUTES = ['filament.app.pages.live-assist.prep', 'public.madad.agreement.voice'];

    /** Whether [$request] is one of the MICROPHONE_ROUTES (read once the request was routed, as the answer goes out). */
    public static function recordsHere(Request $request): bool
    {
        $route = $request->route();

        return $route instanceof Route && in_array($route->getName(), self::MICROPHONE_ROUTES, true);
    }

    public function handle(Request $request, Closure $next): Response
    {
        // Pages outside the console run no Filament expressions, so their scripts need neither inline code by default nor
        // eval: a nonce per answer (Vite and the pages' own inline scripts carry it), so an escaping slip stays text.
        $strict = ! $request->is('api/*') && ! self::isConsole($request);
        if ($strict) {
            Vite::useCspNonce();
        }
        /** @var Response $response */
        $response = $next($request);
        $headers = $response->headers;

        $defaults = [
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'same-origin',
            'X-Frame-Options' => 'DENY',
        ];
        if (! $request->is('api/*')) {
            $message = $request->attributes->get(self::MESSAGE_PAGE);
            $defaults['Content-Security-Policy'] = match (true) {
                $strict && $message === self::MESSAGE_TURNSTILE => self::withTurnstile(self::publicCsp()),
                $strict => self::publicCsp(),
                self::wantsTurnstile($request) => self::turnstileCsp(),
                default => self::CONSOLE_CSP,
            };
            $defaults['Cross-Origin-Opener-Policy'] = 'same-origin-allow-popups';
            // The microphone only on the Get ready page itself (a person's own prep that opened): a refusal there keeps it off.
            $defaults['Permissions-Policy'] = match (true) {
                $message !== null && $response->isSuccessful() => self::MESSAGE_PAGE_POLICY,
                self::recordsHere($request) && $response->isSuccessful() => self::MICROPHONE_POLICY,
                default => self::PERMISSIONS_POLICY,
            };
        }
        if ($request->isSecure()) {
            $defaults['Strict-Transport-Security'] = 'max-age=31536000; includeSubDomains';
        }

        foreach ($defaults as $name => $value) {
            if (! $headers->has($name)) {
                $headers->set($name, $value);
            }
        }

        return $response;
    }

    /**
     * The policy of the pages outside the console (the website, shared and request links, error pages, the apps' sign-in
     * approval, the connector's pages): the console's, with scripts from this site or carrying this answer's nonce only.
     */
    public static function publicCsp(): string
    {
        return str_replace("script-src 'self' 'unsafe-inline' 'unsafe-eval'; ", "script-src 'self' 'nonce-".Vite::cspNonce()."'; ", self::CONSOLE_CSP);
    }

    /** The console's panels (/app, /admin) and Livewire's requests, whose Filament pages need inline scripts and eval. */
    private static function isConsole(Request $request): bool
    {
        return $request->is('app', 'app/*', 'admin', 'admin/*', 'livewire', 'livewire/*', 'livewire-*', 'filament/*');
    }

    public static function turnstileCsp(): string
    {
        return self::withTurnstile(self::CONSOLE_CSP);
    }

    /** [$csp] with Cloudflare Turnstile's script and frame (its only other origin). */
    private static function withTurnstile(string $csp): string
    {
        $origin = 'https://challenges.cloudflare.com';

        return (string) preg_replace('/script-src ([^;]*); /', "script-src \$1 {$origin}; frame-src {$origin}; ", $csp, 1);
    }

    private static function wantsTurnstile(Request $request): bool
    {
        if (! $request->routeIs('filament.app.auth.login', 'filament.app.auth.register')) {
            return false;
        }
        try {
            return app(Turnstile::class)->active();
        } catch (\Throwable) {
            return false;
        }
    }
}

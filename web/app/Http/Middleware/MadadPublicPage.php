<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\IpNetwork;
use Closure;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * The outer lock of Madad's pages without sign-in (`<card>.public.php`, App\Providers\MadadServiceProvider): the link's
 * secret, the last 43 or 22 characters of the address, is the only key.
 *
 * - A right link always opens: thousands of people can share one mobile network's address, so one of them trying links
 *   must not shut the page for the rest. Wrong links are counted per network (IpNetwork: an IPv6 address by its /64);
 *   past WRONG in WINDOW seconds, or the card's own `wrong_links` (config/madad.php), a wrong one gets 429. An answer
 *   that is an error counts as wrong too, but not one a card gives only for a link that opened (OPENED).
 * - Every link that does not open gets one and the same page, whatever the card answered with its 404: not a link's
 *   form, unknown, ended, taken back, the flag or the door off.
 * - Every answer, an error too, stays out of caches and search engines and gives the address to no other site.
 *
 * No secret goes into a limit's name; these pages have no session. The one cookie is that of a page after a call (PageLinks): it
 * says that this phone opened the link before, and nothing else.
 */
final class MadadPublicPage
{
    /** What a link's secret looks like: 32 random bytes in base64url, or the 22 letters and digits of a page after a call. */
    public const TOKEN = '/\A(?:[A-Za-z0-9_-]{43}|[A-Za-z0-9]{22})\z/';

    public const WRONG = 30;

    public const WINDOW = 600;

    /** Every request of one network, right links too, a minute. */
    public const REQUESTS = 120;

    /** A form sent back, a text that changed meanwhile, no more answers today: a link that does not open gets 404. */
    private const OPENED = [409, 422, 429];

    /** What the pages behind these links speak. The first one is for everybody else. */
    private const LANGUAGES = ['en', 'ar', 'ur'];

    public const HEADERS = [
        'Cache-Control' => 'no-store, private',
        'X-Robots-Tag' => 'noindex, nofollow',
        'Referrer-Policy' => 'no-referrer',
    ];

    public function handle(Request $request, Closure $next, string $card): Response
    {
        $network = IpNetwork::of((string) $request->ip());
        $answer = $this->limited($request, 'madad-public:'.$network, self::REQUESTS, 60)
            ?? $this->opened($request, $next, 'madad-public-wrong:'.$card.':'.$network, self::wrongLinks($card));
        foreach (self::HEADERS as $name => $value) {
            $answer->headers->set($name, $value);
        }

        return $answer;
    }

    /** The wrong links a network may try for [$card] in WINDOW: the card's own number, else WRONG. */
    public static function wrongLinks(string $card): int
    {
        $own = config("madad.{$card}.wrong_links");

        return is_int($own) && $own > 0 ? $own : self::WRONG;
    }

    private function opened(Request $request, Closure $next, string $tries, int $limit): Response
    {
        $answer = preg_match(self::TOKEN, (string) $request->route('token')) === 1 ? $next($request) : null;
        $status = $answer?->getStatusCode() ?? 404;
        if ($status < 400 || in_array($status, self::OPENED, true)) {
            return $answer;
        }

        return $this->limited($request, $tries, $limit, self::WINDOW) ?? ($status === 404 ? response()->view('madad.gone', ['language' => self::language($request)], 404) : $answer);
    }

    /** The language that the link itself asks for, else the reader's own, as far as these pages speak it. */
    private static function language(Request $request): string
    {
        $asked = $request->query('lang');

        return is_string($asked) && in_array($asked, self::LANGUAGES, true) ? $asked : (string) $request->getPreferredLanguage(self::LANGUAGES);
    }

    /** Counts one more under [$key]; past [$most] in [$seconds] the usual 429 page, with Retry-After. */
    private function limited(Request $request, string $key, int $most, int $seconds): ?Response
    {
        if (RateLimiter::hit($key, $seconds) <= $most) {
            return null;
        }

        return app(ExceptionHandler::class)->render($request, new ThrottleRequestsException('Too Many Attempts.', null, ['Retry-After' => RateLimiter::availableIn($key)]));
    }
}

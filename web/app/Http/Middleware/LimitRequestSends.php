<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\IpNetwork;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * How many messages come through request links (docs/API.md "Request messages"), for one network (IpNetwork: an IPv6
 * address by its /64): LINK an hour on one link and NETWORK an hour on all links together, so an office or a phone
 * network behind one address can still write to several people. Starting a send (`start`) and sending it (`send`) are
 * counted apart.
 *
 * Counted: what was taken, and a try with a wrong proof (the anti-bot check, the send token, the link). A message refused
 * for its form or the maker's storage, and the same message sent again, give their count back. Refused tries have a wide
 * limit of their own (REFUSED), as reading a long message takes the server real work. Each try is counted before it is
 * read, so tries sent side by side count too. The link's secret is kept hashed in the counters' names.
 */
final class LimitRequestSends
{
    public const LINK = 10;

    public const NETWORK = 60;

    public const REFUSED = 60;

    public const SECONDS = 3600;

    public function handle(Request $request, Closure $next, string $what): Response
    {
        $network = IpNetwork::of((string) $request->ip());
        $refused = 'request-refused:'.$network;
        if (RateLimiter::tooManyAttempts($refused, self::REFUSED)) {
            return self::tooMany($refused);
        }
        $counts = [
            'request-'.$what.':'.hash('sha256', (string) $request->route('token')).'|'.$network => self::LINK,
            'request-'.$what.':'.$network => self::NETWORK,
        ];
        $counted = [];
        foreach ($counts as $key => $most) {
            $counted[] = $key;
            if (RateLimiter::hit($key, self::SECONDS) > $most) {
                self::giveBack($counted);

                return self::tooMany($key);
            }
        }

        $answer = $next($request);
        if (! self::counts($answer)) {
            self::giveBack($counted);
            if ($answer->getStatusCode() >= 400) {
                RateLimiter::hit($refused, self::SECONDS);
            }
        }

        return $answer;
    }

    /** Whether [$answer] uses one of the network's messages: taken, or refused for a wrong proof. */
    private static function counts(Response $answer): bool
    {
        return in_array($answer->getStatusCode(), [201, 403, 404], true)
            || ($answer instanceof JsonResponse && ($answer->getData(true)['code'] ?? null) === 'turnstile_failed');
    }

    /** @param  list<string>  $keys */
    private static function giveBack(array $keys): void
    {
        foreach ($keys as $key) {
            RateLimiter::decrement($key, self::SECONDS);
        }
    }

    /** The answer of the request page's other limits (AppServiceProvider), with when to try again. */
    private static function tooMany(string $key): JsonResponse
    {
        return response()->json(['message' => 'Too Many Attempts.', 'code' => 'rate_limited'], 429, ['Retry-After' => (string) max(1, RateLimiter::availableIn($key))]);
    }
}

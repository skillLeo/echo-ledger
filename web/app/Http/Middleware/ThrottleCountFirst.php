<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Routing\Middleware\ThrottleRequests;

/**
 * The routes' `throttle`, counting a request before it compares (bound in the framework's place, AppServiceProvider).
 * The framework asks whether a count is full and counts afterwards, so requests arriving at the same moment all read the
 * same count and pass together. Here each request takes its number from one atomic increment; the one past a limit
 * gives back what it took and gets the framework's own 429 (body, Retry-After and the rate headers unchanged).
 */
final class ThrottleCountFirst extends ThrottleRequests
{
    /** @param  array<int, object>  $limits */
    protected function handleRequest($request, Closure $next, array $limits)
    {
        // Full already: refused without counting, as before.
        foreach ($limits as $limit) {
            if ($this->limiter->tooManyAttempts($limit->key, $limit->maxAttempts)) {
                throw $this->buildException($request, $limit->key, $limit->maxAttempts, $limit->responseCallback);
            }
        }
        $taken = [];
        foreach ($limits as $limit) {
            if ($limit->afterCallback ?? null) {
                continue;
            }
            $taken[] = $limit;
            if ($this->limiter->hit($limit->key, $limit->decaySeconds) > $limit->maxAttempts) {
                // A refused request counts on none of the route's limits, as before.
                foreach ($taken as $back) {
                    $this->limiter->decrement($back->key, $back->decaySeconds);
                }

                throw $this->buildException($request, $limit->key, $limit->maxAttempts, $limit->responseCallback);
            }
        }

        $response = $next($request);

        foreach ($limits as $limit) {
            if (($limit->afterCallback ?? null) && ($limit->afterCallback)($response)) {
                $this->limiter->hit($limit->key, $limit->decaySeconds);
            }
            $response = $this->addHeaders($response, $limit->maxAttempts, $this->calculateRemainingAttempts($limit->key, $limit->maxAttempts));
        }

        return $response;
    }
}

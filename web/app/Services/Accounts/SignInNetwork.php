<?php

declare(strict_types=1);

namespace App\Services\Accounts;

use App\Exceptions\ApiError;
use App\Support\IpNetwork;
use Illuminate\Support\Facades\RateLimiter;

/**
 * The sign-in counts of everyone on one network together (an IPv4 address as it is, an IPv6 address by its /64:
 * IpNetwork), shared by the console's sign-in and sign-up pages and the apps' sign-in: at most LOOKUPS_PER_HOUR
 * addresses looked up an hour and at most WRONG_PASSWORDS wrong passwords in 15 minutes, whichever accounts they
 * were for. A place is taken before the check, so tries sent at once cannot pass together.
 */
final class SignInNetwork
{
    public const LOOKUPS_PER_HOUR = 200;

    public const WRONG_PASSWORDS = 20;

    public const WRONG_PASSWORD_SECONDS = 15 * 60;

    /** A count of [$what] for [$ip]'s network (the request's when none is given). */
    public static function key(string $what, ?string $ip = null): string
    {
        return 'sign-in-steps:'.hash('sha256', $what.'|'.IpNetwork::of($ip ?? (string) request()->ip()));
    }

    /** Takes a place in [$key]'s count of at most [$max], each place kept [$seconds]; false, with nothing taken, when it is full. */
    public static function take(string $key, int $max, int $seconds): bool
    {
        if (RateLimiter::tooManyAttempts($key, $max)) {
            return false;
        }
        if (RateLimiter::hit($key, $seconds) > $max) {
            RateLimiter::decrement($key, $seconds);

            return false;
        }

        return true;
    }

    public static function giveBack(string $key, int $seconds): void
    {
        RateLimiter::decrement($key, $seconds);
    }

    /** The seconds until [$key]'s count has room again (at least 1). */
    public static function secondsLeft(string $key): int
    {
        return max(1, RateLimiter::availableIn($key));
    }

    /** The apps' address lookup (POST /api/auth/start): `429 rate_limited` once the network looked up its hour's addresses. */
    public static function takeLookup(?string $ip): void
    {
        $key = self::key('lookups', $ip);
        if ($ip !== null && ! self::take($key, self::LOOKUPS_PER_HOUR, 3600)) {
            throw self::tooMany('rate_limited', 'Too many tries. Try again later.', $key);
        }
    }

    /**
     * The apps' password sign-in: a place among the network's wrong passwords while the password is checked, or
     * `429 too_many_attempts` when they are all taken. Returns the key to give back unless the password was wrong
     * (null: nothing taken).
     */
    public static function takeWrongPassword(?string $ip): ?string
    {
        if ($ip === null) {
            return null;
        }
        $key = self::key('wrong-passwords', $ip);
        if (! self::take($key, self::WRONG_PASSWORDS, self::WRONG_PASSWORD_SECONDS)) {
            throw self::tooMany('too_many_attempts', 'Too many sign-in attempts. Try again later.', $key);
        }

        return $key;
    }

    private static function tooMany(string $code, string $message, string $key): ApiError
    {
        return new ApiError(429, $code, $message, [], ['Retry-After' => (string) self::secondsLeft($key)]);
    }
}

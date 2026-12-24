<?php

declare(strict_types=1);

use App\Http\Middleware\ThrottleCountFirst;
use App\Support\IpNetwork;
use App\Support\Limits;
use Illuminate\Cache\RateLimiter;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter as Limiter;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
| Limits count a request before they compare, so requests arriving together cannot pass a limit together. A burst is
| played here with a limiter whose check always reads "not full yet", as every request of a burst reads the count
| before any of them has added to it: only the count each request takes decides, and from the one past the limit on
| the answer is the same 429 as before.
*/

/** The rate limiter as every request of a burst sees it: no count is full when it looks, so only the count decides. */
final class BurstCheckLimiter extends RateLimiter
{
    public static function of(RateLimiter $real): self
    {
        $burst = new self(app('cache')->driver(config('cache.limiter')));
        $burst->limiters = $real->limiters;

        return $burst;
    }

    public function tooManyAttempts($key, $maxAttempts): bool
    {
        return false;
    }
}

function playBurst(): void
{
    Limiter::swap(BurstCheckLimiter::of(app(RateLimiter::class)));
}

/** The count a named route limit keeps for [$by] (the throttle middleware hashes the limiter's name with its key). */
function routeCount(string $limiter, string $by): int
{
    return Limiter::attempts(md5($limiter.$by));
}

beforeEach(function () {
    Mail::fake();
});

it('puts the count-first throttle in the framework\'s place for every route', function () {
    expect(app(ThrottleRequests::class))->toBeInstanceOf(ThrottleCountFirst::class);
});

it('answers a burst past a route\'s limit with its 429 from request max+1 on, and counts only those let through', function () {
    playBurst();
    $codes = [];
    $last = null;
    foreach (range(1, 8) as $i) {
        $last = $this->postJson('/api/auth/password', ['email' => "burst{$i}@example.test", 'password' => 'wrong-password-1', 'name' => 'Phone', 'platform' => 'android']);
        $codes[] = $last->status();
    }

    expect($codes)->toBe([422, 422, 422, 422, 422, 429, 429, 429])
        ->and($last->json())->toBe(['message' => 'Too many sign-in attempts. Try again later.', 'code' => 'too_many_attempts'])
        ->and((int) $last->headers->get('Retry-After'))->toBeGreaterThan(0)
        ->and(routeCount('auth-password', 'auth-pw:'.IpNetwork::of('127.0.0.1')))->toBe(5);
});

it('counts a request one of a route\'s limits refuses on none of them', function () {
    playBurst();
    $codes = [];
    foreach (range(1, 7) as $i) {
        $codes[] = $this->postJson('/api/auth/start', ['email' => 'one@example.test'])->status();
    }

    // Five a minute for one address, ten for the network: the two refused gave back the network place they took.
    expect(array_slice($codes, 5))->toBe([429, 429])->and(array_slice($codes, 0, 5))->not->toContain(429)
        ->and(routeCount('auth-start', 'auth-start:'.IpNetwork::of('127.0.0.1')))->toBe(5);
});

it('locks an email after its fifth wrong password even when the tries come together', function () {
    Fx::user(['email' => 'farah@example.test', 'password' => 'a-good-password-42']);
    playBurst();
    $codes = [];
    foreach (range(1, 7) as $i) {
        $codes[] = $this->withServerVariables(['REMOTE_ADDR' => "198.51.100.{$i}"])
            ->postJson('/api/auth/password', ['email' => 'farah@example.test', 'password' => 'wrong-password-'.$i, 'name' => 'Phone', 'platform' => 'android'])->status();
    }

    expect($codes)->toBe([422, 422, 422, 422, 422, 429, 429]);
});

it('takes a place in a count of the app\'s own limits only while one is left, and gives back a try that did nothing', function () {
    playBurst();
    $taken = array_map(fn (): bool => Limits::take('burst-key', 3, 60), range(1, 5));
    expect($taken)->toBe([true, true, true, false, false])->and(Limiter::attempts('burst-key'))->toBe(3)
        ->and(Limits::takeAll([['burst-a', 5, 60], ['burst-key', 3, 60]]))->toBeFalse()
        ->and(Limiter::attempts('burst-a'))->toBe(0);

    expect(fn () => Limits::attempt('burst-send', 2, fn () => throw new RuntimeException('not sent'), 60))->toThrow(RuntimeException::class)
        ->and(Limiter::attempts('burst-send'))->toBe(0)
        ->and(Limits::attempt('burst-send', 2, fn () => null, 60))->toBeTrue()
        ->and(Limits::attempt('burst-send', 2, fn () => 'sent', 60))->toBe('sent')
        ->and(Limits::attempt('burst-send', 2, fn () => 'sent', 60))->toBeFalse();
});

it('keeps the limits\' counts out of the file store, which does not add up atomically', function () {
    $limiterStore = function (?string $store): mixed {
        $before = [$_SERVER['CACHE_STORE'] ?? null, $_ENV['CACHE_STORE'] ?? null];
        $_SERVER['CACHE_STORE'] = $_ENV['CACHE_STORE'] = $store;
        try {
            return (require config_path('cache.php'))['limiter'];
        } finally {
            [$_SERVER['CACHE_STORE'], $_ENV['CACHE_STORE']] = $before;
        }
    };

    expect($limiterStore('file'))->toBe('database')
        ->and($limiterStore('database'))->toBeNull()
        ->and($limiterStore('redis'))->toBeNull();
});

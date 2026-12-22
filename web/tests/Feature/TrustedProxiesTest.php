<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
| Behind Cloudflare every request comes from one of its addresses. With TRUSTED_PROXIES=cloudflare the app believes
| X-Forwarded-For and X-Forwarded-Proto only from Cloudflare's ranges (config/trustedproxy.php), so each visitor keeps
| their own address for the per-address limits, and nobody else can choose the address the limits see by sending the
| header. From Cloudflare the address is its own CF-Connecting-IP alone: the rest of X-Forwarded-For is the sender's.
| Without the setting (today) no forwarding header is believed.
*/

/** What config/trustedproxy.php makes when TRUSTED_PROXIES is $value (null: not set). */
function trustedProxyConfigFrom(?string $value): array
{
    $value === null ? putenv('TRUSTED_PROXIES') : putenv('TRUSTED_PROXIES='.$value);
    try {
        return require base_path('config/trustedproxy.php');
    } finally {
        putenv('TRUSTED_PROXIES');
    }
}

function trustedProxiesFrom(?string $value): array
{
    return trustedProxyConfigFrom($value)['proxies'];
}

function seenFrom(string $remote, array $headers = []): array
{
    // Over plain http, so only a believed X-Forwarded-Proto makes the request secure.
    $url = 'http://'.parse_url((string) config('app.url'), PHP_URL_HOST).'/test-client-address';

    return test()->withServerVariables(['REMOTE_ADDR' => $remote])->getJson($url, $headers)->assertOk()->json();
}

beforeEach(function () {
    Route::get('/test-client-address', fn (Request $request) => response()->json(['ip' => $request->ip(), 'secure' => $request->isSecure(), 'host' => $request->getHost()]));
    config(['trustedproxy' => trustedProxyConfigFrom('cloudflare')]);
});

it('takes the visitor\'s address and HTTPS from Cloudflare, over IPv4 and IPv6', function () {
    expect(seenFrom('173.245.48.10', ['CF-Connecting-IP' => '203.0.113.7', 'X-Forwarded-For' => '203.0.113.7', 'X-Forwarded-Proto' => 'https']))->toMatchArray(['ip' => '203.0.113.7', 'secure' => true])
        ->and(seenFrom('2606:4700::1', ['CF-Connecting-IP' => '2001:db8::42', 'X-Forwarded-For' => '2001:db8::42']))->toMatchArray(['ip' => '2001:db8::42', 'secure' => false]);
});

it('takes the address from Cloudflare\'s CF-Connecting-IP alone, never the chain the sender wrote', function () {
    // A Cloudflare Worker's request: the sender's chain, then the Worker's Cloudflare address.
    expect(seenFrom('172.70.1.1', ['CF-Connecting-IP' => '2a06:98c0:3600::103', 'X-Forwarded-For' => '203.0.113.7, 2a06:98c0:3600::103'])['ip'])->toBe('2a06:98c0:3600::103')
        ->and(seenFrom('172.70.1.1', ['CF-Connecting-IP' => '198.51.100.9', 'X-Forwarded-For' => '203.0.113.7, 198.51.100.9'])['ip'])->toBe('198.51.100.9')
        // Without it (or with no address in it) the chain is dropped: the address is Cloudflare's own.
        ->and(seenFrom('172.70.1.1', ['X-Forwarded-For' => '203.0.113.7'])['ip'])->toBe('172.70.1.1')
        ->and(seenFrom('172.70.1.1', ['CF-Connecting-IP' => 'unknown', 'X-Forwarded-For' => '203.0.113.7'])['ip'])->toBe('172.70.1.1')
        // From any other address CF-Connecting-IP means nothing.
        ->and(seenFrom('198.51.100.20', ['CF-Connecting-IP' => '203.0.113.7'])['ip'])->toBe('198.51.100.20');
});

it('ignores a proxy listed beside cloudflare, so a chain through it is never believed', function () {
    config(['trustedproxy' => trustedProxyConfigFrom('cloudflare, 10.0.0.1')]);

    expect(seenFrom('10.0.0.1', ['CF-Connecting-IP' => '198.51.100.9', 'X-Forwarded-For' => '203.0.113.7, 2a06:98c0:3600::103'])['ip'])->toBe('10.0.0.1');
});

it('ignores the forwarding headers from any other address', function () {
    expect(seenFrom('198.51.100.20', ['X-Forwarded-For' => '203.0.113.7', 'X-Forwarded-Proto' => 'https']))->toMatchArray(['ip' => '198.51.100.20', 'secure' => false])
        ->and(seenFrom('198.51.100.20'))->toMatchArray(['ip' => '198.51.100.20', 'secure' => false]);
});

it('never believes a forwarded host, even from Cloudflare', function () {
    expect(seenFrom('173.245.48.10', ['CF-Connecting-IP' => '203.0.113.7', 'X-Forwarded-Host' => 'evil.example'])['host'])->not->toBe('evil.example');
});

it('believes no proxy when TRUSTED_PROXIES is not set', function () {
    config(['trustedproxy' => trustedProxyConfigFrom(null)]);

    expect(trustedProxyConfigFrom(null))->toBe(['proxies' => [], 'cloudflare' => []])
        ->and(seenFrom('173.245.48.10', ['CF-Connecting-IP' => '203.0.113.7', 'X-Forwarded-For' => '203.0.113.7', 'X-Forwarded-Proto' => 'https']))->toMatchArray(['ip' => '173.245.48.10', 'secure' => false]);
});

it('takes Cloudflare\'s ranges or a list from TRUSTED_PROXIES, but never every address', function () {
    expect(trustedProxiesFrom('cloudflare'))->toContain('173.245.48.0/20', '2606:4700::/32')
        ->and(trustedProxiesFrom('10.0.0.0/8, 192.168.1.5'))->toBe(['10.0.0.0/8', '192.168.1.5'])
        ->and(trustedProxyConfigFrom('10.0.0.0/8')['cloudflare'])->toBe([])
        // Cloudflare stands alone: the address then comes only from CF-Connecting-IP, so nothing may sit in between.
        ->and(trustedProxiesFrom('Cloudflare, 10.0.0.1'))->toBe(trustedProxiesFrom('cloudflare'))->not->toContain('10.0.0.1')
        ->and(trustedProxiesFrom('*'))->toBe([])
        ->and(trustedProxiesFrom('**, REMOTE_ADDR'))->toBe([]);
});

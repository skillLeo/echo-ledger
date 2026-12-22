<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
| Behind Cloudflare every request comes from one of its addresses. With TRUSTED_PROXIES=cloudflare the app believes
| X-Forwarded-For and X-Forwarded-Proto only from Cloudflare's ranges (config/trustedproxy.php), so each visitor keeps
| their own address for the per-address limits, and nobody else can choose the address the limits see by sending the
| header. Without the setting (today) no forwarding header is believed.
*/

/** The list config/trustedproxy.php makes when TRUSTED_PROXIES is $value (null: not set). */
function trustedProxiesFrom(?string $value): array
{
    $value === null ? putenv('TRUSTED_PROXIES') : putenv('TRUSTED_PROXIES='.$value);
    try {
        return (require base_path('config/trustedproxy.php'))['proxies'];
    } finally {
        putenv('TRUSTED_PROXIES');
    }
}

function seenFrom(string $remote, array $headers = []): array
{
    // Over plain http, so only a believed X-Forwarded-Proto makes the request secure.
    $url = 'http://'.parse_url((string) config('app.url'), PHP_URL_HOST).'/test-client-address';

    return test()->withServerVariables(['REMOTE_ADDR' => $remote])->getJson($url, $headers)->assertOk()->json();
}

beforeEach(function () {
    Route::get('/test-client-address', fn (Request $request) => response()->json(['ip' => $request->ip(), 'secure' => $request->isSecure(), 'host' => $request->getHost()]));
    config(['trustedproxy.proxies' => trustedProxiesFrom('cloudflare')]);
});

it('takes the visitor\'s address and HTTPS from Cloudflare, over IPv4 and IPv6', function () {
    expect(seenFrom('173.245.48.10', ['X-Forwarded-For' => '203.0.113.7', 'X-Forwarded-Proto' => 'https']))->toMatchArray(['ip' => '203.0.113.7', 'secure' => true])
        ->and(seenFrom('2606:4700::1', ['X-Forwarded-For' => '2001:db8::42']))->toMatchArray(['ip' => '2001:db8::42', 'secure' => false]);
});

it('ignores the forwarding headers from any other address', function () {
    expect(seenFrom('198.51.100.20', ['X-Forwarded-For' => '203.0.113.7', 'X-Forwarded-Proto' => 'https']))->toMatchArray(['ip' => '198.51.100.20', 'secure' => false])
        ->and(seenFrom('198.51.100.20'))->toMatchArray(['ip' => '198.51.100.20', 'secure' => false]);
});

it('never believes a forwarded host, even from Cloudflare', function () {
    expect(seenFrom('173.245.48.10', ['X-Forwarded-Host' => 'evil.example'])['host'])->not->toBe('evil.example');
});

it('believes no proxy when TRUSTED_PROXIES is not set', function () {
    config(['trustedproxy.proxies' => trustedProxiesFrom(null)]);

    expect(trustedProxiesFrom(null))->toBe([])
        ->and(seenFrom('173.245.48.10', ['X-Forwarded-For' => '203.0.113.7', 'X-Forwarded-Proto' => 'https']))->toMatchArray(['ip' => '173.245.48.10', 'secure' => false]);
});

it('takes Cloudflare\'s ranges or a list from TRUSTED_PROXIES, but never every address', function () {
    expect(trustedProxiesFrom('cloudflare'))->toContain('173.245.48.0/20', '2606:4700::/32')
        ->and(trustedProxiesFrom('10.0.0.0/8, 192.168.1.5'))->toBe(['10.0.0.0/8', '192.168.1.5'])
        ->and(trustedProxiesFrom('Cloudflare, 10.0.0.1'))->toContain('104.16.0.0/13', '10.0.0.1')
        ->and(trustedProxiesFrom('*'))->toBe([])
        ->and(trustedProxiesFrom('**, REMOTE_ADDR'))->toBe([]);
});

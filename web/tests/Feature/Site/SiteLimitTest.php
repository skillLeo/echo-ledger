<?php

use App\Support\IpNetwork;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Mobile networks put many people behind one address. 60 pages a minute for all of them together, the apps' update
 * checks and sign-in options among them, showed "Too many requests" to visitors who had opened one page.
 */
function siteVisit(object $test, string $path, string $ip): int
{
    return $test->withServerVariables(['REMOTE_ADDR' => $ip])->get($path)->getStatusCode();
}

it('lets the people behind one address open 300 pages a minute together', function () {
    expect(config('echoledger.site_requests_per_minute'))->toBe(300);
    // 299 of them are gone.
    foreach (range(1, 299) as $_) {
        RateLimiter::hit(md5('site'.'site:'.IpNetwork::of('198.51.100.7')));
    }

    expect(siteVisit($this, '/about', '198.51.100.7'))->toBe(200)
        ->and(siteVisit($this, '/pricing', '198.51.100.7'))->toBe(429)
        ->and(siteVisit($this, '/pricing', '198.51.100.8'))->toBe(200);
});

it('counts a whole home network with IPv6 as one', function () {
    config(['echoledger.site_requests_per_minute' => 2]);

    expect(siteVisit($this, '/about', '2001:db8:1:2::1'))->toBe(200)
        ->and(siteVisit($this, '/about', '2001:db8:1:2::2'))->toBe(200)
        ->and(siteVisit($this, '/about', '2001:db8:1:2::3'))->toBe(429)
        ->and(siteVisit($this, '/about', '2001:db8:1:3::1'))->toBe(200);
});

it('keeps 60 a minute for the app files, which are large, and counts them apart from the pages', function () {
    config(['echoledger.site_requests_per_minute' => 1]);
    foreach (range(1, 60) as $_) {
        expect(siteVisit($this, '/downloads/files/none.apk', '198.51.100.9'))->toBe(404);
    }

    expect(siteVisit($this, '/downloads/files/none.apk', '198.51.100.9'))->toBe(429)
        ->and(siteVisit($this, '/about', '198.51.100.9'))->toBe(200);
});

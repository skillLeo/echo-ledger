<?php

declare(strict_types=1);

use App\Support\IpNetwork;

/*
 * The network an address counts for in the limits per network (sign-ups and free trials a day): an IPv4 address as it
 * is, an IPv4-mapped IPv6 address as its IPv4, and an IPv6 address by its /64, which one home or server gets whole and
 * may rotate its addresses inside.
 */

it('names the network an address is in', function (string $ip, string $network) {
    expect(IpNetwork::of($ip))->toBe($network);
})->with([
    'IPv4' => ['203.0.113.7', '203.0.113.7'],
    'IPv4-mapped IPv6' => ['::ffff:203.0.113.7', '203.0.113.7'],
    'IPv4-mapped IPv6, upper case' => ['::FFFF:203.0.113.7', '203.0.113.7'],
    'IPv6' => ['2001:db8:1:2:aaaa:bbbb:cccc:dddd', '2001:db8:1:2::/64'],
    'IPv6, another address in the same /64' => ['2001:0DB8:0001:0002::5', '2001:db8:1:2::/64'],
    'IPv6, the next /64' => ['2001:db8:1:3::1', '2001:db8:1:3::/64'],
    'IPv6 loopback' => ['::1', '::/64'],
    'not an address' => ['unknown', 'unknown'],
]);

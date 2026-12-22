<?php

declare(strict_types=1);

/*
| The proxies whose X-Forwarded-For and X-Forwarded-Proto the app believes (bootstrap/app.php). None by default: today
| nothing hides the visitor (Hostinger's CDN hands PHP the visitor's own address), and every address keeps its own.
| TRUSTED_PROXIES=cloudflare believes Cloudflare's published ranges (https://www.cloudflare.com/ips-v4 and /ips-v6,
| checked 23 Dec 2026), so behind Cloudflare each visitor keeps their own address for the per-address limits and the
| HTTPS check. From Cloudflare the address is its CF-Connecting-IP alone, never the rest of X-Forwarded-For: a
| Cloudflare Worker's request carries a chain its sender wrote, with a Cloudflare address on the right. Set it when the
| site moves behind Cloudflare, together with Authenticated Origin Pulls (or a firewall that lets only this site's
| Cloudflare in): other Cloudflare customers' Workers send from the same ranges, and with it every other entry is
| ignored. Without Cloudflare it may list addresses or ranges, comma-separated (for example a load balancer). Every
| address ("*", REMOTE_ADDR) is refused: anyone could then pick the address the limits see.
*/

$cloudflare = [
    '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18', '108.162.192.0/18',
    '190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13',
    '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
    '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32', '2a06:98c0::/29',
    '2c0f:f248::/32',
];

$listed = array_values(array_filter(array_map(trim(...), explode(',', (string) env('TRUSTED_PROXIES', ''))),
    fn (string $proxy): bool => $proxy !== '' && ! str_contains($proxy, '*') && strcasecmp($proxy, 'REMOTE_ADDR') !== 0));
// "cloudflare" stands alone: a proxy in front of the app behind Cloudflare would hand on a chain only Cloudflare's own
// CF-Connecting-IP can be taken from, so with it every other entry is ignored.
$behindCloudflare = in_array('cloudflare', array_map(strtolower(...), $listed), true);

return [
    'proxies' => $behindCloudflare ? $cloudflare : array_values(array_unique($listed)),
    // From these the visitor's address is CF-Connecting-IP alone (App\Http\Middleware\CloudflareClientAddress).
    'cloudflare' => $behindCloudflare ? $cloudflare : [],
];

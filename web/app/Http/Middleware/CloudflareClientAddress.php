<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Response;

/**
 * Behind Cloudflare (TRUSTED_PROXIES=cloudflare, config/trustedproxy.php), the visitor's address comes only from
 * CF-Connecting-IP, which Cloudflare always writes itself. X-Forwarded-For keeps whatever the sender put on its left,
 * and a request from a Cloudflare Worker adds a Cloudflare address on its right, so the rest of that chain would be
 * believed. Runs before TrustProxies: a request from a Cloudflare address gets X-Forwarded-For set to CF-Connecting-IP
 * alone, or none without it. Requests from any other address are left as they are.
 */
final class CloudflareClientAddress
{
    public const HEADER = 'CF-Connecting-IP';

    public function handle(Request $request, Closure $next): Response
    {
        $ranges = (array) config('trustedproxy.cloudflare', []);
        $peer = (string) $request->server->get('REMOTE_ADDR', '');
        if ($ranges !== [] && $peer !== '' && IpUtils::checkIp($peer, $ranges)) {
            $visitor = trim((string) $request->headers->get(self::HEADER, ''));
            if (filter_var($visitor, FILTER_VALIDATE_IP) !== false) {
                $request->headers->set('X-Forwarded-For', $visitor);
            } else {
                $request->headers->remove('X-Forwarded-For');
            }
        }

        return $next($request);
    }
}

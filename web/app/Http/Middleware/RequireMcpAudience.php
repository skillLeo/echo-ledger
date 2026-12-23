<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\Connector\McpResource;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Token\Parser;
use Lcobucci\JWT\UnencryptedToken;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * /mcp takes only a token made for it (McpResource), after `auth:api` has checked the token's signature, time and row.
 * Anything else answers 401 as a bad token does, so the app refreshes or signs in again.
 */
final class RequireMcpAudience
{
    public function handle(Request $request, Closure $next): Response
    {
        try {
            $token = (new Parser(new JoseEncoder))->parse((string) $request->bearerToken());
        } catch (Throwable) {
            $token = null;
        }
        if (! $token instanceof UnencryptedToken || ! $token->isPermittedFor(McpResource::url())) {
            throw new AuthenticationException('Unauthenticated.', ['api']);
        }

        return $next($request);
    }
}

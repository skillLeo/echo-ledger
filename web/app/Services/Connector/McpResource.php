<?php

declare(strict_types=1);

namespace App\Services\Connector;

use League\OAuth2\Server\Exception\OAuthServerException;

/**
 * The one resource the connector's tokens are for: the MCP endpoint (RFC 8707, MCP authorization; docs/API.md "Claude
 * and ChatGPT connector"). An app may name it in `resource` when it asks for a code and for tokens; it may also name the
 * site, which the metadata at /.well-known/oauth-protected-resource calls the resource. Any other address is refused
 * with `invalid_target`, and every access token names /mcp in its audience, which /mcp checks (RequireMcpAudience).
 * Leaving `resource` out still gets a token for /mcp: this server has no other resource.
 */
final class McpResource
{
    public static function url(): string
    {
        return url('/mcp');
    }

    /** @param  mixed  $value  the `resource` parameter as it came: missing, one address or several */
    public static function accepts(mixed $value): bool
    {
        if ($value === null) {
            return true;
        }
        $values = is_array($value) ? $value : [$value];
        $ours = [self::canonical(self::url()), self::canonical(url('/'))];
        foreach ($values as $one) {
            if (! is_string($one) || ! in_array(self::canonical($one), $ours, true)) {
                return false;
            }
        }

        return $values !== [];
    }

    public static function refusal(): OAuthServerException
    {
        return new OAuthServerException('The requested resource is not served here.', 3, 'invalid_target', 400, 'Name '.self::url().' as the resource, or leave it out.');
    }

    /** Scheme and host in lower case, no default port, no slash at the end; null for anything but a plain absolute address. */
    private static function canonical(string $uri): ?string
    {
        $parts = parse_url($uri);
        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host']) || isset($parts['user']) || isset($parts['query']) || isset($parts['fragment'])) {
            return null;
        }
        $scheme = strtolower($parts['scheme']);
        $port = $parts['port'] ?? null;
        if (($scheme === 'https' && $port === 443) || ($scheme === 'http' && $port === 80)) {
            $port = null;
        }

        return $scheme.'://'.strtolower($parts['host']).($port !== null ? ':'.$port : '').rtrim($parts['path'] ?? '', '/');
    }
}

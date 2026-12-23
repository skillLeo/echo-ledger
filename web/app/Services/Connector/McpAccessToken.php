<?php

declare(strict_types=1);

namespace App\Services\Connector;

use DateTimeImmutable;
use Laravel\Passport\Bridge\AccessToken;
use Lcobucci\JWT\Token;
use League\OAuth2\Server\Entities\Traits\AccessTokenTrait;

/**
 * Passport's access token with /mcp in its audience next to the app's id (McpResource). The app's id stays first: the
 * library reads it from there. The trait is taken again so that this class signs the token itself; the rest is as the
 * library builds it.
 */
final class McpAccessToken extends AccessToken
{
    use AccessTokenTrait;

    private function convertToJWT(): Token
    {
        $this->initJwtConfiguration();

        return $this->jwtConfiguration->builder()
            ->permittedFor($this->getClient()->getIdentifier(), McpResource::url())
            ->identifiedBy($this->getIdentifier())
            ->issuedAt(new DateTimeImmutable)
            ->canOnlyBeUsedAfter(new DateTimeImmutable)
            ->expiresAt($this->getExpiryDateTime())
            ->relatedTo($this->getSubjectIdentifier())
            ->withClaim('scopes', $this->getScopes())
            ->getToken($this->jwtConfiguration->signer(), $this->jwtConfiguration->signingKey());
    }
}

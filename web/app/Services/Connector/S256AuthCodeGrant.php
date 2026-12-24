<?php

declare(strict_types=1);

namespace App\Services\Connector;

use DateInterval;
use Exception;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use League\OAuth2\Server\Entities\AccessTokenEntityInterface;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Grant\AuthCodeGrant;
use League\OAuth2\Server\Repositories\AuthCodeRepositoryInterface;
use League\OAuth2\Server\Repositories\RefreshTokenRepositoryInterface;
use League\OAuth2\Server\RequestTypes\AuthorizationRequestInterface;
use League\OAuth2\Server\ResponseTypes\ResponseTypeInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * The authorization code grant with PKCE S256 only (since v1.5, docs/API.md "Claude and ChatGPT connector"). The library
 * also takes `plain`, and takes it silently when the method is left out, so every other request is refused here, before
 * the person sees anything, for every client. A used code coming back means it leaked (OAuth 2.1 section 4.1.3): it is
 * refused as the library does, and what it gave stops too. A `resource` other than this server's is refused at both steps
 * (McpResource).
 */
final class S256AuthCodeGrant extends AuthCodeGrant
{
    /** The code being exchanged, used up just before its tokens (issueAccessToken). */
    private string $claiming = '';

    /** The exchange found the code already used up by another one. */
    private bool $claimLost = false;

    public function __construct(
        AuthCodeRepositoryInterface $codes,
        RefreshTokenRepositoryInterface $refreshTokens,
        DateInterval $codeLifetime,
        private readonly ConnectedApps $apps,
    ) {
        parent::__construct($codes, $refreshTokens, $codeLifetime);
    }

    public function validateAuthorizationRequest(ServerRequestInterface $request): AuthorizationRequestInterface
    {
        $query = $request->getQueryParams();
        if (($query['code_challenge'] ?? '') === '') {
            throw OAuthServerException::invalidRequest('code_challenge', 'A PKCE code challenge is required.');
        }
        if (($query['code_challenge_method'] ?? null) !== 'S256') {
            throw OAuthServerException::invalidRequest('code_challenge_method', 'Only the S256 code challenge method is supported.');
        }
        if (! McpResource::accepts($query['resource'] ?? null)) {
            throw McpResource::refusal();
        }

        return parent::validateAuthorizationRequest($request);
    }

    public function respondToAccessTokenRequest(ServerRequestInterface $request, ResponseTypeInterface $responseType, DateInterval $accessTokenTTL): ResponseTypeInterface
    {
        // Before the code is looked at, so a refused request leaves it unused.
        if (! McpResource::accepts(((array) $request->getParsedBody())['resource'] ?? null)) {
            throw McpResource::refusal();
        }
        $this->claiming = (string) ($this->payload($request)['auth_code_id'] ?? '');
        try {
            // One transaction, so an exchange of the same code at the same moment waits for this one to finish and then
            // ends the connection with the tokens given here, after the transaction.
            return DB::transaction(fn (): ResponseTypeInterface => parent::respondToAccessTokenRequest($request, $responseType, $accessTokenTTL));
        } catch (OAuthServerException $e) {
            $this->noticeReuse($request);

            throw $e;
        } finally {
            $this->claiming = '';
            $this->claimLost = false;
        }
    }

    /**
     * After every check and before any token, the code is used up at once (the library marks it used only after the
     * tokens): of two exchanges at the same moment one gets tokens, and the other is a code used again.
     */
    protected function issueAccessToken(DateInterval $accessTokenTTL, ClientEntityInterface $client, ?string $userIdentifier, array $scopes = []): AccessTokenEntityInterface
    {
        if ($this->claiming === '' || Passport::authCode()->newQuery()->whereKey($this->claiming)->where('revoked', false)->update(['revoked' => true]) !== 1) {
            $this->claimLost = $this->claiming !== '';

            throw OAuthServerException::invalidGrant('Authorization code has been revoked');
        }

        return parent::issueAccessToken($accessTokenTTL, $client, $userIdentifier, $scopes);
    }

    /** @return array<string, mixed>|null the code as the library reads it; null when it cannot be read */
    private function payload(ServerRequestInterface $request): ?array
    {
        try {
            $code = json_decode($this->decrypt((string) $this->getRequestParameter('code', $request)), true);
        } catch (Exception) {
            return null;
        }

        return is_array($code) ? $code : null;
    }

    private function noticeReuse(ServerRequestInterface $request): void
    {
        $code = $this->payload($request);
        $clientId = $this->getRequestParameter('client_id', $request);
        // Only a real code of this app, still in its time, and used: a wrong verifier leaves a code unused.
        if ($code === null || ($code['client_id'] ?? null) !== $clientId || (int) $code['expire_time'] < time()
            || (! $this->claimLost && ! $this->authCodeRepository->isAuthCodeRevoked((string) $code['auth_code_id']))) {
            return;
        }
        $this->apps->codeReused((int) $code['user_id'], (string) $clientId);
    }
}

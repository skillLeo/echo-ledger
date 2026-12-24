<?php

declare(strict_types=1);

namespace App\Services\Connector;

use DateInterval;
use Exception;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Grant\RefreshTokenGrant;
use League\OAuth2\Server\Repositories\RefreshTokenRepositoryInterface;
use League\OAuth2\Server\ResponseTypes\ResponseTypeInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * The refresh token grant, which notices a used token coming back (since v1.5, docs/API.md "Claude and ChatGPT
 * connector"; OAuth 2.1 asks this of public clients, and every app here is one). The library only refuses it, so whoever
 * refreshed first would keep the connection for 30 days and the other party would just be turned away. A `resource` other
 * than this server's is refused before the token is looked at, so it stays good (McpResource).
 */
final class RotatingRefreshGrant extends RefreshTokenGrant
{
    /** The app whose refresh token was refused, to look at once the transaction is over. */
    private ?string $refused = null;

    public function __construct(RefreshTokenRepositoryInterface $refreshTokens, private readonly ConnectedApps $apps)
    {
        parent::__construct($refreshTokens);
    }

    public function respondToAccessTokenRequest(ServerRequestInterface $request, ResponseTypeInterface $responseType, DateInterval $accessTokenTTL): ResponseTypeInterface
    {
        if (! McpResource::accepts(((array) $request->getParsedBody())['resource'] ?? null)) {
            throw McpResource::refusal();
        }
        try {
            // One transaction, so a refresh with the same token at the same moment waits for this one to finish, and so
            // does a Disconnect, which then revokes the tokens given here too.
            return DB::transaction(fn (): ResponseTypeInterface => parent::respondToAccessTokenRequest($request, $responseType, $accessTokenTTL));
        } catch (OAuthServerException $e) {
            if ($this->refused !== null) {
                $this->noticeReuse($request, $this->refused);
            }

            throw $e;
        } finally {
            $this->refused = null;
        }
    }

    protected function validateOldRefreshToken(ServerRequestInterface $request, string $clientId): array
    {
        try {
            $token = parent::validateOldRefreshToken($request, $clientId);
            // Used up at once, before any new token (the library marks it used later): of two refreshes at the same
            // moment one goes on, and the other is a token used again.
            if (Passport::refreshToken()->newQuery()->whereKey($token['refresh_token_id'])->where('revoked', false)->update(['revoked' => true]) !== 1) {
                throw OAuthServerException::invalidRefreshToken('Token has been revoked');
            }

            return $token;
        } catch (OAuthServerException $e) {
            $this->refused = $clientId;

            throw $e;
        }
    }

    private function noticeReuse(ServerRequestInterface $request, string $clientId): void
    {
        try {
            $token = json_decode($this->decrypt((string) $this->getRequestParameter('refresh_token', $request)), true);
        } catch (Exception) {
            return;
        }
        // Only a real token of this app, still in its time. A removed row reads as revoked, so the clean-up changes nothing.
        if (! is_array($token) || ($token['client_id'] ?? null) !== $clientId || (int) $token['expire_time'] < time()
            || ! $this->refreshTokenRepository->isRefreshTokenRevoked((string) $token['refresh_token_id'])) {
            return;
        }
        $this->apps->refreshTokenReused((int) $token['user_id'], $clientId, (string) $token['access_token_id'], (int) $token['expire_time']);
    }
}

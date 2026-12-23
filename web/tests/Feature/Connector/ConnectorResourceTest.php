<?php

declare(strict_types=1);

use App\Services\Accounts\WebProof;
use Illuminate\Support\Facades\Mail;
use Lcobucci\JWT\Configuration;
use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Signer\Rsa\Sha256;
use Lcobucci\JWT\Token\Parser;
use Lcobucci\JWT\UnencryptedToken;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/Support/connector_helpers.php';

/*
 * docs/API.md "Claude and ChatGPT connector": the tokens are for /mcp only (RFC 8707). An app may name the resource
 * when it asks for a code and for tokens; another server's address is refused, and /mcp takes only a token made for it.
 */

beforeEach(function () {
    connectorKeys();
    Mail::fake();
    $this->person = Fx::user(['name' => 'Ayesha Khan', 'email' => 'ayesha@example.test']);
    $this->withSession([WebProof::SESSION => ['user' => $this->person->id, 'at' => now()->getTimestamp()]]);
});

function resourceClaims(string $jwt): UnencryptedToken
{
    $token = (new Parser(new JoseEncoder))->parse($jwt);
    assert($token instanceof UnencryptedToken);

    return $token;
}

it('asks the person when the app names this server, in any of its spellings', function (string $resource) {
    $client = connectorRegister($this);
    [, $challenge] = connectorPkce();
    $this->actingAs($this->person, 'web');

    $this->get(connectorAuthorizeUrl($client, $challenge, ['resource' => $resource]))->assertOk()->assertSee('Allow Claude');
})->with([
    'the MCP address' => fn () => url('/mcp'),
    'with a slash' => fn () => url('/mcp').'/',
    'in capitals' => fn () => strtoupper((string) parse_url(url('/'), PHP_URL_SCHEME)).'://'.strtoupper((string) parse_url(url('/'), PHP_URL_HOST)).'/mcp',
    'the site, as its metadata says' => fn () => url('/'),
]);

it('refuses another server\'s address before asking the person', function (string $resource) {
    $client = connectorRegister($this);
    [, $challenge] = connectorPkce();
    $this->actingAs($this->person, 'web');

    $response = $this->get(connectorAuthorizeUrl($client, $challenge, ['resource' => $resource]));

    expect($response->getStatusCode())->toBe(400)
        ->and($response->json('error'))->toBe('invalid_target')
        ->and((string) $response->getContent())->not->toContain('Allow Claude');
})->with([
    'another site' => 'https://attacker.example/mcp',
    'another path here' => fn () => url('/api/library'),
    'a fragment' => fn () => url('/mcp').'#x',
    'not an address' => 'mcp',
]);

it('gives tokens for the MCP address, which /mcp takes', function () {
    $client = connectorRegister($this);
    [$verifier, $challenge] = connectorPkce();
    $code = connectorAllow($this, $this->person, $client, $challenge);

    $tokens = $this->post('/oauth/token', [
        'grant_type' => 'authorization_code', 'client_id' => $client, 'redirect_uri' => CONNECTOR_REDIRECT, 'code' => $code,
        'code_verifier' => $verifier, 'resource' => url('/mcp'),
    ])->assertOk()->json();

    expect(resourceClaims($tokens['access_token'])->claims()->get('aud'))->toBe([$client, url('/mcp')]);
    connectorMessage($this, $tokens['access_token'], 'tools/list')->assertOk();
});

it('refuses a code exchange for another server, and the code still works for this one', function () {
    $client = connectorRegister($this);
    [$verifier, $challenge] = connectorPkce();
    $code = connectorAllow($this, $this->person, $client, $challenge);
    $exchange = ['grant_type' => 'authorization_code', 'client_id' => $client, 'redirect_uri' => CONNECTOR_REDIRECT, 'code' => $code, 'code_verifier' => $verifier];

    $this->post('/oauth/token', [...$exchange, 'resource' => 'https://attacker.example/mcp'])->assertStatus(400)->assertJsonPath('error', 'invalid_target');
    $this->post('/oauth/token', [...$exchange, 'resource' => ['https://attacker.example/mcp']])->assertStatus(400)->assertJsonPath('error', 'invalid_target');

    connectorExchange($this, $client, $code, $verifier)->assertOk();
});

it('refuses a refresh for another server, and the refresh token still works for this one', function () {
    $connected = connectorConnect($this, $this->person);
    $refresh = ['grant_type' => 'refresh_token', 'client_id' => $connected['client'], 'refresh_token' => $connected['refresh']];

    $this->post('/oauth/token', [...$refresh, 'resource' => 'https://attacker.example/mcp'])->assertStatus(400)->assertJsonPath('error', 'invalid_target');

    $fresh = $this->post('/oauth/token', [...$refresh, 'resource' => url('/mcp')])->assertOk()->json('access_token');
    expect(resourceClaims($fresh)->claims()->get('aud'))->toBe([$connected['client'], url('/mcp')]);
});

it('takes on /mcp only a token made for it, even one this server signed', function () {
    $connected = connectorConnect($this, $this->person);
    $real = resourceClaims($connected['access']);
    $config = Configuration::forAsymmetricSigner(new Sha256, InMemory::plainText((string) config('passport.private_key')), InMemory::plainText('empty', 'empty'));
    $now = new DateTimeImmutable;

    // Same signature, same token id and person: only the audience lacks /mcp, as no token made from now on does.
    $forClientOnly = $config->builder()->permittedFor($connected['client'])->identifiedBy((string) $real->claims()->get('jti'))
        ->issuedAt($now)->canOnlyBeUsedAfter($now)->expiresAt($now->modify('+1 hour'))->relatedTo((string) $this->person->id)
        ->withClaim('scopes', ['mcp:use'])->getToken($config->signer(), $config->signingKey())->toString();

    connectorMessage($this, $forClientOnly, 'tools/list')->assertUnauthorized()->assertHeader('WWW-Authenticate');
    connectorMessage($this, $connected['access'], 'tools/list')->assertOk();
});

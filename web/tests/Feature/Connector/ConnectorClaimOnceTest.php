<?php

declare(strict_types=1);

use App\Models\ConnectedApp;
use App\Services\Accounts\WebProof;
use Illuminate\Support\Facades\Mail;
use Laravel\Passport\Bridge\AuthCodeRepository;
use Laravel\Passport\Bridge\RefreshTokenRepository;
use Laravel\Passport\Passport;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/Support/connector_helpers.php';

/*
 * A code or a refresh token used twice at the same moment gives tokens once. Both requests read it as unused before
 * either has used it up; here a repository that always reads "unused" stands for the second of the two.
 */

beforeEach(function () {
    connectorKeys();
    Mail::fake();
    $this->person = Fx::user(['name' => 'Ayesha Khan', 'email' => 'ayesha@example.test']);
    $this->withSession([WebProof::SESSION => ['user' => $this->person->id, 'at' => now()->getTimestamp()]]);
});

it('exchanges a code only once when two exchanges read it as unused, and the second ends the connection', function () {
    app()->instance(AuthCodeRepository::class, new class extends AuthCodeRepository
    {
        public function isAuthCodeRevoked(string $codeId): bool
        {
            return false;
        }
    });
    $client = connectorRegister($this);
    [$verifier, $challenge] = connectorPkce();
    $code = connectorAllow($this, $this->person, $client, $challenge);

    connectorExchange($this, $client, $code, $verifier)->assertOk();
    connectorExchange($this, $client, $code, $verifier)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

    expect(Passport::token()->newQuery()->count())->toBe(1)
        ->and(Passport::refreshToken()->newQuery()->count())->toBe(1)
        ->and(Passport::token()->newQuery()->where('revoked', false)->count())->toBe(0)
        ->and(ConnectedApp::query()->connected()->count())->toBe(0);
});

it('leaves a code unused when its verifier is wrong, so the right one still exchanges it', function () {
    $client = connectorRegister($this);
    [$verifier, $challenge] = connectorPkce();
    $code = connectorAllow($this, $this->person, $client, $challenge);

    connectorExchange($this, $client, $code, str_repeat('x', 64))->assertStatus(400);

    connectorExchange($this, $client, $code, $verifier)->assertOk();
});

it('refreshes with a refresh token only once when two refreshes read it as unused', function () {
    app()->instance(RefreshTokenRepository::class, new class(app('events')) extends RefreshTokenRepository
    {
        public function isRefreshTokenRevoked(string $tokenId): bool
        {
            return false;
        }
    });
    $connected = connectorConnect($this, $this->person);

    connectorRefresh($this, $connected['client'], $connected['refresh'])->assertOk();
    connectorRefresh($this, $connected['client'], $connected['refresh'])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

    expect(Passport::token()->newQuery()->count())->toBe(2)
        ->and(Passport::refreshToken()->newQuery()->where('revoked', false)->count())->toBe(1);
});

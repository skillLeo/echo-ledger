<?php

declare(strict_types=1);

use App\Models\SttGrant;
use App\Services\CredentialVault;
use App\Services\SettingsRepository;
use App\Services\Usage\StreamingStarts;
use App\Stt\Exceptions\NoTemporaryKey;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

uses(InteractsWithDeviceApi::class);

/*
 * A speech company that answers "200 OK" to the ask for a live ticket, but with no key in it (cut on the way, empty, or
 * with something else in its place), is trouble at the company: `502 provider_error`, as when it refuses. It is never a
 * server error of ours, no ticket without a key goes to an app, and nothing counts as started.
 */

beforeEach(function () {
    [$this->device, $this->token] = $this->enroll();
    $this->asToken($this->token);
    $this->configureAssemblyAi();
    app(CredentialVault::class)->put('soniox', 'api_key', 'soniox_test_key_1234567890');
    app(CredentialVault::class)->put('azure', 'api_key', 'azure_test_key_1234567890');
    // Five new sessions a minute on the account, two of them for one person: captions of two sides use both.
    app(SettingsRepository::class)->setMany(['azure.region' => 'westeurope', StreamingStarts::SETTING => 5]);
});

it('answers live captions with 502 and gives the start back', function (string $body) {
    Exceptions::fake();
    $answers = [$body, '{"token":"tmp_stream_token"}'];
    Http::fake(function () use (&$answers) {
        return Http::response((string) array_shift($answers), 200, ['Content-Type' => 'application/json']);
    });
    $ask = ['use_case' => 'live_captions', 'session_id' => $this->openSession(), 'channels' => ['me', 'client']];

    $this->postJson('/api/stt/token', $ask)->assertStatus(502)->assertJsonPath('code', 'provider_error')
        ->assertJsonPath('message', 'The speech provider did not answer as expected.');
    expect(SttGrant::query()->count())->toBe(0);
    Exceptions::assertReported(NoTemporaryKey::class);

    // Had the failed ticket counted as a start, this one would have to wait for the next minute.
    $this->postJson('/api/stt/token', $ask)->assertOk()->assertJsonCount(2, 'grants');
    expect(SttGrant::query()->count())->toBe(1);
})->with([
    'cut on the way' => '{"token":"tmp_stre',
    'empty' => '',
    'no key in it' => '{"expires_in_seconds":60}',
    'nothing as the key' => '{"token":null}',
    'a list as the key' => '{"token":["tmp_stream_token"]}',
]);

it('answers dictation with 502, whichever engine it runs on', function (string $engine, string $body) {
    Exceptions::fake();
    app(SettingsRepository::class)->set('provider.dictation', $engine);
    Http::fake(fn () => Http::response($body, 200));

    $this->postJson('/api/stt/token', ['use_case' => 'dictation'])->assertStatus(502)->assertJsonPath('code', 'provider_error');

    expect(SttGrant::query()->count())->toBe(0);
    Exceptions::assertReported(NoTemporaryKey::class);
})->with([
    'AssemblyAI, cut' => ['assemblyai', '{"token":"tmp_stre'],
    'Soniox, cut' => ['soniox', '{"api_key":"tem'],
    'Soniox, empty' => ['soniox', ''],
    'Azure, empty' => ['azure_mai', ''],
    'Azure, a blank line' => ['azure_mai', "\n"],
]);

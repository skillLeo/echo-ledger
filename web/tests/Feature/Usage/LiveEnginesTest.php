<?php

declare(strict_types=1);

use App\Enums\SttProviderKey;
use App\Models\Device;
use App\Services\CredentialVault;
use App\Services\SettingsRepository;
use App\Services\Usage\EngineRoom;
use App\Services\Usage\LiveEngines;
use App\Services\Usage\LiveSeat;
use App\Services\Usage\SttGrants;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

uses(InteractsWithDeviceApi::class);

/** Which engine takes a live start when one is full: the next one with room, before the first refuses. */
beforeEach(function () {
    foreach ([EngineRoom::SETTING => true, EngineRoom::setting('soniox') => 10, EngineRoom::setting('assemblyai') => 4, EngineRoom::RESERVE_SETTING => 2] as $key => $value) {
        app(SettingsRepository::class)->set($key, $value);
    }
    app(CredentialVault::class)->put('assemblyai', 'api_key', 'aai-invented-key-1234567890');
    app(CredentialVault::class)->put('soniox', 'api_key', 'snx-invented-key-1234567890');
    $this->device = Device::factory()->create();
    $this->travelTo(now()->startOfMinute());
});

function openStreams(string $provider, int $streams): void
{
    // One grant has one or two streams: each of these is a call of its own.
    for ($i = 0; $i < $streams; $i++) {
        app(SttGrants::class)->note(Device::factory()->create(), SttGrants::KIND_CAPTIONS, 'live_captions', $provider, 1, 10800, 10860, true);
    }
}

/** A start of [$streams] streams that AssemblyAI would take by the settings; [$refused]: the engine its app names as full. */
function seatFor(Device $device, int $streams = 2, ?string $refused = null, mixed ...$more): LiveSeat
{
    app(LiveEngines::class)->refused($device, $refused);

    return app(LiveEngines::class)->seat($device, SttProviderKey::AssemblyAi, $streams, ...[...['language' => 'en', 'allowed' => null, 'soniox' => true], ...$more]);
}

it('leaves every start where the settings send it, and counts nothing, while the count is off', function () {
    app(SettingsRepository::class)->set(EngineRoom::SETTING, false);
    openStreams('assemblyai', 40);

    $seat = seatFor($this->device, refused: 'assemblyai');
    expect($seat->provider)->toBe(SttProviderKey::AssemblyAi)
        ->and($seat->other())->toBeNull()
        ->and($seat->moveTo(SttProviderKey::Soniox))->toBeTrue()
        ->and($seat->provider)->toBe(SttProviderKey::Soniox)
        ->and(app(EngineRoom::class)->open('soniox'))->toBe(0)
        ->and(app(EngineRoom::class)->refusedLately($this->device, 'assemblyai'))->toBeFalse();
});

it('gives a start to the settings\' engine while it has room, and says that another one could take over', function () {
    $seat = seatFor($this->device);

    expect($seat->provider)->toBe(SttProviderKey::AssemblyAi)
        ->and($seat->other())->toBeTrue()
        ->and(app(EngineRoom::class)->open('assemblyai'))->toBe(2);
    $seat->release();
    $seat->release();
    expect(app(EngineRoom::class)->open('assemblyai'))->toBe(0);
});

it('gives a start to the next engine before the first refuses, and to none when both are full', function () {
    openStreams('assemblyai', 2);
    $seat = seatFor($this->device);
    expect($seat->provider)->toBe(SttProviderKey::Soniox)->and($seat->other())->toBeFalse();
    $seat->release();

    openStreams('soniox', 7);
    expect(seatFor($this->device)->provider)->toBeNull();
});

it('keeps the last places for a recording that had streams before', function () {
    openStreams('assemblyai', 2);
    openStreams('soniox', 8);
    $engines = app(LiveEngines::class);
    expect(seatFor($this->device, recording: '01KXINVENTEDCALL0000000001')->provider)->toBeNull();

    $engines->given('01KXINVENTEDCALL0000000001');
    expect(seatFor($this->device, recording: '01KXINVENTEDCALL0000000001')->provider)->toBe(SttProviderKey::AssemblyAi)
        ->and(seatFor($this->device, recording: '01KXINVENTEDCALL0000000002')->provider)->toBeNull();
});

it('never gives a device the engine that has just refused it within a minute, and nobody else is touched', function () {
    expect(seatFor($this->device, refused: 'assemblyai')->provider)->toBe(SttProviderKey::Soniox)
        ->and(seatFor(Device::factory()->create())->provider)->toBe(SttProviderKey::AssemblyAi);

    // Soniox refuses too: nobody is left for this minute, not round and round.
    $both = seatFor($this->device, refused: 'soniox');
    expect($both->provider)->toBeNull()->and($both->other())->toBeFalse();

    $this->travel(EngineRoom::REFUSED_SECONDS + 1)->seconds();
    expect(seatFor($this->device)->provider)->toBe(SttProviderKey::AssemblyAi);
});

it('changes only between the engines the owner allowed, and only to one that can hear this start', function () {
    expect(LiveEngines::CHANGES)->toBe([SttProviderKey::AssemblyAi, SttProviderKey::Soniox]);
    openStreams('assemblyai', 2);

    // An app that does not speak Soniox's stream, a plan without it, a server without its key.
    expect(seatFor($this->device, soniox: false)->provider)->toBeNull()
        ->and(seatFor($this->device, allowed: ['assemblyai'])->provider)->toBeNull()
        ->and(seatFor($this->device, allowed: ['assemblyai', 'soniox'])->provider)->toBe(SttProviderKey::Soniox);
    app(CredentialVault::class)->forget('soniox', 'api_key');
    expect(seatFor(Device::factory()->create())->provider)->toBeNull();

    // An engine nobody may change to is no refusal, and one that is not in the list stays where the settings sent it.
    seatFor($this->device, refused: 'elevenlabs');
    expect(app(EngineRoom::class)->refusedLately($this->device, 'elevenlabs'))->toBeFalse()
        ->and(app(LiveEngines::class)->seat($this->device, SttProviderKey::AzureMai, 2, 'en', null, true)->provider)->toBe(SttProviderKey::AzureMai);
});

it('goes from Soniox to AssemblyAI too, when Soniox is the settings\' engine', function () {
    openStreams('soniox', 8);
    $seat = app(LiveEngines::class)->seat($this->device, SttProviderKey::Soniox, 1, 'en', null, true);

    expect($seat->provider)->toBe(SttProviderKey::AssemblyAi);
});

it('takes the place at Soniox when AssemblyAI can take no start this minute, and gives the first one back', function () {
    $seat = seatFor($this->device);

    expect($seat->moveTo(SttProviderKey::Soniox))->toBeTrue()
        ->and(app(EngineRoom::class)->open('assemblyai'))->toBe(0)
        ->and(app(EngineRoom::class)->open('soniox'))->toBe(2);
    $seat->release();

    openStreams('soniox', 8);
    $full = seatFor($this->device);
    expect($full->moveTo(SttProviderKey::Soniox))->toBeFalse()
        ->and($full->provider)->toBe(SttProviderKey::AssemblyAi);
});

it('counts Live Translate in the same places: it never takes one of a call that is on, and says that it can\'t start now', function () {
    Http::fake(['api.soniox.com/v1/auth/temporary-api-key' => Http::response(['api_key' => 'temp:invented', 'expires_at' => now()->addMinutes(10)->toIso8601String()])]);
    [$device, $token] = $this->enroll(platform: 'android');
    grantStreaming($device);
    $this->asToken($token);
    $ask = fn () => $this->postJson('/api/live-translate/token', ['mode' => 'watch', 'target_language' => 'ur', 'reports_all' => true]);

    openStreams('soniox', 7);
    $ask()->assertOk();
    expect(app(EngineRoom::class)->open('soniox'))->toBe(8)
        ->and(Cache::get('engine-room:soniox:places'))->toBe([]);

    $ask()->assertStatus(502)->assertJsonPath('code', 'provider_error')
        ->assertJsonPath('message', 'Live Translate could not start right now. Try again in a minute.');
    Http::assertSentCount(1);

    app(SettingsRepository::class)->set(EngineRoom::SETTING, false);
    $ask()->assertOk();
});

it('counts a start that moves to Soniox from an engine without a count, at a server for our own tests', function (?int $most, bool $moves) {
    config(['echoledger.soniox_streams_at_most' => $most]);
    $device = Device::factory()->create();
    $room = app(EngineRoom::class);
    app(SettingsRepository::class)->set(EngineRoom::setting('soniox'), 100);
    $room->take('soniox', 2);

    $seat = app(LiveEngines::class)->seat($device, SttProviderKey::AzureMai, 2, null, null, true);
    expect($seat->moveTo(SttProviderKey::Soniox))->toBe($moves);
})->with(['the customers\' server, as before' => [null, true], 'no room left for our tests' => [3, false], 'room for our tests' => [30, true]]);

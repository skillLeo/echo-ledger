<?php

declare(strict_types=1);

use App\Enums\SttProviderKey;
use App\Enums\SttUseCase;
use App\Filament\Admin\Pages\Settings;
use App\Http\Controllers\Api\SttTokenController;
use App\Models\Setting;
use App\Services\CredentialVault;
use App\Services\SettingsRepository;
use App\Stt\Data\StreamingRequest;
use App\Stt\Exceptions\UnsupportedFeature;
use App\Stt\LanguageChoice;
use App\Stt\LanguageRouter;
use App\Stt\SttManager;
use Filament\Facades\Filament;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Admin\Support\AdminTestHelpers;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

uses(InteractsWithDeviceApi::class, AdminTestHelpers::class);

/*
 * ElevenLabs keeps live sessions and has no call to delete them, so nothing live goes there with the server's key:
 * live captions stream from AssemblyAI, else from Soniox where the app speaks its stream, else there are none and the
 * transcript comes after the recording. Recordings may still go to ElevenLabs.
 */

beforeEach(function () {
    [$this->device, $this->token] = $this->enroll(platform: 'macos');
    paidStreamingStarts();
    grantStreaming($this->device);
    $this->asToken($this->token);
    app(CredentialVault::class)->put('elevenlabs', 'api_key', 'el_test_key');
    Http::fake([
        'https://streaming.assemblyai.com/*' => Http::response(['token' => 'tmp_tok'], 200),
        'https://api.elevenlabs.io/*' => Http::response(['token' => 'el_tmp'], 200),
        'https://api.soniox.com/*' => Http::response(['api_key' => 'soniox_tmp', 'expires_at' => now()->addMinutes(15)->toAtomString()], 201),
    ]);
    $this->sessionId = $this->openSession();
    $this->captions = fn (array $extra = []) => $this->postJson('/api/stt/token', ['use_case' => 'live_captions', 'session_id' => $this->sessionId, 'channels' => ['me'], ...$extra]);
    $this->nothingLiveAtElevenLabs = fn () => Http::assertNotSent(fn (HttpRequest $request): bool => str_contains($request->url(), 'elevenlabs'));
});

it('gives live captions without AssemblyAI\'s key from Soniox, to an app that speaks its stream', function (?string $language) {
    app(CredentialVault::class)->put('soniox', 'api_key', 'soniox_test_key');

    ($this->captions)(['language' => $language, 'protocols' => ['soniox_rt']])->assertOk()
        ->assertJsonPath('provider', 'soniox')->assertJsonPath('grants.0.protocol', 'soniox_rt');
    ($this->nothingLiveAtElevenLabs)();
})->with([null, 'en', 'ur', 'ar', 'fr']);

it('gives Soniox\'s key to such a start within the same limits a minute', function () {
    app(CredentialVault::class)->put('soniox', 'api_key', 'soniox_test_key');
    config(['echoledger.stt_fallback.limits.device' => 2]);
    $this->freezeTime();

    foreach ([1, 2] as $_) {
        ($this->captions)(['protocols' => ['soniox_rt']])->assertOk()->assertJsonPath('provider', 'soniox');
    }
    ($this->captions)(['protocols' => ['soniox_rt']])->assertStatus(429)->assertJsonPath('code', 'streaming_busy');
});

it('says in one plain sentence that the transcript comes after the recording when no engine can stream', function (bool $soniox, array $extra) {
    if ($soniox) {
        app(CredentialVault::class)->put('soniox', 'api_key', 'soniox_test_key');
    }

    ($this->captions)($extra)->assertStatus(503)->assertJsonPath('code', 'provider_not_configured')->assertJsonPath('message', SttTokenController::NOT_SET_UP);
    expect(SttTokenController::NOT_SET_UP)->toContain('Your transcript comes after the recording.');
    Http::assertNothingSent();
})->with([
    'no engine has a key, Auto' => [false, []],
    'no engine has a key, Urdu' => [false, ['language' => 'ur']],
    'an app that does not speak Soniox\'s stream' => [true, ['language' => 'ur']],
]);

it('streams a language from Soniox where AssemblyAI is not on its list, and from no one when Soniox has no key', function () {
    // AssemblyAI's model hears every language offered today: the language's list says here that it does not.
    $this->configureAssemblyAi();
    app(SettingsRepository::class)->set('routing.live', ['ur' => ['soniox']]);
    app(CredentialVault::class)->put('soniox', 'api_key', 'soniox_test_key');

    ($this->captions)(['language' => 'ur', 'protocols' => ['soniox_rt']])->assertOk()->assertJsonPath('provider', 'soniox');
    ($this->captions)(['language' => 'en', 'protocols' => ['soniox_rt']])->assertOk()->assertJsonPath('provider', 'assemblyai');

    config(['echoledger.stt_fallback.soniox_languages' => ['en']]);
    expect(app(LanguageRouter::class)->supportsLive(SttProviderKey::Soniox, 'ur'))->toBeFalse();
    ($this->nothingLiveAtElevenLabs)();
});

it('reads ElevenLabs stored for live captions or dictation as not chosen', function () {
    elevenLabsHearsCustomers(lists: false); // also while it may hear a finished recording
    $this->configureAssemblyAi();
    app(SettingsRepository::class)->setMany(['provider.live_captions' => 'elevenlabs', 'provider.dictation' => 'elevenlabs', 'provider.final_transcript' => 'elevenlabs',
        'routing.live' => ['ur' => ['elevenlabs'], 'ar' => ['elevenlabs', 'assemblyai']]]);

    foreach ([null, 'en', 'ur', 'ar'] as $language) {
        ($this->captions)(['language' => $language])->assertOk()->assertJsonPath('provider', 'assemblyai');
    }
    $this->postJson('/api/stt/token', ['use_case' => 'dictation'])->assertOk()->assertJsonPath('provider', 'assemblyai');
    $this->getJson('/api/config')->assertOk()->assertJsonPath('providers.live_captions.provider', 'assemblyai')
        ->assertJsonPath('providers.dictation.provider', 'assemblyai')->assertJsonPath('providers.final_transcript.provider', 'elevenlabs');
    ($this->nothingLiveAtElevenLabs)();
});

it('opens and saves the console\'s settings with ElevenLabs stored for live use', function () {
    $this->provesOnSignIn = true;
    app(SettingsRepository::class)->setMany(['provider.live_captions' => 'elevenlabs', 'provider.dictation' => 'elevenlabs']);
    $this->signInAsAdmin();
    Filament::setCurrentPanel('admin');

    $this->panelComponent(Settings::class)
        ->assertSchemaStateSet(['provider_live_captions' => 'assemblyai', 'provider_dictation' => 'assemblyai'])
        ->call('save')->assertHasNoFormErrors();

    expect(Setting::query()->whereIn('key', ['provider.live_captions', 'provider.dictation'])->pluck('value')->all())->toBe(['assemblyai', 'assemblyai']);
});

it('never picks ElevenLabs for live use, whatever is stored, has a key or is in the plan', function () {
    $keys = ['assemblyai', 'soniox', 'elevenlabs'];
    $stored = [[], ['provider.live_captions' => 'elevenlabs', 'provider.dictation' => 'elevenlabs'], ['routing.live' => ['ur' => ['elevenlabs'], 'fr' => ['elevenlabs', 'soniox']]]];
    foreach ($stored as $settings) {
        app(SettingsRepository::class)->setMany(['provider.live_captions' => 'assemblyai', 'provider.dictation' => 'assemblyai', 'routing.live' => [], ...$settings]);
        foreach ([$keys, ['soniox', 'elevenlabs'], ['elevenlabs']] as $having) {
            foreach ($keys as $company) {
                in_array($company, $having, true) ? app(CredentialVault::class)->put($company, 'api_key', "{$company}_test_key") : app(CredentialVault::class)->forget($company, 'api_key');
            }
            foreach ([null, ['elevenlabs'], ['groq', 'elevenlabs', 'soniox'], ['assemblyai', 'elevenlabs']] as $allowed) {
                foreach ([null, ...array_filter(array_keys(LanguageChoice::OFFERED))] as $language) {
                    foreach ([true, false] as $soniox) {
                        expect(app(LanguageRouter::class)->live($language, $allowed, $soniox)->provider)->not->toBe(SttProviderKey::ElevenLabs);
                    }
                }
            }
        }
        expect(app(SettingsRepository::class)->providerFor(SttUseCase::Dictation))->toBe(SttProviderKey::AssemblyAi);
    }
    expect(fn () => app(SttManager::class)->driver(SttProviderKey::ElevenLabs)->streamingGrant(new StreamingRequest(SttUseCase::LiveCaptions, ['me'], 16000, 'en', [])))
        ->toThrow(UnsupportedFeature::class);
});

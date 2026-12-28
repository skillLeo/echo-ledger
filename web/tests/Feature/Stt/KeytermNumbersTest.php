<?php

declare(strict_types=1);

use App\Enums\CompletionMode;
use App\Enums\SttProviderKey;
use App\Enums\SttUseCase;
use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Jobs\TranscribeFinalJob;
use App\Models\Client;
use App\Models\ClientContact;
use App\Services\ChunkedUploadService;
use App\Services\CredentialVault;
use App\Services\SettingsRepository;
use App\Services\TranscriptStore;
use App\Stt\Audio\AudioPrep;
use App\Stt\Data\ProviderCapabilities;
use App\Stt\Data\StreamingRequest;
use App\Stt\KeytermPolicy;
use App\Stt\SttManager;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Tests\Feature\Api\Support\Fixtures;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

uses(InteractsWithDeviceApi::class);

/*
 * The words an engine is given for a call never carry a number; the vocabulary people saved keeps every word. All numbers
 * are invented.
 */

beforeEach(function () {
    checkNumbers();
    [$this->device, $this->token] = $this->enroll(platform: 'windows');
    $this->client = Client::factory()->create(['user_id' => $this->device->user_id]);
});

it('gives an engine the project and shared words without their numbers', function () {
    app(SettingsRepository::class)->set('vocabulary.keyterms', ['10Pearls', '۱۵٪', 'Zong 4G']);
    foreach (['Farah Khan', 'SAR 4,000', 'Tower 12'] as $term) {
        $this->client->keyterms()->create(['term' => $term]);
    }
    ClientContact::query()->create(['client_id' => $this->client->id, 'name' => 'Omar 0500000000']);

    expect(app(SttManager::class)->keytermsFor($this->client))->toBe(['Farah Khan', 'Tower', 'Omar', 'Zong'])
        ->and(app(SttManager::class)->keytermsFor(null))->toBe(['Zong']);
});

it('logs how many words had a number and never which', function () {
    app(SettingsRepository::class)->set('vocabulary.keyterms', ['Farah Khan', 'SAR 4,000', 'Tower 12']);
    Log::spy();

    app(SttManager::class)->keytermsFor(null);

    Log::shouldHaveReceived('info')->withArgs(fn (string $message, array $context): bool => $message === 'Numbers taken out of word hints' && $context === ['count' => 2])->once();
});

it('logs nothing when no word had a number', function () {
    app(SettingsRepository::class)->set('vocabulary.keyterms', ['Farah Khan', 'Acme Holdings']);
    Log::spy();

    app(SttManager::class)->keytermsFor(null);

    Log::shouldNotHaveReceived('info');
});

it('keeps a saved word that carries a number when another word is added', function () {
    // The shared (no client) vocabulary is server-wide: its writer is the super admin.
    $this->device->user->forceFill(['is_super_admin' => true])->save();
    app(SettingsRepository::class)->set('vocabulary.keyterms', ['10Pearls', 'Tower 12', 'SAR 4,000']);

    $this->asToken($this->token)->postJson('/api/vocabulary/keyterms', ['term' => 'Acme'])->assertCreated()
        ->assertJsonPath('keyterms', ['10Pearls', 'Tower 12', 'SAR 4,000', 'Acme']);
    expect(app(SettingsRepository::class)->globalKeyterms())->toBe(['10Pearls', 'Tower 12', 'SAR 4,000', 'Acme']);
});

/**
 * A project with a name, a name beside a number, and a price; the answers every engine's client can go on with. Each
 * request is written down as it goes out, because its files are closed afterwards, and without the sound in it: random
 * bytes can hold a digit. Gives what was asked so far.
 *
 * @return Closure(): string
 */
function hintsForEveryEngine(object $test, string $sound = ''): Closure
{
    Queue::fake();
    Sleep::fake();
    foreach (['Farah Khan', 'Studio 54321', 'SAR 98,765', '۴۳۲۱۰ روپے'] as $term) {
        $test->client->keyterms()->create(['term' => $term]);
    }
    foreach (['assemblyai', 'elevenlabs', 'azure', 'soniox', 'groq', 'gemini'] as $provider) {
        app(CredentialVault::class)->put($provider, 'api_key', "{$provider}_test_key_abcdef");
    }
    elevenLabsHearsCustomers();
    geminiHearsCustomers();
    app(SettingsRepository::class)->set('azure.region', 'centralindia');
    app(SettingsRepository::class)->set('azure.endpoint', 'https://pretend.cognitiveservices.azure.com');
    app(SettingsRepository::class)->set('whisper.base_url', 'http://127.0.0.1:8080');
    // Without ffmpeg: the file goes as it is.
    app()->instance(AudioPrep::class, new class(app(SettingsRepository::class)) extends AudioPrep
    {
        public function available(): bool
        {
            return false;
        }
    });
    $gemini = 'https://generativelanguage.googleapis.com';
    $asked = [];
    Http::fake(function (Request $request) use (&$asked, $gemini, $sound) {
        $asked[] = $request->url()."\n".str_replace($sound, '', $request->body());

        return Http::response([
            'id' => 'job-a', 'status' => 'queued', 'upload_url' => 'https://cdn.assemblyai.com/upload/abc', 'token' => 'tmp', 'api_key' => 'tmp',
            'expires_at' => now()->addMinutes(15)->toAtomString(), 'text' => 'Hello.', 'segments' => [],
            'file' => ['name' => 'files/a', 'uri' => "{$gemini}/v1beta/files/a", 'mimeType' => 'audio/ogg', 'state' => 'ACTIVE'],
        ], 200, ['X-Goog-Upload-URL' => "{$gemini}/upload/v1beta/files?upload_id=up"]);
    });

    // JSON writes other scripts as \u06f4: read them as letters again.
    return function () use (&$asked): string {
        return (string) preg_replace_callback('/\\\\u([0-9a-f]{4})/i', fn (array $m): string => mb_chr((int) hexdec($m[1])), implode("\n", $asked));
    };
}

/** That [$sent] holds the names and none of the numbers. */
function expectNamesOnly(string $sent): void
{
    expect($sent)->toContain('Farah Khan')->toContain('Studio')
        ->and($sent)->not->toMatch('/54321|98,?765|43210|[۰-۹]|SAR|روپے/u');
}

it('sends every engine the names and no number, for a finished recording', function (SttProviderKey $engine) {
    $sound = Fixtures::audio(4000);
    $asked = hintsForEveryEngine($this, $sound);
    $session = $this->makeReadySession($this->device, $sound, ['client_id' => $this->client->id, 'final_provider' => $engine->value], ['channels' => 1]);
    $transcript = $session->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => $engine->value, 'status' => TranscriptStatus::Pending, 'language' => 'en']);

    (new TranscribeFinalJob($transcript->id))->handle(app(SttManager::class), app(ChunkedUploadService::class), app(TranscriptStore::class));

    // The answers are made up, so what comes of them does not matter: only what was asked.
    expectNamesOnly($asked());
})->with([SttProviderKey::AssemblyAi, SttProviderKey::ElevenLabs, SttProviderKey::AzureMai, SttProviderKey::Soniox, SttProviderKey::Groq, SttProviderKey::Gemini,
    SttProviderKey::WhisperCppLocal]);

it('gives every live stream the names and no number', function (SttProviderKey $engine) {
    hintsForEveryEngine($this);
    $stt = app(SttManager::class);

    $grant = $stt->driver($engine)->streamingGrant(new StreamingRequest(SttUseCase::LiveCaptions, ['me'], 16000, 'en', $stt->keytermsFor($this->client)));

    expect($grant->keyterms)->toBe(['Farah Khan', 'Studio']);
    expectNamesOnly(urldecode((string) json_encode($grant->grants, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)));
})->with([SttProviderKey::AssemblyAi, SttProviderKey::AzureMai, SttProviderKey::Soniox]); // ElevenLabs takes recordings only.

it('leaves the same hints out of what a provider gets, before its limits are counted', function () {
    $caps = new ProviderCapabilities(CompletionMode::AsyncWebhook, 'cloud', true, false, [], 2, 50, 6, 2, 50);
    $terms = ['SAR 4,000', 'Tower 12', '۱۵٪', 'Tower 5', 'Farah Khan'];

    expect(KeytermPolicy::forProvider($terms, $caps, true))->toBe(['Tower', 'Farah Khan'])
        ->and(KeytermPolicy::forProvider($terms, $caps, false))->toBe(['Tower', 'Farah Khan']);
});

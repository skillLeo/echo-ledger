<?php

declare(strict_types=1);

use App\Enums\TranscriptErrorCode;
use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Jobs\EngineFallbackJob;
use App\Jobs\TranscribeFinalJob;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\Transcript;
use App\Models\UsageLedgerEntry;
use App\Services\ChunkedUploadService;
use App\Services\CredentialVault;
use App\Services\TranscriptStore;
use App\Stt\Drivers\AssemblyAiDriver;
use App\Stt\LanguageRouter;
use App\Stt\SttManager;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Api\Support\Fixtures;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

uses(InteractsWithDeviceApi::class);

/*
 * A recording on Auto in Urdu is heard once. AssemblyAI-STT-3.7 writes Urdu it was not told about in Hindi letters (5 of
 * 5 recordings, measured 2026-12-25); the server then runs it once more as Urdu, which is paid for and waited for twice.
 * So when Urdu is to be expected, Universal-2 hears it at once.
 */

const URDU_SAID = 'جی بالکل، میں کل صبح آپ کو قیمت بتا دوں گا اور پھر ہم معاہدہ بھیج دیں گے';
const ARABIC_SAID = 'نعم بالتأكيد، سوف أرسل لكم السعر غدا صباحا ثم نكتب العقد ونوقع عليه في المكتب';
const ENGLISH_SAID = 'Yes of course, I will tell you the price tomorrow morning and then we send the contract';
const URDU_IN_HINDI_LETTERS = 'जी बिल्कुल, मैं कल सुबह आपको कीमत बता दूंगा और फिर हम अनुबंध भेज देंगे';
const AUTO_MODELS = ['assemblyai-stt-3-7', 'universal-2'];

beforeEach(function () {
    [$this->device] = $this->enroll();
    $this->audio = Fixtures::audio(4096, 'AUTO-URDU');
    $this->configureAssemblyAi();

    /** The bodies of `POST /v2/transcript`, in order; $during runs while the sound is on its way to the engine. */
    $this->sent = new ArrayObject;
    $this->fakeStarts = function (?Closure $during = null): void {
        Http::fake(function (HttpRequest $request) use ($during) {
            if (parse_url($request->url(), PHP_URL_PATH) === '/v2/upload') {
                $during !== null && $during();

                return Http::response(['upload_url' => 'https://cdn.assemblyai.com/upload/abc'], 200);
            }
            $this->sent->append($request->data());

            return Http::response(['id' => 'job_'.count($this->sent), 'status' => 'queued'], 200);
        });
    };
    $this->hear = function (CaptureSession $session, ?string $language = null): Transcript {
        $transcript = $session->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'assemblyai', 'status' => TranscriptStatus::Pending, 'language' => $language]);
        (new TranscribeFinalJob($transcript->id))->handle(app(SttManager::class), app(ChunkedUploadService::class), app(TranscriptStore::class));

        return $transcript->refresh();
    };
    $this->captions = fn (CaptureSession $session, string $text): Transcript => $session->transcripts()->create([
        'kind' => TranscriptKind::Live, 'provider' => 'assemblyai', 'status' => TranscriptStatus::Completed, 'text' => $text, 'completed_at' => now(),
    ]);
    /** Finished recordings, the oldest first, each heard in the language given. */
    $this->earlier = function (array $languages, array $session = []): void {
        foreach ($languages as $i => $language) {
            CaptureSession::factory()->create(['user_id' => $this->device->user_id, ...$session])->transcripts()->create([
                'kind' => TranscriptKind::Final, 'provider' => 'assemblyai', 'status' => TranscriptStatus::Completed, 'language' => $language, 'completed_at' => now()->subDays(20 - $i),
            ]);
        }
    };
});

it('goes by the recording\'s own captions', function (string $said, array $earlier, array $models) {
    ($this->fakeStarts)();
    ($this->earlier)($earlier);
    $session = $this->makeReadySession($this->device, $this->audio);
    ($this->captions)($session, $said);

    ($this->hear)($session);

    // Auto stays Auto: only the model is another one, so a wrong guess costs no second run.
    expect($this->sent)->toHaveCount(1)
        ->and($this->sent[0]['speech_models'])->toBe($models)
        ->and($this->sent[0]['language_detection'])->toBeTrue()
        ->and($this->sent[0]['language_detection_options']['expected_languages'])->toBe(['en', 'ur', 'ar'])
        ->and($this->sent[0])->not->toHaveKeys(['language_code', 'language_codes']);
})->with([
    'Urdu' => [URDU_SAID, [], ['universal-2']],
    'Urdu in Hindi letters' => [URDU_IN_HINDI_LETTERS, [], ['universal-2']],
    'Urdu with many English words' => [ENGLISH_SAID.' '.URDU_SAID, [], ['universal-2']],
    'one Urdu sentence in an English call' => [str_repeat(ENGLISH_SAID.' ', 9).URDU_SAID, [], AUTO_MODELS],
    'Arabic' => [ARABIC_SAID, [], AUTO_MODELS],
    'Arabic with one Urdu name' => [ARABIC_SAID.' چوہدری '.ARABIC_SAID, [], AUTO_MODELS],
    'English, though the person mostly speaks Urdu' => [ENGLISH_SAID, ['ur', 'ur', 'ur'], AUTO_MODELS],
    'too little to say, and the person mostly speaks Urdu' => ['Hello?', ['ur', 'ur', 'ur'], ['universal-2']],
    'too little to say, and nothing else is known' => ['جی', [], AUTO_MODELS],
]);

it('reads captions that arrive while the sound is on its way to the engine', function () {
    // Both apps send the captions right after the last piece of the sound, when the server may have begun already.
    $session = $this->makeReadySession($this->device, $this->audio);
    ($this->fakeStarts)(fn () => ($this->captions)($session, URDU_SAID));

    ($this->hear)($session);

    expect($this->sent[0]['speech_models'])->toBe(['universal-2']);
});

it('goes by the last recordings of the person when there are no captions', function (array $earlier, array $models) {
    ($this->fakeStarts)();
    ($this->earlier)($earlier);

    ($this->hear)($this->makeReadySession($this->device, $this->audio));

    expect($this->sent[0]['speech_models'])->toBe($models);
})->with([
    'none yet' => [[], AUTO_MODELS],
    'one is too few' => [['ur'], AUTO_MODELS],
    'two' => [['ur', 'ur'], ['universal-2']],
    'most of the last five' => [['en', 'en', 'en', 'en', 'ur', 'en', 'ur', 'ar', 'ur'], ['universal-2']],
    'Urdu long ago' => [['ur', 'ur', 'ur', 'ur', 'en', 'en', 'en', 'ur', 'ur'], AUTO_MODELS],
    'half is not most' => [['ur', 'en', 'ur', 'en'], AUTO_MODELS],
    'some whose language nobody knows' => [['ur', null, 'ur', null, null], ['universal-2']],
]);

it('goes by the project before the person', function (array $project, array $person, array $models) {
    ($this->fakeStarts)();
    $client = Client::factory()->create(['user_id' => $this->device->user_id, 'language' => null]);
    ($this->earlier)($project, ['client_id' => $client->id]);
    ($this->earlier)($person);

    ($this->hear)($this->makeReadySession($this->device, $this->audio, ['client_id' => $client->id]));

    expect($this->sent[0]['speech_models'])->toBe($models);
})->with([
    'an Urdu project of a person who mostly speaks English' => [['ur', 'ur'], ['en', 'en', 'en', 'en', 'en'], ['universal-2']],
    'an English project of a person who mostly speaks Urdu' => [['en', 'en'], ['ur', 'ur', 'ur', 'ur', 'ur'], AUTO_MODELS],
    'a new project of a person who mostly speaks Urdu' => [[], ['ur', 'ur', 'ur'], ['universal-2']],
]);

it('never looks at other people, at runs that did not finish or at the bin', function () {
    ($this->fakeStarts)();
    [$other] = $this->enroll();
    ($this->earlier)(['ur', 'ur', 'ur'], ['user_id' => $other->user_id]);
    ($this->earlier)(['ur', 'ur', 'ur'], ['deleted_at' => now()]);
    ($this->earlier)(['ur', 'ur', 'ur']);
    Transcript::query()->whereRelation('captureSession', 'user_id', $this->device->user_id)->update(['status' => TranscriptStatus::Failed]);

    ($this->hear)($this->makeReadySession($this->device, $this->audio));

    expect($this->sent[0]['speech_models'])->toBe(AUTO_MODELS);
});

it('leaves a chosen language alone', function (string $language, array $models) {
    ($this->fakeStarts)();
    $session = $this->makeReadySession($this->device, $this->audio);
    ($this->captions)($session, URDU_SAID);

    ($this->hear)($session, $language);

    expect($this->sent[0]['speech_models'])->toBe($models)->and($this->sent[0])->not->toHaveKey('language_detection');
})->with(['English' => ['en', AUTO_MODELS], 'Urdu' => ['ur', ['universal-2']]]);

it('runs Hindi letters from AssemblyAI-STT-3.7 once more as Urdu, on Universal-2', function () {
    Queue::fake();
    ($this->fakeStarts)();
    $answer = fn (string $model, string $text): array => ['id' => 'job', 'status' => 'completed', 'audio_channels' => 2, 'language_code' => 'ur', 'speech_model_used' => $model,
        'audio_duration' => 60, 'utterances' => [['channel' => '1', 'start' => 0, 'end' => 9000, 'text' => $text, 'words' => []]]];
    $transcript = ($this->hear)($this->makeReadySession($this->device, $this->audio));
    $driver = app(AssemblyAiDriver::class);

    // What 3.7 answers for Urdu on Auto: it names the language right and writes it in Hindi letters.
    app(TranscriptStore::class)->complete($transcript, $driver->normalize($answer('assemblyai-stt-3-7', URDU_IN_HINDI_LETTERS)));

    $transcript->refresh();
    expect($this->sent[0]['speech_models'])->toBe(AUTO_MODELS)
        ->and($transcript->status)->toBe(TranscriptStatus::Pending)
        ->and($transcript->text)->toBeNull()
        ->and($transcript->meta['forced_language'])->toBe('ur')
        ->and($transcript->meta['forced_reason'])->toBe('devanagari');
    Queue::assertPushed(TranscribeFinalJob::class, 1);

    (new TranscribeFinalJob($transcript->id))->handle(app(SttManager::class), app(ChunkedUploadService::class), app(TranscriptStore::class));
    app(TranscriptStore::class)->complete($transcript->refresh(), $driver->normalize($answer('universal-2', URDU_SAID)));

    $transcript->refresh();
    expect($this->sent)->toHaveCount(2)
        ->and($this->sent[1]['speech_models'])->toBe(['universal-2'])
        ->and($this->sent[1]['language_codes'])->toBe(['ur', 'en'])
        ->and($transcript->status)->toBe(TranscriptStatus::Completed)
        ->and($transcript->language)->toBe('ur')
        ->and($transcript->text)->toContain(URDU_SAID)
        ->and($transcript->meta)->not->toHaveKey('script_warning')
        // Both runs were billed by the engine: this is what Urdu that is expected spares.
        ->and(UsageLedgerEntry::query()->where('transcript_id', $transcript->id)->count())->toBe(2);
});

it('keeps what the backup engine heard and never goes back to the engine that failed', function (string $language, string $said, array $models) {
    Queue::fake();
    ($this->fakeStarts)();
    app(CredentialVault::class)->put('groq', 'api_key', 'gsk_test');
    $session = $this->makeReadySession($this->device, $this->audio);
    ($this->captions)($session, $said);
    // Groq, the first engine for Auto, stayed unavailable for the whole wait: AssemblyAI takes over.
    $transcript = $session->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'groq', 'status' => TranscriptStatus::Failed,
        'error' => 'Service Unavailable', 'error_code' => TranscriptErrorCode::ProviderUnreachable->value]);
    (new EngineFallbackJob($transcript->id))->handle(app(LanguageRouter::class));
    expect($transcript->refresh()->provider)->toBe('assemblyai');
    (new TranscribeFinalJob($transcript->id))->handle(app(SttManager::class), app(ChunkedUploadService::class), app(TranscriptStore::class));

    app(TranscriptStore::class)->complete($transcript->refresh(), app(AssemblyAiDriver::class)->normalize(['id' => 'job_1', 'status' => 'completed',
        'audio_channels' => 2, 'language_code' => $language, 'speech_model_used' => $models[0], 'audio_duration' => 60,
        'utterances' => [['channel' => '1', 'start' => 0, 'end' => 9000, 'text' => $said, 'words' => []]]]));

    $transcript->refresh();
    expect($this->sent)->toHaveCount(1)
        ->and($this->sent[0]['speech_models'])->toBe($models)
        ->and($transcript->status)->toBe(TranscriptStatus::Completed)
        ->and($transcript->provider)->toBe('assemblyai')
        ->and($transcript->language)->toBe($language)
        ->and($transcript->text)->toContain($said)
        ->and($transcript->meta)->not->toHaveKey('rerouted_from')
        ->and(UsageLedgerEntry::query()->where('transcript_id', $transcript->id)->count())->toBe(1);
    Queue::assertPushed(TranscribeFinalJob::class, 1); // the one that AssemblyAI answered
})->with([
    'Urdu' => ['ur', URDU_SAID, ['universal-2']],
    'English' => ['en', ENGLISH_SAID, AUTO_MODELS],
]);

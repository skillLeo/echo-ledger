<?php

declare(strict_types=1);

use App\Enums\SttProviderKey;
use App\Enums\TranscriptErrorCode;
use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Jobs\EngineFallbackJob;
use App\Models\CaptureSession;
use App\Models\ProviderDeletion;
use App\Models\Transcript;
use App\Models\UsageLedgerEntry;
use App\Services\CredentialVault;
use App\Services\FinalTranscriptCoordinator;
use App\Services\SettingsRepository;
use App\Stt\Audio\AudioPrep;
use App\Stt\Contracts\ClipTranscriber;
use App\Stt\Exceptions\ProviderJobFailed;
use App\Stt\SttManager;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Tests\Feature\Api\Support\Fixtures;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

uses(InteractsWithDeviceApi::class);

/*
 * An engine that answers "200 OK" without a transcript (cut in the middle, empty, or without its words) has failed: the
 * recording is never shown as finished and empty, no minutes are counted, and the next engine writes the transcript. A
 * recording in which nobody spoke stays a finished, empty one.
 */

const BROKEN_KEYS = ['assemblyai' => 'assemblyai', 'elevenlabs' => 'elevenlabs', 'soniox' => 'soniox', 'groq' => 'groq', 'azure_mai' => 'azure'];

beforeEach(function () {
    [$this->device, $this->token] = $this->enroll(platform: 'android');
    Sleep::fake();
    // Without ffmpeg each engine gets the whole recording in one request.
    app()->instance(AudioPrep::class, new class(app(SettingsRepository::class)) extends AudioPrep
    {
        public function available(): bool
        {
            return false;
        }
    });
    app(SettingsRepository::class)->set('azure.region', 'centralindia');
    app(SettingsRepository::class)->set('azure.endpoint', 'https://example.cognitiveservices.azure.com');
});

/** @return array<string, mixed> what [$engine] answers for a recording that says "zebra lantern", or for a silent one */
function engineSays(string $engine, bool $silent = false): array
{
    $said = $silent ? '' : 'zebra lantern';
    $words = fn (string $key, int $unit): array => $silent ? [] : [
        [$key => 'zebra', 'type' => 'word', 'start' => 0 * $unit, 'end' => 1 * $unit], [$key => 'lantern', 'type' => 'word', 'start' => 1 * $unit, 'end' => 2 * $unit],
    ];

    return match ($engine) {
        'elevenlabs' => ['language_code' => 'en', 'transcription_id' => 'el_1', 'text' => $said, 'words' => $words('text', 1)],
        'groq' => ['language' => 'english', 'duration' => 4.0, 'text' => $said, 'segments' => $silent ? [] : [['start' => 0.0, 'end' => 2.0, 'text' => $said, 'avg_logprob' => -0.1, 'compression_ratio' => 1.1, 'no_speech_prob' => 0.01]], 'words' => $words('word', 1)],
        'azure_mai' => ['durationMilliseconds' => 4000, 'combinedPhrases' => $silent ? [] : [['text' => $said]], 'phrases' => $silent ? [] : [['offsetMilliseconds' => 0, 'durationMilliseconds' => 2000, 'text' => $said, 'words' => []]]],
        'soniox' => ['id' => 'so_1', 'text' => $said, 'tokens' => $silent ? [] : [['text' => 'zebra', 'start_ms' => 0, 'end_ms' => 900], ['text' => ' lantern', 'start_ms' => 1000, 'end_ms' => 1900]]],
        'assemblyai' => ['id' => 'aai_1', 'status' => 'completed', 'audio_channels' => 2, 'language_code' => 'en', 'text' => $said, 'utterances' => null, 'words' => array_map(fn (array $w): array => [...$w, 'channel' => '1'], $words('text', 1000))],
    };
}

/** The same answer broken in one way: its raw body. */
function brokenBody(string $engine, string $how): string
{
    $whole = engineSays($engine);
    $lists = ['words', 'segments', 'tokens', 'phrases', 'utterances'];

    return match ($how) {
        'cut' => substr((string) json_encode($whole), 0, -20),
        'empty' => '',
        'no fields' => (string) json_encode(array_diff_key($whole, array_flip([...$lists, 'text', 'combinedPhrases']))),
        'text without words' => (string) json_encode([...$whole, ...array_map(fn (): array => [], array_intersect_key($whole, array_flip($lists)))]),
    };
}

/**
 * Every engine whole, but the first [$times] transcripts of [$engine], which are [$body].
 *
 * @param  ArrayObject<int, string>  $sent  "METHOD host/path" of each request
 */
function enginesWith(string $engine, string $body, int $times, ArrayObject $sent): void
{
    Http::fake(function (Request $request) use ($engine, $body, &$times, $sent) {
        $host = (string) parse_url($request->url(), PHP_URL_HOST);
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        $sent[] = $request->method().' '.$path;
        // Read now: the recording's file is closed as soon as the request is answered.
        if ($path === '/v1/speech-to-text' && str_contains($request->body(), 'name="webhook_id"')) {
            $sent[] = 'ElevenLabs answers by webhook';
        }
        $of = match (true) {
            str_contains($host, 'elevenlabs') => 'elevenlabs', str_contains($host, 'groq') => 'groq', str_contains($host, 'azure') => 'azure_mai',
            str_contains($host, 'soniox') => 'soniox', default => 'assemblyai',
        };
        if ($request->method() === 'DELETE') {
            return Http::response([], 200);
        }
        // The steps before the transcript itself: an upload, a job started, a job finished.
        $step = match (true) {
            $path === '/v2/upload' => ['upload_url' => 'https://cdn.assemblyai.com/upload/1'],
            $path === '/v2/transcript' => ['id' => 'aai_1', 'status' => 'queued'],
            $path === '/v1/files' => ['id' => 'file_1'],
            $path === '/v1/transcriptions' => ['id' => 'so_1', 'status' => 'queued'],
            $path === '/v1/transcriptions/so_1' => ['id' => 'so_1', 'status' => 'completed'],
            default => null,
        };
        if ($step !== null) {
            return Http::response($step, 200);
        }
        if ($of === $engine && $times > 0) {
            $times--;

            return Http::response($body, 200, ['Content-Type' => 'application/json']);
        }

        return Http::response(engineSays($of), 200);
    });
}

/** Starts the final transcript of a new recording on [$engines], the first one first. */
function transcribedBy(object $test, string ...$engines): Transcript
{
    foreach ($engines as $engine) {
        app(CredentialVault::class)->put(BROKEN_KEYS[$engine], 'api_key', 'test-key-for-'.$engine);
    }
    elevenLabsHearsCustomers(lists: false);
    app(SettingsRepository::class)->set('routing.final', ['en' => $engines]);
    /** @var CaptureSession $session */
    $session = $test->makeReadySession($test->device, Fixtures::audio(4000), ['language' => 'en', 'final_provider' => $engines[0]], ['channels' => 1, 'mime' => 'audio/wav', 'duration_ms' => 60_000]);

    return app(FinalTranscriptCoordinator::class)->start($session, null, true)->refresh();
}

function finalOf(object $test): Transcript
{
    return Transcript::query()->where('kind', TranscriptKind::Final)->sole();
}

describe('an engine that answers in the same call', function () {
    it('has failed when its answer is broken, and the next engine writes the transcript', function (string $engine, string $how) {
        enginesWith($engine, brokenBody($engine, $how), PHP_INT_MAX, $sent = new ArrayObject);

        $transcript = transcribedBy($this, $engine, $engine === 'groq' ? 'azure_mai' : 'groq');

        expect($transcript->status)->toBe(TranscriptStatus::Completed)
            ->and($transcript->provider)->not->toBe($engine)
            ->and($transcript->text)->toContain('zebra lantern')
            ->and(UsageLedgerEntry::query()->pluck('provider')->all())->toBe([$transcript->provider]);
    })->with(['elevenlabs', 'groq', 'azure_mai'])->with(['cut', 'empty', 'no fields', 'text without words']);

    it('says so in plain words with no other engine, counts no minutes, and Try again works', function (string $engine) {
        enginesWith($engine, brokenBody($engine, 'cut'), 1, $sent = new ArrayObject);

        $transcript = transcribedBy($this, $engine);

        expect($transcript->status)->toBe(TranscriptStatus::Failed)
            ->and($transcript->error_code)->toBe(TranscriptErrorCode::ProviderRejected->value)
            ->and($transcript->error)->not->toContain('zebra')
            ->and(UsageLedgerEntry::query()->count())->toBe(0);

        $this->asToken($this->token)->postJson("/api/sessions/{$transcript->capture_session_id}/retranscribe", ['language' => 'en'])->assertSuccessful();

        expect(finalOf($this)->status)->toBe(TranscriptStatus::Completed)
            ->and(finalOf($this)->text)->toContain('zebra lantern')
            ->and(UsageLedgerEntry::query()->count())->toBe(1);
    })->with(['elevenlabs', 'groq', 'azure_mai']);

    it('has the copy ElevenLabs keeps deleted, also when the answer was cut after its id', function (string $how) {
        enginesWith('elevenlabs', brokenBody('elevenlabs', $how), PHP_INT_MAX, $sent = new ArrayObject);

        transcribedBy($this, 'elevenlabs');

        expect($sent->getArrayCopy())->toContain('DELETE /v1/speech-to-text/transcripts/el_1')
            ->and(ProviderDeletion::query()->count())->toBe(0);
    })->with(['cut', 'no fields', 'text without words']);
});

describe('an engine that keeps its answer', function () {
    it('is read again, and its transcript is used', function (string $engine) {
        enginesWith($engine, brokenBody($engine, 'cut'), 2, $sent = new ArrayObject);
        transcribedBy($this, $engine);

        $this->travel(11)->minutes();
        $this->artisan('stt:reconcile')->assertSuccessful();

        expect(finalOf($this)->status)->toBe(TranscriptStatus::Completed)
            ->and(finalOf($this)->text)->toContain('zebra lantern')
            ->and(UsageLedgerEntry::query()->count())->toBe(1);
    })->with(['soniox']);

    it('has failed when the answer stays broken: its copy is deleted and the next engine is asked', function (string $engine, string $how, string $copy) {
        enginesWith($engine, brokenBody($engine, $how), PHP_INT_MAX, $sent = new ArrayObject);
        $transcript = transcribedBy($this, $engine, 'groq');
        expect($transcript->status)->toBe(TranscriptStatus::Submitted);

        Queue::fake([EngineFallbackJob::class]);
        $this->travel(11)->minutes();
        $this->artisan('stt:reconcile')->assertSuccessful();

        expect(finalOf($this)->status)->toBe(TranscriptStatus::Failed)
            ->and(finalOf($this)->error_code)->toBe(TranscriptErrorCode::ProviderRejected->value)
            ->and($sent->getArrayCopy())->toContain($copy)
            ->and(UsageLedgerEntry::query()->count())->toBe(0);
        Queue::assertPushed(EngineFallbackJob::class, 1);
    })->with([
        'Soniox, cut' => ['soniox', 'cut', 'DELETE /v1/transcriptions/so_1'],
        'Soniox, no fields' => ['soniox', 'no fields', 'DELETE /v1/transcriptions/so_1'],
        'Soniox, text without words' => ['soniox', 'text without words', 'DELETE /v1/files/file_1'],
        'AssemblyAI, no fields' => ['assemblyai', 'no fields', 'DELETE /v2/transcript/aai_1'],
        'AssemblyAI, two sides without words' => ['assemblyai', 'text without words', 'DELETE /v2/transcript/aai_1'],
    ]);
});

it('keeps a recording in which nobody spoke as a finished, empty transcript', function (string $engine) {
    enginesWith($engine, (string) json_encode(engineSays($engine, silent: true)), PHP_INT_MAX, $sent = new ArrayObject);
    transcribedBy($this, $engine, $engine === 'groq' ? 'azure_mai' : 'groq');

    $this->travel(11)->minutes();
    $this->artisan('stt:reconcile')->assertSuccessful();

    expect(finalOf($this)->status)->toBe(TranscriptStatus::Completed)
        ->and(finalOf($this)->provider)->toBe($engine)
        ->and((string) finalOf($this)->text)->toBe('');
})->with(array_keys(BROKEN_KEYS));

it('does not take a broken answer to a short clip for a clip in which nothing was said', function (string $engine) {
    enginesWith($engine, brokenBody($engine, 'no fields'), PHP_INT_MAX, $sent = new ArrayObject);
    app(CredentialVault::class)->put(BROKEN_KEYS[$engine], 'api_key', 'test-key-for-'.$engine);
    elevenLabsHearsCustomers(lists: false);
    $clip = tempnam(sys_get_temp_dir(), 'clip');
    file_put_contents($clip, Fixtures::audio(2000));
    /** @var ClipTranscriber $driver */
    $driver = app(SttManager::class)->driver(SttProviderKey::from($engine));

    try {
        expect(fn () => $driver->transcribeClip($clip, 2.0, 'en'))->toThrow(ProviderJobFailed::class);
    } finally {
        unlink($clip);
    }
    if ($engine !== 'groq') {
        expect(array_filter($sent->getArrayCopy(), fn (string $line): bool => str_starts_with($line, 'DELETE')))->not->toBe([]);
    }
})->with(['elevenlabs', 'groq', 'soniox']);

it('does not wait for a webhook of a job ElevenLabs gave no number for, and deletes its copy later', function (string $answer, array $queued) {
    config(['app.url' => 'https://ledger.example.com']); // A webhook is asked for only when it can reach this server.
    app(CredentialVault::class)->put('elevenlabs', 'webhook_id', 'wh_1');
    app(CredentialVault::class)->put('elevenlabs', 'webhook_secret', 'wsec_test');
    enginesWith('elevenlabs', $answer, PHP_INT_MAX, $sent = new ArrayObject);

    $transcript = transcribedBy($this, 'elevenlabs', 'groq');

    // The job may still run, so "not found" would not mean that its copy is gone: nothing is deleted at once.
    expect($transcript->status)->toBe(TranscriptStatus::Completed)->and($transcript->provider)->toBe('groq')
        ->and(ProviderDeletion::query()->pluck('provider_transcript_id')->all())->toBe($queued)
        ->and($sent->getArrayCopy())->toContain('ElevenLabs answers by webhook')->not->toContain('DELETE /v1/speech-to-text/transcripts/el_1');
})->with([
    'an empty answer' => ['', []],
    'only the id of its copy' => ['{"message":"accepted","transcription_id":"el_1"}', ['el_1']],
    'cut after the id of its copy' => ['{"transcription_id":"el_1","mess', ['el_1']],
]);

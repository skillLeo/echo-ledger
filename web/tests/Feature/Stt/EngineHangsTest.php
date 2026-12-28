<?php

declare(strict_types=1);

use App\Enums\RecordingRole;
use App\Enums\SessionStatus;
use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Jobs\EngineFallbackJob;
use App\Jobs\TranscribeFinalJob;
use App\Models\Transcript;
use App\Models\UsageLedgerEntry;
use App\Services\ChunkedUploadService;
use App\Services\CredentialVault;
use App\Services\SettingsRepository;
use App\Stt\Audio\AudioPrep;
use App\Stt\Drivers\SonioxDriver;
use App\Stt\EngineLimits;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Api\Support\Fixtures;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;
use Tests\Support\HangingEngine\HangingEngine;

uses(InteractsWithDeviceApi::class);

/*
 * An engine that takes a finished recording and never answers does not hold it: each request has a time limit made from
 * the length of its sound (App\Stt\EngineLimits), and after it the next engine writes the text. The first tests meet a real
 * server on this computer that hangs (Tests\Support\HangingEngine), so the limits are the ones of the real client.
 */

beforeEach(function () {
    [$this->device] = $this->enroll(platform: 'android');
    app(CredentialVault::class)->put('groq', 'api_key', 'gsk_test_key_1234567890');
    $this->configureAssemblyAi();
    app(SettingsRepository::class)->setMany([
        'routing.final' => ['ur' => ['soniox', 'groq', 'assemblyai'], 'en' => ['groq', 'assemblyai']],
        'routing.urdu_wait_hours' => 0,
    ]);
    $this->engine = null;
    $this->groq = null;
    $this->assembly = [];
    // AssemblyAI works; what goes to this computer meets the pretended engine; Groq is what a test says.
    Http::fake(function (HttpRequest $request, array $options) {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        $host = parse_url($request->url(), PHP_URL_HOST);
        if ($host === '127.0.0.1') {
            return null;
        }
        if ($host === 'api.groq.com') {
            return ($this->groq)($request, $options);
        }
        $this->assembly[] = $request->method().' '.$path;

        return match (true) {
            $path === '/v2/upload' => Http::response(['upload_url' => 'https://cdn.assemblyai.com/upload/abc']),
            $request->method() === 'POST' && $path === '/v2/transcript' => Http::response(['id' => 'job_1', 'status' => 'queued']),
            $request->method() === 'GET' && $path === '/v2/transcript/job_1' => Http::response(Fixtures::assemblyAiResult('job_1')),
            default => Http::response(['id' => 'job_1', 'status' => 'deleted']),
        };
    });
});

afterEach(fn () => $this->engine?->stop());

/** Audio prep that finds one side of [$seconds], cut into pieces of ten minutes. */
function hangPrep(float $seconds): void
{
    app()->instance(AudioPrep::class, new class(app(SettingsRepository::class), $seconds) extends AudioPrep
    {
        public function __construct(SettingsRepository $settings, private readonly float $seconds)
        {
            parent::__construct($settings);
        }

        public function available(): bool
        {
            return true;
        }

        public function extractChannel(string $input, ?int $channel, string $out): string
        {
            file_put_contents($out, 'wav');

            return $out;
        }

        public function durationSeconds(string $wav): float
        {
            return $this->seconds;
        }

        public function silences(string $wav): array
        {
            return $this->seconds > 600 ? array_map(fn (int $n): array => [600.0 * $n - 1.0, 600.0 * $n + 1.0], range(1, max(1, (int) floor($this->seconds / 600) - 1))) : [];
        }

        public function cut(string $wav, float $startS, float $endS, string $out): string
        {
            file_put_contents($out, "piece {$startS}-{$endS}");

            return $out;
        }
    });
}

/** @return array<string, mixed> a whole answer of Whisper */
function hangWhisper(string $text = 'The meeting begins at nine.'): array
{
    return ['task' => 'transcribe', 'language' => 'english', 'text' => $text, 'words' => [],
        'segments' => [['id' => 0, 'start' => 0.0, 'end' => 3.0, 'text' => $text, 'avg_logprob' => -0.2, 'compression_ratio' => 1.2, 'no_speech_prob' => 0.01]]];
}

/** A finished recording that waits for [$engine]. */
function hangRecording(object $test, string $engine = 'groq', ?string $language = 'en', int $bytes = 4000): Transcript
{
    $session = $test->makeReadySession($test->device, Fixtures::audio($bytes), ['language' => $language, 'final_provider' => $engine, 'duration_ms' => 600_000], ['duration_ms' => 600_000, 'channels' => 1]);

    return $session->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => $engine, 'status' => TranscriptStatus::Pending, 'language' => $language]);
}

/** Runs [$transcript] as the queue does, with everything that follows it, and says how many seconds that took. */
function hangRun(Transcript $transcript): float
{
    $began = microtime(true);
    dispatch(new TranscribeFinalJob($transcript->id));
    $transcript->refresh();

    return microtime(true) - $began;
}

/** The limits of a test: an answer may take [$seconds], whatever the length of the sound. */
function hangLimit(float $seconds): void
{
    config(['engine_limits.answer' => ['base_seconds' => $seconds, 'per_audio_second' => 0, 'most_seconds' => $seconds],
        'engine_limits.send' => ['base_seconds' => $seconds, 'bytes_per_second' => 1_000_000_000, 'most_seconds' => $seconds]]);
}

describe('an engine that hangs', function () {
    it('gives the recording to the next engine when Groq hangs', function (string $does, ?string $language) {
        hangPrep(600);
        hangLimit(1);
        $this->engine = new HangingEngine('api.groq.com', $does, hangWhisper());
        $transcript = hangRecording($this, language: $language);

        $took = hangRun($transcript);

        expect($took)->toBeLessThan(8.0)
            ->and($this->engine->asked())->toBe(1) // never the hanging one again
            ->and($transcript->provider)->toBe('assemblyai')
            ->and($transcript->status)->toBe(TranscriptStatus::Submitted)
            ->and($transcript->meta['route']['tried'][0]['engine'])->toBe('groq');

        $this->travel(11)->minutes();
        $this->artisan('stt:reconcile')->assertSuccessful();
        expect($transcript->refresh()->status)->toBe(TranscriptStatus::Completed)
            ->and($transcript->text)->not->toBe('')
            ->and($transcript->captureSession->refresh()->status)->toBe(SessionStatus::Completed);
    })->with([
        'it never answers' => ['never', 'en'],
        'it sends one byte every 30 seconds' => ['drip', 'en'],
        'it dies in the middle of its answer' => ['dies', 'en'],
        'it never answers an Urdu recording' => ['never', 'ur'],
        'it never answers a recording on Auto' => ['never', null],
    ]);

    it('gives the recording to the next engine when it hangs in the middle of a long recording', function () {
        hangPrep(1800);
        hangLimit(1);
        $this->engine = new HangingEngine('api.groq.com', 'answers never', hangWhisper());
        $transcript = hangRecording($this);

        expect(hangRun($transcript))->toBeLessThan(8.0)
            ->and($this->engine->asked())->toBe(2)
            ->and($transcript->provider)->toBe('assemblyai')
            ->and($transcript->status)->toBe(TranscriptStatus::Submitted);
    });

    it('gives the recording to the next engine when sending it to Soniox hangs', function (string $does) {
        app(CredentialVault::class)->put('soniox', 'api_key', 'soniox_test_key_1234567890');
        app(SettingsRepository::class)->set('routing.final', ['ur' => ['soniox', 'assemblyai']]);
        hangLimit(1);
        $this->engine = new HangingEngine('api.soniox.com', $does);
        $transcript = hangRecording($this, 'soniox', 'ur', bytes: 12_000_000);

        expect(hangRun($transcript))->toBeLessThan(10.0)
            ->and($transcript->provider)->toBe('assemblyai')
            ->and($transcript->status)->toBe(TranscriptStatus::Submitted);
    })->with(['it does not read the sound' => 'deaf', 'it never says that it has the sound' => 'never']);

    it('gives the recording to the next engine when sending it to AssemblyAI hangs', function () {
        app(SettingsRepository::class)->set('routing.final', ['en' => ['assemblyai', 'groq']]);
        hangPrep(600);
        hangLimit(1);
        $this->engine = new HangingEngine('api.assemblyai.com', 'never');
        $this->groq = fn () => Http::response(hangWhisper());
        $transcript = hangRecording($this, 'assemblyai');

        expect(hangRun($transcript))->toBeLessThan(8.0)
            ->and($transcript->provider)->toBe('groq')
            ->and($transcript->status)->toBe(TranscriptStatus::Completed)
            ->and($transcript->text)->toContain('The meeting begins at nine.');
    });

    it('takes a slow answer that comes within the limit', function () {
        hangPrep(600);
        hangLimit(5);
        $this->engine = new HangingEngine('api.groq.com', 'late:2', hangWhisper());
        $transcript = hangRecording($this);

        expect(hangRun($transcript))->toBeGreaterThan(2.0)
            ->and($transcript->provider)->toBe('groq')
            ->and($transcript->status)->toBe(TranscriptStatus::Completed)
            ->and($this->assembly)->toBe([]);
    });

    it('keeps the recording and lets the person try again when every engine hangs', function () {
        hangPrep(600);
        hangLimit(1);
        app(SettingsRepository::class)->set('routing.final', ['en' => ['groq']]);
        app(CredentialVault::class)->forget('assemblyai', 'api_key');
        $this->engine = new HangingEngine('api.groq.com', 'never answers', hangWhisper());
        $transcript = hangRecording($this);

        expect(hangRun($transcript))->toBeLessThan(8.0)
            ->and($transcript->status)->toBe(TranscriptStatus::Failed)
            ->and($transcript->error_code)->toBe('provider_unreachable');
        $recording = $transcript->captureSession->recordings()->where('role', RecordingRole::Primary->value)->sole();
        expect(app(ChunkedUploadService::class)->storedFileExists($recording))->toBeTrue();

        $transcript->update(['status' => TranscriptStatus::Pending, 'error' => null, 'error_code' => null]);
        hangRun($transcript);
        expect($transcript->status)->toBe(TranscriptStatus::Completed)
            ->and(UsageLedgerEntry::query()->count())->toBe(1);
    });

    it('never sends a recording on a person\'s own key to an engine of the server', function () {
        hangPrep(600);
        hangLimit(1);
        $this->engine = new HangingEngine('api.groq.com', 'never', hangWhisper());
        $transcript = hangRecording($this);
        $transcript->captureSession->user->forceFill(['transcription_key' => 'gsk_their_own_key_1234567890', 'transcription_key_provider' => 'groq'])->save();
        $transcript->update(['meta' => ['own_key' => true]]);

        expect(hangRun($transcript))->toBeLessThan(8.0)
            ->and($transcript->status)->toBe(TranscriptStatus::Failed)
            ->and($transcript->provider)->toBe('groq')
            ->and($this->assembly)->toBe([]);
    });
});

describe('the hours an Urdu recording may wait for its engine', function () {
    beforeEach(function () {
        app(SettingsRepository::class)->set('routing.urdu_wait_hours', 6);
        hangPrep(600);
    });

    it('are not for one that hangs: the next engine writes it at once', function () {
        hangLimit(1);
        $this->engine = new HangingEngine('api.groq.com', 'never', hangWhisper());
        $transcript = hangRecording($this, language: 'ur');

        expect(hangRun($transcript))->toBeLessThan(8.0)
            ->and($transcript->provider)->toBe('assemblyai')
            ->and($transcript->status)->toBe(TranscriptStatus::Submitted);
    });

    it('are for one that cannot be reached, as before', function () {
        $this->groq = fn () => throw new ConnectionException('cURL error 7: Failed to connect to api.groq.com port 443');
        $transcript = hangRecording($this, language: 'ur');

        hangRun($transcript);

        expect($transcript->provider)->toBe('groq')
            ->and($transcript->status)->toBe(TranscriptStatus::Pending)
            ->and($transcript->meta['route']['retry_reason'])->toBe('unavailable');
    });
});

it('does not write the late text of Soniox over the text of the next engine', function () {
    app(CredentialVault::class)->put('soniox', 'api_key', 'soniox_test_key_1234567890');
    app(CredentialVault::class)->put('soniox', 'webhook_secret', 'soniox_secret');
    app(SettingsRepository::class)->set('routing.final', ['ur' => ['soniox', 'assemblyai']]);
    hangLimit(1);
    // Soniox does not say that it has the sound; that it did begin a job comes out when the next engine is done.
    $this->engine = new HangingEngine('api.soniox.com', 'never answers', ['id' => 'job_late', 'status' => 'completed']);
    $transcript = hangRecording($this, 'soniox', 'ur');
    hangRun($transcript);
    $this->travel(11)->minutes();
    $this->artisan('stt:reconcile')->assertSuccessful();
    $text = $transcript->refresh()->text;
    expect($transcript->status)->toBe(TranscriptStatus::Completed)->and($transcript->provider)->toBe('assemblyai')->and($text)->not->toBe('');

    $this->withHeaders([SonioxDriver::WEBHOOK_HEADER => SonioxDriver::webhookToken('soniox_secret', $transcript->id)])
        ->postJson('/api/webhooks/stt/soniox?rid='.$transcript->id, ['id' => 'job_late', 'status' => 'completed'])->assertOk();

    expect($transcript->refresh()->text)->toBe($text)
        ->and($transcript->provider)->toBe('assemblyai')
        ->and(UsageLedgerEntry::query()->where('provider', 'assemblyai')->count())->toBe(1);
});

describe('the limits', function () {
    it('are made from the length of the sound', function (float $audio, float $limit) {
        expect(EngineLimits::answerSeconds($audio))->toBe($limit);
    })->with([
        'ten seconds' => [10.0, 61.0],
        'a piece of ten minutes' => [600.0, 120.0],
        'four hours in one file' => [14_400.0, 600.0],
        'a length nobody knows' => [0.0, 600.0],
    ]);

    it('for sending are made from the size of the file', function (int $bytes, float $limit) {
        expect(EngineLimits::sendSeconds($bytes))->toBe($limit);
    })->with([
        'ten minutes, both sides' => [5_000_000, 80.0],
        'an hour, both sides' => [30_000_000, 180.0],
        'four hours, both sides' => [120_000_000, 360.0],
        'a size nobody knows' => [0, 360.0],
    ]);

    it('for a job that stays "processing" are made from the length of the recording', function (int $minutes, int $limit) {
        expect(EngineLimits::finishMinutes($minutes * 60_000))->toBe($limit);
    })->with([
        'a minute' => [1, 46],
        'ten minutes' => [10, 50],
        'an hour' => [60, 75],
        'four hours' => [240, 165],
        'a length nobody knows' => [0, 360],
    ]);

    it('for all runs of a long recording together are made from its length', function (int $minutes, int $limit) {
        expect(EngineLimits::wholeMinutes($minutes * 60_000))->toBe($limit);
    })->with(['ten minutes' => [10, 40], 'four hours' => [240, 270], 'a length nobody knows' => [0, 360]]);

    it('go to Groq with each piece, and two sendings to Soniox end before the job does', function () {
        hangPrep(1500);
        $limits = [];
        $this->groq = function (HttpRequest $request, array $options) use (&$limits) {
            $limits[] = (float) $options['timeout'];

            return Http::response(hangWhisper('Piece number '.count($limits).' of a long talk.'));
        };
        $transcript = hangRecording($this);
        hangRun($transcript);

        expect($transcript->status)->toBe(TranscriptStatus::Completed)
            ->and($limits)->toHaveCount(3)->each->toBeLessThanOrEqual(121.0)
            ->and(2 * EngineLimits::sendSeconds(PHP_INT_MAX) + 2 * 60)->toBeLessThan((float) (new TranscribeFinalJob('x'))->timeout);
    });
});

describe('a long recording whose pieces are answered slowly', function () {
    beforeEach(function () {
        hangPrep(12_000); // twenty pieces, each answered after 100 seconds
        $this->freezeTime();
        Queue::fake();
        $this->sent = [];
        $this->groq = function (HttpRequest $request) {
            preg_match('/piece [\d.]+-[\d.]+/', $request->body(), $m);
            $this->sent[] = $m[0];
            ($this->during ?? fn () => null)();
            $this->travel(100)->seconds();

            return Http::response(hangWhisper('Piece number '.count($this->sent).' of a long talk.'));
        };
        /** Runs [$transcript] once, as the worker does, and says how many seconds that took. */
        $this->once = function (Transcript $transcript): float {
            $began = now();
            app()->call([new TranscribeFinalJob($transcript->id), 'handle']);
            $transcript->refresh();

            return $began->diffInSeconds(now());
        };
    });

    it('goes on in a new run before the job is killed, and sends no piece twice', function (string $language) {
        $transcript = hangRecording($this, language: $language);
        $runs = [];
        while ($transcript->status === TranscriptStatus::Pending && count($runs) < 10) {
            $runs[] = ($this->once)($transcript);
            Queue::assertPushed(TranscribeFinalJob::class, count($runs) - ($transcript->status === TranscriptStatus::Completed ? 1 : 0));
            $this->travel(1)->minutes();
        }

        expect($transcript->status)->toBe(TranscriptStatus::Completed)
            ->and($transcript->provider)->toBe('groq')
            ->and($this->sent)->toHaveCount(20)->and(array_unique($this->sent))->toHaveCount(20)
            ->and(count($runs))->toBeGreaterThan(2)->and(max($runs))->toBeLessThan(900)
            ->and($transcript->text)->toContain('Piece number 1 of')->toContain('Piece number 20 of')
            ->and(UsageLedgerEntry::query()->count())->toBe(1);
    })->with(['English' => 'en', 'Urdu, which does not wait for its engine' => 'ur']);

    it('goes to the next engine when a run brought no new piece', function () {
        $transcript = hangRecording($this);
        ($this->once)($transcript);
        expect($transcript->status)->toBe(TranscriptStatus::Pending);
        Cache::flush(); // what was answered is lost: every run would begin at the first piece again

        ($this->once)($transcript);

        expect($transcript->status)->toBe(TranscriptStatus::Failed)->and($transcript->provider)->toBe('groq');
        Queue::assertPushed(EngineFallbackJob::class, 1);
        Queue::assertPushed(TranscribeFinalJob::class, 1);
    });

    it('goes to the next engine when all its runs together take too long for its length', function () {
        $transcript = hangRecording($this);
        ($this->once)($transcript);
        $this->travel(EngineLimits::wholeMinutes(600_000))->minutes();

        ($this->once)($transcript);

        expect($transcript->status)->toBe(TranscriptStatus::Failed);
        Queue::assertPushed(EngineFallbackJob::class, 1);
    });

    it('is never worked on by two runs at once', function () {
        $transcript = hangRecording($this);
        // Another run of the same recording starts while each piece is on its way.
        $this->during = fn () => app()->call([new TranscribeFinalJob($transcript->id), 'handle']);

        ($this->once)($transcript);
        $first = count($this->sent);
        ($this->once)($transcript);

        expect($first)->toBeGreaterThan(3)
            ->and(count($this->sent))->toBeGreaterThan($first)
            ->and(array_unique($this->sent))->toHaveCount(count($this->sent));
    });

    it('is left alone by a run that is over when another engine has it', function () {
        $transcript = hangRecording($this);
        $this->during = fn () => count($this->sent) === 3 ? Transcript::query()->whereKey($transcript->id)->update(['provider' => 'assemblyai', 'status' => 'submitted', 'provider_job_id' => 'job_1']) : null;

        ($this->once)($transcript);

        expect($transcript->provider)->toBe('assemblyai')->and($transcript->status)->toBe(TranscriptStatus::Submitted);
        Queue::assertNotPushed(TranscribeFinalJob::class);
    });
});

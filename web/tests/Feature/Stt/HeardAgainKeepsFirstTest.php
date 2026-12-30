<?php

declare(strict_types=1);

use App\Enums\RetranscribeStatus;
use App\Enums\SessionStatus;
use App\Enums\SttProviderKey;
use App\Enums\TranscriptErrorCode;
use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Jobs\EngineFallbackJob;
use App\Jobs\MakeAutoTitleJob;
use App\Jobs\TranscribeFinalJob;
use App\Models\Transcript;
use App\Models\UsageLedgerEntry;
use App\Services\ChunkedUploadService;
use App\Services\CredentialVault;
use App\Services\FinalTranscriptCoordinator;
use App\Services\SettingsRepository;
use App\Services\TranscriptImprover;
use App\Services\TranscriptStore;
use App\Services\Usage\AiOff;
use App\Stt\Audio\AudioPrep;
use App\Stt\Data\NormalizedTranscript;
use App\Stt\Data\Segment;
use App\Stt\LanguageRouter;
use App\Stt\SttManager;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Api\Support\Fixtures;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

uses(InteractsWithDeviceApi::class);

/*
 * A recording that is heard again as Urdu (its engine named a language Auto may not pick, or wrote Hindi letters) has a
 * finished text already. That text is kept until the second run is really there: when no engine writes it, when it is
 * stopped or crashes, or when it brings no words, the first text is the transcript, whole and with its marks.
 */

beforeEach(function () {
    Queue::fake();
    Http::preventStrayRequests();
    [$this->device] = $this->enroll(platform: 'macos');
    // No ffmpeg, wherever the tests run (a runner with /usr/bin/ffmpeg cannot open this made-up audio, and Groq would never
    // be asked): each engine gets the whole recording in one request.
    app()->instance(AudioPrep::class, new class(app(SettingsRepository::class)) extends AudioPrep
    {
        public function available(): bool
        {
            return false;
        }
    });
    foreach (['groq' => 'gsk_test_key_1234567890', 'soniox' => 'soniox-test-key-123456'] as $engine => $key) {
        app(CredentialVault::class)->put($engine, 'api_key', $key);
    }
    app(SettingsRepository::class)->set('routing.final', [...LanguageRouter::DEFAULT_FINAL_ROUTES, 'ur' => ['soniox', 'groq'], 'auto' => ['soniox', 'groq']]);
});

const HEARD_URDU = 'میں کل صبح آپ کو قیمت بتا دوں گا';
const HEARD_HINDI = 'मैं कल सुबह आपको कीमत बता दूंगा और फिर हम समझौते पर दस्तखत करेंगे';
const HEARD_HINDI_SHOWN = 'میں کل صبح آپکو کیمت بتا دونگا اور پھر ہم سمجھوتے پر دستکھت کرینگے';

/** @param  list<array{0: string, 1: string}>  $lines  [language of the line, its words] */
function heardFirst(string $language, array $lines): NormalizedTranscript
{
    $segments = array_map(fn (int $i): Segment => new Segment(1, 'Me', $i * 5000, $i * 5000 + 4000, $lines[$i][1], [], false, $lines[$i][0]), array_keys($lines));

    return new NormalizedTranscript(implode("\n", array_map(fn (Segment $s): string => 'Me: '.$s->text, $segments)), $segments, $language, ['model' => 'stt-async-v6', 'audio_channels' => 1]);
}

/** A finished first run that sends the recording to a second one: the picked language, and what the engine wrote. */
dataset('first texts', [
    '"Okay", then a language Auto may not pick' => [null, fn (): NormalizedTranscript => heardFirst('fa', [['en', 'Okay'], ...array_fill(0, 20, ['fa', HEARD_URDU])])],
    'that language from the first word on' => [null, fn (): NormalizedTranscript => heardFirst('fa', array_fill(0, 20, ['fa', HEARD_URDU]))],
    'Hindi letters' => [null, fn (): NormalizedTranscript => heardFirst('ur', [...array_fill(0, 4, ['ur', HEARD_URDU]), ['ur', HEARD_HINDI], ['ur', HEARD_HINDI]])],
    'Hindi letters, and Urdu was picked' => ['ur', fn (): NormalizedTranscript => heardFirst('ur', [...array_fill(0, 4, ['ur', HEARD_URDU]), ['ur', HEARD_HINDI], ['ur', HEARD_HINDI]])],
]);

/** The recording after its first run: waiting for the second one, forced to Urdu. */
function heardAgain(object $test, ?string $picked, NormalizedTranscript $first): Transcript
{
    $session = $test->makeReadySession($test->device, Fixtures::audio(4000), ['language' => $picked, 'final_provider' => 'soniox', 'duration_ms' => 600_000], ['channels' => 1, 'duration_ms' => 600_000]);
    $transcript = $session->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'soniox', 'status' => TranscriptStatus::Processing, 'language' => $picked, 'attempts' => 1,
        'meta' => ['route' => ['used' => 'soniox', 'wanted' => 'soniox', 'language' => $picked, 'fallback' => false]]]);
    app(TranscriptStore::class)->complete($transcript, $first);

    $transcript->refresh();
    expect($transcript->status)->toBe(TranscriptStatus::Pending)->and($transcript->language)->toBe('ur')->and($transcript->meta['forced_language'])->toBe('ur');

    return $transcript;
}

/** Runs what the queue would run, until the transcript is finished or nothing goes on; hours pass between the tries. */
function heardAgainRuns(object $test, Transcript $transcript): Transcript
{
    for ($i = 0; $i < 12; $i++) {
        $transcript->refresh();
        if ($transcript->status === TranscriptStatus::Pending) {
            $token = $transcript->meta['route']['retry_at'] ?? null;
            (new TranscribeFinalJob($transcript->id, $token))->handle(app(SttManager::class), app(ChunkedUploadService::class), app(TranscriptStore::class));
        } elseif ($transcript->status === TranscriptStatus::Failed && Queue::pushed(EngineFallbackJob::class)->isNotEmpty()) {
            (new EngineFallbackJob($transcript->id))->handle(app(LanguageRouter::class));
        } else {
            break;
        }
        $test->travel(7)->hours();
    }

    return $transcript->refresh();
}

/** The transcript is the first one again: its lines, its engine, the language as it was picked, and each Hindi line in Urdu letters and marked. */
function expectFirstKept(Transcript $transcript, ?string $picked, NormalizedTranscript $first): void
{
    $transcript->refresh();
    $lines = array_map(fn (Segment $s): string => $s->text === HEARD_HINDI ? HEARD_HINDI_SHOWN : $s->text, $first->segments);
    $marks = array_map(fn (Segment $s): array => $s->text === HEARD_HINDI ? [true, 'wrong_script', HEARD_HINDI] : [false, null, null], $first->segments);
    $session = $transcript->captureSession()->firstOrFail();
    expect($transcript->status)->toBe(TranscriptStatus::Completed)
        ->and($transcript->error)->toBeNull()->and($transcript->error_code)->toBeNull()
        ->and($transcript->provider)->toBe('soniox')
        ->and(array_column($transcript->segments, 'text'))->toBe($lines)
        ->and(array_map(fn (array $line): array => [$line['uncertain'] ?? false, $line['flag'] ?? null, $line['raw_text'] ?? null], $transcript->segments))->toBe($marks)
        ->and(array_column($transcript->segments, 'start_ms'))->toBe(array_map(fn (Segment $s): int => $s->startMs, $first->segments))
        ->and($transcript->text)->not->toMatch('/\p{Devanagari}/u')
        ->and($transcript->language)->toBe($picked ?? ($first->language === 'ur' ? 'ur' : null))
        ->and($transcript->meta['kept_first']['engine'])->toBe('soniox')
        ->and($transcript->meta['route'])->toMatchArray(['used' => 'soniox', 'wanted' => 'soniox', 'fallback' => false])
        ->and($transcript->meta['route'])->not->toHaveKeys(['backup', 'retry_at', 'transient'])
        ->and($transcript->meta)->not->toHaveKeys(['first_result', 'forced_language', 'forced_reason'])
        ->and($session->status)->toBe(SessionStatus::Completed)
        ->and($session->final_provider)->toBe('soniox')
        // The person's minutes are taken once, by the run they see.
        ->and((int) UsageLedgerEntry::query()->where('capture_session_id', $session->id)->sum('billed_ms'))->toBe(600_000);
}

it('gives the first text back when the second run is stopped', function (?string $picked, NormalizedTranscript $first, string $why, TranscriptErrorCode $code) {
    $transcript = heardAgain($this, $picked, $first);
    match ($why) {
        'money' => app(SettingsRepository::class)->set('budget.monthly_usd', 0.01),
        'switch' => app(SettingsRepository::class)->set(AiOff::SETTING, [AiOff::TRANSCRIPTION]),
    };

    heardAgainRuns($this, $transcript);

    expectFirstKept($transcript, $picked, $first);
    expect($transcript->meta['kept_first']['reason'])->toBe($code->value);
})->with('first texts')->with([
    'the server\'s money' => ['money', TranscriptErrorCode::BudgetExceeded],
    'the admin\'s switch' => ['switch', TranscriptErrorCode::TurnedOff],
]);

it('gives the first text back when no engine writes the second one', function (?string $picked, NormalizedTranscript $first, int $answer) {
    Http::fake(fn () => $answer === 0 ? Http::failedConnection() : Http::response(['error' => 'no'], $answer));
    $transcript = heardAgain($this, $picked, $first);

    heardAgainRuns($this, $transcript);

    expectFirstKept($transcript, $picked, $first);
})->with('first texts')->with(['each refuses the recording' => [400], 'each is down' => [503], 'none can be reached' => [0]]);

it('gives the first text back when the run crashes until nobody is left', function (?string $picked, NormalizedTranscript $first) {
    Http::fake(fn () => Http::response(['error' => 'no'], 400));
    $transcript = heardAgain($this, $picked, $first);
    $this->travel(1)->minutes();

    (new TranscribeFinalJob($transcript->id))->failed(new RuntimeException('Maximum execution time exceeded'));
    heardAgainRuns($this, $transcript);

    expectFirstKept($transcript, $picked, $first);
})->with('first texts');

it('gives the first text back when the second run brings no words, and books what it cost without minutes', function (?string $picked, NormalizedTranscript $first) {
    $transcript = heardAgain($this, $picked, $first);
    $transcript->update(['status' => TranscriptStatus::Submitted, 'provider_job_id' => 'job-2']);

    app(TranscriptStore::class)->complete($transcript, new NormalizedTranscript('', [], 'ur', ['model' => 'stt-async-v6', 'audio_channels' => 1]));

    expectFirstKept($transcript, $picked, $first);
    expect(UsageLedgerEntry::query()->count())->toBe(2)
        ->and($transcript->meta['kept_first']['reason'])->toBe(TranscriptErrorCode::ProviderRejected->value);
})->with('first texts');

it('puts the second text in the place of the first one, as before', function (?string $picked, NormalizedTranscript $first) {
    $transcript = heardAgain($this, $picked, $first);
    $transcript->update(['status' => TranscriptStatus::Submitted, 'provider_job_id' => 'job-2']);

    app(TranscriptStore::class)->complete($transcript, heardFirst('ur', array_fill(0, 7, ['ur', HEARD_URDU])));

    $transcript->refresh();
    expect($transcript->status)->toBe(TranscriptStatus::Completed)
        ->and(array_column($transcript->segments, 'text'))->toBe(array_fill(0, 7, HEARD_URDU))
        ->and($transcript->language)->toBe('ur')
        ->and($transcript->meta['forced_language'])->toBe('ur')
        ->and($transcript->meta)->not->toHaveKeys(['first_result', 'kept_first']);
})->with('first texts');

it('still asks the next engine for the Urdu before the first text comes back', function (?string $picked, NormalizedTranscript $first) {
    Http::fake([
        'api.soniox.com/*' => Http::response(['error' => 'no'], 400),
        'api.groq.com/*' => Http::response(['language' => 'urdu', 'duration' => 120, 'text' => HEARD_URDU, 'segments' => [['start' => 0, 'end' => 4, 'text' => HEARD_URDU, 'avg_logprob' => -0.1, 'no_speech_prob' => 0.01, 'compression_ratio' => 1.2]]]),
    ]);
    $transcript = heardAgain($this, $picked, $first);
    $transcript->update(['provider_job_id' => null]);

    (new TranscribeFinalJob($transcript->id))->handle(app(SttManager::class), app(ChunkedUploadService::class), app(TranscriptStore::class));

    expect($transcript->refresh()->status)->toBe(TranscriptStatus::Failed)
        ->and($transcript->meta['first_result']['segments'])->toHaveCount(count($first->segments));
    Queue::assertPushed(EngineFallbackJob::class);
    (new EngineFallbackJob($transcript->id))->handle(app(LanguageRouter::class));
    expect($transcript->refresh()->status)->toBe(TranscriptStatus::Pending)
        ->and($transcript->provider)->toBe(SttProviderKey::Groq->value)
        ->and($transcript->language)->toBe('ur');
})->with('first texts');

it('gives the first text back when the recording went to the bin while the second run failed', function () {
    Http::fake(fn () => Http::response(['error' => 'no'], 400));
    $first = heardFirst('fa', array_fill(0, 20, ['fa', HEARD_URDU]));
    $transcript = heardAgain($this, null, $first);
    (new TranscribeFinalJob($transcript->id))->handle(app(SttManager::class), app(ChunkedUploadService::class), app(TranscriptStore::class));
    expect($transcript->refresh()->status)->toBe(TranscriptStatus::Failed);
    $transcript->captureSession()->firstOrFail()->delete();

    (new EngineFallbackJob($transcript->id))->handle(app(LanguageRouter::class));

    expect($transcript->refresh()->status)->toBe(TranscriptStatus::Completed)
        ->and($transcript->segments)->toHaveCount(20);
});

it('keeps the first text also through a Retry that comes before the next engine was asked', function () {
    Http::fake(fn () => Http::response(['error' => 'no'], 400));
    $first = heardFirst('fa', array_fill(0, 20, ['fa', HEARD_URDU]));
    $transcript = heardAgain($this, null, $first);
    (new TranscribeFinalJob($transcript->id))->handle(app(SttManager::class), app(ChunkedUploadService::class), app(TranscriptStore::class));
    expect($transcript->refresh()->status)->toBe(TranscriptStatus::Failed);

    app(FinalTranscriptCoordinator::class)->start($transcript->captureSession()->firstOrFail(), $transcript, queued: true);
    heardAgainRuns($this, $transcript);

    expectFirstKept($transcript, null, $first);
});

it('gives the first text of the person\'s own key back at once: no engine of the server is asked', function () {
    $first = heardFirst('fa', array_fill(0, 20, ['fa', HEARD_URDU]));
    $session = $this->makeReadySession($this->device, Fixtures::audio(4000), ['language' => null, 'final_provider' => 'groq', 'duration_ms' => 600_000], ['channels' => 1, 'duration_ms' => 600_000]);
    $transcript = $session->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'groq', 'status' => TranscriptStatus::Processing, 'language' => null, 'attempts' => 1, 'meta' => ['own_key' => true]]);
    app(TranscriptStore::class)->complete($transcript, $first);
    expect($transcript->refresh()->status)->toBe(TranscriptStatus::Pending);

    app(TranscriptStore::class)->fail($transcript, 'refused', TranscriptErrorCode::ProviderRejected);

    expect($transcript->refresh()->status)->toBe(TranscriptStatus::Completed)
        ->and($transcript->segments)->toHaveCount(20)
        ->and($transcript->provider)->toBe('groq')
        ->and($transcript->meta['own_key'])->toBeTrue();
    Queue::assertNotPushed(EngineFallbackJob::class);
});

it('gives the first text back when the engine of its language brings no words', function () {
    app(SettingsRepository::class)->set('routing.final', [...LanguageRouter::DEFAULT_FINAL_ROUTES, 'ur' => ['groq'], 'auto' => ['soniox']]);
    $session = $this->makeReadySession($this->device, Fixtures::audio(4000), ['language' => null, 'final_provider' => 'soniox', 'duration_ms' => 600_000], ['channels' => 1, 'duration_ms' => 600_000]);
    $transcript = $session->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'soniox', 'status' => TranscriptStatus::Processing, 'language' => null, 'attempts' => 1, 'meta' => []]);
    app(TranscriptStore::class)->complete($transcript, heardFirst('ur', array_fill(0, 20, ['ur', HEARD_URDU])));
    expect($transcript->refresh()->provider)->toBe('groq')->and($transcript->meta['rerouted_from'])->toBe('soniox');
    $transcript->update(['status' => TranscriptStatus::Processing, 'attempts' => 1]);

    app(TranscriptStore::class)->complete($transcript, new NormalizedTranscript('', [], 'ur', ['billed_audio_ms' => 600_000]));

    expect($transcript->refresh()->status)->toBe(TranscriptStatus::Completed)
        ->and($transcript->provider)->toBe('soniox')
        ->and($transcript->segments)->toHaveCount(20)
        ->and($transcript->meta['kept_first'])->toBe(['engine' => 'groq', 'reason' => TranscriptErrorCode::ProviderRejected->value]);
});

it('gives the first text back when the second run brings no line that can be read', function (?string $picked, NormalizedTranscript $first, array $lines) {
    $transcript = heardAgain($this, $picked, $first);
    $transcript->update(['status' => TranscriptStatus::Submitted, 'provider_job_id' => 'job-2']);

    app(TranscriptStore::class)->complete($transcript, heardFirst('ur', $lines));

    expectFirstKept($transcript, $picked, $first);
})->with('first texts')->with([
    'only Hindi letters' => [[['ur', HEARD_HINDI], ['ur', HEARD_HINDI]]],
    'only a full stop' => [[['ur', '.']]],
]);

it('takes a second text of which one line can be read', function () {
    $transcript = heardAgain($this, null, heardFirst('fa', array_fill(0, 20, ['fa', HEARD_URDU])));
    $transcript->update(['status' => TranscriptStatus::Submitted, 'provider_job_id' => 'job-2']);

    app(TranscriptStore::class)->complete($transcript, heardFirst('ur', [['ur', HEARD_HINDI], ['ur', HEARD_URDU]]));

    expect(array_column($transcript->refresh()->segments, 'text'))->toBe([HEARD_HINDI_SHOWN, HEARD_URDU])
        ->and($transcript->segments[0])->toMatchArray(['uncertain' => true, 'flag' => 'wrong_script', 'raw_text' => HEARD_HINDI])
        ->and($transcript->segments[1])->not->toHaveKeys(['uncertain', 'flag', 'raw_text'])
        ->and($transcript->meta)->not->toHaveKeys(['first_result', 'kept_first']);
});

/** The second run waits because every engine is down (or has just failed), and the person asks for [$language] by Improve. */
function improvedMeanwhile(object $test, Transcript $transcript, ?string $language, int $answer): array
{
    Http::fake(fn () => Http::response(['error' => 'no'], $answer));
    (new TranscribeFinalJob($transcript->id))->handle(app(SttManager::class), app(ChunkedUploadService::class), app(TranscriptStore::class));
    expect($transcript->refresh()->status)->toBe($answer === 400 ? TranscriptStatus::Failed : TranscriptStatus::Pending);
    [$job] = app(TranscriptImprover::class)->start($transcript->captureSession()->firstOrFail(), ['language' => $language]);
    expect($job->transcript_id)->toBe($transcript->id)->and($transcript->refresh()->status)->toBe(TranscriptStatus::Pending)
        ->and($transcript->language)->toBe($language);

    return [$transcript, $job];
}

it('keeps the first text when the person picks a language meanwhile and no engine writes that either', function (?string $language, int $answer) {
    $first = heardFirst('fa', array_fill(0, 20, ['fa', HEARD_URDU]));
    [$transcript, $job] = improvedMeanwhile($this, heardAgain($this, null, $first), $language, $answer);

    heardAgainRuns($this, $transcript);

    expectFirstKept($transcript, null, $first);
    // What the person asked for did not come: the text they see is the one from before.
    expect($job->refresh()->status)->toBe(RetranscribeStatus::Failed)->and($job->error_code)->not->toBeNull();
})->with(['Urdu' => 'ur', 'English' => 'en'])->with(['while it waits' => 503, 'just after it failed' => 400]);

it('puts the text of the language the person picked meanwhile in its place', function () {
    [$transcript, $job] = improvedMeanwhile($this, heardAgain($this, null, heardFirst('fa', array_fill(0, 20, ['fa', HEARD_URDU]))), 'en', 503);
    $transcript->update(['status' => TranscriptStatus::Submitted, 'provider_job_id' => 'job-3']);

    app(TranscriptStore::class)->complete($transcript, heardFirst('en', [['en', 'I will tell you the price tomorrow morning.']]));

    expect(array_column($transcript->refresh()->segments, 'text'))->toBe(['I will tell you the price tomorrow morning.'])
        ->and($transcript->language)->toBe('en')
        ->and($transcript->meta)->not->toHaveKeys(['first_result', 'kept_first'])
        ->and($job->refresh()->status)->toBe(RetranscribeStatus::Done);
});

it('makes nothing of a first text that comes back to a recording in the bin', function (string $why, bool $binned) {
    Http::fake(fn () => Http::response(['error' => 'no'], 400));
    $transcript = heardAgain($this, null, heardFirst('fa', array_fill(0, 20, ['fa', HEARD_URDU])));
    if ($why === 'refused') {
        (new TranscribeFinalJob($transcript->id))->handle(app(SttManager::class), app(ChunkedUploadService::class), app(TranscriptStore::class));
    }
    if ($binned) {
        $transcript->captureSession()->firstOrFail()->delete();
    }
    $before = array_sum(array_map(count(...), Queue::pushedJobs()));

    $why === 'refused'
        ? heardAgainRuns($this, $transcript)
        : app(TranscriptStore::class)->failWith($transcript->refresh(), TranscriptErrorCode::TurnedOff);

    expect($transcript->refresh()->status)->toBe(TranscriptStatus::Completed)->and($transcript->segments)->toHaveCount(20);
    if ($binned) {
        expect(array_sum(array_map(count(...), Queue::pushedJobs())))->toBe($before);
    } else {
        Queue::assertPushed(MakeAutoTitleJob::class); // what a recording that is still there gets
    }
})->with(['refused', 'switched off'])->with(['in the bin' => true, 'still there' => false]);

it('still makes the Urdu run when the person picked a language and the engine writes Hindi letters again', function (?string $language, string $heard) {
    $first = heardFirst($heard, array_fill(0, 6, [$heard, $heard === 'fa' ? HEARD_URDU : HEARD_HINDI]));
    [$transcript, $job] = improvedMeanwhile($this, heardAgain($this, null, $first), $language, 503);
    $transcript->update(['status' => TranscriptStatus::Submitted, 'provider_job_id' => 'job-3']);

    app(TranscriptStore::class)->complete($transcript, heardFirst('ur', array_fill(0, 6, ['ur', HEARD_HINDI])));

    expect($transcript->refresh()->status)->toBe(TranscriptStatus::Pending)
        ->and($transcript->language)->toBe('ur')->and($transcript->meta['forced_language'])->toBe('ur')
        ->and($transcript->meta['first_result']['text'] ?? null)->toBe($heard === 'fa' ? $first->text : null);
    $transcript->update(['status' => TranscriptStatus::Submitted, 'provider_job_id' => 'job-4']);
    app(TranscriptStore::class)->complete($transcript, heardFirst('ur', array_fill(0, 6, ['ur', HEARD_URDU])));

    expect(array_column($transcript->refresh()->segments, 'text'))->toBe(array_fill(0, 6, HEARD_URDU))
        ->and($transcript->meta)->not->toHaveKeys(['first_result', 'kept_first'])
        ->and($job->refresh()->status)->toBe(RetranscribeStatus::Done);
})->with(['Automatic' => null, 'Urdu' => 'ur', 'English' => 'en'])->with(['a first text in Hindi letters' => 'ur', 'a Persian first text' => 'fa']);

/** Heard as Urdu by Groq on Auto, sent to Soniox for it, which writes [$lines]. */
function sentToUrduEngine(object $test, array $lines): Transcript
{
    app(SettingsRepository::class)->set('routing.final', [...LanguageRouter::DEFAULT_FINAL_ROUTES, 'ur' => ['soniox'], 'auto' => ['groq']]);
    $session = $test->makeReadySession($test->device, Fixtures::audio(4000), ['language' => null, 'final_provider' => 'groq', 'duration_ms' => 600_000], ['channels' => 1, 'duration_ms' => 600_000]);
    $transcript = $session->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'groq', 'status' => TranscriptStatus::Processing, 'language' => null, 'attempts' => 1, 'meta' => []]);
    app(TranscriptStore::class)->complete($transcript, heardFirst('ur', array_fill(0, 20, ['ur', HEARD_URDU])));
    expect($transcript->refresh()->provider)->toBe('soniox')->and($transcript->meta['rerouted_from'])->toBe('groq');
    $transcript->update(['status' => TranscriptStatus::Submitted, 'provider_job_id' => 'job-2']);
    app(TranscriptStore::class)->complete($transcript, heardFirst('ur', $lines));

    return $transcript->refresh();
}

it('asks the engine of Urdu once more when it writes only Hindi letters, as before', function () {
    $transcript = sentToUrduEngine($this, array_fill(0, 6, ['ur', HEARD_HINDI]));

    expect($transcript->status)->toBe(TranscriptStatus::Pending)
        ->and($transcript->provider)->toBe('soniox')
        ->and($transcript->meta['forced_reason'])->toBe('devanagari')
        ->and($transcript->meta['first_result']['segments'])->toHaveCount(20);
});

it('keeps the text of the engine before when the person picks a language while the Urdu run waits', function (?string $language) {
    $transcript = sentToUrduEngine($this, [['ur', HEARD_URDU], ['ur', HEARD_HINDI], ['ur', HEARD_HINDI]]);
    expect($transcript->meta['forced_language'])->toBe('ur');
    [$transcript, $job] = improvedMeanwhile($this, $transcript, $language, 503);

    heardAgainRuns($this, $transcript);

    expect($transcript->refresh()->status)->toBe(TranscriptStatus::Completed)
        ->and($transcript->provider)->toBe('groq')
        ->and(array_column($transcript->segments, 'text'))->toBe(array_fill(0, 20, HEARD_URDU))
        ->and($job->refresh()->status)->toBe(RetranscribeStatus::Failed);
})->with(['Automatic' => null, 'Urdu' => 'ur']);

it('gives back the text from before the person picked a language when the new one is heard again too and does not come', function (string $before) {
    $urdu = array_fill(0, 20, HEARD_URDU);
    $again = [['ur', HEARD_URDU], ...array_fill(0, 19, ['ur', HEARD_HINDI])];
    $waiting = $before === 'Persian' ? heardAgain($this, null, heardFirst('fa', array_fill(0, 20, ['fa', HEARD_URDU]))) : sentToUrduEngine($this, $again);
    [$transcript, $job] = improvedMeanwhile($this, $waiting, 'ur', 503);
    $transcript->update(['status' => TranscriptStatus::Submitted, 'provider_job_id' => 'job-3']);
    app(TranscriptStore::class)->complete($transcript, heardFirst('ur', $again));
    expect($transcript->refresh()->meta['forced_reason'])->toBe('devanagari');

    app(TranscriptStore::class)->failWith($transcript, TranscriptErrorCode::TurnedOff);

    expect(array_column($transcript->refresh()->segments, 'text'))->toBe($urdu)
        ->and($transcript->status)->toBe(TranscriptStatus::Completed)
        ->and($job->refresh()->status)->toBe(RetranscribeStatus::Failed);
})->with(['Persian', 'of the engine before']);

it('still goes on to the engine of Urdu when the person picks Automatic and the answer is one short line in Hindi letters', function (string $line) {
    app(SettingsRepository::class)->set('routing.final', [...LanguageRouter::DEFAULT_FINAL_ROUTES, 'ur' => ['soniox'], 'auto' => ['groq']]);
    $session = $this->makeReadySession($this->device, Fixtures::audio(4000), ['language' => null, 'final_provider' => 'groq', 'duration_ms' => 600_000], ['channels' => 1, 'duration_ms' => 600_000]);
    $transcript = $session->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'groq', 'status' => TranscriptStatus::Processing, 'language' => null, 'attempts' => 1, 'meta' => []]);
    app(TranscriptStore::class)->complete($transcript, heardFirst('fa', array_fill(0, 20, ['fa', HEARD_URDU])));
    [$transcript, $job] = improvedMeanwhile($this, $transcript->refresh(), null, 503);
    $transcript->update(['status' => TranscriptStatus::Processing, 'provider' => 'groq', 'attempts' => 1]);

    app(TranscriptStore::class)->complete($transcript, heardFirst('ur', [['ur', $line]]));

    expect($transcript->refresh()->status)->toBe(TranscriptStatus::Pending)->and($transcript->provider)->toBe('soniox');
    $transcript->update(['status' => TranscriptStatus::Submitted, 'provider_job_id' => 'job-3']);
    app(TranscriptStore::class)->complete($transcript, heardFirst('ur', [['ur', HEARD_URDU]]));
    expect(array_column($transcript->refresh()->segments, 'text'))->toBe([HEARD_URDU])
        ->and($job->refresh()->status)->toBe(RetranscribeStatus::Done);
})->with(['a short Hindi line' => 'हाँ ठीक है', 'a full stop' => '.']);

it('makes nothing of a text that went along with a new choice of language and comes back in the bin', function () {
    [$transcript] = improvedMeanwhile($this, sentToUrduEngine($this, [['ur', HEARD_URDU], ['ur', HEARD_HINDI], ['ur', HEARD_HINDI]]), 'ur', 503);
    $transcript->captureSession()->firstOrFail()->delete();
    $before = array_sum(array_map(count(...), Queue::pushedJobs()));

    app(TranscriptStore::class)->failWith($transcript->refresh(), TranscriptErrorCode::TurnedOff);

    expect($transcript->refresh()->status)->toBe(TranscriptStatus::Completed)->and($transcript->segments)->toHaveCount(20)
        ->and(array_sum(array_map(count(...), Queue::pushedJobs())))->toBe($before);
});

it('fails as before, with its reason and a Retry that takes no minutes again, when the first text has no line that can be read', function (string $why, string $code) {
    $transcript = heardAgain($this, null, heardFirst('ur', array_fill(0, 9, ['ur', HEARD_HINDI])));
    expect($transcript->meta)->not->toHaveKey('first_result');
    Http::fake(fn () => Http::response(['error' => 'no'], 400));
    $why === 'switch' ? app(TranscriptStore::class)->failWith($transcript, TranscriptErrorCode::TurnedOff) : heardAgainRuns($this, $transcript);
    foreach (['api.soniox.com', 'api.groq.com'] as $engine) {
        expect(Http::recorded(fn ($request) => str_contains($request->url(), $engine))->isNotEmpty())->toBe($why !== 'switch', $engine);
    }
    expect($transcript->refresh()->status)->toBe(TranscriptStatus::Failed)->and($transcript->error_code)->toBe($code)
        ->and($transcript->meta)->not->toHaveKey('kept_first');

    app(FinalTranscriptCoordinator::class)->start($transcript->captureSession()->firstOrFail(), $transcript, queued: true);
    expect($transcript->refresh()->language)->toBe('ur')->and($transcript->meta['forced_reason'])->toBe('devanagari');
    $transcript->update(['status' => TranscriptStatus::Submitted, 'provider_job_id' => 'job-9']);
    app(TranscriptStore::class)->complete($transcript, heardFirst('ur', [['ur', HEARD_URDU]]));

    expect(array_column($transcript->refresh()->segments, 'text'))->toBe([HEARD_URDU])
        ->and((int) UsageLedgerEntry::query()->where('capture_session_id', $transcript->capture_session_id)->sum('billed_ms'))->toBe(600_000);
})->with(['switched off' => ['switch', 'turned_off'], 'each engine refuses' => ['refused', 'provider_rejected']]);

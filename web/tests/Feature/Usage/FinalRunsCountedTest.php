<?php

declare(strict_types=1);

use App\Enums\SessionStatus;
use App\Enums\SttProviderKey;
use App\Enums\SttUseCase;
use App\Enums\TranscriptErrorCode;
use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Jobs\TranscribeFinalJob;
use App\Models\Transcript;
use App\Models\UsageLedgerEntry;
use App\Services\ChunkedUploadService;
use App\Services\CredentialVault;
use App\Services\EngineComparison;
use App\Services\FinalTranscriptCoordinator;
use App\Services\Retranscriber;
use App\Services\SettingsRepository;
use App\Services\TranscriptStore;
use App\Services\Usage\UsageLedger;
use App\Services\Usage\UsageSummary;
use App\Services\Workspaces\PlanLimits;
use App\Stt\Data\NormalizedTranscript;
use App\Stt\Data\Segment;
use App\Stt\SttManager;
use App\Stt\Support\PaidAudio;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

uses(InteractsWithDeviceApi::class);

/*
 * Every run of a final transcript an engine was paid for is in the usage ledger once. Azure, Groq and Gemini answer in
 * the same call and give no job id, so a second run (the language forced, another engine, Retry) had the first one's id
 * and was dropped (BW-114); and a run that failed after its first request was not written at all (BW-122). A person pays
 * minutes for a transcript once: what the server runs again by itself is the server's cost alone.
 */

const HINDI_LETTERS = 'नमस्ते आप कैसे हैं नमस्ते आप कैसे हैं नमस्ते आप कैसे हैं';

beforeEach(function () {
    Queue::fake();
    [$this->device, $this->token] = $this->enroll(platform: 'windows');
    $this->asToken($this->token);
    app(SettingsRepository::class)->setMany(['azure.model' => 'MAI-Transcribe-2', 'azure.endpoint' => 'https://speech.example.cognitiveservices.azure.com']);
    app(CredentialVault::class)->put('azure', 'api_key', 'azure_test_key_1234567890');
});

/** A second of 16-bit WAV at 16 kHz, silent. */
function silentWav(int $channels): string
{
    $data = str_repeat("\0", 16000 * 2 * $channels);

    return 'RIFF'.pack('V', 36 + strlen($data)).'WAVEfmt '.pack('VvvVVvv', 16, 1, $channels, 16000, 16000 * 2 * $channels, 2 * $channels, 16).'data'.pack('V', strlen($data)).$data;
}

/** A recording of a minute on [$provider], pending; with [$sides] it has a file for each side as well, as a call of the apps has. */
function countedFinal(object $test, string $provider, int $channels = 1, ?string $language = 'en', bool $sides = false): Transcript
{
    $session = $test->makeReadySession($test->device, silentWav($channels), ['final_provider' => $provider, 'language' => $language, 'duration_ms' => 60_000],
        $file = ['channels' => $channels, 'duration_ms' => 60_000, 'mime' => 'audio/wav', 'sample_rate' => 16000]);
    foreach ($sides ? ['channel_1', 'channel_2'] : [] as $role) {
        $test->makeReadyRecording($session, silentWav(1), [...$file, 'channels' => 1, 'role' => $role]);
    }

    return $session->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => $provider, 'status' => TranscriptStatus::Pending, 'language' => $language]);
}

function runCounted(Transcript $transcript): Transcript
{
    (new TranscribeFinalJob($transcript->id))->handle(app(SttManager::class), app(ChunkedUploadService::class), app(TranscriptStore::class));

    return $transcript->refresh();
}

/** @return Collection<int, UsageLedgerEntry> the transcript's rows, oldest first */
function countedRows(Transcript $transcript): Collection
{
    return UsageLedgerEntry::query()->withoutGlobalScopes()->where('transcript_id', $transcript->id)->orderBy('id')->get();
}

function azurePhrases(string $text): array
{
    return ['phrases' => [['offsetMilliseconds' => 0, 'durationMilliseconds' => 900, 'text' => $text, 'words' => []]]];
}

/** Azure answers with these, in order: a text is a 200 with one phrase, a number that status, null a lost connection. */
function azureAnswers(string|int|null ...$answers): void
{
    Http::fake(['speech.example.cognitiveservices.azure.com/*' => function (HttpRequest $request) use (&$answers) {
        $answer = array_shift($answers);
        if ($answer === null) {
            throw new ConnectionException('Connection timed out');
        }

        return is_int($answer) ? Http::response(['error' => ['message' => 'Not now.']], $answer) : Http::response(azurePhrases($answer), 200);
    }]);
}

/** A recording with a finished transcript and an Improve of it on [$provider] that somebody asked for. */
function improving(object $test, string $provider, int $channels = 1, bool $sides = false): Transcript
{
    $final = countedFinal($test, $provider, $channels, sides: $sides);
    $final->update(['status' => TranscriptStatus::Completed, 'text' => 'Hello there.', 'segments' => [], 'completed_at' => now()]);
    $final->captureSession->update(['status' => SessionStatus::Completed]);
    $id = $test->postJson("/api/sessions/{$final->capture_session_id}/improve", [])->assertStatus(202)->json('job.transcript_id');
    $run = Transcript::query()->findOrFail($id);
    $run->update(['provider' => $provider]);

    return $run;
}

/** Azure answers with "Hello there." after [$meanwhile] has happened. */
function azureAnswersAfter(Closure $meanwhile): void
{
    Http::fake(['speech.example.cognitiveservices.azure.com/*' => function () use ($meanwhile) {
        $meanwhile();

        return Http::response(azurePhrases('Hello there.'), 200);
    }]);
}

/*
 * What an engine worked on is paid for, whoever reads it: the cost is in the ledger once. A recording that is gone when
 * the engine answers takes no minutes of the plan. What a stopped Improve takes is what it always took.
 */
describe('a run nobody got a transcript from', function () {
    /** The job as a worker runs it: the transcript's row may be gone at its end. */
    beforeEach(function () {
        $this->work = fn (Transcript $run) => (new TranscribeFinalJob($run->id))->handle(app(SttManager::class), app(ChunkedUploadService::class), app(TranscriptStore::class));
        $this->booked = fn (Transcript $run): array => countedRows($run)->map(fn (UsageLedgerEntry $r): array => [$r->billed_ms, $r->billable, (float) $r->cost_usd])->all();
        $this->used = fn (): float => app(PlanLimits::class)->minutesUsed($this->device->workspace_id);
    });

    it('takes the minutes of an Improve that was stopped while an engine that answers at once worked, as before', function () {
        $run = improving($this, 'azure_mai');
        azureAnswersAfter(fn () => $this->deleteJson("/api/sessions/{$run->capture_session_id}/improve")->assertOk()->assertJsonPath('job.status', 'cancelled'));

        ($this->work)($run);

        expect(Transcript::query()->find($run->id))->toBeNull()
            ->and(($this->booked)($run))->toBe([[60_000, true, 0.009]])->and(($this->used)())->toBe(1.0);
    });

    it('takes no minutes when its recording was erased while the engine worked, and keeps its cost', function () {
        $transcript = countedFinal($this, 'azure_mai');
        azureAnswersAfter(function () use ($transcript) {
            $transcript->captureSession->delete();
            $transcript->captureSession->purgeMedia();
        });

        ($this->work)($transcript);

        expect(Transcript::query()->find($transcript->id))->toBeNull()
            ->and(($this->booked)($transcript))->toBe([[0, true, 0.009]])->and(($this->used)())->toBe(0.0);
    });

    it('takes minutes for a recording that waits in Trash, which gives its transcript back when it is restored', function () {
        $transcript = countedFinal($this, 'azure_mai');
        azureAnswersAfter(fn () => $transcript->captureSession->delete());

        ($this->work)($transcript);

        expect($transcript->refresh()->status)->toBe(TranscriptStatus::Completed)
            ->and(($this->booked)($transcript))->toBe([[60_000, true, 0.009]])->and(($this->used)())->toBe(1.0);
    });

    it('keeps the cost of a run that was stopped after an engine that answers later had taken it, once', function (string $engine, int $channels) {
        $run = improving($this, $engine, $channels);
        $run->update(['status' => TranscriptStatus::Submitted, 'provider_job_id' => 'job_1', 'submitted_at' => now()]);

        $this->deleteJson("/api/sessions/{$run->capture_session_id}/improve")->assertOk();

        $rows = countedRows($run);
        expect($rows->map(fn (UsageLedgerEntry $r): array => [$r->report_id, $r->billed_ms, $r->duration_ms, $r->channels, $r->billable])->all())
            ->toBe([["final/{$run->id}/job_1", 0, 60_000, $channels, true]])
            ->and((float) $rows->first()->cost_usd)->toBeGreaterThan(0.0)->and(($this->used)())->toBe(0.0);
        app(UsageLedger::class)->recordStopped($run);
        expect(countedRows($run))->toHaveCount(1);
    })->with([['soniox', 1], ['soniox', 2], ['assemblyai', 1], ['elevenlabs', 2]]);

    it('counts both sides of a call, each a job of its own, though its playback file has one channel', function () {
        $run = improving($this, 'soniox', sides: true);
        $run->update(['status' => TranscriptStatus::Submitted, 'provider_job_id' => 'job_1,job_2', 'submitted_at' => now()]);

        $this->deleteJson("/api/sessions/{$run->capture_session_id}/improve")->assertOk();

        expect(countedRows($run)->map(fn (UsageLedgerEntry $r): array => [$r->channels, $r->billed_ms])->all())->toBe([[2, 0]]);
    });

    it('keeps the cost of a run that was stopped in the moment an engine that answers later took it', function () {
        $run = improving($this, 'assemblyai');
        app(CredentialVault::class)->put('assemblyai', 'api_key', 'assembly_test_key_1234567890');
        Http::fake([
            'api.*assemblyai.com/v2/upload' => Http::response(['upload_url' => 'https://cdn.assemblyai.com/upload/1']),
            'api.*assemblyai.com/v2/transcript' => function () use ($run) {
                $this->deleteJson("/api/sessions/{$run->capture_session_id}/improve")->assertOk();

                return Http::response(['id' => 'job_1', 'status' => 'queued']);
            },
            '*' => Http::response([]),
        ]);

        ($this->work)($run);

        expect(Transcript::query()->find($run->id))->toBeNull()
            ->and(countedRows($run)->map(fn (UsageLedgerEntry $r): array => [$r->report_id, $r->billed_ms, $r->duration_ms])->all())->toBe([["final/{$run->id}/job_1", 0, 60_000]]);
    });

    it('leaves a comparison run alone that is started again while its engine still has it, so that it is paid once', function () {
        $transcript = countedFinal($this, 'soniox');
        app(CredentialVault::class)->put('soniox', 'api_key', 'soniox_test_key_1234567890');
        $session = $transcript->captureSession;
        $run = app(EngineComparison::class)->start($session, [SttProviderKey::Soniox], 'en')[0];
        $run->update(['status' => TranscriptStatus::Submitted, 'provider_job_id' => 'job_1', 'submitted_at' => now()]);

        // Its own answer will book it. A second run would be a second payment for one result.
        expect(app(EngineComparison::class)->start($session, [SttProviderKey::Soniox], 'en'))->toBe([])
            ->and($session->trials()->sole()->only(['id', 'status', 'provider_job_id']))->toBe(['id' => $run->id, 'status' => TranscriptStatus::Submitted, 'provider_job_id' => 'job_1'])
            ->and(countedRows($run))->toHaveCount(0);

        app(UsageLedger::class)->recordFinal($run->refresh(), new NormalizedTranscript('x', []));

        expect(countedRows($run)->map(fn (UsageLedgerEntry $r): array => [$r->report_id, $r->duration_ms])->all())->toBe([["final/{$run->id}/job_1", 60_000]]);
    });

    it('books nothing for a comparison run that never began and is started again', function () {
        $transcript = countedFinal($this, 'soniox');
        app(CredentialVault::class)->put('soniox', 'api_key', 'soniox_test_key_1234567890');
        $session = $transcript->captureSession;
        $run = app(EngineComparison::class)->start($session, [SttProviderKey::Soniox], 'en')[0];

        $again = app(EngineComparison::class)->start($session, [SttProviderKey::Soniox], 'en');

        expect(Transcript::query()->find($run->id))->toBeNull()
            ->and($again)->toHaveCount(1)
            ->and(countedRows($run)->all())->toBe([])
            ->and(($this->used)())->toBe(0.0);
    });

    it('keeps the cost of a run whose recording is erased while an engine that answers later has it', function (string $erase) {
        $transcript = countedFinal($this, 'soniox', sides: true);
        $transcript->update(['status' => TranscriptStatus::Submitted, 'provider_job_id' => 'job_1', 'submitted_at' => now()]);
        $session = $transcript->captureSession;
        $session->delete();

        $session->{$erase}();

        expect(Transcript::query()->find($transcript->id))->toBeNull()
            ->and(countedRows($transcript)->map(fn (UsageLedgerEntry $r): array => [$r->channels, $r->billed_ms, $r->duration_ms])->all())->toBe([[2, 0, 60_000]])
            ->and(($this->used)())->toBe(0.0);
    })->with(['purgeMedia', 'eraseMedia']);

    it('writes nothing for one that was stopped before any engine had it, or that ran on the person\'s own key', function (array $as) {
        $run = improving($this, 'groq');
        $run->update($as);

        $this->deleteJson("/api/sessions/{$run->capture_session_id}/improve")->assertOk();

        expect(($this->booked)($run))->toBe([]);
    })->with([
        'waiting' => [['status' => TranscriptStatus::Pending]],
        'own key' => [['status' => TranscriptStatus::Submitted, 'meta' => ['own_key' => true]]],
    ]);
});

describe('a run after another', function () {
    it('counts both runs when the language is forced', function () {
        azureAnswers(HINDI_LETTERS, 'السلام علیکم آپ کیسے ہیں');
        $transcript = countedFinal($this, 'azure_mai', language: 'ur');

        expect(runCounted($transcript)->status)->toBe(TranscriptStatus::Pending)->and($transcript->meta['forced_language'])->toBe('ur')
            ->and(runCounted($transcript)->status)->toBe(TranscriptStatus::Completed);

        $rows = countedRows($transcript);
        expect($rows->pluck('report_id')->all())->toBe(["final/{$transcript->id}/a1", "final/{$transcript->id}/a2"])
            ->and($rows->pluck('billed_ms')->all())->toBe([60_000, 0])
            ->and($rows->pluck('cost_usd')->map(fn ($c): float => (float) $c)->all())->toBe([0.009, 0.009]);
    });

    it('counts both runs when the heard language has another engine', function () {
        $transcript = countedFinal($this, 'groq', language: null);
        $transcript->update(['status' => TranscriptStatus::Processing, 'attempts' => 1]);
        app(CredentialVault::class)->put('gemini', 'api_key', 'gemini_test_key_1234567890');
        geminiHearsCustomers();
        app(SettingsRepository::class)->set('routing.final', ['ar' => ['gemini', 'groq'], 'ur' => ['groq'], 'en' => ['groq'], 'auto' => ['groq']]);
        $said = 'السلام عليكم كيف حالك اليوم';
        $result = fn (int $ms): NormalizedTranscript => new NormalizedTranscript($said, [new Segment(1, 'Me', 0, 1000, $said)], 'ar', ['billed_audio_ms' => $ms]);

        app(TranscriptStore::class)->complete($transcript, $result(60_000));
        $transcript->refresh();
        expect($transcript->provider)->toBe('gemini')->and($transcript->meta['rerouted_from'])->toBe('groq');
        $transcript->update(['status' => TranscriptStatus::Processing, 'attempts' => 1]);
        app(TranscriptStore::class)->complete($transcript, $result(61_000));

        expect(countedRows($transcript)->map(fn (UsageLedgerEntry $r): array => [$r->provider, $r->duration_ms, $r->billed_ms, (float) $r->cost_usd > 0])->all())
            ->toBe([['groq', 60_000, 60_000, true], ['gemini', 61_000, 0, true]]);
    });

    it('counts the run of a Retry, whatever ran before it', function () {
        azureAnswers('Hello there.', 'Hello again.', HINDI_LETTERS, 'السلام علیکم آپ کیسے ہیں');
        $transcript = countedFinal($this, 'azure_mai');
        app(SettingsRepository::class)->set('routing.final', ['en' => ['azure_mai'], 'ur' => ['azure_mai'], 'ar' => ['azure_mai'], 'auto' => ['azure_mai']]);
        runCounted($transcript);
        app(FinalTranscriptCoordinator::class)->start($transcript->captureSession, $transcript);
        expect($transcript->refresh()->attempts)->toBe(0);
        runCounted($transcript);
        app(FinalTranscriptCoordinator::class)->start($transcript->captureSession->refresh(), $transcript);
        $transcript->refresh()->update(['language' => 'ur']);
        runCounted($transcript);
        runCounted($transcript);

        expect($transcript->status)->toBe(TranscriptStatus::Completed)
            ->and(countedRows($transcript)->pluck('report_id')->all())->toBe(array_map(fn (int $n): string => "final/{$transcript->id}/a{$n}", [1, 2, 3, 4]));
    });

    it('writes one row for one run, however often it is stored', function () {
        azureAnswers('Hello there.');
        $transcript = runCounted(countedFinal($this, 'azure_mai'));
        app(TranscriptStore::class)->complete($transcript, new NormalizedTranscript('Hello there.', [new Segment(1, 'Me', 0, 900, 'Hello there.')], 'en', ['model' => 'MAI-Transcribe-2', 'audio_channels' => 1]));

        expect(countedRows($transcript)->pluck('report_id')->all())->toBe(["final/{$transcript->id}/a1"]);
    });
});

describe('the minutes of the person', function () {
    it('takes them once for a transcript, and again for an Improve, on every engine', function (SttProviderKey $engine, ?string $job) {
        geminiHearsCustomers();
        elevenLabsHearsCustomers(lists: false);
        $paid = UsageLedger::isBillable($engine);
        geminiHearsCustomers();
        $result = fn (string $text): NormalizedTranscript => new NormalizedTranscript($text, [new Segment(1, 'Me', 0, 1000, $text)], 'ur',
            ['audio_duration_s' => 60, 'billed_audio_ms' => 60_000, 'audio_channels' => 1]);
        $run = function (Transcript $transcript, string $text, string $number) use ($job, $result): void {
            $transcript->update(['status' => TranscriptStatus::Processing, 'attempts' => 1, 'provider_job_id' => $job !== null ? $job.$number : null]);
            // The same report twice (a webhook and the reconciler): one row.
            app(UsageLedger::class)->recordFinal($transcript, $result($text));
            app(TranscriptStore::class)->complete($transcript, $result($text));
            $transcript->refresh();
        };
        $row = fn (UsageLedgerEntry $r): array => [$r->provider, $r->duration_ms, $r->billed_ms, $r->billable, (float) $r->cost_usd > 0];

        $transcript = countedFinal($this, $engine->value, language: 'ur');
        $run($transcript, HINDI_LETTERS, '1');
        expect($transcript->meta['forced_language'])->toBe('ur')->and($transcript->status)->toBe(TranscriptStatus::Pending);
        $run($transcript, 'السلام علیکم آپ کیسے ہیں', '2');
        expect($transcript->status)->toBe(TranscriptStatus::Completed)
            ->and(countedRows($transcript)->map($row)->all())->toBe([[$engine->value, 60_000, 60_000, $paid, $paid], [$engine->value, 60_000, 0, $paid, $paid]]);

        // Improve says "Uses about 1 min of your plan": a transcript of its own, with its minutes.
        $again = app(Retranscriber::class)->start($transcript->captureSession->refresh(), $engine, 'ur');
        $run($again, 'السلام علیکم آپ کیسے ہیں', '3');
        expect(countedRows($again)->map($row)->all())->toBe([[$engine->value, 60_000, 60_000, $paid, $paid]])
            ->and(app(PlanLimits::class)->minutesUsed($this->device->workspace_id))->toBe($paid ? 2.0 : 0.0);
    })->with([
        'AssemblyAI' => [SttProviderKey::AssemblyAi, 'job-'], 'ElevenLabs' => [SttProviderKey::ElevenLabs, 'job-'], 'Soniox' => [SttProviderKey::Soniox, 'job-'],
        'Azure' => [SttProviderKey::AzureMai, null], 'Groq' => [SttProviderKey::Groq, null], 'Gemini' => [SttProviderKey::Gemini, null],
        'whisper.cpp' => [SttProviderKey::WhisperCppLocal, null], 'Parakeet' => [SttProviderKey::ParakeetLocal, null],
    ]);

    it('takes them for a paid run after a first run that took none', function (string $first, bool $ownKey) {
        app(CredentialVault::class)->put('gemini', 'api_key', 'gemini_test_key_1234567890');
        $transcript = countedFinal($this, $first, language: null);
        $transcript->update(['status' => TranscriptStatus::Processing, 'attempts' => 1, 'meta' => $ownKey ? ['own_key' => true] : []]);
        $result = new NormalizedTranscript('Hello', [new Segment(1, 'Me', 0, 1000, 'Hello')], 'en', ['billed_audio_ms' => 60_000]);
        app(UsageLedger::class)->recordFinal($transcript, $result);
        $paid = fn (): array => countedRows($transcript)->map(fn (UsageLedgerEntry $r): array => [$r->provider, $r->billed_ms, $r->billable])->all();
        expect($paid())->toBe([[$first, 60_000, false]])->and(app(PlanLimits::class)->minutesUsed($this->device->workspace_id))->toBe(0.0);

        // The next one runs on the server's paid engine, and a plan without minutes left stops it.
        $plan = app(PlanLimits::class)->plan($this->device->workspace_id);
        $plan->forceFill(['monthly_minutes' => 0])->save();
        $transcript->update(['provider' => 'gemini', 'status' => TranscriptStatus::Pending, 'attempts' => 0, 'meta' => ['earlier_runs' => 1]]);
        expect(UsageLedger::minutesTaken($transcript))->toBeFalse()->and(runCounted($transcript)->error_code)->toBe(TranscriptErrorCode::BudgetExceeded->value);

        $plan->forceFill(['monthly_minutes' => 10])->save();
        $transcript->update(['status' => TranscriptStatus::Processing, 'attempts' => 1, 'error_code' => null]);
        app(UsageLedger::class)->recordFinal($transcript, $result);
        expect($paid())->toBe([[$first, 60_000, false], ['gemini', 60_000, true]])
            ->and(app(PlanLimits::class)->minutesUsed($this->device->workspace_id))->toBe(1.0);

        // And the one after that takes none again.
        $transcript->update(['meta' => ['earlier_runs' => 2]]);
        expect(UsageLedger::minutesTaken($transcript))->toBeTrue()->and(app(UsageLedger::class)->recordFinal($transcript, $result)?->billed_ms)->toBe(0);
    })->with(['the own key' => ['groq', true], 'an engine of our own' => [SttProviderKey::WhisperCppLocal->value, false]]);

    it('does not let the plan\'s limit stop the run the server starts by itself', function () {
        app(PlanLimits::class)->plan($this->device->workspace_id)->forceFill(['monthly_minutes' => 1])->save();
        azureAnswers(HINDI_LETTERS, 'السلام علیکم آپ کیسے ہیں');
        $transcript = runCounted(countedFinal($this, 'azure_mai', language: 'ur'));

        expect(app(PlanLimits::class)->minutesInFlight($this->device->workspace_id))->toBe(0)
            ->and(runCounted($transcript)->status)->toBe(TranscriptStatus::Completed)
            ->and(app(PlanLimits::class)->minutesUsed($this->device->workspace_id))->toBe(1.0);

        // Another recording is over the limit as before.
        expect(runCounted(countedFinal($this, 'azure_mai'))->error_code)->toBe(TranscriptErrorCode::BudgetExceeded->value);
    });

    it('takes none for a Retry after the second run failed', function () {
        azureAnswers(HINDI_LETTERS, 400, 'Hello there.');
        $transcript = runCounted(countedFinal($this, 'azure_mai', language: 'ur'));
        expect(runCounted($transcript)->status)->toBe(TranscriptStatus::Failed);
        $transcript->captureSession->update(['language' => 'en']);
        app(FinalTranscriptCoordinator::class)->start($transcript->captureSession->refresh(), $transcript);
        app(SettingsRepository::class)->set('routing.final', ['en' => ['azure_mai'], 'ur' => ['azure_mai'], 'ar' => ['azure_mai'], 'auto' => ['azure_mai']]);

        $transcript->refresh()->update(['provider' => 'azure_mai']);
        expect(runCounted($transcript)->status)->toBe(TranscriptStatus::Completed)
            ->and(countedRows($transcript)->map(fn (UsageLedgerEntry $r): array => [$r->report_id, $r->billed_ms, (float) $r->cost_usd])->all())
            ->toBe([["final/{$transcript->id}/a1", 60_000, 0.009], ["final/{$transcript->id}/a3", 0, 0.009]]);
    });

    it('takes none and counts the run when the second one was stopped before it began and a Retry makes it', function () {
        app(SettingsRepository::class)->set('routing.final', ['en' => ['groq'], 'ur' => ['groq'], 'ar' => ['groq'], 'auto' => ['groq']]);
        $transcript = countedFinal($this, 'groq', language: null);
        $transcript->update(['status' => TranscriptStatus::Processing, 'attempts' => 1]);
        $result = fn (string $text, string $language): NormalizedTranscript => new NormalizedTranscript($text, [new Segment(1, 'Me', 0, 1000, $text)], $language, ['billed_audio_ms' => 60_000]);
        app(TranscriptStore::class)->complete($transcript, $result('Bonjour, comment allez-vous aujourd\'hui ?', 'fr'));
        expect($transcript->refresh()->meta['forced_reason'])->toBe('not_allowed:fr');
        // One from before the first text was kept beside the second run (HeardAgainKeepsFirstTest): it failed, and has a Retry.
        $transcript->update(['meta' => array_diff_key($transcript->meta, ['first_result' => true])]);
        app(TranscriptStore::class)->failWith($transcript, TranscriptErrorCode::TurnedOff);
        expect($transcript->refresh()->status)->toBe(TranscriptStatus::Failed);

        app(FinalTranscriptCoordinator::class)->start($transcript->captureSession->refresh(), $transcript->refresh());
        $transcript->refresh()->update(['status' => TranscriptStatus::Processing, 'attempts' => 1]);
        app(TranscriptStore::class)->complete($transcript, $result('السلام علیکم آپ کیسے ہیں', 'ur'));

        expect($transcript->refresh()->status)->toBe(TranscriptStatus::Completed)
            ->and(countedRows($transcript)->map(fn (UsageLedgerEntry $r): array => [$r->report_id, $r->billed_ms])->all())->toBe([["final/{$transcript->id}/a1", 60_000], ["final/{$transcript->id}/a2", 0]]);
    });

    it('still stops the second run at the server\'s own limit in US dollars', function () {
        app(SettingsRepository::class)->set('budget.monthly_usd', 0.01);
        azureAnswers(HINDI_LETTERS);
        $transcript = runCounted(countedFinal($this, 'azure_mai', language: 'ur'));

        expect(runCounted($transcript)->meta['kept_first']['reason'])->toBe(TranscriptErrorCode::BudgetExceeded->value)
            ->and(countedRows($transcript))->toHaveCount(1);
    });
});

describe('a run that fails half way', function () {
    it('counts the side Azure answered at its cost, and no minutes of the person', function (?int $second, bool $sides) {
        azureAnswers('Hello there.', $second);
        $transcript = runCounted(countedFinal($this, 'azure_mai', channels: 2, sides: $sides));

        expect($transcript->status)->toBe(TranscriptStatus::Failed);
        $row = countedRows($transcript)->sole();
        expect([$row->report_id, $row->provider, $row->use_case, $row->model, $row->duration_ms, $row->channels, $row->billed_ms, (float) $row->cost_usd, $row->billable])
            ->toBe(["final/{$transcript->id}/a1", 'azure_mai', 'final_transcript', 'MAI-Transcribe-2', 60_000, 1, 0, 0.009, true])
            ->and($row->capture_session_id)->toBe($transcript->capture_session_id)
            ->and($row->workspace_id)->toBe($this->device->workspace_id);
        // The server's month sees the cost; the plan's minutes do not.
        expect(app(UsageSummary::class)->toArray()['cost_usd'])->toBe(0.01)
            ->and(app(PlanLimits::class)->minutesUsed($this->device->workspace_id))->toBe(0.0);
    })->with(['too many requests' => 429, 'an error' => 500, 'a lost connection' => null])->with(['a file for each side' => true, 'one stereo WAV' => false]);

    it('counts the whole run after it as well', function () {
        azureAnswers('Hello there.', 429, 'Hello there.', 'Hi, thanks for calling.');
        $transcript = runCounted(countedFinal($this, 'azure_mai', channels: 2, sides: true));
        app(SettingsRepository::class)->set('routing.final', ['en' => ['azure_mai'], 'ur' => ['azure_mai'], 'ar' => ['azure_mai'], 'auto' => ['azure_mai']]);
        app(FinalTranscriptCoordinator::class)->start($transcript->captureSession, $transcript);
        runCounted($transcript);

        expect([$transcript->error, $transcript->provider])->toBe([null, 'azure_mai'])
            ->and(countedRows($transcript)->map(fn (UsageLedgerEntry $r): array => [$r->channels, $r->billed_ms, (float) $r->cost_usd])->all())->toBe([[1, 0, 0.009], [2, 120_000, 0.018]]);
    });

    it('counts the pieces Gemini answered', function () {
        $transcript = countedFinal($this, 'gemini');
        $transcript->update(['status' => TranscriptStatus::Processing, 'attempts' => 1]);
        $paid = new PaidAudio;
        $paid->part(30_000, 'gemini-4-carbon');
        $paid->part(12_500, 'gemini-4-carbon');
        $row = app(UsageLedger::class)->recordUnfinished($transcript, $paid);

        expect([$row->provider, $row->model, $row->duration_ms, $row->channels, $row->billed_ms])->toBe(['gemini', 'gemini-4-carbon', 42_500, 1, 0])
            ->and((float) $row->cost_usd)->toBe(round(42_500 / 3_600_000 * app(SettingsRepository::class)->priceFor(SttProviderKey::Gemini, SttUseCase::FinalTranscript), 6));
    });

    it('charges nobody for a run with the person\'s own key', function () {
        $transcript = countedFinal($this, 'groq');
        $transcript->update(['meta' => ['own_key' => true], 'attempts' => 1]);
        $paid = new PaidAudio;
        $paid->part(30_000, 'whisper-large-v3');

        expect(app(UsageLedger::class)->recordUnfinished($transcript, $paid))->toBeNull()->and(countedRows($transcript))->toHaveCount(0);
    });

    it('writes nothing when the first request already fails', function () {
        azureAnswers(429);
        $transcript = runCounted(countedFinal($this, 'azure_mai', channels: 2));

        expect($transcript->status)->toBe(TranscriptStatus::Failed)->and(countedRows($transcript))->toHaveCount(0);
    });

    it('keeps the reason of the failure when the ledger cannot be written', function () {
        azureAnswers('Hello there.', 429);
        UsageLedgerEntry::creating(fn () => throw new RuntimeException('ledger down'));
        $transcript = runCounted(countedFinal($this, 'azure_mai', channels: 2));

        expect($transcript->status)->toBe(TranscriptStatus::Failed)->and($transcript->error)->toContain('HTTP 429');
    });
});

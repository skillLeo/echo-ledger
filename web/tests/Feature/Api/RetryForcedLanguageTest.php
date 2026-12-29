<?php

declare(strict_types=1);

use App\Enums\SttProviderKey;
use App\Enums\TranscriptErrorCode;
use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Jobs\TranscribeFinalJob;
use App\Models\Plan;
use App\Models\Transcript;
use App\Models\UsageLedgerEntry;
use App\Models\Workspace;
use App\Services\ChunkedUploadService;
use App\Services\CredentialVault;
use App\Services\Entitlements\Entitlements;
use App\Services\FinalTranscriptCoordinator;
use App\Services\SettingsRepository;
use App\Services\TranscriptStore;
use App\Services\Usage\AiOff;
use App\Stt\Data\NormalizedTranscript;
use App\Stt\Data\Segment;
use App\Stt\SttManager;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Api\Support\Fixtures;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

uses(InteractsWithDeviceApi::class);

/*
 * BW-101: a recording on Auto heard in a language it may not use (or written in Hindi letters) runs once more with its
 * language forced. When that second run stops (the server's monthly limit, the admin's switch), Retry makes the second run
 * only: the first one finished and was counted. The plan's minutes do not stop it, for it takes none (BW-114). BW-102: Automatic keeps the engine of when the recording was made only while
 * the plan allows it, and `meta.route` names the engine that runs.
 */

beforeEach(function () {
    Queue::fake();
    Http::fake();
    [$this->device] = $this->enroll(platform: 'macos');
    foreach (['assemblyai' => 'aai-test-key-1234567890', 'elevenlabs' => 'el-test-key-1234567890', 'groq' => 'gsk_test_key_1234567890'] as $engine => $key) {
        app(CredentialVault::class)->put($engine, 'api_key', $key);
    }
    elevenLabsHearsCustomers();
});

function forcedPlan(object $test, string $key, ?int $minutes = null): void
{
    Workspace::query()->findOrFail($test->device->workspace_id)->forceFill(['plan_id' => Plan::query()->where('key', $key)->value('id'), 'plan_expires_at' => null,
        'trial_ends_at' => null, 'trial_ended_at' => now()->subDay()])->save();
    Plan::query()->where('key', $key)->update(['monthly_minutes' => $minutes]);
    app(Entitlements::class)->forget();
}

/** A call of 10 minutes with two sides on [$engine], sent off as [$jobId]. */
function forcedCall(object $test, string $engine, ?string $jobId, ?string $language = null): Transcript
{
    $session = $test->makeReadySession($test->device, Fixtures::audio(4000), ['language' => $language, 'duration_ms' => 600_000, 'final_provider' => $engine],
        ['channels' => 2, 'duration_ms' => 600_000]);

    return $session->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => $engine, 'status' => TranscriptStatus::Processing, 'language' => $language,
        'attempts' => 1, 'provider_job_id' => $jobId]);
}

function forcedAnswer(string $text, string $detected): NormalizedTranscript
{
    return new NormalizedTranscript('Client: '.$text, [new Segment(2, 'Client', 0, 4000, $text)], $detected, ['billed_audio_ms' => 1_200_000, 'audio_channels' => 2]);
}

/** The server's own limit for the month in US dollars; null takes it away. */
function forcedServerLimit(?float $usd): void
{
    app(SettingsRepository::class)->set('budget.monthly_usd', $usd);
}

/**
 * Runs the queued second run, which a limit stops. The recording is one from before its first text was kept beside that
 * run (HeardAgainKeepsFirstTest): it has none to give back, so it failed and Retry is offered.
 */
function forcedRunStops(Transcript $transcript): Transcript
{
    $transcript->update(['meta' => array_diff_key($transcript->meta ?? [], ['first_result' => true])]);
    (new TranscribeFinalJob($transcript->id))->handle(app(SttManager::class), app(ChunkedUploadService::class), app(TranscriptStore::class));

    return $transcript->refresh();
}

function retried(Transcript $transcript): Transcript
{
    app(FinalTranscriptCoordinator::class)->start($transcript->captureSession()->first(), $transcript, queued: true);

    return $transcript->refresh();
}

it('makes only the second run again on Retry, and counts the first one once', function (string $why, TranscriptErrorCode $code) {
    forcedPlan($this, 'pro', 25);
    $transcript = forcedCall($this, 'assemblyai', 'aai-1');
    app(TranscriptStore::class)->complete($transcript, forcedAnswer('Bonjour, la réunion est demain matin à dix heures.', 'fr'));
    expect($transcript->refresh()->status)->toBe(TranscriptStatus::Pending)->and($transcript->language)->toBe('ur');
    $why === 'switch' ? app(SettingsRepository::class)->set(AiOff::SETTING, [AiOff::TRANSCRIPTION]) : forcedServerLimit(0.01);
    forcedRunStops($transcript);
    expect($transcript->status)->toBe(TranscriptStatus::Failed)->and($transcript->error_code)->toBe($code->value);

    // The limit is up, or the switch is off again: Retry. The plan's 25 minutes stay, 20 of them used.
    forcedServerLimit(null);
    app(SettingsRepository::class)->set(AiOff::SETTING, []);
    retried($transcript);
    expect($transcript->status)->toBe(TranscriptStatus::Pending)
        ->and($transcript->language)->toBe('ur')
        ->and($transcript->provider)->toBe('assemblyai')
        ->and($transcript->meta['forced_language'])->toBe('ur')
        ->and($transcript->meta['forced_reason'])->toBe('not_allowed:fr')
        ->and($transcript->meta['first_detected_language'])->toBe('fr');

    $pushed = Queue::pushed(TranscribeFinalJob::class)->count();
    $transcript->update(['status' => TranscriptStatus::Processing, 'attempts' => 1, 'provider_job_id' => 'aai-2']);
    app(TranscriptStore::class)->complete($transcript, forcedAnswer('میٹنگ کل صبح دس بجے ہے', 'ur'));

    expect($transcript->refresh()->status)->toBe(TranscriptStatus::Completed)
        ->and($transcript->language)->toBe('ur')
        ->and(Queue::pushed(TranscribeFinalJob::class)->count())->toBe($pushed)
        ->and(UsageLedgerEntry::query()->pluck('report_id')->all())->toBe(["final/{$transcript->id}/aai-1", "final/{$transcript->id}/aai-2"])
        ->and(UsageLedgerEntry::query()->pluck('billed_ms')->all())->toBe([1_200_000, 0]);
})->with([
    'the server\'s limit' => ['limit', TranscriptErrorCode::BudgetExceeded],
    'the admin\'s switch' => ['switch', TranscriptErrorCode::TurnedOff],
]);

it('keeps Urdu for a call written in Hindi letters', function () {
    forcedPlan($this, 'pro', 25);
    $transcript = forcedCall($this, 'assemblyai', 'aai-1');
    app(TranscriptStore::class)->complete($transcript, forcedAnswer(str_repeat('नमस्ते आप कैसे हैं ', 5), 'hi'));
    forcedServerLimit(0.01);
    forcedRunStops($transcript->refresh());
    expect($transcript->error_code)->toBe('budget_exceeded');

    expect(retried($transcript)->language)->toBe('ur')->and($transcript->meta['forced_reason'])->toBe('devanagari');
});

it('starts from the beginning when the person chose another language, or the first one is allowed now', function (string $change) {
    forcedPlan($this, 'pro', 25);
    $transcript = forcedCall($this, 'assemblyai', 'aai-1');
    app(TranscriptStore::class)->complete($transcript, forcedAnswer('Bonjour, la réunion est demain matin à dix heures.', 'fr'));
    forcedServerLimit(0.01);
    expect(forcedRunStops($transcript->refresh())->status)->toBe(TranscriptStatus::Failed);

    $change === 'language' ? $transcript->captureSession()->first()->update(['language' => 'en']) : app(SettingsRepository::class)->set('languages.auto_more', ['fr']);

    expect(retried($transcript)->language)->toBe($change === 'language' ? 'en' : null)
        ->and($transcript->meta)->not->toHaveKeys(['forced_language', 'forced_reason', 'first_detected_language']);
})->with(['another language' => 'language', 'allowed now' => 'allowed']);

it('retries any other failed recording as before', function () {
    forcedPlan($this, 'pro');
    $transcript = forcedCall($this, 'assemblyai', 'aai-1');
    app(TranscriptStore::class)->failWith($transcript, TranscriptErrorCode::BudgetExceeded);

    expect(retried($transcript)->language)->toBeNull()->and(array_keys($transcript->meta))->toBe(['route', 'earlier_runs']);
});

it('keeps an engine for Automatic only while the plan allows it, and names the engine that runs', function (string $plan, string $stored, string $runs) {
    forcedPlan($this, $plan);
    $session = $this->makeReadySession($this->device, Fixtures::audio(4000), ['language' => null, 'final_provider' => $stored], ['channels' => 2]);

    expect(app(FinalTranscriptCoordinator::class)->plan($session)['provider'])->toBe(SttProviderKey::from($runs));
    $transcript = app(FinalTranscriptCoordinator::class)->start($session, queued: true)->fresh();

    expect($transcript->provider)->toBe($runs)
        ->and($transcript->meta['route'])->toMatchArray(['used' => $runs, 'language' => null, 'fallback' => false])
        ->and($session->fresh()->final_provider)->toBe($runs);
})->with([
    'Pro after Business: ElevenLabs is not kept' => ['pro', 'elevenlabs', 'groq'],
    'Business keeps ElevenLabs' => ['business', 'elevenlabs', 'elevenlabs'],
    'Pro keeps an engine that is not premium' => ['pro', 'assemblyai', 'assemblyai'],
    'the route\'s own engine' => ['pro', 'groq', 'groq'],
]);

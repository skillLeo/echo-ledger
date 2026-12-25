<?php

declare(strict_types=1);

use App\Enums\SessionStatus;
use App\Enums\TranscriptErrorCode;
use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Jobs\EngineFallbackJob;
use App\Jobs\ShortNoteCheckJob;
use App\Jobs\TranscribeFinalJob;
use App\Models\Plan;
use App\Models\Transcript;
use App\Models\UsageLedgerEntry;
use App\Models\Workspace;
use App\Services\ActivityFeed;
use App\Services\ChunkedUploadService;
use App\Services\CredentialVault;
use App\Services\Entitlements\Entitlements;
use App\Services\SettingsRepository;
use App\Services\TranscriptStore;
use App\Services\Usage\AiOff;
use App\Services\Workspaces\PlanLimits;
use App\Stt\Data\NormalizedTranscript;
use App\Stt\Data\Segment;
use App\Stt\Data\Word;
use App\Stt\LanguageRouter;
use App\Stt\SttManager;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Api\Support\Fixtures;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

uses(InteractsWithDeviceApi::class);

/*
 * A recording on Auto that Whisper finished and whose language has its own engine (Arabic: ElevenLabs) runs there once
 * more. Whisper's run is billed, so it never ends as a failure: a second run that may not start (the server's money, the
 * admin's switch) is not started, and one that stops, whatever stops it, gives Whisper's transcript back, whole and with
 * its times, and nothing is counted twice. Minutes do not stop it: a person pays minutes for one transcript, and Whisper's
 * run took them (UsageLedger::minutesTaken). On every plan: Pro and the trial while the console opens
 * ElevenLabs for Arabic (GT-01), Business always.
 */

beforeEach(function () {
    Queue::fake();
    [$this->device] = $this->enroll(platform: 'macos');
    foreach (['elevenlabs' => 'el-test-key-1234567890', 'groq' => 'gsk_test_key_1234567890', 'soniox' => 'soniox-test-key-123456'] as $engine => $key) {
        app(CredentialVault::class)->put($engine, 'api_key', $key);
    }
    app(SettingsRepository::class)->set('routing.final', LanguageRouter::DEFAULT_FINAL_ROUTES);
});

/** The plans whose Arabic goes to ElevenLabs: the plan of the workspace, and the languages the console opens. */
dataset('second run plans', [
    'Pro, Arabic opened' => ['pro', ['ar']],
    'Pro trial, Arabic opened' => ['trial', ['ar']],
    'Business, nothing opened' => ['business', []],
]);

/** What can keep a second run from starting, with the code it is stopped for. */
dataset('limits', [
    'the server\'s money' => ['server', TranscriptErrorCode::BudgetExceeded],
    'the admin\'s switch' => ['switch', TranscriptErrorCode::TurnedOff],
]);

/** Puts the device's person on [$which], with [$minutes] a month (null: no limit). */
function secondRunPlan(object $test, string $which, array $open, ?int $minutes = null): void
{
    app(SettingsRepository::class)->set('routing.open_premium_for', $open);
    app(SettingsRepository::class)->set('budget.monthly_minutes', null);
    $trial = $which === 'trial';
    Workspace::query()->findOrFail($test->device->workspace_id)->forceFill([
        'plan_id' => Plan::query()->where('key', $trial ? 'free' : $which)->value('id'), 'plan_expires_at' => null,
        'trial_ends_at' => $trial ? now()->addDays(5) : null, 'trial_ended_at' => null,
    ])->save();
    Plan::query()->where('key', $trial ? 'pro' : $which)->update(['monthly_minutes' => $minutes]);
    app(Entitlements::class)->forget();
}

/** A call of 10 minutes with two sides on Auto, sent to Whisper. */
function secondRunCall(object $test, ?string $language = null, string $provider = 'groq'): Transcript
{
    $session = $test->makeReadySession($test->device, Fixtures::audio(4000), ['language' => $language, 'duration_ms' => 600_000, 'final_provider' => $provider],
        ['channels' => 2, 'duration_ms' => 600_000]);

    return $session->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => $provider, 'status' => TranscriptStatus::Pending, 'language' => $language,
        'attempts' => 1, 'meta' => ['route' => ['used' => $provider, 'wanted' => $provider, 'language' => $language, 'fallback' => false]]]);
}

/** Whisper's answer: both sides with their times; it counts 14 minutes, the silences left out. */
function secondRunWhisper(string $language = 'arabic'): NormalizedTranscript
{
    return new NormalizedTranscript("Me: مرحبا كيف حالك\nClient: الحمد لله بخير", [
        new Segment(1, 'Me', 1200, 3400, 'مرحبا كيف حالك', [new Word('مرحبا', 1200, 1900, 0.95), new Word('كيف', 2000, 2500, 0.9), new Word('حالك', 2600, 3400, 0.9)]),
        new Segment(2, 'Client', 4100, 6000, 'الحمد لله بخير', [new Word('الحمد', 4100, 4700, 0.95), new Word('لله', 4800, 5200, 0.9), new Word('بخير', 5300, 6000, 0.9)]),
    ], $language, ['billed_audio_ms' => 14 * 60_000, 'model' => 'whisper-large-v3']);
}

function secondRunStops(string $why): void
{
    match ($why) {
        // Whisper's 14 minutes cost less than 3 cents; ElevenLabs would add more than 7 for 10 minutes of two sides.
        'server' => app(SettingsRepository::class)->set('budget.monthly_usd', 0.05),
        'switch' => app(SettingsRepository::class)->set(AiOff::SETTING, [AiOff::TRANSCRIPTION]),
    };
    app(Entitlements::class)->forget();
}

/** Runs the second engine's job as the queue worker does. */
function secondRunJob(Transcript $transcript): Transcript
{
    (new TranscribeFinalJob($transcript->id))->handle(app(SttManager::class), app(ChunkedUploadService::class), app(TranscriptStore::class));

    return $transcript->refresh();
}

/** The transcript is Whisper's, whole, counted once, and says which engine Arabic wanted and why it did not write it. */
function expectWhisperKept(Transcript $transcript, TranscriptErrorCode $why): void
{
    $transcript->refresh();
    $session = $transcript->captureSession()->first();
    $result = secondRunWhisper();
    $rows = UsageLedgerEntry::query()->where('capture_session_id', $session->id)->get();

    expect($transcript->status)->toBe(TranscriptStatus::Completed)
        ->and($transcript->error_code)->toBeNull()->and($transcript->error)->toBeNull()
        ->and($transcript->provider)->toBe('groq')
        ->and($transcript->language)->toBe('ar')
        ->and($transcript->text)->toBe($result->text)
        ->and($transcript->segments)->toEqual($result->segmentsArray())
        ->and($transcript->completed_at)->not->toBeNull()
        ->and($transcript->provider_job_id)->toBeNull()
        ->and($transcript->meta['model'])->toBe('whisper-large-v3')
        ->and($transcript->meta['detected_language'])->toBe('arabic')
        ->and($transcript->meta['kept_first'])->toBe(['engine' => 'elevenlabs', 'reason' => $why->value])
        ->and($transcript->meta['route'])->toMatchArray(['used' => 'groq', 'wanted' => 'elevenlabs', 'fallback' => true])
        ->and($transcript->meta)->not->toHaveKeys(['first_result', 'first_run', 'rerouted_from', 'own_key'])
        ->and($session->status)->toBe(SessionStatus::Completed)
        ->and($session->final_provider)->toBe('groq')
        // One run was billed, the one people see.
        ->and($rows)->toHaveCount(1)
        ->and($rows[0]->provider)->toBe('groq')
        ->and((int) $rows[0]->billed_ms)->toBe(14 * 60_000);
    Queue::assertNotPushed(EngineFallbackJob::class);
    expect($session->user->notifications()->get()->filter(fn ($n): bool => ActivityFeed::kindOf($n) === 'transcript_failed'))->toBeEmpty();
}

it('keeps Whisper\'s transcript when the second run may not start', function (string $which, array $open, string $why, TranscriptErrorCode $code) {
    secondRunPlan($this, $which, $open);
    $transcript = secondRunCall($this);
    secondRunStops($why);

    app(TranscriptStore::class)->complete($transcript, secondRunWhisper());

    expectWhisperKept($transcript, $code);
    Queue::assertNotPushed(TranscribeFinalJob::class);
})->with('second run plans')->with('limits');

it('sends the call on, also when the plan has no minutes left for a second run', function (string $which, array $open) {
    secondRunPlan($this, $which, $open, 15); // Whisper takes 14 of them; ElevenLabs would need 20 and takes none
    $transcript = secondRunCall($this);

    app(TranscriptStore::class)->complete($transcript, secondRunWhisper());

    expect($transcript->refresh()->status)->toBe(TranscriptStatus::Pending)
        ->and($transcript->provider)->toBe('elevenlabs')
        ->and($transcript->meta['rerouted_from'])->toBe('groq')
        ->and($transcript->meta)->not->toHaveKey('kept_first');
    Queue::assertPushed(TranscribeFinalJob::class, 1);
})->with('second run plans');

it('gives Whisper\'s transcript back when a limit stops the second run after it was sent on', function (string $which, array $open, string $why, TranscriptErrorCode $code) {
    Http::fake();
    secondRunPlan($this, $which, $open);
    $transcript = secondRunCall($this);
    app(TranscriptStore::class)->complete($transcript, secondRunWhisper());
    expect($transcript->refresh()->provider)->toBe('elevenlabs');

    // The server's money went to something else, or the admin turned transcription off, before its job ran.
    secondRunStops($why);
    secondRunJob($transcript);

    expectWhisperKept($transcript, $code);
    Http::assertNothingSent();
})->with('second run plans')->with('limits');

it('gives Whisper\'s transcript back when ElevenLabs does not answer, without a second Whisper run', function (string $which, array $open, string $how, TranscriptErrorCode $code) {
    Http::fake(fn () => match ($how) {
        'refused' => Http::response(['detail' => ['message' => 'Unsupported audio']], 400),
        'down' => Http::response('', 503),
        default => throw new ConnectionException('no route'),
    });
    secondRunPlan($this, $which, $open);
    $transcript = secondRunCall($this);
    app(TranscriptStore::class)->complete($transcript, secondRunWhisper());

    if ($how === 'crashed') {
        // The worker died in the middle of the run: the queue tells the job, nothing else does.
        (new TranscribeFinalJob($transcript->id))->failed(new RuntimeException('Maximum execution time exceeded'));
    } else {
        secondRunJob($transcript);
    }

    expectWhisperKept($transcript, $code);
})->with('second run plans')->with([
    'it refuses the recording' => ['refused', TranscriptErrorCode::ProviderRejected],
    'it is down' => ['down', TranscriptErrorCode::ProviderRejected],
    'it cannot be reached' => ['unreachable', TranscriptErrorCode::ProviderUnreachable],
    'the run crashes' => ['crashed', TranscriptErrorCode::Interrupted],
]);

it('waits for Urdu\'s own engine first, and gives the first transcript back once the wait is over', function () {
    Http::fake(fn () => Http::response('', 503));
    secondRunPlan($this, 'pro', []);
    app(SettingsRepository::class)->set('routing.final', [...LanguageRouter::DEFAULT_FINAL_ROUTES, 'ur' => ['soniox', 'groq']]);
    $transcript = secondRunCall($this);
    app(TranscriptStore::class)->complete($transcript, secondRunWhisper('urdu'));
    expect($transcript->refresh()->provider)->toBe('soniox');

    secondRunJob($transcript);
    expect($transcript->status)->toBe(TranscriptStatus::Pending)->and($transcript->meta['route'])->toHaveKey('retry_at');

    $this->travel(7)->hours();
    secondRunJob($transcript);
    expect($transcript->status)->toBe(TranscriptStatus::Completed)
        ->and($transcript->provider)->toBe('groq')
        ->and($transcript->language)->toBe('ur')
        ->and($transcript->meta['kept_first']['engine'])->toBe('soniox')
        ->and($transcript->meta['route'])->not->toHaveKey('retry_at')
        ->and(UsageLedgerEntry::query()->count())->toBe(1);
});

it('drops the kept result once ElevenLabs has written the transcript', function () {
    Http::fake(['api.elevenlabs.io/v1/speech-to-text' => Http::response([
        'transcription_id' => 'tr_9', 'language_code' => 'ar',
        'transcripts' => [
            ['channel_index' => 0, 'words' => [['text' => 'مرحبا', 'start' => 1.2, 'end' => 1.9, 'type' => 'word']]],
            ['channel_index' => 1, 'words' => [['text' => 'بخير', 'start' => 5.3, 'end' => 6.0, 'type' => 'word']]],
        ],
    ], 200), 'api.elevenlabs.io/v1/speech-to-text/transcripts/*' => Http::response([], 200)]);
    // One minute is left once Whisper's run is counted, and none when its job runs: neither stops it.
    secondRunPlan($this, 'pro', ['ar'], 15);
    $transcript = secondRunCall($this);
    app(TranscriptStore::class)->complete($transcript, secondRunWhisper());
    expect($transcript->refresh()->meta['first_result']['segments'])->toHaveCount(2);
    Plan::query()->where('key', 'pro')->update(['monthly_minutes' => 14]);
    app(Entitlements::class)->forget();

    secondRunJob($transcript);

    expect($transcript->status)->toBe(TranscriptStatus::Completed)
        ->and($transcript->provider)->toBe('elevenlabs')
        ->and($transcript->text)->toBe("Me: مرحبا\nClient: بخير")
        ->and($transcript->meta)->not->toHaveKeys(['first_result', 'kept_first'])
        ->and($transcript->meta['first_run']['provider'])->toBe('groq')
        // Both runs were made and are in the ledger; the person's minutes are taken once, by the first.
        ->and(UsageLedgerEntry::query()->count())->toBe(2)
        ->and(app(PlanLimits::class)->minutesUsed((int) $this->device->workspace_id))->toEqual(14);
});

it('still fails a recording that has no first transcript when the minutes do not fit', function () {
    Http::fake();
    secondRunPlan($this, 'pro', ['ar'], 15);
    $transcript = secondRunCall($this, 'ar', 'elevenlabs');

    secondRunJob($transcript);

    expect($transcript->status)->toBe(TranscriptStatus::Failed)
        ->and($transcript->error_code)->toBe(TranscriptErrorCode::BudgetExceeded->value)
        ->and(UsageLedgerEntry::query()->count())->toBe(0);
    Http::assertNothingSent();
});

it('leaves the second engine\'s transcript as it is when an error of its run comes in after its answer', function () {
    secondRunPlan($this, 'pro', ['ar']);
    $transcript = secondRunCall($this);
    app(TranscriptStore::class)->complete($transcript, secondRunWhisper());
    $transcript->refresh()->update(['attempts' => 1]); // its job began
    $late = Transcript::query()->findOrFail($transcript->id); // read before the answer came
    app(TranscriptStore::class)->complete(Transcript::query()->findOrFail($transcript->id),
        new NormalizedTranscript('Me: مرحبا', [new Segment(1, 'Me', 1200, 1900, 'مرحبا', [new Word('مرحبا', 1200, 1900, 0.95)])], 'ar', []));

    app(TranscriptStore::class)->fail($late, 'Unsupported audio', TranscriptErrorCode::ProviderRejected);

    expect($transcript->refresh()->status)->toBe(TranscriptStatus::Completed)
        ->and($transcript->provider)->toBe('elevenlabs')
        ->and($transcript->text)->toBe('Me: مرحبا')
        ->and($transcript->meta)->not->toHaveKey('kept_first')
        ->and($transcript->captureSession()->first()->final_provider)->toBe('elevenlabs')
        ->and(UsageLedgerEntry::query()->count())->toBe(2);
});

it('takes no minutes for a first run that was stopped while its engine finished', function () {
    secondRunPlan($this, 'pro', ['ar']);
    $transcript = secondRunCall($this);
    Transcript::query()->whereKey($transcript->id)->delete();

    app(TranscriptStore::class)->complete($transcript, secondRunWhisper());

    expect((int) UsageLedgerEntry::query()->sole()->billed_ms)->toBe(0);
    Queue::assertNotPushed(TranscribeFinalJob::class);
});

it('asks no engine about the transcript given back while its row is held', function () {
    secondRunPlan($this, 'business', []);
    $session = $this->makeReadySession($this->device, Fixtures::audio(4000), ['language' => null, 'duration_ms' => 20_000, 'final_provider' => 'groq'], ['channels' => 2, 'duration_ms' => 20_000]);
    $transcript = $session->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'groq', 'status' => TranscriptStatus::Pending, 'attempts' => 1, 'meta' => []]);
    app(TranscriptStore::class)->complete($transcript, secondRunWhisper());
    Http::fake(fn () => Http::response(['detail' => ['message' => 'Unsupported audio']], 400));
    $open = [];
    Event::listen(JobProcessing::class, function (JobProcessing $event) use (&$open): void {
        $open[$event->job->resolveName()] = DB::transactionLevel();
    });
    $before = DB::transactionLevel();
    Queue::fakeExcept([ShortNoteCheckJob::class]);

    secondRunJob($transcript->refresh());

    expect($transcript->status)->toBe(TranscriptStatus::Completed)->and($transcript->provider)->toBe('groq')
        ->and($open)->toBe([ShortNoteCheckJob::class => $before]);
});

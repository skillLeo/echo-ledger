<?php

declare(strict_types=1);

use App\Enums\RetranscribeStatus;
use App\Enums\SttProviderKey;
use App\Enums\TranscriptErrorCode;
use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Jobs\EngineFallbackJob;
use App\Jobs\TranscribeFinalJob;
use App\Models\CaptureSession;
use App\Models\Plan;
use App\Models\RetranscribeJob;
use App\Models\Transcript;
use App\Models\Workspace;
use App\Services\CredentialVault;
use App\Services\Retranscriber;
use App\Services\TranscriptImprover;
use App\Services\TranscriptStore;
use App\Stt\Data\NormalizedTranscript;
use App\Stt\Data\Segment;
use App\Stt\LanguageRouter;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\QueryException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Api\Support\Fixtures;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

uses(InteractsWithDeviceApi::class);

/*
 * Improve a transcript (2.1, RTX-01; docs/API.md "Improve a transcript"): one job per recording, its state and progress
 * for the apps, the recording's own language unless the person picks one (never English by itself), the transcript it
 * replaces kept 30 days as a version to switch back to, and no transcript text in the logs.
 */

beforeEach(function () {
    [$this->device, $this->token] = $this->enroll(platform: 'android');
    foreach (['assemblyai', 'elevenlabs'] as $p) {
        app(CredentialVault::class)->put($p, 'api_key', $p.'_test_key_1234567890');
    }
    elevenLabsHearsCustomers();
});

const URDU_LINE = 'میں کل invoice بھیج دوں گا';

/**
 * A recording with a finished transcript; [$language] is the recording's own (null = Auto). [$artifact]: its audio file
 * (a call's two channels of one minute by default).
 *
 * @param  array<string, mixed>  $artifact
 */
function improvable(object $test, ?string $language, string $transcriptLanguage = 'ur', int $durationMs = 150_000, array $artifact = []): CaptureSession
{
    $session = $test->makeReadySession($test->device, Fixtures::audio(4000), ['language' => $language, 'status' => 'completed', 'duration_ms' => $durationMs], $artifact);
    $session->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'groq', 'status' => TranscriptStatus::Completed,
        'language' => $transcriptLanguage, 'text' => 'Me: '.URDU_LINE, 'completed_at' => now()->subHour(),
        'segments' => [['channel' => 1, 'speaker' => 'Me', 'start_ms' => 0, 'end_ms' => 1000, 'text' => URDU_LINE]]]);

    return $session;
}

/** How many times the recording's person was told its transcript is ready (one Activity item, counted up each time). */
function readyCount(object $test, CaptureSession $session): int
{
    return (int) $test->device->user->notifications()->where('dedupe_key', 'transcript_ready:'.$session->id)->value('repeat_count');
}

/** The run of the job finishes with [$text]. */
function finishRun(string $runId, string $text = 'Me: میں کل انوائس بھیج دوں گا', string $language = 'ur'): void
{
    $run = Transcript::query()->findOrFail($runId);
    $run->update(['status' => TranscriptStatus::Processing]);
    app(TranscriptStore::class)->complete($run, new NormalizedTranscript($text, [new Segment(1, 'Me', 0, 1000, trim(substr($text, 4)))], $language));
}

it('improves in the recording\'s own language, never English by itself', function () {
    Queue::fake();
    $this->asToken($this->token);
    // An Urdu call whose quick transcript an engine labelled English: the recording's own language (Urdu) is used.
    $urdu = improvable($this, 'ur', transcriptLanguage: 'en');
    $job = $this->postJson("/api/sessions/{$urdu->id}/improve", [])->assertStatus(202)->json('job');
    expect($job['language'])->toBe('ur')
        ->and($job['status'])->toBe('waiting')
        ->and($job['progress'])->toBe(0)
        // As the usage ledger bills it: the audio's length (4 s, so 1 minute) times its two channels.
        ->and($job['minutes'])->toBe(2)
        ->and(Transcript::query()->find($job['transcript_id'])->language)->toBe('ur')
        ->and($urdu->fresh()->language)->toBe('ur');

    // A recording on Auto stays on Auto, whatever its transcript says.
    $auto = improvable($this, null, transcriptLanguage: 'en');
    $job = $this->postJson("/api/sessions/{$auto->id}/improve", [])->assertStatus(202)->json('job');
    expect($job['language'])->toBeNull()
        ->and(Transcript::query()->find($job['transcript_id'])->language)->toBeNull()
        ->and($auto->fresh()->language)->toBeNull();
});

it('uses the language the person picks, and Auto when they pick it', function () {
    Queue::fake();
    $this->asToken($this->token);
    $session = improvable($this, 'ur');
    $job = $this->postJson("/api/sessions/{$session->id}/improve", ['language' => 'auto', 'speakers' => 2])->assertStatus(202)->json('job');
    expect($job['language'])->toBeNull()->and($job['speakers'])->toBe(2)
        ->and(Transcript::query()->find($job['transcript_id'])->meta['speakers'])->toBe(2);

    $other = improvable($this, null);
    $job = $this->postJson("/api/sessions/{$other->id}/improve", ['language' => 'en', 'speakers' => 'auto'])->assertStatus(202)->json('job');
    expect($job['language'])->toBe('en')->and($job['speakers'])->toBeNull();
    $this->postJson("/api/sessions/{$other->id}/improve", ['speakers' => 7])->assertStatus(422);
});

it('runs one job per recording: a second tap returns the running job', function () {
    Queue::fake();
    $this->asToken($this->token);
    $session = improvable($this, 'ur');

    $first = $this->postJson("/api/sessions/{$session->id}/improve", [])->assertStatus(202)->json('job');
    $second = $this->postJson("/api/sessions/{$session->id}/improve", ['language' => 'en'])->assertStatus(200)->json('job');
    // The older Re-transcribe as answers with the same run too.
    $legacy = $this->postJson("/api/sessions/{$session->id}/retranscribe", ['language' => 'ur'])->assertStatus(202);

    expect($second['id'])->toBe($first['id'])
        ->and($second['language'])->toBe('ur')
        ->and($legacy->json('job.id'))->toBe($first['id'])
        ->and($legacy->json('transcript.id'))->toBe($first['transcript_id'])
        ->and($session->transcripts()->where('kind', 'alternate')->count())->toBe(1);
    Queue::assertPushed(TranscribeFinalJob::class, 1);
});

it('starts at most three a day for one recording, however they end, and says so in a plain sentence', function () {
    Queue::fake();
    $this->asToken($this->token);
    $session = improvable($this, 'ur');
    $stopped = fn () => $this->deleteJson("/api/sessions/{$session->id}/improve")->assertOk();
    foreach ([1, 2] as $_) {
        $this->postJson("/api/sessions/{$session->id}/improve", [])->assertStatus(202);
        $stopped();
    }
    finishRun($this->postJson("/api/sessions/{$session->id}/improve", [])->assertStatus(202)->json('job.transcript_id'));

    foreach (['improve' => [], 'retranscribe' => ['language' => 'en']] as $address => $body) {
        $this->postJson("/api/sessions/{$session->id}/{$address}", $body)->assertStatus(409)->assertJsonPath('code', 'improved_often')
            ->assertJsonPath('message', 'You can improve a recording 3 times a day. Try again tomorrow.');
    }
    // Nothing of the refused start stays: no run, and the recording's own language.
    expect($session->transcripts()->where('kind', 'alternate')->count())->toBe(0)->and($session->fresh()->language)->toBe('ur');
    // Another recording has its own three, and this one has them again a day later.
    $other = improvable($this, 'ur');
    $this->postJson("/api/sessions/{$other->id}/improve", [])->assertStatus(202);
    $this->travel(25)->hours();
    $this->postJson("/api/sessions/{$session->id}/improve", [])->assertStatus(202);
});

it('counts a run whose version was removed while it ran: it was stopped, it did not fail', function () {
    Queue::fake();
    $this->asToken($this->token);
    $session = improvable($this, 'ur');
    foreach (range(1, 3) as $_) {
        $run = Transcript::query()->findOrFail($this->postJson("/api/sessions/{$session->id}/improve", [])->assertStatus(202)->json('job.transcript_id'));
        app(Retranscriber::class)->discard($run);
        expect($this->getJson("/api/sessions/{$session->id}/improve")->json('job.status'))->toBe('cancelled');
    }

    $this->postJson("/api/sessions/{$session->id}/improve", [])->assertStatus(409)->assertJsonPath('code', 'improved_often');
});

it('does not count a run that failed, nor stands in the way of a first transcript', function () {
    Queue::fake();
    $this->asToken($this->token);
    $session = improvable($this, 'ur');
    foreach (range(1, 4) as $_) {
        $run = Transcript::query()->findOrFail($this->postJson("/api/sessions/{$session->id}/improve", [])->assertStatus(202)->json('job.transcript_id'));
        app(TranscriptStore::class)->failWith($run, TranscriptErrorCode::NoAudio);
        expect($this->getJson("/api/sessions/{$session->id}/improve")->json('job.status'))->toBe('failed');
    }

    $first = improvable($this, 'ur');
    foreach (range(1, 3) as $_) {
        RetranscribeJob::query()->create(['capture_session_id' => $first->id, 'user_id' => $first->user_id, 'status' => 'done', 'progress' => 100, 'started_at' => now()]);
    }
    $first->finalTranscript->update(['status' => TranscriptStatus::Failed, 'error_code' => TranscriptErrorCode::Interrupted->value]);
    $this->postJson("/api/sessions/{$first->id}/improve", [])->assertStatus(202);
});

it('says waiting, running with a percent, then done, and the better transcript replaces the quick one', function () {
    Queue::fake();
    $this->asToken($this->token);
    $session = improvable($this, 'ur', durationMs: 600_000);
    $quickId = $session->finalTranscript->id;
    $job = $this->postJson("/api/sessions/{$session->id}/improve", [])->assertStatus(202)->json('job');
    expect($this->getJson("/api/sessions/{$session->id}/improve")->assertOk()->json('job.status'))->toBe('waiting');

    // The engine took it: running, and the percent moves with the time it usually takes.
    Transcript::query()->whereKey($job['transcript_id'])->update(['status' => TranscriptStatus::Processing->value, 'attempt_started_at' => now()->subSeconds(30)]);
    $running = $this->getJson("/api/sessions/{$session->id}/improve")->assertOk()->json('job');
    expect($running['status'])->toBe('running')->and($running['progress'])->toBeGreaterThanOrEqual(5)->toBeLessThanOrEqual(95);
    $this->travel(60)->seconds();
    $later = $this->getJson("/api/sessions/{$session->id}/improve")->json('job.progress');
    expect($later)->toBeGreaterThan($running['progress'])->toBeLessThanOrEqual(95);
    // The current transcript is still the quick one while it runs.
    expect($session->fresh()->finalTranscript->id)->toBe($quickId);

    finishRun($job['transcript_id']);

    $done = $this->getJson("/api/sessions/{$session->id}")->assertOk()->json('improve.job');
    expect($done['status'])->toBe('done')->and($done['progress'])->toBe(100)->and($done['finished_at'])->not->toBeNull()
        ->and($session->fresh()->finalTranscript->id)->toBe($job['transcript_id']);
});

it('fails loudly and keeps the current transcript, and Try again starts a new job', function () {
    Queue::fake();
    $this->asToken($this->token);
    $session = improvable($this, 'ur');
    $quickId = $session->finalTranscript->id;
    $job = $this->postJson("/api/sessions/{$session->id}/improve", [])->json('job');

    app(TranscriptStore::class)->failWith(Transcript::query()->findOrFail($job['transcript_id']), TranscriptErrorCode::ProviderUnreachable);

    $failed = $this->getJson("/api/sessions/{$session->id}/improve")->assertOk()->json('job');
    expect($failed['status'])->toBe('failed')->and($failed['error_code'])->toBe('provider_unreachable')
        ->and($session->fresh()->finalTranscript->id)->toBe($quickId)
        ->and($session->fresh()->finalTranscript->text)->toBe('Me: '.URDU_LINE);

    $again = $this->postJson("/api/sessions/{$session->id}/improve", [])->assertStatus(202)->json('job');
    expect($again['id'])->not->toBe($failed['id'])->and($again['status'])->toBe('waiting');
});

it('says failed when the run is gone or crashed, instead of running for ever', function () {
    Queue::fake();
    $this->asToken($this->token);
    $session = improvable($this, 'ur');
    $job = $this->postJson("/api/sessions/{$session->id}/improve", [])->json('job');

    (new TranscribeFinalJob($job['transcript_id']))->failed(new RuntimeException('worker lost'));

    expect($this->getJson("/api/sessions/{$session->id}/improve")->json('job'))
        ->status->toBe('failed')->error_code->toBe('interrupted');
});

it('keeps the replaced transcript 30 days as a version to switch back to, then removes it', function () {
    Queue::fake();
    $this->asToken($this->token);
    $session = improvable($this, 'ur');
    $quickId = $session->finalTranscript->id;
    $job = $this->postJson("/api/sessions/{$session->id}/improve", [])->json('job');
    finishRun($job['transcript_id']);

    $versions = $this->getJson("/api/sessions/{$session->id}/versions")->assertOk()->json('versions');
    expect(collect($versions)->pluck('transcript_id')->all())->toBe([$job['transcript_id'], $quickId])
        ->and($versions[0]['current'])->toBeTrue()->and($versions[0]['kept_until'])->toBeNull()
        ->and($versions[1]['current'])->toBeFalse()
        ->and(abs(now()->addDays(30)->diffInMinutes($versions[1]['kept_until'])))->toBeLessThan(2)
        ->and(Transcript::query()->find($quickId)->kind)->toBe(TranscriptKind::Previous);
    // Older apps still see it as the other version.
    expect($this->getJson("/api/sessions/{$session->id}")->json('transcript.alternate_transcript_id'))->toBe($quickId);

    // Switch back: the quick one is the transcript again, the better one is kept as a version.
    $after = $this->postJson("/api/sessions/{$session->id}/versions/{$quickId}/use")->assertOk()->json('versions');
    expect($after[0]['transcript_id'])->toBe($quickId)->and($after[0]['current'])->toBeTrue()
        ->and($after[1]['transcript_id'])->toBe($job['transcript_id'])
        ->and($session->fresh()->finalTranscript->id)->toBe($quickId);

    // 29 days on it is still there; after 30 it goes.
    $this->travel(29)->days();
    $this->artisan('transcripts:prune-versions')->assertSuccessful();
    expect(Transcript::query()->find($job['transcript_id']))->not->toBeNull();
    $this->travel(2)->days();
    $this->artisan('transcripts:prune-versions')->assertSuccessful();
    expect(Transcript::query()->find($job['transcript_id']))->toBeNull()
        ->and($session->fresh()->finalTranscript->id)->toBe($quickId);
    $this->postJson("/api/sessions/{$session->id}/versions/{$job['transcript_id']}/use")->assertStatus(404);
});

it('keeps the earlier version through the next Improve, and switches versions only when nothing runs', function () {
    Queue::fake();
    $this->asToken($this->token);
    $session = improvable($this, 'ur');
    $quickId = $session->finalTranscript->id;
    $first = $this->postJson("/api/sessions/{$session->id}/improve", [])->json('job');
    finishRun($first['transcript_id']);

    $second = $this->postJson("/api/sessions/{$session->id}/improve", ['language' => 'auto'])->assertStatus(202)->json('job');
    expect(Transcript::query()->find($quickId))->not->toBeNull();
    $this->postJson("/api/sessions/{$session->id}/versions/{$quickId}/use")->assertStatus(409)->assertJsonPath('code', 'busy');
    // A version list while it runs leaves the run out.
    expect(collect($this->getJson("/api/sessions/{$session->id}/versions")->json('versions'))->pluck('transcript_id'))
        ->not->toContain($second['transcript_id']);
});

it('stops a job: the run goes, the transcript stays as it was', function () {
    Queue::fake();
    $this->asToken($this->token);
    $session = improvable($this, 'ur');
    $quickId = $session->finalTranscript->id;
    $job = $this->postJson("/api/sessions/{$session->id}/improve", [])->json('job');

    $cancelled = $this->deleteJson("/api/sessions/{$session->id}/improve")->assertOk()->json('job');

    expect($cancelled['status'])->toBe('cancelled')
        ->and(Transcript::query()->find($job['transcript_id']))->toBeNull()
        ->and($session->fresh()->finalTranscript->id)->toBe($quickId);
    $this->deleteJson("/api/sessions/{$session->id}/improve")->assertStatus(409)->assertJsonPath('code', 'not_running');
    expect($this->getJson("/api/sessions/{$session->id}/improve")->json('job.status'))->toBe('cancelled');
});

it('answers only for the person\'s own recording', function () {
    Queue::fake();
    $session = improvable($this, 'ur');
    [, $stranger] = $this->enroll(platform: 'android');
    $this->asToken($stranger);

    $this->postJson("/api/sessions/{$session->id}/improve", [])->assertStatus(404);
    $this->getJson("/api/sessions/{$session->id}/improve")->assertStatus(404);
    $this->getJson("/api/sessions/{$session->id}/versions")->assertStatus(404);
    Queue::assertNothingPushed();
});

it('runs the engine for real and finishes, with no transcript text in the logs', function () {
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $e) use (&$logged): void {
        $logged[] = $e->message.' '.json_encode($e->context, JSON_UNESCAPED_UNICODE);
    });
    $this->asToken($this->token);
    $session = improvable($this, 'ur');
    // The engine for Urdu here (ElevenLabs, Groq has no key) answers at once.
    Http::fake(['api.elevenlabs.io/*' => Http::response([
        'language_code' => 'urd', 'text' => 'میں کل انوائس بھیج دوں گا',
        'words' => [['text' => 'میں', 'start' => 0.0, 'end' => 0.4, 'type' => 'word'], ['text' => 'کل', 'start' => 0.5, 'end' => 0.8, 'type' => 'word']],
        'transcription_id' => 'tr_1',
    ]), '*' => Http::response([], 200)]);

    $job = $this->postJson("/api/sessions/{$session->id}/improve", [])->assertStatus(202)->json('job');

    $now = $this->getJson("/api/sessions/{$session->id}/improve")->json('job');
    expect($now['status'])->toBe('done')
        ->and($session->fresh()->finalTranscript->id)->toBe($job['transcript_id']);
    foreach ($logged as $line) {
        expect($line)->not->toContain('میں')->not->toContain('invoice');
    }
});

it('tells the apps what an Improve would use, as the ledger bills it, and whether Speakers is used', function () {
    Queue::fake();
    $this->asToken($this->token);
    // A call of 2.5 minutes on two channels: 3 minutes × 2. Its channels already tell its sides apart: no Speakers.
    $call = improvable($this, 'ur', artifact: ['duration_ms' => 150_000]);
    $this->getJson("/api/sessions/{$call->id}/improve")->assertOk()
        ->assertExactJson(['job' => null, 'estimate_minutes' => 6, 'speakers_supported' => false]);

    // An English note on one channel goes to AssemblyAI, which is told them; the session carries the same block.
    $note = improvable($this, 'en', transcriptLanguage: 'en', artifact: ['channels' => 1, 'duration_ms' => 150_000]);
    expect($this->getJson("/api/sessions/{$note->id}")->assertOk()->json('improve'))
        ->toBe(['job' => null, 'estimate_minutes' => 3, 'speakers_supported' => true]);
    // An Urdu note on one channel: its engine (ElevenLabs here) tells speakers apart too since 2.0.0-ag (REC-02).
    $urduNote = improvable($this, 'ur', artifact: ['channels' => 1, 'duration_ms' => 150_000]);
    $this->getJson("/api/sessions/{$urduNote->id}/improve")->assertOk()
        ->assertExactJson(['job' => null, 'estimate_minutes' => 3, 'speakers_supported' => true]);
    $job = $this->postJson("/api/sessions/{$note->id}/improve", [])->assertStatus(202)->json('job');
    expect($job['minutes'])->toBe(3)
        ->and($this->getJson("/api/sessions/{$note->id}/improve")->json('job.id'))->toBe($job['id']);
    // Whisper on Groq does not tell speakers apart: a one-channel note it writes has no Speakers.
    app(CredentialVault::class)->put('groq', 'api_key', 'gsk_test_key_1234567890');
    $groqNote = improvable($this, 'en', transcriptLanguage: 'en', artifact: ['channels' => 1, 'duration_ms' => 150_000]);
    $this->getJson("/api/sessions/{$groqNote->id}/improve")->assertOk()
        ->assertExactJson(['job' => null, 'estimate_minutes' => 3, 'speakers_supported' => false]);

    // The Free plan, where the person's own key transcribes (as before the launch's values), bills nothing: no
    // estimate, and the apps hide the line.
    freeOnOwnKey();
    Workspace::query()->whereKey($this->device->workspace_id)->update(['plan_id' => Plan::free()->id]);
    $this->device->user->forceFill(['entitlement_overrides' => ['limits' => ['trial_minutes' => 0]]])->save();
    expect($this->getJson("/api/sessions/{$call->id}/improve")->assertOk()->json('estimate_minutes'))->toBeNull();
});

it('answers busy while another start, stop or switch of the same recording is under way', function () {
    Queue::fake();
    $this->asToken($this->token);
    $session = improvable($this, 'ur');
    $quickId = $session->finalTranscript->id;
    $first = $this->postJson("/api/sessions/{$session->id}/improve", [])->assertStatus(202)->json('job');
    finishRun($first['transcript_id']);

    TranscriptImprover::$lockWaitSeconds = 0;
    $lock = Cache::lock('retranscribe:'.$session->id, 30);
    expect($lock->get())->toBeTrue();
    try {
        $this->postJson("/api/sessions/{$session->id}/improve", [])->assertStatus(409)->assertJsonPath('code', 'busy');
        $this->deleteJson("/api/sessions/{$session->id}/improve")->assertStatus(409)->assertJsonPath('code', 'busy');
        $this->postJson("/api/sessions/{$session->id}/versions/{$quickId}/use")->assertStatus(409)->assertJsonPath('code', 'busy');
    } finally {
        $lock->release();
        TranscriptImprover::$lockWaitSeconds = 10;
    }
    // Its turn over, the switch goes through.
    $this->postJson("/api/sessions/{$session->id}/versions/{$quickId}/use")->assertOk();
    expect($session->fresh()->finalTranscript->id)->toBe($quickId);
});

it('never leaves a recording without its transcript when a stop and the run\'s end cross', function () {
    Queue::fake();
    $this->asToken($this->token);
    // The run ended first: there is nothing to stop, and the better transcript is the recording's.
    $first = improvable($this, 'ur');
    $firstQuickId = $first->finalTranscript->id;
    $job = $this->postJson("/api/sessions/{$first->id}/improve", [])->json('job');
    finishRun($job['transcript_id']);
    $this->deleteJson("/api/sessions/{$first->id}/improve")->assertStatus(409)->assertJsonPath('code', 'not_running');
    expect($this->getJson("/api/sessions/{$first->id}/improve")->json('job.status'))->toBe('done')
        ->and($first->fresh()->finalTranscript->id)->toBe($job['transcript_id'])
        ->and($first->transcripts()->where('kind', TranscriptKind::Previous->value)->pluck('id')->all())->toBe([$firstQuickId]);

    // The stop came first: the engine's answer arriving after it stores nothing, and the quick transcript stays.
    $second = improvable($this, 'ur');
    $quickId = $second->finalTranscript->id;
    $job = $this->postJson("/api/sessions/{$second->id}/improve", [])->json('job');
    $run = Transcript::query()->findOrFail($job['transcript_id']);
    $run->update(['status' => TranscriptStatus::Processing]);
    $this->deleteJson("/api/sessions/{$second->id}/improve")->assertOk()->assertJsonPath('job.status', 'cancelled');

    app(TranscriptStore::class)->complete($run, new NormalizedTranscript('Me: late words', [new Segment(1, 'Me', 0, 1000, 'late words')], 'ur'));
    $run->status = TranscriptStatus::Completed;
    expect(app(Retranscriber::class)->choose($run))->toBeFalse();

    $final = $second->fresh()->finalTranscript;
    expect($final->id)->toBe($quickId)
        ->and($final->text)->toBe('Me: '.URDU_LINE)
        ->and(Transcript::query()->find($job['transcript_id']))->toBeNull()
        ->and($second->transcripts()->where('kind', TranscriptKind::Previous->value)->count())->toBe(0)
        ->and($this->getJson("/api/sessions/{$second->id}/improve")->json('job.status'))->toBe('cancelled');
});

it('tells the person when an Improve is done or failed, in Activity and its notification', function () {
    Queue::fake();
    $this->asToken($this->token);
    $done = improvable($this, 'ur');
    $failed = improvable($this, 'ur');
    $readyBefore = readyCount($this, $done);
    // Later than the quick transcripts' own items: Activity goes by the second, and two in one second have no order.
    $this->travel(1)->minutes();
    $doneJob = $this->postJson("/api/sessions/{$done->id}/improve", [])->json('job');
    $failedJob = $this->postJson("/api/sessions/{$failed->id}/improve", [])->json('job');

    finishRun($doneJob['transcript_id']);
    app(TranscriptStore::class)->failWith(Transcript::query()->findOrFail($failedJob['transcript_id']), TranscriptErrorCode::ProviderUnreachable);

    $items = collect($this->getJson('/api/activity?limit=100')->assertOk()->json('data'));
    // Newest first: each recording's newest item is its Improve's end.
    expect($items->firstWhere('session_id', $done->id)['kind'])->toBe('transcript_ready')
        // Told once by the Improve (the quick transcript's own item counted before it).
        ->and(readyCount($this, $done))->toBe($readyBefore + 1)
        ->and($items->firstWhere('session_id', $failed->id)['kind'])->toBe('transcript_failed')
        ->and($items->firstWhere('session_id', $failed->id)['body'])->not->toContain('ElevenLabs');
});

it('runs on while a failed final transcript goes to the next engine, and fails once none is left', function () {
    Queue::fake();
    $this->asToken($this->token);
    // A recording whose only transcript failed: the Improve runs as its final transcript.
    $session = $this->makeReadySession($this->device, Fixtures::audio(4000), ['language' => 'en', 'status' => 'failed']);
    $session->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'assemblyai', 'status' => TranscriptStatus::Failed,
        'language' => 'en', 'error_code' => TranscriptErrorCode::ProviderRejected->value]);
    $job = $this->postJson("/api/sessions/{$session->id}/improve", [])->assertStatus(202)->json('job');
    $run = Transcript::query()->findOrFail($job['transcript_id']);
    expect($run->kind)->toBe(TranscriptKind::Final);

    app(TranscriptStore::class)->failWith($run, TranscriptErrorCode::ProviderUnreachable);
    Queue::assertPushed(EngineFallbackJob::class);
    expect($this->getJson("/api/sessions/{$session->id}/improve")->json('job.status'))->toBe('running');

    // Every engine was tried: the fallback gives up, and so does the job.
    $run->refresh();
    $run->update(['meta' => [...($run->meta ?? []), 'route' => ['tried' => array_map(fn (SttProviderKey $k): array => ['engine' => $k->value], SttProviderKey::cases())]]]);
    (new EngineFallbackJob($run->id))->handle(app(LanguageRouter::class));
    expect($this->getJson("/api/sessions/{$session->id}/improve")->json('job'))
        ->status->toBe('failed')->error_code->toBe('provider_unreachable');
});

it('leaves the second version as it was when a start is refused', function () {
    Queue::fake();
    $this->asToken($this->token);
    $session = improvable($this, 'ur');
    $second = $session->transcripts()->create(['kind' => TranscriptKind::Alternate, 'provider' => 'elevenlabs', 'status' => TranscriptStatus::Completed,
        'language' => 'ur', 'text' => 'Me: second', 'completed_at' => now()]);
    $session->recordings()->where('role', 'primary')->update(['upload_status' => 'failed']);

    $this->postJson("/api/sessions/{$session->id}/improve", [])->assertStatus(409)->assertJsonPath('code', 'cannot_retranscribe');
    expect($second->fresh()->kind)->toBe(TranscriptKind::Alternate)
        ->and($second->fresh()->meta['kept_until'] ?? null)->toBeNull();
});

it('answers a database error as a server error, never as a refusal with its SQL', function () {
    Queue::fake();
    $this->asToken($this->token);
    $session = improvable($this, 'ur');
    // The jobs' table answers with an error (no DDL here: MySQL would not roll it back after the test).
    DB::connection()->beforeExecuting(function (string $query): void {
        if (str_contains($query, 'retranscribe_jobs')) {
            throw new QueryException(DB::getDefaultConnection(), $query, [], new PDOException('no such table: retranscribe_jobs'));
        }
    });

    $response = $this->postJson("/api/sessions/{$session->id}/improve", []);
    expect($response->status())->toBe(500)
        ->and($response->json('code'))->toBe('server_error')
        ->and($response->getContent())->not->toContain('retranscribe_jobs');
});

it('keeps the job running until the better transcript has replaced the quick one, and says it is ready once', function () {
    Queue::fake();
    $this->asToken($this->token);
    $session = improvable($this, 'ur');
    $quickId = $session->finalTranscript->id;
    $readyBefore = readyCount($this, $session);
    $job = $this->postJson("/api/sessions/{$session->id}/improve", [])->json('job');
    // The run's row says finished first (its own commit), then it replaces the transcript: what the apps see in between.
    $seen = null;
    Event::listen(TransactionCommitted::class, function () use (&$seen, $job, $session, $quickId): void {
        $run = Transcript::query()->find($job['transcript_id']);
        if ($seen !== null || $run?->status !== TranscriptStatus::Completed || $run->kind !== TranscriptKind::Alternate) {
            return;
        }
        $seen = [];
        $seen['job'] = $this->getJson("/api/sessions/{$session->id}/improve")->assertOk()->json('job');
        $seen['stop'] = $this->deleteJson("/api/sessions/{$session->id}/improve")->assertStatus(409)->json('code');
        $seen['switch'] = $this->postJson("/api/sessions/{$session->id}/versions/{$quickId}/use")->assertStatus(409)->json('code');
        $seen['final'] = $session->fresh()->finalTranscript->id;
    });

    finishRun($job['transcript_id']);

    expect($seen['job']['status'])->toBe('running')->and($seen['job']['progress'])->toBe(99)
        ->and($seen['stop'])->toBe('not_running')
        ->and($seen['switch'])->toBe('busy')
        ->and($seen['final'])->toBe($quickId);
    $done = $this->getJson("/api/sessions/{$session->id}/improve")->json('job');
    expect($done['status'])->toBe('done')->and($done['progress'])->toBe(100)
        ->and($session->fresh()->finalTranscript->id)->toBe($job['transcript_id'])
        ->and($session->transcripts()->where('kind', TranscriptKind::Previous->value)->pluck('id')->all())->toBe([$quickId])
        ->and($session->transcripts()->where('kind', TranscriptKind::Final->value)->count())->toBe(1)
        ->and(readyCount($this, $session))->toBe($readyBefore + 1);
});

it('finishes a job whose run finished but was never settled, two minutes on, and says it is ready once', function () {
    Queue::fake();
    $this->asToken($this->token);
    $session = improvable($this, 'ur');
    $quickId = $session->finalTranscript->id;
    $readyBefore = readyCount($this, $session);
    $job = $this->postJson("/api/sessions/{$session->id}/improve", [])->json('job');
    // The process finishing it stopped right after the row said finished: no swap, no settle.
    Transcript::query()->whereKey($job['transcript_id'])->update(['status' => TranscriptStatus::Completed->value, 'text' => 'Me: better', 'completed_at' => now()]);
    expect($this->getJson("/api/sessions/{$session->id}/improve")->json('job'))->status->toBe('running')->progress->toBe(99)
        ->and($session->fresh()->finalTranscript->id)->toBe($quickId);

    $this->travel(TranscriptImprover::SETTLE_AFTER_SECONDS + 1)->seconds();

    expect($this->getJson("/api/sessions/{$session->id}/improve")->json('job'))->status->toBe('done')->progress->toBe(100)
        ->and($session->fresh()->finalTranscript->id)->toBe($job['transcript_id'])
        ->and(Transcript::query()->find($quickId)->kind)->toBe(TranscriptKind::Previous);
    $this->getJson("/api/sessions/{$session->id}/improve")->assertOk();
    expect(readyCount($this, $session))->toBe($readyBefore + 1);
});

it('ends a job whose failed final transcript will not go to another engine', function () {
    Queue::fake();
    $this->asToken($this->token);
    $session = $this->makeReadySession($this->device, Fixtures::audio(4000), ['language' => 'en', 'status' => 'failed']);
    $session->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'assemblyai', 'status' => TranscriptStatus::Failed,
        'language' => 'en', 'error_code' => TranscriptErrorCode::ProviderRejected->value]);
    $job = $this->postJson("/api/sessions/{$session->id}/improve", [])->assertStatus(202)->json('job');
    $run = Transcript::query()->findOrFail($job['transcript_id']);
    app(TranscriptStore::class)->failWith($run, TranscriptErrorCode::ProviderUnreachable);
    expect($this->getJson("/api/sessions/{$session->id}/improve")->json('job.status'))->toBe('running');

    // The recording was deleted before the next engine was tried: the fallback stops, and so does the job.
    $session->delete();
    (new EngineFallbackJob($run->id))->handle(app(LanguageRouter::class));

    expect(RetranscribeJob::query()->findOrFail($job['id']))
        ->status->toBe(RetranscribeStatus::Failed)->error_code->toBe('provider_unreachable');
});

it('hands a failed final transcript on once more after 15 minutes with no next engine, and ends its job when that does not move it either', function () {
    Queue::fake();
    $this->asToken($this->token);
    $session = $this->makeReadySession($this->device, Fixtures::audio(4000), ['language' => 'en', 'status' => 'failed']);
    $session->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'assemblyai', 'status' => TranscriptStatus::Failed,
        'language' => 'en', 'error_code' => TranscriptErrorCode::ProviderRejected->value]);
    $job = $this->postJson("/api/sessions/{$session->id}/improve", [])->assertStatus(202)->json('job');
    app(TranscriptStore::class)->failWith(Transcript::query()->findOrFail($job['transcript_id']), TranscriptErrorCode::ProviderUnreachable);

    // The fallback job never comes (it crashed): running for a while, then it is handed on once more, once.
    $this->travel(TranscriptImprover::FALLBACK_WAIT_SECONDS - 60)->seconds();
    expect($this->getJson("/api/sessions/{$session->id}/improve")->json('job.status'))->toBe('running');
    // Pushed once, when it failed.
    Queue::assertPushed(EngineFallbackJob::class, 1);
    $this->travel(61)->seconds();
    expect($this->getJson("/api/sessions/{$session->id}/improve")->json('job.status'))->toBe('running');
    expect($this->getJson("/api/sessions/{$session->id}/improve")->json('job.status'))->toBe('running');
    Queue::assertPushed(EngineFallbackJob::class, 2);
    // That one never ran either: after the same wait again, failed as the run failed.
    $this->travel(TranscriptImprover::FALLBACK_WAIT_SECONDS + 1)->seconds();
    expect($this->getJson("/api/sessions/{$session->id}/improve")->json('job'))
        ->status->toBe('failed')->error_code->toBe('provider_unreachable');
    Queue::assertPushed(EngineFallbackJob::class, 2);
});

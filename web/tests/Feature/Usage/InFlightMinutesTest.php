<?php

declare(strict_types=1);

use App\Enums\SttProviderKey;
use App\Enums\SttUseCase;
use App\Enums\TranscriptErrorCode;
use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Jobs\TranscribeFinalJob;
use App\Models\Transcript;
use App\Models\UsageLedgerEntry;
use App\Services\SettingsRepository;
use App\Services\Usage\UsageLedger;
use App\Services\Workspaces\PlanLimits;
use App\Stt\Data\NormalizedTranscript;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Api\Support\Fixtures;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

uses(InteractsWithDeviceApi::class);

/*
 * Minutes on their way (since launch, 2.3): the plan's check counts the transcripts started and not finished yet, so
 * recordings sent at once near the limit, or a live session started meanwhile, cannot all pass. Of two sent at once the
 * first runs, and the second counts the first.
 */

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-12-10 10:00:00', 'UTC'));
    [$this->device, $this->token] = $this->enroll(platform: 'windows');
    $this->asToken($this->token);
    $this->configureAssemblyAi();
    paidStreamingStarts();
    app(PlanLimits::class)->plan($this->device->workspace_id)->forceFill(['monthly_minutes' => 30])->save();
});

/** A one-channel recording of [$minutes] sent for its final transcript on AssemblyAI, not started yet. */
function inFlightRecording(object $test, int $minutes, TranscriptStatus $status = TranscriptStatus::Pending): Transcript
{
    $session = $test->makeReadySession($test->device, Fixtures::audio(4000), ['final_provider' => 'assemblyai', 'language' => 'en', 'duration_ms' => $minutes * 60_000],
        ['channels' => 1, 'duration_ms' => $minutes * 60_000]);

    return $session->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'assemblyai', 'status' => $status, 'language' => 'en']);
}

/** Minutes the workspace used this month already. */
function inFlightUsed(object $test, int $minutes): void
{
    UsageLedgerEntry::query()->create([
        'user_id' => $test->device->user_id, 'workspace_id' => $test->device->workspace_id, 'source' => 'server', 'report_id' => 'seed-'.bin2hex(random_bytes(6)),
        'use_case' => 'final_transcript', 'provider' => 'assemblyai', 'duration_ms' => $minutes * 60_000, 'channels' => 1, 'billed_ms' => $minutes * 60_000,
        'unit_price_usd' => 0.26, 'cost_usd' => 0.01, 'billable' => true, 'occurred_at' => now(),
    ]);
}

it('sends the first of two recordings sent at once near the limit and stops the second, whichever job runs first', function () {
    $this->fakeAssemblyAi();
    $first = inFlightRecording($this, 20);
    $this->travel(1)->seconds();
    $second = inFlightRecording($this, 20);

    // The second's job runs first: the first was sent before it and counts.
    dispatch_sync(new TranscribeFinalJob($second->id));
    dispatch_sync(new TranscribeFinalJob($first->id));

    expect($second->fresh()->status)->toBe(TranscriptStatus::Failed)
        ->and($second->fresh()->error_code)->toBe(TranscriptErrorCode::BudgetExceeded->value)
        ->and($first->fresh()->status)->toBe(TranscriptStatus::Submitted);
    Http::assertSentCount(2); // the first's upload and its job, nothing of the second's
});

it('lets a recording through that fits what is left after those on their way', function () {
    $this->fakeAssemblyAi();
    inFlightRecording($this, 10, TranscriptStatus::Submitted);
    inFlightUsed($this, 5);

    $fits = inFlightRecording($this, 15);
    dispatch_sync(new TranscribeFinalJob($fits->id));

    expect($fits->fresh()->status)->toBe(TranscriptStatus::Submitted);
});

it('refuses a live session once the minutes used and those on their way reach the plan\'s, and caps one by what is left', function () {
    Http::fake(['streaming.assemblyai.com/v3/token*' => Http::response(['token' => 'tmp_stream_token'], 200)]);
    inFlightUsed($this, 10);
    $sent = inFlightRecording($this, 12, TranscriptStatus::Processing);

    // 30 − 10 − 12 = 8 minutes left, one channel.
    expect($this->postJson('/api/stt/token', ['use_case' => 'dictation'])->assertOk()->json('grants.0.max_session_seconds'))->toBe(8 * 60 + 300);

    inFlightRecording($this, 8, TranscriptStatus::Submitted);
    $this->postJson('/api/stt/token', ['use_case' => 'dictation'])->assertForbidden()
        ->assertJson(['code' => 'budget_exceeded', 'message' => PlanLimits::MINUTES_MESSAGE]);

    // One finishes for fewer minutes than it was counted at: room again.
    $sent->forceFill(['status' => TranscriptStatus::Completed])->save();
    inFlightUsed($this, 3);
    $this->postJson('/api/stt/token', ['use_case' => 'dictation'])->assertOk();
});

it('counts nothing on its way for the person\'s own key or another workspace', function () {
    inFlightRecording($this, 25)->forceFill(['meta' => ['own_key' => true]])->save();
    [$stranger] = $this->enroll();
    $theirs = $this->makeReadySession($stranger, Fixtures::audio(4000), ['final_provider' => 'assemblyai'], ['channels' => 1, 'duration_ms' => 25 * 60_000]);
    $theirs->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'assemblyai', 'status' => TranscriptStatus::Submitted, 'language' => 'en']);
    app(SettingsRepository::class)->set('budget.monthly_minutes', null);

    expect(app(PlanLimits::class)->minutesInFlight($this->device->workspace_id))->toBe(0)
        ->and(app(PlanLimits::class)->minutesLeft($this->device->workspace_id, $this->device->user_id))->toEqual(30.0);
});

describe('the server\'s monthly limit (since 2.0.0-bh)', function () {
    beforeEach(function () {
        app(PlanLimits::class)->plan($this->device->workspace_id)->forceFill(['monthly_minutes' => null])->save();
        app(SettingsRepository::class)->set('budget.monthly_minutes', 30);
    });

    it('counts another workspace\'s recordings on their way: of two sent at once near it, the first runs', function () {
        $this->fakeAssemblyAi();
        $mine = inFlightRecording($this, 20);
        $this->travel(1)->seconds();
        [$stranger] = $this->enroll();
        $theirs = $this->makeReadySession($stranger, Fixtures::audio(4000), ['final_provider' => 'assemblyai', 'language' => 'en', 'duration_ms' => 20 * 60_000],
            ['channels' => 1, 'duration_ms' => 20 * 60_000])
            ->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'assemblyai', 'status' => TranscriptStatus::Pending, 'language' => 'en']);

        // Theirs runs first: mine was sent before it and counts, though no plan limits either workspace.
        dispatch_sync(new TranscribeFinalJob($theirs->id));
        dispatch_sync(new TranscribeFinalJob($mine->id));

        expect($theirs->fresh()->status)->toBe(TranscriptStatus::Failed)
            ->and($theirs->fresh()->error_code)->toBe(TranscriptErrorCode::BudgetExceeded->value)
            ->and($mine->fresh()->status)->toBe(TranscriptStatus::Submitted);
        Http::assertSentCount(2);
    });

    it('counts their estimated cost against the limit in US dollars', function () {
        $this->fakeAssemblyAi();
        $hour = app(SettingsRepository::class)->priceFor(SttProviderKey::AssemblyAi, SttUseCase::FinalTranscript);
        app(SettingsRepository::class)->set('budget.monthly_minutes', null);
        app(SettingsRepository::class)->set('budget.monthly_usd', round($hour * 3.5, 2));
        inFlightRecording($this, 120, TranscriptStatus::Submitted);

        $tooLong = inFlightRecording($this, 120);
        dispatch_sync(new TranscribeFinalJob($tooLong->id));
        $fits = inFlightRecording($this, 60);
        dispatch_sync(new TranscribeFinalJob($fits->id));

        expect($tooLong->fresh()->error_code)->toBe(TranscriptErrorCode::BudgetExceeded->value)
            ->and($fits->fresh()->status)->toBe(TranscriptStatus::Submitted);
    });

    it('refuses a live session once what is used and on its way reaches it, and caps one by what is left', function () {
        Http::fake(['streaming.assemblyai.com/v3/token*' => Http::response(['token' => 'tmp_stream_token'], 200)]);
        inFlightUsed($this, 10);
        inFlightRecording($this, 12, TranscriptStatus::Processing);

        // 30 − 10 − 12 = 8 minutes left on the server, one channel.
        expect($this->postJson('/api/stt/token', ['use_case' => 'dictation'])->assertOk()->json('grants.0.max_session_seconds'))->toBe(8 * 60 + 300);

        inFlightRecording($this, 8, TranscriptStatus::Submitted);
        $this->postJson('/api/stt/token', ['use_case' => 'dictation'])->assertForbidden()->assertJsonPath('code', 'budget_exceeded');
    });

    it('keeps a declared length within what the file can hold', function () {
        // Declared as nothing, a file of 75 MB plays at least 10 minutes at 1 Mbps; declared as ten days, it counts a day.
        $silent = inFlightRecording($this, 0, TranscriptStatus::Submitted);
        $silent->captureSession->recordings()->update(['duration_ms' => 0, 'declared_size_bytes' => 125_000 * 600]);
        $endless = inFlightRecording($this, 0, TranscriptStatus::Submitted);
        $endless->captureSession->recordings()->update(['duration_ms' => 10 * 86_400_000]);
        $endless->captureSession->forceFill(['duration_ms' => 10 * 86_400_000])->save();

        expect(app(PlanLimits::class)->inFlight(null)['minutes'])->toBe(10 + 1440);
    });

    it('counts a finished transcript of an engine that reports no length at least at what its file plays', function () {
        $done = inFlightRecording($this, 0, TranscriptStatus::Processing);
        $done->forceFill(['provider' => SttProviderKey::ElevenLabs->value])->save();
        $done->captureSession->recordings()->update(['duration_ms' => 0, 'declared_size_bytes' => 125_000 * 600]);
        $done->captureSession->forceFill(['duration_ms' => 0])->save();

        $row = app(UsageLedger::class)->recordFinal($done->fresh(), new NormalizedTranscript('Hello.', [], 'en'));

        expect($row?->duration_ms)->toBe(600_000)->and($row?->billable)->toBeTrue();
    });

    it('counts the longest file an engine is sent and at most a day, before and after the transcript', function () {
        // The playback file declares a minute; a channel file of 75 MB plays at least 10.
        $split = inFlightRecording($this, 1, TranscriptStatus::Processing);
        $split->forceFill(['provider' => SttProviderKey::ElevenLabs->value])->save();
        $split->captureSession->recordings()->firstOrFail()->replicate()->fill(['role' => 'channel_1', 'duration_ms' => 60_000, 'declared_size_bytes' => 125_000 * 600])->save();
        // Declared as ten days, with no length from the engine.
        $endless = inFlightRecording($this, 0, TranscriptStatus::Processing);
        $endless->forceFill(['provider' => SttProviderKey::ElevenLabs->value])->save();
        $endless->captureSession->recordings()->update(['duration_ms' => 10 * 86_400_000]);

        expect(app(PlanLimits::class)->inFlight(null)['minutes'])->toBe(10 + 1440)
            ->and(app(UsageLedger::class)->recordFinal($split->fresh(), new NormalizedTranscript('Hello.', [], 'en'))?->duration_ms)->toBe(600_000)
            ->and(app(UsageLedger::class)->recordFinal($endless->fresh(), new NormalizedTranscript('Hello.', [], 'en'))?->duration_ms)->toBe(86_400_000);
    });

    it('counts a channel for each channel file an engine is sent, whatever the playback file says', function () {
        // A one-channel playback file and both channel files: Soniox runs one job per channel file; AssemblyAI is sent
        // the playback file alone.
        $split = inFlightRecording($this, 10, TranscriptStatus::Submitted);
        $split->forceFill(['provider' => SttProviderKey::Soniox->value])->save();
        $playback = $split->captureSession->recordings()->firstOrFail();
        foreach (['channel_1', 'channel_2'] as $role) {
            $playback->replicate()->fill(['role' => $role])->save();
        }
        $whole = inFlightRecording($this, 10, TranscriptStatus::Submitted);
        $whole->captureSession->recordings()->firstOrFail()->replicate()->fill(['role' => 'channel_1'])->save();

        expect(PlanLimits::estimatedMinutes($split->captureSession->fresh(), SttProviderKey::Soniox))->toBe(20)
            ->and(PlanLimits::estimatedMinutes($whole->captureSession->fresh(), SttProviderKey::Soniox))->toBe(10)
            ->and(PlanLimits::estimatedMinutes($split->captureSession->fresh(), SttProviderKey::AssemblyAi))->toBe(10)
            ->and(app(PlanLimits::class)->inFlight(null)['minutes'])->toBe(20 + 10);
    });

    it('counts nothing on its way for a person\'s own key or an engine on the device', function () {
        Http::fake(['streaming.assemblyai.com/v3/token*' => Http::response(['token' => 'tmp_stream_token'], 200)]);
        // 5 minutes a month, so the grant shows them all (a grant holds at most 15, 2.0.0-by).
        app(PlanLimits::class)->plan($this->device->workspace_id)->forceFill(['monthly_minutes' => 5])->save();
        inFlightRecording($this, 25)->forceFill(['meta' => ['own_key' => true]])->save();
        inFlightRecording($this, 25)->forceFill(['provider' => SttProviderKey::ParakeetLocal->value, 'status' => TranscriptStatus::AwaitingDevice])->save();

        expect(app(PlanLimits::class)->inFlight(null))->toBe(['minutes' => 0, 'cost_usd' => 0.0])
            ->and($this->postJson('/api/stt/token', ['use_case' => 'dictation'])->assertOk()->json('grants.0.max_session_seconds'))->toBe(5 * 60 + 300);
    });
});

<?php

declare(strict_types=1);

use App\Models\AssistSession;
use App\Models\Device;
use App\Models\UsageLedgerEntry;
use App\Models\User;
use App\Services\Assist\AssistPlans;
use App\Services\SettingsRepository;
use App\Services\Workspaces\PlanLimits;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

uses(InteractsWithDeviceApi::class);

/*
 * A practice's speech (docs/API.md 2.0.0-aw): the desktop hears the person's practice answers with a streaming token
 * and reports the time with use case `practice` and its Live Assist session. It comes off the Practice budget, never
 * the person's transcription minutes; another person's session is refused, and a session that is no practice is billed
 * as dictation.
 */

beforeEach(function () {
    [$this->device, $this->token] = $this->enroll(platform: 'macos');
    grantStreaming($this->device);
    $this->asToken($this->token);
    $this->configureAssemblyAi();
    Http::fake(['streaming.assemblyai.com/v3/token*' => Http::response(['token' => 'tmp_stream_token'], 200)]);
});

/** A Live Assist session of [$device]'s person: a practice unless [$practice] is false, running unless [$ended]. */
function speechPractice(Device $device, bool $practice = true, bool $ended = false): AssistSession
{
    return AssistSession::query()->create(['workspace_id' => $device->workspace_id, 'user_id' => $device->user_id, 'device_id' => $device->id,
        'mode' => 'fast', 'practice' => $practice, 'platform' => 'desktop', 'status' => $ended ? 'ended' : 'active',
        'started_at' => now()->subMinutes(10), 'ended_at' => $ended ? now()->subMinute() : null]);
}

/** A practice speech report: an hour of one microphone, by default. */
function speechPracticeReport(?string $sessionId, array $overrides = []): array
{
    return [
        'report_id' => 'prac-'.bin2hex(random_bytes(6)), 'use_case' => 'practice', 'provider' => 'assemblyai',
        'session_id' => $sessionId, 'streamed_ms' => 3_600_000, 'channels' => 1, ...$overrides,
    ];
}

/** The person's transcription minutes this month, as the monthly limit counts them. */
function speechMinutes(Device $device): float
{
    return app(PlanLimits::class)->minutesUsed($device->workspace_id);
}

describe('usage reports', function () {
    it('bills a practice\'s speech to the Practice budget, never to the transcription minutes', function () {
        $session = speechPractice($this->device);
        $plans = app(AssistPlans::class);
        $before = ['practice' => $plans->left($this->device->workspace_id, $this->device->user_id, true), 'live' => $plans->left($this->device->workspace_id, $this->device->user_id, false)];

        $this->postJson('/api/usage', speechPracticeReport($session->id))->assertCreated()
            ->assertJsonPath('report.use_case', 'practice')->assertJsonPath('report.session_id', $session->id)
            ->assertJsonPath('report.streamed_ms', 3_600_000)->assertJsonPath('report.billed_ms', 0)
            // Priced as dictation: an hour at US$0.45.
            ->assertJsonPath('report.cost_usd', 0.45)
            ->assertJsonPath('usage.minutes', 0);

        $row = UsageLedgerEntry::query()->withoutGlobalScopes()->sole();
        expect($row->only(['use_case', 'provider', 'duration_ms', 'channels', 'billed_ms', 'billable', 'capture_session_id', 'workspace_id']))
            ->toBe(['use_case' => 'practice', 'provider' => 'assemblyai', 'duration_ms' => 3_600_000, 'channels' => 1, 'billed_ms' => 0, 'billable' => true,
                'capture_session_id' => null, 'workspace_id' => $this->device->workspace_id])
            ->and(speechMinutes($this->device))->toEqual(0.0);
        // The 45 cents come off Practice's budget; the live one is untouched.
        expect($before['practice']['cents_left'] - $plans->left($this->device->workspace_id, $this->device->user_id, true)['cents_left'])->toBe(45)
            ->and($plans->left($this->device->workspace_id, $this->device->user_id, false))->toBe($before['live']);
    });

    it('answers a repeat with the stored report, its practice named', function () {
        $session = speechPractice($this->device, ended: true);
        $report = speechPracticeReport($session->id);
        $this->postJson('/api/usage', $report)->assertCreated();

        $this->postJson('/api/usage', $report)->assertOk()->assertJsonPath('report.duplicate', true)
            ->assertJsonPath('report.use_case', 'practice')->assertJsonPath('report.session_id', $session->id);
        expect(UsageLedgerEntry::query()->withoutGlobalScopes()->count())->toBe(1);
    });

    it('refuses another person\'s session, or one that is nobody\'s, and stores nothing', function () {
        [$other] = $this->enroll(User::factory()->create());
        $theirs = speechPractice($other);

        foreach ([$theirs->id, '01jzzzzzzzzzzzzzzzzzzzzzzz'] as $id) {
            $this->postJson('/api/usage', speechPracticeReport($id))->assertNotFound()->assertJsonPath('code', 'session_not_found');
        }
        expect(UsageLedgerEntry::query()->withoutGlobalScopes()->count())->toBe(0)
            ->and(app(AssistPlans::class)->spent($other->user_id, true))->toEqual(0.0);
    });

    it('bills a session of the person\'s that is no practice, or none at all, as dictation', function (bool $named) {
        $live = speechPractice($this->device, practice: false);

        $this->postJson('/api/usage', speechPracticeReport($named ? $live->id : null))->assertCreated()
            ->assertJsonPath('report.use_case', 'dictation')->assertJsonPath('report.session_id', null)
            ->assertJsonPath('report.billed_ms', 3_600_000)->assertJsonPath('report.cost_usd', 0.45);

        expect(speechMinutes($this->device))->toEqual(60.0)
            ->and(app(AssistPlans::class)->spent($this->device->user_id, true))->toEqual(0.0)
            ->and(app(AssistPlans::class)->spent($this->device->user_id, false))->toEqual(0.0);
    })->with(['a live session' => true, 'no session' => false]);

    it('counts a practice\'s speech only for streaming the device was granted', function () {
        [$fresh, $token] = $this->enroll(User::factory()->create(), platform: 'macos');
        $this->asToken($token);

        $this->postJson('/api/usage', speechPracticeReport(speechPractice($fresh)->id))->assertCreated()
            ->assertJsonPath('report.streamed_ms', 0)->assertJsonPath('report.cost_usd', 0);
    });
});

describe('speech tokens', function () {
    it('gives a practice its token when the person\'s transcription minutes are used up', function () {
        app(SettingsRepository::class)->set('budget.monthly_minutes', 1);
        app(PlanLimits::class)->plan($this->device->workspace_id)->update(['monthly_minutes' => 1]);
        UsageLedgerEntry::query()->create(['user_id' => $this->device->user_id, 'workspace_id' => $this->device->workspace_id, 'device_id' => $this->device->id,
            'source' => 'device', 'report_id' => 'seed-minutes', 'use_case' => 'dictation', 'provider' => 'assemblyai', 'duration_ms' => 120_000,
            'channels' => 1, 'billed_ms' => 120_000, 'unit_price_usd' => 0.45, 'cost_usd' => 0.015, 'billable' => true, 'occurred_at' => now()]);
        $session = speechPractice($this->device);

        $this->postJson('/api/stt/token', ['use_case' => 'dictation'])->assertForbidden()->assertJsonPath('code', 'budget_exceeded');
        $grant = $this->postJson('/api/stt/token', ['use_case' => 'practice', 'session_id' => $session->id, 'channels' => ['me', 'client']])
            ->assertOk()->assertJsonPath('provider', 'assemblyai')->json('grants');

        // Dictation's engine: one channel, the microphone.
        expect($grant)->toHaveCount(1)->and($grant[0]['channel'])->toBe('me');
        // A session of the person's that is no practice gets dictation's checks.
        $this->postJson('/api/stt/token', ['use_case' => 'practice', 'session_id' => speechPractice($this->device, practice: false)->id])
            ->assertForbidden()->assertJsonPath('code', 'budget_exceeded');
    });

    it('refuses a practice\'s token when Practice\'s budget is used up, when it ended, or when it is someone else\'s', function () {
        [$other] = $this->enroll(User::factory()->create());
        $this->postJson('/api/stt/token', ['use_case' => 'practice', 'session_id' => speechPractice($other)->id])->assertNotFound()->assertJsonPath('code', 'session_not_found');
        $this->postJson('/api/stt/token', ['use_case' => 'practice', 'session_id' => speechPractice($this->device, ended: true)->id])
            ->assertStatus(409)->assertJsonPath('code', 'session_ended');

        $session = speechPractice($this->device);
        $allowance = app(AssistPlans::class)->allowance($this->device->workspace_id, true)['cents'];
        UsageLedgerEntry::query()->create(['user_id' => $this->device->user_id, 'workspace_id' => $this->device->workspace_id, 'device_id' => $this->device->id,
            'source' => 'device', 'report_id' => 'seed-practice', 'use_case' => 'practice', 'provider' => 'assemblyai', 'duration_ms' => 3_600_000,
            'channels' => 1, 'billed_ms' => 0, 'unit_price_usd' => 0.45, 'cost_usd' => $allowance / 100, 'billable' => true, 'occurred_at' => now()]);

        $this->postJson('/api/stt/token', ['use_case' => 'practice', 'session_id' => $session->id])->assertStatus(402)->assertJsonPath('code', 'budget_exhausted');
        Http::assertNothingSent();
    });
});

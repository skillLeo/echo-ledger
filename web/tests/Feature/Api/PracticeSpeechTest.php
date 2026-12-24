<?php

declare(strict_types=1);

use App\Enums\SttProviderKey;
use App\Models\AssistSession;
use App\Models\CaptureSession;
use App\Models\Device;
use App\Models\PracticeSpeechGrant;
use App\Models\UsageLedgerEntry;
use App\Models\User;
use App\Services\ActivityFeed;
use App\Services\Assist\AssistPlans;
use App\Services\Assist\AssistStats;
use App\Services\Assist\PracticeSpeech;
use App\Services\SettingsRepository;
use App\Services\Usage\SttGrants;
use App\Services\Workspaces\PlanLimits;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

uses(InteractsWithDeviceApi::class);

/*
 * A practice's speech (docs/API.md 2.0.0-ax): the desktop hears the person's practice answers with a streaming token
 * for its Live Assist session and reports the time with use case `practice`. Under that token's grant it comes off the
 * Practice budget, never the person's transcription minutes; anything else (no grant, a closed one, a practice long
 * ended or deleted, more time than the grant or the practice had, Practice's budget used up) is billed as dictation.
 * The server's own monthly limit sees what that speech cost.
 */

beforeEach(function () {
    // Since 2.0.0-bz the 15-minute grants of 2.0.0-by are Admin's streaming.short_grants, off until the release; these tests are written for them on.
    app(SettingsRepository::class)->set(SttGrants::SHORT_SETTING, true);
    [$this->device, $this->token] = $this->enroll(platform: 'macos');
    paidStreamingStarts();
    grantStreaming($this->device);
    $this->asToken($this->token);
    $this->configureAssemblyAi();
    Http::fake(['streaming.assemblyai.com/v3/token*' => Http::response(['token' => 'tmp_stream_token'], 200)]);
    // Practice: ten hours and US$10 a month, so the long practices below fit.
    app(PlanLimits::class)->plan($this->device->workspace_id)->update(['practice_minutes' => 600, 'practice_usd' => 10]);
});

/**
 * A Live Assist session [$device] started [$minutes] ago and refreshed just now: a practice unless [$practice] is false,
 * running unless [$ended].
 */
function speechPractice(Device $device, bool $practice = true, bool $ended = false, int $minutes = 70): AssistSession
{
    return AssistSession::query()->create(['workspace_id' => $device->workspace_id, 'user_id' => $device->user_id, 'device_id' => $device->id,
        'mode' => 'fast', 'practice' => $practice, 'platform' => 'desktop', 'status' => $ended ? 'ended' : 'active',
        'started_at' => now()->subMinutes($minutes), 'last_token_at' => now(), 'ended_at' => $ended ? now()->subMinute() : null]);
}

/** The practice's speech token, asked for by the device the test signed in as. */
function speechToken(object $test, AssistSession $practice): TestResponse
{
    return $test->postJson('/api/stt/token', ['use_case' => 'practice', 'session_id' => $practice->id]);
}

/** A practice speech report: an hour of one microphone, by default. */
function speechPracticeReport(?string $sessionId, array $overrides = []): array
{
    return [
        'report_id' => 'prac-'.bin2hex(random_bytes(6)), 'use_case' => 'practice', 'provider' => 'assemblyai',
        'session_id' => $sessionId, 'streamed_ms' => 3_600_000, 'channels' => 1, ...$overrides,
    ];
}

/** A ledger row of [$device]'s person costing [$usd], as use case [$useCase]. */
function speechSpend(Device $device, float $usd, string $useCase = 'practice'): void
{
    UsageLedgerEntry::query()->create(['user_id' => $device->user_id, 'workspace_id' => $device->workspace_id, 'device_id' => $device->id,
        'source' => 'device', 'report_id' => 'seed-'.bin2hex(random_bytes(6)), 'use_case' => $useCase, 'provider' => 'assemblyai', 'duration_ms' => 60_000,
        'channels' => 1, 'billed_ms' => $useCase === 'practice' ? 0 : 60_000, 'unit_price_usd' => 0.45, 'cost_usd' => $usd, 'billable' => true, 'occurred_at' => now()]);
}

/** The person's transcription minutes this month, as the monthly limit counts them. */
function speechMinutes(Device $device): float
{
    return app(PlanLimits::class)->minutesUsed($device->workspace_id);
}

/** Practice's cents left this month for [$device]'s person. */
function speechCentsLeft(Device $device): int
{
    return app(AssistPlans::class)->left($device->workspace_id, $device->user_id, true)['cents_left'];
}

describe('usage reports', function () {
    it('bills a practice\'s speech under its token to the Practice budget, never to the transcription minutes', function () {
        $session = speechPractice($this->device);
        speechToken($this, $session)->assertOk();
        $live = app(AssistPlans::class)->left($this->device->workspace_id, $this->device->user_id, false);
        $practice = speechCentsLeft($this->device);

        // Twelve minutes: a grant holds at most 15 (2.0.0-by).
        $this->postJson('/api/usage', speechPracticeReport($session->id, ['streamed_ms' => 720_000]))->assertCreated()
            ->assertJsonPath('report.use_case', 'practice')->assertJsonPath('report.session_id', $session->id)
            ->assertJsonPath('report.streamed_ms', 720_000)->assertJsonPath('report.billed_ms', 0)
            // Priced as dictation: US$0.45 an hour, 9 cents, which the server's monthly spend counts, with no minutes.
            ->assertJsonPath('report.cost_usd', 0.09)
            ->assertJsonPath('usage.minutes', 0)->assertJsonPath('usage.cost_usd', 0.09);

        $row = UsageLedgerEntry::query()->withoutGlobalScopes()->sole();
        expect($row->only(['use_case', 'provider', 'duration_ms', 'channels', 'billed_ms', 'billable', 'capture_session_id', 'workspace_id']))
            ->toBe(['use_case' => 'practice', 'provider' => 'assemblyai', 'duration_ms' => 720_000, 'channels' => 1, 'billed_ms' => 0, 'billable' => true,
                'capture_session_id' => null, 'workspace_id' => $this->device->workspace_id])
            ->and(speechMinutes($this->device))->toEqual(0.0)
            ->and(PracticeSpeechGrant::query()->sole()->used_ms)->toBe(720_000);
        // The 9 cents come off Practice's budget; the live one is untouched.
        expect($practice - speechCentsLeft($this->device))->toBe(9)
            ->and(app(AssistPlans::class)->left($this->device->workspace_id, $this->device->user_id, false))->toBe($live);
    });

    it('answers a repeat with the stored report, its practice named, and takes nothing more from the grant', function () {
        $session = speechPractice($this->device);
        speechToken($this, $session)->assertOk();
        $report = speechPracticeReport($session->id, ['streamed_ms' => 600_000]);
        $this->postJson('/api/usage', $report)->assertCreated();
        $session->forceFill(['status' => 'ended', 'ended_at' => now()])->save();

        $this->postJson('/api/usage', $report)->assertOk()->assertJsonPath('report.duplicate', true)
            ->assertJsonPath('report.use_case', 'practice')->assertJsonPath('report.session_id', $session->id);
        expect(UsageLedgerEntry::query()->withoutGlobalScopes()->count())->toBe(1)
            ->and(PracticeSpeechGrant::query()->sole()->used_ms)->toBe(600_000);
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

    it('bills a practice\'s report with no grant as dictation: no token, or another device\'s', function () {
        $session = speechPractice($this->device);
        $this->postJson('/api/usage', speechPracticeReport($session->id, ['streamed_ms' => 600_000]))->assertCreated()
            ->assertJsonPath('report.use_case', 'dictation')->assertJsonPath('report.billed_ms', 600_000);

        // The person's other computer reports on a practice this one was given the token for.
        speechToken($this, $session)->assertOk();
        [$second, $secondToken] = $this->enroll($this->device->user, platform: 'windows');
        grantStreaming($second);
        $this->asToken($secondToken)->postJson('/api/usage', speechPracticeReport($session->id, ['streamed_ms' => 600_000]))->assertCreated()
            ->assertJsonPath('report.use_case', 'dictation');

        expect(speechMinutes($this->device))->toEqual(20.0)
            ->and(app(AssistPlans::class)->spent($this->device->user_id, true))->toEqual(0.0)
            ->and(PracticeSpeechGrant::query()->sole()->used_ms)->toBe(0);
    });

    it('bills a report after its grant closed as dictation', function () {
        $session = speechPractice($this->device, minutes: 5);
        speechToken($this, $session)->assertOk();
        $grant = PracticeSpeechGrant::query()->sole();
        // AssemblyAI: 15 seconds to open the socket and 15 minutes of session (2.0.0-by), plus five minutes for the report.
        expect($grant->lifetime_ms)->toBe(915_000)
            ->and($grant->open_until->timestamp)->toBe($grant->minted_at->copy()->addSeconds(915 + PracticeSpeech::GRACE_SECONDS)->timestamp);

        $this->travelTo($grant->open_until->copy()->addSecond());
        $session->forceFill(['last_token_at' => now()])->save();
        $this->postJson('/api/usage', speechPracticeReport($session->id, ['streamed_ms' => 600_000]))->assertCreated()
            ->assertJsonPath('report.use_case', 'dictation');
        expect($grant->fresh()->used_ms)->toBe(0);
    });

    it('counts a practice\'s last report just after it ended, and bills later ones, or a deleted practice\'s, as dictation', function () {
        $session = speechPractice($this->device);
        speechToken($this, $session)->assertOk();
        $session->forceFill(['status' => 'ended', 'ended_at' => now()->subMinutes(2)])->save();
        $this->postJson('/api/usage', speechPracticeReport($session->id, ['streamed_ms' => 600_000]))->assertCreated()
            ->assertJsonPath('report.use_case', 'practice');

        $session->forceFill(['ended_at' => now()->subSeconds(PracticeSpeech::GRACE_SECONDS + 1)])->save();
        $this->postJson('/api/usage', speechPracticeReport($session->id, ['streamed_ms' => 600_000]))->assertCreated()
            ->assertJsonPath('report.use_case', 'dictation');

        $deleted = speechPractice($this->device);
        speechToken($this, $deleted)->assertOk();
        $deleted->delete();
        $this->postJson('/api/usage', speechPracticeReport($deleted->id, ['streamed_ms' => 600_000]))->assertCreated()
            ->assertJsonPath('report.use_case', 'dictation');
        expect(speechMinutes($this->device))->toEqual(20.0);
    });

    it('bills time past the practice\'s own, or past its grant, as dictation', function () {
        // Ten minutes of practice: its reports may add up to that and a minute (its grant holds 15, 2.0.0-by).
        $session = speechPractice($this->device, minutes: 10);
        speechToken($this, $session)->assertOk();
        $this->postJson('/api/usage', speechPracticeReport($session->id, ['streamed_ms' => 12 * 60_000]))->assertCreated()
            ->assertJsonPath('report.use_case', 'dictation');
        $this->postJson('/api/usage', speechPracticeReport($session->id, ['streamed_ms' => 10 * 60_000]))->assertCreated()
            ->assertJsonPath('report.use_case', 'practice');
        $this->postJson('/api/usage', speechPracticeReport($session->id, ['streamed_ms' => 2 * 60_000]))->assertCreated()
            ->assertJsonPath('report.use_case', 'dictation');

        // Forty minutes: one grant takes 15 minutes and 15 seconds; two minutes more need the next token's too.
        $long = speechPractice($this->device, minutes: 40);
        speechToken($this, $long)->assertOk();
        $this->postJson('/api/usage', speechPracticeReport($long->id, ['streamed_ms' => 900_000]))->assertCreated()
            ->assertJsonPath('report.use_case', 'practice');
        $this->postJson('/api/usage', speechPracticeReport($long->id, ['streamed_ms' => 120_000]))->assertCreated()
            ->assertJsonPath('report.use_case', 'dictation');
        $this->travel(1)->seconds();
        speechToken($this, $long)->assertOk();
        // One report across both: the first grant's last minute, then the second's.
        $this->postJson('/api/usage', speechPracticeReport($long->id, ['streamed_ms' => 120_000]))->assertCreated()
            ->assertJsonPath('report.use_case', 'practice');

        expect(speechMinutes($this->device))->toEqual(16.0)
            ->and(PracticeSpeechGrant::query()->where('assist_session_id', $long->id)->orderBy('minted_at')->orderBy('id')->pluck('used_ms')->all())->toBe([915_000, 105_000]);
    });

    it('counts a practice\'s speech on one channel, and its dictation fallback on no fewer than the device\'s last token had', function () {
        $session = speechPractice($this->device);
        speechToken($this, $session)->assertOk();
        // Under its grant: one channel, whatever the report says.
        $this->postJson('/api/usage', speechPracticeReport($session->id, ['streamed_ms' => 720_000, 'channels' => 2]))->assertCreated()
            ->assertJsonPath('report.use_case', 'practice')->assertJsonPath('report.channels', 1)->assertJsonPath('report.cost_usd', 0.09);

        // The device's last token was a call's captions on both channels: a report naming a practice with no grant, or
        // none, is billed on both, whatever it says.
        $call = CaptureSession::factory()->open()->create(['user_id' => $this->device->user_id, 'device_id' => $this->device->id]);
        $this->postJson('/api/stt/token', ['use_case' => 'live_captions', 'session_id' => $call->id, 'channels' => ['me', 'client']])->assertOk();
        foreach ([speechPractice($this->device)->id, null] as $id) {
            $this->postJson('/api/usage', speechPracticeReport($id, ['streamed_ms' => 600_000]))->assertCreated()
                ->assertJsonPath('report.use_case', 'dictation')->assertJsonPath('report.channels', 2)->assertJsonPath('report.billed_ms', 1_200_000);
        }

        // The last token was the practice's own, one channel: a report that says two is billed on two.
        speechToken($this, $session)->assertOk();
        $this->postJson('/api/usage', speechPracticeReport(speechPractice($this->device)->id, ['streamed_ms' => 600_000, 'channels' => 2]))->assertCreated()
            ->assertJsonPath('report.use_case', 'dictation')->assertJsonPath('report.channels', 2)->assertJsonPath('report.billed_ms', 1_200_000);
        expect(speechMinutes($this->device))->toEqual(60.0);
    });

    it('bills as dictation once Practice\'s budget is used up, and keeps the report', function () {
        $session = speechPractice($this->device);
        speechToken($this, $session)->assertOk();
        speechSpend($this->device, app(AssistPlans::class)->allowance($this->device->workspace_id, true)['cents'] / 100);

        $this->postJson('/api/usage', speechPracticeReport($session->id, ['streamed_ms' => 600_000]))->assertCreated()
            ->assertJsonPath('report.use_case', 'dictation')->assertJsonPath('report.billed_ms', 600_000);
        expect(speechMinutes($this->device))->toEqual(10.0)->and(PracticeSpeechGrant::query()->sole()->used_ms)->toBe(0);
    });

    it('counts a report only when its cost fits in what Practice\'s budget has left', function () {
        $session = speechPractice($this->device);
        speechToken($this, $session)->assertOk();
        // Ten cents left: an hour (45 cents) doesn't fit and is dictation; ten minutes (7.5 cents) do.
        speechSpend($this->device, (speechCentsLeft($this->device) - 10) / 100);

        $this->postJson('/api/usage', speechPracticeReport($session->id))->assertCreated()
            ->assertJsonPath('report.use_case', 'dictation')->assertJsonPath('report.billed_ms', 3_600_000);
        $this->postJson('/api/usage', speechPracticeReport($session->id, ['streamed_ms' => 600_000]))->assertCreated()
            ->assertJsonPath('report.use_case', 'practice')->assertJsonPath('report.cost_usd', 0.075);
        expect(PracticeSpeechGrant::query()->sole()->used_ms)->toBe(600_000)->and(speechMinutes($this->device))->toEqual(60.0);
    });

    it('ends a practice still marked on where its app\'s last token ran out, so a stale one takes no more reports', function () {
        $ttl = (int) config('assist.token_ttl_seconds', 900);
        // Its app stopped refreshing: the last token ran out more than the grace ago, though nothing ended it yet.
        $stale = speechPractice($this->device);
        speechToken($this, $stale)->assertOk();
        $this->travel($ttl + PracticeSpeech::GRACE_SECONDS + 1)->seconds();
        expect($stale->fresh()->status)->toBe('active');
        $this->postJson('/api/usage', speechPracticeReport($stale->id, ['streamed_ms' => 600_000]))->assertCreated()
            ->assertJsonPath('report.use_case', 'dictation');

        // Within the grace after it ran out: still the practice's, up to its time until then and a minute (two grants of
        // 15 minutes hold it, 2.0.0-by).
        $quiet = speechPractice($this->device, minutes: 10);
        speechToken($this, $quiet)->assertOk();
        $this->travel(1)->seconds();
        speechToken($this, $quiet)->assertOk();
        $this->travel($ttl + PracticeSpeech::GRACE_SECONDS - 30)->seconds();
        $this->postJson('/api/usage', speechPracticeReport($quiet->id, ['streamed_ms' => (10 * 60 + $ttl + 60) * 1000 + 1]))->assertCreated()
            ->assertJsonPath('report.use_case', 'dictation');
        $this->postJson('/api/usage', speechPracticeReport($quiet->id, ['streamed_ms' => (10 * 60 + $ttl + 60) * 1000]))->assertCreated()
            ->assertJsonPath('report.use_case', 'practice');
    });

    it('tells the staff who see usage when a practice\'s speech takes the person past 80% of Practice\'s budget', function () {
        $boss = Fx::superAdmin(['email' => 'boss@example.test']);
        $alerts = fn (): int => $boss->notifications()->get()->filter(fn (DatabaseNotification $n): bool => ActivityFeed::kindOf($n) === 'assist_budget')->count();
        $session = speechPractice($this->device);
        speechToken($this, $session)->assertOk();
        $budget = app(AssistPlans::class)->allowance($this->device->workspace_id, true)['cents'] / 100;
        speechSpend($this->device, round($budget * 0.8 - 0.01, 2));
        expect($alerts())->toBe(0);

        $this->postJson('/api/usage', speechPracticeReport($session->id, ['streamed_ms' => 600_000]))->assertCreated()->assertJsonPath('report.use_case', 'practice');
        expect($alerts())->toBe(1);
    });

    it('counts a practice\'s speech in the admin numbers\' Practice budget', function () {
        $session = speechPractice($this->device);
        speechToken($this, $session)->assertOk();
        $this->postJson('/api/usage', speechPracticeReport($session->id, ['streamed_ms' => 720_000]))->assertCreated();

        expect(app(AssistStats::class)->between(now()->startOfMonth(), now()->addDay())['budgets'])->toBe(['live' => 0.0, 'practice' => 0.09, 'prep' => 0.0]);
    });

    it('counts nothing a device that was never given streaming reports', function () {
        [$fresh, $token] = $this->enroll(User::factory()->create(), platform: 'macos');
        $this->asToken($token);

        $this->postJson('/api/usage', speechPracticeReport(speechPractice($fresh)->id))->assertCreated()
            ->assertJsonPath('report.streamed_ms', 0)->assertJsonPath('report.cost_usd', 0);
    });
});

describe('speech tokens', function () {
    it('gives a practice its token, and notes its grant, when the person\'s transcription minutes are used up', function () {
        app(PlanLimits::class)->plan($this->device->workspace_id)->update(['monthly_minutes' => 1]);
        speechSpend($this->device, 0.015, 'dictation');
        $session = speechPractice($this->device);

        $this->postJson('/api/stt/token', ['use_case' => 'dictation'])->assertForbidden()->assertJsonPath('code', 'budget_exceeded');
        $grant = $this->postJson('/api/stt/token', ['use_case' => 'practice', 'session_id' => $session->id, 'channels' => ['me', 'client']])
            ->assertOk()->assertJsonPath('provider', 'assemblyai')->json('grants');

        // Dictation's engine: one channel, the microphone.
        expect($grant)->toHaveCount(1)->and($grant[0]['channel'])->toBe('me')
            ->and(PracticeSpeechGrant::query()->sole()->only(['user_id', 'device_id', 'assist_session_id', 'provider', 'lifetime_ms', 'used_ms']))
            ->toBe(['user_id' => $this->device->user_id, 'device_id' => $this->device->id, 'assist_session_id' => $session->id, 'provider' => 'assemblyai',
                'lifetime_ms' => 915_000, 'used_ms' => 0]);
        // A session of the person's that is no practice gets dictation's checks.
        $this->postJson('/api/stt/token', ['use_case' => 'practice', 'session_id' => speechPractice($this->device, practice: false)->id])
            ->assertForbidden()->assertJsonPath('code', 'budget_exceeded');
    });

    it('keeps the server\'s monthly limit for a practice, which counts what practice speech cost', function () {
        app(SettingsRepository::class)->set('budget.monthly_usd', 0.40);
        $session = speechPractice($this->device);
        speechSpend($this->device, 0.45);

        speechToken($this, $session)->assertForbidden()->assertJsonPath('code', 'budget_exceeded');
        $this->getJson('/api/config')->assertOk()->assertJsonPath('usage.limit_reached', true)->assertJsonPath('usage.minutes', 0);
        expect(PracticeSpeechGrant::query()->count())->toBe(0);
        Http::assertNothingSent();
    });

    it('refuses another person\'s practice, another device\'s, and one deleted, ended, abandoned or too old', function () {
        [$other] = $this->enroll(User::factory()->create());
        speechToken($this, speechPractice($other))->assertNotFound()->assertJsonPath('code', 'session_not_found');
        [$second] = $this->enroll($this->device->user, platform: 'windows');
        speechToken($this, speechPractice($second))->assertNotFound()->assertJsonPath('code', 'session_not_found');

        $deleted = speechPractice($this->device);
        $deleted->delete();
        $abandoned = speechPractice($this->device);
        $abandoned->forceFill(['last_token_at' => now()->subSeconds((int) config('assist.abandoned_after_seconds') + 1)])->save();
        foreach ([$deleted, speechPractice($this->device, ended: true), $abandoned, speechPractice($this->device, minutes: PracticeSpeech::MAX_HOURS * 60)] as $gone) {
            speechToken($this, $gone)->assertStatus(409)->assertJsonPath('code', 'session_ended');
        }
        expect(PracticeSpeechGrant::query()->count())->toBe(0);
        Http::assertNothingSent();
    });

    it('needs room in Practice\'s budget for a few minutes of speech, beside what its own relay token holds', function () {
        // Its relay token holds all that is left: the practice's own claim does not count against its speech.
        $session = speechPractice($this->device);
        $session->forceFill(['claimed_cents' => 100, 'claimed_at' => now()])->save();
        // Three minutes at US$0.45 an hour: 2.25 cents, so 3.
        expect(app(PracticeSpeech::class)->roomCents(SttProviderKey::AssemblyAi))->toBe(3);
        $allowance = app(AssistPlans::class)->allowance($this->device->workspace_id, true)['cents'];
        speechSpend($this->device, ($allowance - 3) / 100);
        speechToken($this, $session)->assertOk();

        speechSpend($this->device, 0.01);
        speechToken($this, $session)->assertStatus(402)->assertJsonPath('code', 'budget_exhausted');
        expect(PracticeSpeechGrant::query()->count())->toBe(1);
    });
});

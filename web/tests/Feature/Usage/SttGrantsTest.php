<?php

declare(strict_types=1);

use App\Exceptions\ApiError;
use App\Filament\Admin\Pages\Settings;
use App\Models\SttGrant;
use App\Models\UsageLedgerEntry;
use App\Services\Accounts\WebProof;
use App\Services\CredentialVault;
use App\Services\LiveTranslate\LiveTranslateBudget;
use App\Services\SettingsRepository;
use App\Services\Usage\SttGrants;
use App\Services\Usage\UsageLedger;
use App\Services\Usage\UsageSummary;
use App\Services\Workspaces\PlanLimits;
use Filament\Facades\Filament;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

uses(InteractsWithDeviceApi::class);

/*
 * Streaming grants (since launch, 2.3; docs/API.md "Streaming grants"): a speech token's session lasts at most what the
 * month leaves, a person holding too many grants with no usage report waits for one to end, and a grant whose report
 * never comes is counted at its full length once it ran out. Live Translate's Soniox key the same.
 */

beforeEach(function () {
    // The middle of a month: a charge is counted in the month its grant was given, hours before.
    $this->travelTo(Carbon::parse('2026-12-10 10:00:00', 'UTC'));
    [$this->device, $this->token] = $this->enroll(platform: 'windows');
    $this->asToken($this->token);
    $this->configureAssemblyAi();
    paidStreamingStarts();
    app(CredentialVault::class)->put('soniox', 'api_key', 'snx-account-key-1234567890');
    Http::fake([
        'streaming.assemblyai.com/v3/token*' => Http::response(['token' => 'tmp_stream_token'], 200),
        'api.soniox.com/v1/auth/temporary-api-key' => Http::response(['api_key' => 'temp:lt-key']),
    ]);
});

/** A dictation token for the signed-in device: one channel, as the apps ask for one. */
function sgDictation(object $test): TestResponse
{
    return $test->postJson('/api/stt/token', ['use_case' => 'dictation']);
}

/** A Live Translate key for the signed-in device. */
function sgTranslate(object $test, string $mode = 'game'): TestResponse
{
    return $test->postJson('/api/live-translate/token', ['mode' => $mode, 'target_language' => 'en']);
}

/** A usage report of the signed-in device (a minute of dictation unless [$overrides] says otherwise). */
function sgReport(object $test, array $overrides = []): TestResponse
{
    return $test->postJson('/api/usage', array_merge([
        'report_id' => 'rep-'.bin2hex(random_bytes(6)), 'use_case' => 'dictation', 'provider' => 'assemblyai', 'streamed_ms' => 60_000, 'channels' => 1,
    ], $overrides));
}

/** This month's spend of the device's workspace so far: [$minutes] billed, costing [$usd]. */
function sgSpent(object $test, float $minutes, float $usd = 0.0, string $useCase = 'final_transcript'): void
{
    UsageLedgerEntry::query()->create([
        'user_id' => $test->device->user_id, 'workspace_id' => $test->device->workspace_id, 'device_id' => $test->device->id, 'source' => 'server',
        'report_id' => 'seed-'.bin2hex(random_bytes(6)), 'use_case' => $useCase, 'provider' => $useCase === 'game_translate' ? 'soniox' : 'assemblyai',
        'duration_ms' => (int) ($minutes * 60_000), 'channels' => 1, 'billed_ms' => $useCase === 'game_translate' ? 0 : (int) ($minutes * 60_000),
        'unit_price_usd' => 0.26, 'cost_usd' => $usd, 'billable' => true, 'occurred_at' => now(),
    ]);
}

/** The grants kept for the signed-in device, oldest first. */
function sgGrants(object $test): Collection
{
    return SttGrant::query()->where('device_id', $test->device->id)->orderBy('minted_at')->orderBy('id')->get();
}

describe('the length of a session', function () {
    it('caps a token\'s session at what the month leaves on each channel, plus five minutes, which AssemblyAI ends it at', function () {
        app(SettingsRepository::class)->set('budget.monthly_minutes', 100);
        sgSpent($this, 40);

        // 60 minutes left: a dictation streams one channel.
        expect(sgDictation($this)->assertOk()->json('grants.0.max_session_seconds'))->toBe(60 * 60 + 300);
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), '/v3/token?expires_in_seconds=60&max_session_duration_seconds=3900'));
        // Live captions stream two channels: each has half.
        $captions = $this->postJson('/api/stt/token', ['use_case' => 'live_captions', 'session_id' => $this->openSession(), 'channels' => ['me', 'client']])->assertOk();
        expect(array_column($captions->json('grants'), 'max_session_seconds'))->toBe([2100, 2100]);

        // One minute left: still five minutes more, so a sentence is never cut at the last second.
        sgSpent($this, 59);
        expect(sgDictation($this)->assertOk()->json('grants.0.max_session_seconds'))->toBe(360);
    });

    it('caps it at the US$ limit and at the plan\'s minutes too, and at AssemblyAI\'s three hours with nothing to limit it', function () {
        expect(sgDictation($this)->assertOk()->json('grants.0.max_session_seconds'))->toBe(10800);

        // $1 left at $0.45 an hour of dictation: 8000 seconds.
        app(SettingsRepository::class)->set('budget.monthly_usd', 2.0);
        sgSpent($this, 0, 1.0);
        expect(sgDictation($this)->assertOk()->json('grants.0.max_session_seconds'))->toBe(8000 + 300);

        // The plan's minutes are the person's own: 20 left.
        app(SettingsRepository::class)->set('budget.monthly_usd', null);
        app(PlanLimits::class)->plan($this->device->workspace_id)->forceFill(['monthly_minutes' => 20])->save();
        expect(sgDictation($this)->assertOk()->json('grants.0.max_session_seconds'))->toBe(20 * 60 + 300);
    });

    it('keeps each grant with its full length and until when its report counts', function () {
        $this->freezeTime();
        app(SettingsRepository::class)->set('budget.monthly_minutes', 100);
        sgDictation($this)->assertOk();

        $grant = sgGrants($this)->sole();
        expect($grant->only(['user_id', 'workspace_id', 'kind', 'use_case', 'provider', 'channels', 'length_seconds']))->toMatchArray([
            'user_id' => $this->device->user_id, 'workspace_id' => $this->device->workspace_id, 'kind' => 'dictation', 'use_case' => 'dictation',
            'provider' => 'assemblyai', 'channels' => 1, 'length_seconds' => 6300,
        ])
            // The minute to open it, its session and five minutes for the report to arrive.
            ->and($grant->open_until->timestamp - now()->timestamp)->toBe(60 + 6300 + 300)
            ->and($grant->reported_at)->toBeNull()->and($grant->charged_at)->toBeNull();
    });

    it('keeps nothing while captions are off', function () {
        app(SettingsRepository::class)->set('captions.channels', 'off');
        $this->postJson('/api/stt/token', ['use_case' => 'live_captions', 'session_id' => $this->openSession()])->assertOk()->assertJsonPath('mode', 'off');

        expect(SttGrant::query()->count())->toBe(0);
    });
});

/**
 * Six live sessions with no report yet for the signed-in device's person, a dictation on each of six more of their
 * devices; returns those devices' tokens. The signed-in device is left as it was.
 *
 * @return list<string>
 */
function sgSixElsewhere(object $test): array
{
    $tokens = [];
    foreach (range(1, 6) as $_) {
        [, $token] = $test->enroll($test->device->user, platform: 'windows');
        sgDictation($test->asToken($token))->assertOk();
        $tokens[] = $token;
    }
    $test->asToken($test->token);

    return $tokens;
}

describe('grants with no report yet', function () {
    it('lets a person hold six live sessions, then answers 429 live_sessions_open until one is reported or runs out', function () {
        $this->freezeTime();
        $others = sgSixElsewhere($this);

        $refused = sgDictation($this)->assertStatus(429)->assertJsonPath('code', 'live_sessions_open')
            ->assertJsonPath('message', SttGrants::TOO_MANY);
        // What to do next, in Urdu too.
        $urdu = __(SttGrants::TOO_MANY, [], 'ur');
        expect($urdu)->not->toBe(SttGrants::TOO_MANY)->and(preg_match('/\p{Arabic}/u', $urdu))->toBe(1);
        $wait = (int) $refused->headers->get('Retry-After');
        expect($wait)->toBeGreaterThanOrEqual(15)->toBeLessThanOrEqual(600)
            ->and($refused->json('retry_after_ms'))->toBe($wait * 1000);
        // Live Translate waits too: they are the same person's live sessions.
        sgTranslate($this)->assertStatus(429)->assertJsonPath('code', 'live_sessions_open');

        // A report closes the grant it came under: one more may start.
        $this->travel(2)->minutes();
        sgReport($this->asToken($others[0]), ['ended_at' => now()->toIso8601String()])->assertCreated();
        sgDictation($this->asToken($this->token))->assertOk();
        // That device's next dictation adds no session; its Live Translate would.
        sgDictation($this)->assertOk();
        sgTranslate($this)->assertStatus(429);

        // Grants that ran out no longer count, reported or not.
        $this->travel(4)->hours();
        sgTranslate($this)->assertOk();
    });

    it('counts a device\'s grants of one kind as one session, so retries that never connected lock nobody out', function () {
        $this->freezeTime();
        foreach (range(1, 6) as $_) {
            sgDictation($this)->assertOk(); // the socket never opens, and today's apps send no report for it
        }

        sgDictation($this)->assertOk();
        expect(sgGrants($this))->toHaveCount(7);
        // Each kind of the device is one session: the person's other live sessions still start.
        sgTranslate($this)->assertOk();
        [, $laptop] = $this->enroll($this->device->user, platform: 'windows');
        sgDictation($this->asToken($laptop))->assertOk();
    });

    it('counts one person\'s grants only: another person, or another workspace, is never held back by them', function () {
        sgSixElsewhere($this);
        sgDictation($this)->assertStatus(429);

        [, $other] = $this->enroll();
        $this->asToken($other);
        sgDictation($this)->assertOk();
        expect(SttGrant::query()->where('user_id', $this->device->user_id)->count())->toBe(6);
    });

    it('still counts the live sessions of a device that was removed, each as one', function () {
        app(SettingsRepository::class)->set(SttGrants::SETTING, 2);
        foreach (range(1, 2) as $_) {
            [$laptop, $token] = $this->enroll($this->device->user, platform: 'windows');
            sgDictation($this->asToken($token))->assertOk();
            $laptop->delete();
        }

        sgDictation($this->asToken($this->token))->assertStatus(429);
        expect(SttGrant::query()->whereNull('device_id')->count())->toBe(2);
    });

    it('refuses the later of two token requests that passed the check at the same moment', function () {
        app(SettingsRepository::class)->set(SttGrants::SETTING, 1);
        [$laptop] = $this->enroll($this->device->user, platform: 'windows');
        $grants = app(SttGrants::class);
        // Both pass: neither grant is kept yet.
        $grants->assertRoom($this->device, SttGrants::KIND_DICTATION);
        $grants->assertRoom($laptop, SttGrants::KIND_DICTATION);

        $grants->note($this->device, SttGrants::KIND_DICTATION, 'dictation', 'assemblyai', 1, 600, 900);
        expect(fn () => $grants->note($laptop, SttGrants::KIND_DICTATION, 'dictation', 'assemblyai', 1, 600, 900))
            ->toThrow(fn (ApiError $e) => expect($e->getStatusCode())->toBe(429));
        expect(SttGrant::query()->pluck('device_id')->all())->toBe([$this->device->id]);
    });

    it('takes the number of live sessions from Admin › Settings, 1 to 50', function () {
        app(SettingsRepository::class)->set(SttGrants::SETTING, 2);
        sgDictation($this)->assertOk();
        sgTranslate($this)->assertOk();
        [, $laptop] = $this->enroll($this->device->user, platform: 'windows');
        sgDictation($this->asToken($laptop))->assertStatus(429);

        app(SettingsRepository::class)->set(SttGrants::SETTING, 500);
        expect(app(SttGrants::class)->openMax())->toBe(50);
        app(SettingsRepository::class)->set(SttGrants::SETTING, 'many');
        expect(app(SttGrants::class)->openMax())->toBe(6);
    });
});

it('counts no grant whose report never came by default, as today\'s apps send no report for a session that never connected', function () {
    $this->freezeTime();
    sgDictation($this)->assertOk();
    $this->travel(4)->hours();

    expect(app(SttGrants::class)->chargesUnreported())->toBeFalse();
    $this->artisan('stt:charge-unreported')->assertSuccessful()->expectsOutput('0 live sessions counted at their full length.');
    expect(UsageLedgerEntry::query()->count())->toBe(0);
});

describe('the charge of a grant whose report never came', function () {
    // Off by default (today's apps send no report for a session that never connected); these are with it turned on.
    beforeEach(fn () => app(SettingsRepository::class)->set(SttGrants::CHARGE_SETTING, true));

    it('counts it at its full length once it ran out, in the month it was given, once', function () {
        $this->freezeTime();
        $minted = now()->toImmutable();
        sgDictation($this)->assertOk();
        $grant = sgGrants($this)->sole();

        // Not before it ran out, and half an hour more for a report queued on a device that was offline.
        $this->travelTo($grant->open_until->copy()->addMinutes(29));
        $this->artisan('stt:charge-unreported')->assertSuccessful()->expectsOutput('0 live sessions counted at their full length.');
        expect(UsageLedgerEntry::query()->count())->toBe(0);

        $this->travel(2)->minutes();
        $this->artisan('stt:charge-unreported')->assertSuccessful()->expectsOutput('1 live session counted at its full length.');
        $charge = UsageLedgerEntry::query()->sole();
        expect($charge->only(['user_id', 'workspace_id', 'device_id', 'report_id', 'source', 'use_case', 'provider', 'duration_ms', 'channels', 'billed_ms', 'model', 'billable']))->toMatchArray([
            'user_id' => $this->device->user_id, 'workspace_id' => $this->device->workspace_id, 'device_id' => $this->device->id, 'report_id' => 'grant/'.$grant->id,
            'source' => 'server', 'use_case' => 'dictation', 'provider' => 'assemblyai', 'duration_ms' => 10_800_000, 'channels' => 1, 'billed_ms' => 10_800_000,
            'model' => SttGrants::CHARGE_MODEL, 'billable' => true,
        ])
            ->and($charge->cost_usd)->toEqualWithDelta(1.35, 1e-6)
            ->and($charge->occurred_at->toDateTimeString())->toBe($minted->toDateTimeString())
            ->and($grant->fresh()->charged_at)->not->toBeNull()->and($grant->fresh()->charged_ms)->toBe(10_800_000);

        // Once: the next run finds nothing to charge.
        $this->artisan('stt:charge-unreported')->assertSuccessful();
        expect(UsageLedgerEntry::query()->count())->toBe(1);
    });

    it('bills a report that comes after the charge only for what goes beyond it', function () {
        $this->freezeTime();
        app(SettingsRepository::class)->set('budget.monthly_minutes', 1000);
        sgSpent($this, 960);
        sgDictation($this)->assertOk();
        $grant = sgGrants($this)->sole();
        expect($grant->length_seconds)->toBe(40 * 60 + 300);
        $this->travelTo($grant->open_until->copy()->addHour());
        $this->artisan('stt:charge-unreported')->assertSuccessful();

        // A report of 50 minutes comes late: 45 were charged, 5 more are billed.
        $late = sgReport($this, ['streamed_ms' => 50 * 60_000])->assertCreated();
        expect($late->json('report.billed_ms'))->toBe(5 * 60_000)
            ->and($grant->fresh()->reported_ms)->toBe(50 * 60_000);
        // Another report under it, later still, is billed in full: the charge is used up.
        sgReport($this, ['streamed_ms' => 60_000])->assertCreated()->assertJsonPath('report.billed_ms', 60_000);
    });

    it('matches a report that comes after its grant was charged to that grant, never to a newer one', function () {
        $this->freezeTime();
        app(SettingsRepository::class)->set('budget.monthly_minutes', 1000);
        sgSpent($this, 960);
        sgDictation($this)->assertOk();
        $asleep = sgGrants($this)->sole();
        $began = now()->copy();
        // The laptop sleeps with the session's report still queued: its grant is charged meanwhile (45 minutes).
        $this->travelTo($asleep->open_until->copy()->addHour());
        $this->artisan('stt:charge-unreported')->assertSuccessful();
        // It wakes, and dictation starts again (the admin raised the limit the charge used up): a newer grant.
        app(SettingsRepository::class)->set('budget.monthly_minutes', 5000);
        sgDictation($this)->assertOk();
        $newer = sgGrants($this)->last();

        // Then the queued report comes: 30 minutes that ended long before the newer grant, all within the charge.
        sgReport($this, ['streamed_ms' => 30 * 60_000, 'ended_at' => $began->copy()->addMinutes(31)->toIso8601String()])
            ->assertCreated()->assertJsonPath('report.billed_ms', 0);
        expect($asleep->fresh()->reported_ms)->toBe(30 * 60_000)
            ->and($newer->fresh()->reported_at)->toBeNull();
    });

    it('still charges a grant whose device was removed before its report came', function () {
        $this->freezeTime();
        sgDictation($this)->assertOk();
        $grant = sgGrants($this)->sole();
        $this->device->delete();

        $this->travel(5)->hours();
        $this->artisan('stt:charge-unreported')->assertSuccessful();
        expect($grant->fresh()->device_id)->toBeNull()
            ->and(UsageLedgerEntry::query()->where('report_id', 'grant/'.$grant->id)->sole()->user_id)->toBe($grant->user_id);
    });

    it('closes a reported grant and the device\'s older grants of that kind, which were never used, with nothing to charge', function () {
        $this->freezeTime();
        sgDictation($this)->assertOk();
        $this->travel(1)->minutes();
        sgDictation($this)->assertOk();
        $this->travel(1)->minutes();
        sgDictation($this)->assertOk();
        $captions = $this->postJson('/api/stt/token', ['use_case' => 'live_captions', 'session_id' => $this->openSession()])->assertOk();
        [$first, $second, $third] = sgGrants($this)->where('kind', 'dictation')->values()->all();

        // Five minutes of dictation from the third grant on.
        $this->travel(6)->minutes();
        sgReport($this, ['streamed_ms' => 5 * 60_000, 'ended_at' => now()->toIso8601String()])->assertCreated();

        expect($third->fresh()->reported_ms)->toBe(5 * 60_000)
            ->and($first->fresh()->reported_at)->not->toBeNull()->and($first->fresh()->reported_ms)->toBe(0)
            ->and($second->fresh()->reported_at)->not->toBeNull()
            // Live captions are another kind: still open.
            ->and(sgGrants($this)->firstWhere('kind', 'captions')->reported_at)->toBeNull();
        expect($captions->json('provider'))->toBe('assemblyai');

        $this->travel(5)->hours();
        $this->artisan('stt:charge-unreported')->assertSuccessful();
        expect(UsageLedgerEntry::query()->where('report_id', 'like', 'grant/%')->pluck('use_case')->all())->toBe(['live_captions']);
    });

    it('never closes or charges another person\'s grants with a report', function () {
        $this->freezeTime();
        [$otherDevice, $other] = $this->enroll();
        $this->asToken($other);
        sgDictation($this)->assertOk();
        $this->asToken($this->token);
        sgDictation($this)->assertOk();
        $this->travel(5)->minutes();

        sgReport($this, ['streamed_ms' => 60_000, 'ended_at' => now()->toIso8601String()])->assertCreated();

        expect(SttGrant::query()->where('device_id', $otherDevice->id)->sole()->reported_at)->toBeNull()
            ->and(SttGrant::query()->where('device_id', $this->device->id)->sole()->reported_at)->not->toBeNull();
    });

    it('counts a practice\'s grant as its speech: dictation\'s price on one channel, against Practice\'s budget', function () {
        $grant = app(SttGrants::class)->note($this->device, SttGrants::KIND_PRACTICE, 'practice', 'assemblyai', 1, 600, 900);

        $charge = app(UsageLedger::class)->recordGrantCharge($grant);

        expect($charge->only(['use_case', 'channels', 'duration_ms', 'billed_ms']))->toMatchArray(['use_case' => 'practice', 'channels' => 1, 'duration_ms' => 600_000, 'billed_ms' => 0])
            ->and($charge->cost_usd)->toEqualWithDelta(0.075, 1e-6);
    });

    it('closes them with nothing on them while the charge is turned off, so turning it on again charges no old one', function () {
        $this->freezeTime();
        app(SettingsRepository::class)->set(SttGrants::CHARGE_SETTING, false);
        sgDictation($this)->assertOk();
        $this->travel(4)->hours();

        $this->artisan('stt:charge-unreported')->assertSuccessful()->expectsOutput('0 live sessions counted at their full length.');
        app(SettingsRepository::class)->set(SttGrants::CHARGE_SETTING, true);
        $this->artisan('stt:charge-unreported')->assertSuccessful();

        expect(UsageLedgerEntry::query()->count())->toBe(0)
            ->and(sgGrants($this)->sole()->charged_at)->not->toBeNull()->and(sgGrants($this)->sole()->charged_ms)->toBe(0);
    });

    it('runs every five minutes', function () {
        $events = collect(app(Schedule::class)->events())
            ->filter(fn ($e) => str_contains((string) $e->command, 'stt:charge-unreported'));

        expect($events)->toHaveCount(1)->and($events->first()->expression)->toBe('*/5 * * * *');
    });
});

describe('Live Translate', function () {
    it('gives a key for at most what the month\'s budget leaves, plus five minutes, and keeps it', function () {
        $this->freezeTime();
        sgTranslate($this)->assertOk()->assertJsonPath('expires_at', now()->addSeconds(600)->toAtomString());
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'temporary-api-key') && $r['expires_in_seconds'] === 600);

        // $0.01 left of $1 at $0.18 an hour: 200 seconds, and five minutes more.
        app(SettingsRepository::class)->set('live_translate.monthly_usd', 1.0);
        sgSpent($this, 0, 0.99, 'game_translate');
        sgTranslate($this)->assertOk()->assertJsonPath('expires_at', now()->addSeconds(500)->toAtomString());
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'temporary-api-key') && $r['expires_in_seconds'] === 500);

        $key = sgGrants($this)->last();
        expect($key->only(['kind', 'use_case', 'provider', 'channels', 'length_seconds']))->toMatchArray(['kind' => 'translate', 'use_case' => 'game_translate', 'provider' => 'soniox', 'channels' => 1, 'length_seconds' => 500])
            // Opened at its last second, its stream may run what the budget leaves too.
            ->and($key->open_until->timestamp - now()->timestamp)->toBe(500 + 500 + 300);
    });

    it('counts a key no report came under at its lifetime, in Live Translate\'s own budget', function () {
        app(SettingsRepository::class)->set(SttGrants::CHARGE_SETTING, true);
        $this->freezeTime();
        sgTranslate($this, 'watch')->assertOk();
        $key = sgGrants($this)->sole();
        $this->travelTo($key->open_until->copy()->addMinutes(31));

        $this->artisan('stt:charge-unreported')->assertSuccessful();

        $charge = UsageLedgerEntry::query()->sole();
        expect($charge->only(['use_case', 'provider', 'duration_ms', 'channels']))->toMatchArray(['use_case' => 'watch_translate', 'provider' => 'soniox', 'duration_ms' => 600_000, 'channels' => 1])
            ->and($charge->cost_usd)->toEqualWithDelta(0.03, 1e-6)
            ->and(app(LiveTranslateBudget::class)->spentUsd($this->device->workspace_id))->toEqualWithDelta(0.03, 1e-6)
            // Live Translate has its own budget: never the transcription limit.
            ->and(app(UsageSummary::class)->toArray()['cost_usd'])->toEqual(0.0);
    });

    it('takes a stream\'s report as the key it opened with, and the next key the phone fetched while it streamed', function () {
        $this->freezeTime();
        sgTranslate($this)->assertOk();
        $this->travel(510)->seconds();
        // Fetched ahead of time, 90 seconds before the first key expires, while the stream runs.
        sgTranslate($this)->assertOk();
        $this->travel(15)->minutes();
        sgReport($this, ['use_case' => 'game_translate', 'provider' => 'soniox', 'streamed_ms' => 23 * 60_000, 'ended_at' => now()->toIso8601String()])->assertCreated();

        expect(sgGrants($this)->pluck('reported_at')->filter()->count())->toBe(2);
        $this->travel(6)->hours();
        $this->artisan('stt:charge-unreported')->assertSuccessful();
        expect(UsageLedgerEntry::query()->where('report_id', 'like', 'grant/%')->count())->toBe(0);
    });
});

it('lets the admin set the live sessions one person may hold and turn the charge on and off (off by default)', function () {
    $this->actingAs(Fx::superAdmin(), 'web');
    WebProof::remember(); // spend limits ask Confirm it's you (Security/AdminSpendProofTest)
    Filament::setCurrentPanel('app');

    Livewire::test(Settings::class)->assertFormSet(['open_live_sessions' => 6, 'charge_unreported' => false])
        ->fillForm(['charge_unreported' => true])->call('save')->assertHasNoFormErrors();
    expect(app(SttGrants::class)->chargesUnreported())->toBeTrue();
    Livewire::test(Settings::class)->assertFormSet(['charge_unreported' => true])
        ->fillForm(['open_live_sessions' => 0])->call('save')->assertHasFormErrors(['open_live_sessions']);
    Livewire::test(Settings::class)->fillForm(['open_live_sessions' => 51])->call('save')->assertHasFormErrors(['open_live_sessions']);
    Livewire::test(Settings::class)->fillForm(['open_live_sessions' => 3, 'charge_unreported' => false])->call('save')->assertHasNoFormErrors();

    expect(app(SttGrants::class)->openMax())->toBe(3)->and(app(SttGrants::class)->chargesUnreported())->toBeFalse();
    Livewire::test(Settings::class)->assertFormSet(['open_live_sessions' => 3, 'charge_unreported' => false]);
});

it('creates and drops its table', function () {
    expect(Schema::hasTable('stt_grants'))->toBeTrue();

    $this->artisan('migrate:rollback', ['--path' => ['database/migrations/2027_01_30_000001_create_stt_grants.php']])->assertSuccessful();
    expect(Schema::hasTable('stt_grants'))->toBeFalse();

    $this->artisan('migrate')->assertSuccessful();
    expect(Schema::hasColumns('stt_grants', ['kind', 'length_seconds', 'open_until', 'reported_at', 'charged_at', 'charged_ms']))->toBeTrue();
});

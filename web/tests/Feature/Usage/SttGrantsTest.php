<?php

declare(strict_types=1);

use App\Exceptions\ApiError;
use App\Filament\Admin\Pages\Settings;
use App\Models\Plan;
use App\Models\Setting;
use App\Models\SttGrant;
use App\Models\UsageLedgerEntry;
use App\Models\Workspace;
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
 * month leaves, a person holding too many grants with no usage report waits for one to end, a person starts only so
 * many in an hour, and a grant whose report never comes, from an app that reports every grant, is counted once it ran
 * out (at most 10 minutes on each channel). Live Translate's Soniox key the same.
 */

beforeEach(function () {
    // Since 2.0.0-bz the 15-minute grants of 2.0.0-by are Admin's streaming.short_grants, off until the release; these tests are written for them on.
    app(SettingsRepository::class)->set(SttGrants::SHORT_SETTING, true);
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

/** A dictation token for the signed-in device: one channel, as the apps ask for one ([$all]: from an app that reports every grant). */
function sgDictation(object $test, bool $all = false): TestResponse
{
    return $test->postJson('/api/stt/token', ['use_case' => 'dictation', ...($all ? ['reports_all' => true] : [])]);
}

/** A Live Translate key for the signed-in device ([$all]: from an app that reports every key). */
function sgTranslate(object $test, string $mode = 'game', bool $all = false): TestResponse
{
    return $test->postJson('/api/live-translate/token', ['mode' => $mode, 'target_language' => 'en', ...($all ? ['reports_all' => true] : [])]);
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
        sgSpent($this, 96);

        // 4 minutes left: a dictation streams one channel.
        expect(sgDictation($this)->assertOk()->json('grants.0.max_session_seconds'))->toBe(4 * 60 + 300);
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), '/v3/token?expires_in_seconds=15&max_session_duration_seconds=540'));
        // Live captions stream two channels: each has half.
        $captions = $this->postJson('/api/stt/token', ['use_case' => 'live_captions', 'session_id' => $this->openSession(), 'channels' => ['me', 'client']])->assertOk();
        expect(array_column($captions->json('grants'), 'max_session_seconds'))->toBe([2 * 60 + 300, 2 * 60 + 300]);

        // One minute left: still five minutes more, so a sentence is never cut at the last second.
        sgSpent($this, 3);
        expect(sgDictation($this)->assertOk()->json('grants.0.max_session_seconds'))->toBe(360);
    });

    it('caps it at the US$ limit and at the plan\'s minutes too, and at 15 minutes with nothing to limit it', function () {
        // Since 2.0.0-by 15 minutes, with or without `reports_all` (before, AssemblyAI's three hours).
        expect(sgDictation($this)->assertOk()->json('grants.0.max_session_seconds'))->toBe(900);
        // Settled, so its full cost no longer counts in the server's US$ limit (2.0.0-bx).
        sgReport($this, ['streamed_ms' => 0, 'grant_id' => sgGrants($this)->sole()->id])->assertCreated();

        // 5 cents left at $0.45 an hour of dictation: 400 seconds.
        app(SettingsRepository::class)->set('budget.monthly_usd', 2.0);
        sgSpent($this, 0, 1.95);
        expect(sgDictation($this)->assertOk()->json('grants.0.max_session_seconds'))->toBe((int) floor((2.0 - 1.95) / 0.45 * 3600) + 300);

        // The plan's minutes are the person's own: 5 left.
        app(SettingsRepository::class)->set('budget.monthly_usd', null);
        app(PlanLimits::class)->plan($this->device->workspace_id)->forceFill(['monthly_minutes' => 5])->save();
        expect(sgDictation($this)->assertOk()->json('grants.0.max_session_seconds'))->toBe(5 * 60 + 300);
    });

    it('gives every grant at most 15 minutes, with or without reports_all, and still less when less is left (2.0.0-by)', function () {
        // Nothing to limit it: 15 minutes, which AssemblyAI ends it at; an app that leaves out `reports_all` gets no more.
        expect(sgDictation($this, all: true)->assertOk()->json('grants.0.max_session_seconds'))->toBe(900);
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'max_session_duration_seconds=900'));
        expect(sgGrants($this)->last()->length_seconds)->toBe(900);
        expect(sgDictation($this)->assertOk()->json('grants.0.max_session_seconds'))->toBe(900);

        // Five minutes left: those and five more, under the 15.
        app(SettingsRepository::class)->set('budget.monthly_minutes', 100);
        sgSpent($this, 95);
        expect(sgDictation($this, all: true)->assertOk()->json('grants.0.max_session_seconds'))->toBe(5 * 60 + 300);
    });

    it('gives a grant up to three hours while short grants are off, and keeps the rest of 2.0.0-by (2.0.0-bz)', function () {
        app(SettingsRepository::class)->set(SttGrants::SHORT_SETTING, false);
        $this->freezeTime();

        // Nothing to limit it: AssemblyAI's three hours, as before 2.0.0-by, in the answer, the grant and AssemblyAI's token.
        $answer = sgDictation($this, all: true)->assertOk();
        expect($answer->json('grants.0.max_session_seconds'))->toBe(SttGrants::LONG_SESSION_SECONDS)->toBe(10800)
            // Still 2.0.0-by's 15 seconds to open it, and the grant's id for its report.
            ->and(strtotime((string) $answer->json('grants.0.redeem_by')) - now()->timestamp)->toBe(15)
            ->and($answer->json('grant_id'))->toBe(sgGrants($this)->last()->id);
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'max_session_duration_seconds=10800'));
        expect(sgGrants($this)->last()->only(['length_seconds', 'reports_all']))->toBe(['length_seconds' => 10800, 'reports_all' => true]);

        // What is left still limits it, as with short grants on.
        app(SettingsRepository::class)->set('budget.monthly_minutes', 100);
        sgSpent($this, 95);
        expect(sgDictation($this, all: true)->assertOk()->json('grants.0.max_session_seconds'))->toBe(5 * 60 + 300);

        // On again: 15 minutes at most.
        app(SettingsRepository::class)->set('budget.monthly_minutes', null);
        app(SettingsRepository::class)->set(SttGrants::SHORT_SETTING, true);
        expect(sgDictation($this)->assertOk()->json('grants.0.max_session_seconds'))->toBe(900);
    });

    it('keeps each grant with its full length and until when its report counts', function () {
        $this->freezeTime();
        app(SettingsRepository::class)->set('budget.monthly_minutes', 100);
        sgSpent($this, 95);
        sgDictation($this)->assertOk();

        $grant = sgGrants($this)->sole();
        expect($grant->only(['user_id', 'workspace_id', 'kind', 'use_case', 'provider', 'channels', 'length_seconds']))->toMatchArray([
            'user_id' => $this->device->user_id, 'workspace_id' => $this->device->workspace_id, 'kind' => 'dictation', 'use_case' => 'dictation',
            'provider' => 'assemblyai', 'channels' => 1, 'length_seconds' => 600,
        ])
            // The 15 seconds to open it (2.0.0-by; was a minute), its session and five minutes for the report to arrive.
            ->and($grant->open_until->timestamp - now()->timestamp)->toBe(15 + 600 + 300)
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

    it('counts a device\'s first two grants of one kind as one session, and each one more as another', function () {
        $this->freezeTime();
        // A start and a retry that never connected, with no report: one session. Five more sessions fill the six.
        sgDictation($this)->assertOk();
        sgDictation($this)->assertOk();
        foreach (range(1, 5) as $_) {
            sgDictation($this)->assertOk();
        }
        expect(sgGrants($this))->toHaveCount(7);
        // Seven grants with no report on one device are six sessions: the next one, of any kind, on any device, waits.
        sgDictation($this)->assertStatus(429)->assertJsonPath('code', 'live_sessions_open');
        sgTranslate($this)->assertStatus(429);
        [, $laptop] = $this->enroll($this->device->user, platform: 'windows');
        sgDictation($this->asToken($laptop))->assertStatus(429);
        expect(sgGrants($this))->toHaveCount(7);
    });

    it('lets an app settle each retry that never connected with a 0 ms report naming its grant, so retries lock nobody out', function () {
        $this->freezeTime();
        foreach (range(1, 10) as $_) {
            $id = sgDictation($this, all: true)->assertOk()->json('grant_id');
            expect($id)->toBeString();
            sgReport($this, ['streamed_ms' => 0, 'grant_id' => $id, 'ended_at' => now()->toIso8601String()])->assertCreated()->assertJsonPath('report.billed_ms', 0);
        }

        expect(sgGrants($this)->whereNull('reported_at'))->toHaveCount(0);
        sgDictation($this)->assertOk();
        sgTranslate($this)->assertOk();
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

it('never counts a grant whose report never came from an older app, which sends no report for a session that never connected', function () {
    $this->freezeTime();
    sgDictation($this)->assertOk();
    $this->travel(4)->hours();

    // On by default since 2.0.0-bx, for apps that report every grant only.
    expect(app(SttGrants::class)->chargesUnreported())->toBeTrue();
    $this->artisan('stt:charge-unreported')->assertSuccessful()->expectsOutput('0 live sessions with no usage report counted.');
    expect(UsageLedgerEntry::query()->count())->toBe(0)->and(sgGrants($this)->sole()->charged_ms)->toBe(0);
});

describe('the charge of a grant whose report never came', function () {
    // On by default since 2.0.0-bx, for grants from apps that report every grant (reports_all).
    beforeEach(fn () => app(SettingsRepository::class)->set(SttGrants::CHARGE_SETTING, true));

    it('counts it at 10 minutes on each channel once it ran out, never its full length, in the month it was given, once', function () {
        $this->freezeTime();
        $minted = now()->toImmutable();
        sgDictation($this, all: true)->assertOk();
        $grant = sgGrants($this)->sole();

        // Not before it ran out, and half an hour more for a report queued on a device that was offline.
        $this->travelTo($grant->open_until->copy()->addMinutes(29));
        $this->artisan('stt:charge-unreported')->assertSuccessful()->expectsOutput('0 live sessions with no usage report counted.');
        expect(UsageLedgerEntry::query()->count())->toBe(0);

        $this->travel(2)->minutes();
        $this->artisan('stt:charge-unreported')->assertSuccessful()->expectsOutput('1 live session with no usage report counted.');
        $charge = UsageLedgerEntry::query()->sole();
        expect($charge->only(['user_id', 'workspace_id', 'device_id', 'report_id', 'source', 'use_case', 'provider', 'duration_ms', 'channels', 'billed_ms', 'model', 'billable']))->toMatchArray([
            'user_id' => $this->device->user_id, 'workspace_id' => $this->device->workspace_id, 'device_id' => $this->device->id, 'report_id' => 'grant/'.$grant->id,
            'source' => 'server', 'use_case' => 'dictation', 'provider' => 'assemblyai', 'duration_ms' => 600_000, 'channels' => 1, 'billed_ms' => 600_000,
            'model' => SttGrants::CHARGE_MODEL, 'billable' => true,
        ])
            // A 15-minute grant (2.0.0-by): 10 minutes at $0.45 an hour, so an honest app that crashed and was never
            // reopened pays little.
            ->and($grant->length_seconds)->toBe(900)
            ->and($charge->cost_usd)->toEqualWithDelta(0.075, 1e-6)
            ->and($charge->occurred_at->toDateTimeString())->toBe($minted->toDateTimeString())
            ->and($grant->fresh()->charged_at)->not->toBeNull()->and($grant->fresh()->charged_ms)->toBe(600_000);

        // Once: the next run finds nothing to charge.
        $this->artisan('stt:charge-unreported')->assertSuccessful();
        expect(UsageLedgerEntry::query()->count())->toBe(1);
    });

    it('bills a report that comes after the charge only for what goes beyond it', function () {
        $this->freezeTime();
        app(SettingsRepository::class)->set('budget.monthly_minutes', 1000);
        sgSpent($this, 960);
        sgDictation($this, all: true)->assertOk();
        $grant = sgGrants($this)->sole();
        // 40 minutes left, but at most 15 a grant for an app that reports every grant (2.0.0-by).
        expect($grant->length_seconds)->toBe(900);
        $this->travelTo($grant->open_until->copy()->addHour());
        $this->artisan('stt:charge-unreported')->assertSuccessful();

        // A report of 50 minutes comes late: 10 were charged, 40 more are billed.
        $late = sgReport($this, ['streamed_ms' => 50 * 60_000])->assertCreated();
        expect($late->json('report.billed_ms'))->toBe(40 * 60_000)
            ->and($grant->fresh()->reported_ms)->toBe(50 * 60_000);
        // Another report under it, later still, is billed in full: the charge is used up.
        sgReport($this, ['streamed_ms' => 60_000])->assertCreated()->assertJsonPath('report.billed_ms', 60_000);
    });

    it('matches a report that comes after its grant was charged to that grant, never to a newer one', function () {
        $this->freezeTime();
        app(SettingsRepository::class)->set('budget.monthly_minutes', 1000);
        sgSpent($this, 960);
        sgDictation($this, all: true)->assertOk();
        $asleep = sgGrants($this)->sole();
        $began = now()->copy();
        // The laptop sleeps with the session's report still queued: its grant is charged meanwhile (10 minutes).
        $this->travelTo($asleep->open_until->copy()->addHour());
        $this->artisan('stt:charge-unreported')->assertSuccessful();
        // It wakes, and dictation starts again (the admin raised the limit the charge used up): a newer grant.
        app(SettingsRepository::class)->set('budget.monthly_minutes', 5000);
        sgDictation($this)->assertOk();
        $newer = sgGrants($this)->last();

        // Then the queued report comes: 30 minutes that ended long before the newer grant, 10 of them charged already.
        sgReport($this, ['streamed_ms' => 30 * 60_000, 'ended_at' => $began->copy()->addMinutes(31)->toIso8601String()])
            ->assertCreated()->assertJsonPath('report.billed_ms', 20 * 60_000);
        expect($asleep->fresh()->reported_ms)->toBe(30 * 60_000)
            ->and($newer->fresh()->reported_at)->toBeNull();
    });

    it('still charges a grant whose device was removed before its report came', function () {
        $this->freezeTime();
        sgDictation($this, all: true)->assertOk();
        $grant = sgGrants($this)->sole();
        $this->device->delete();

        $this->travel(5)->hours();
        $this->artisan('stt:charge-unreported')->assertSuccessful();
        expect($grant->fresh()->device_id)->toBeNull()
            ->and(UsageLedgerEntry::query()->where('report_id', 'grant/'.$grant->id)->sole()->user_id)->toBe($grant->user_id);
    });

    it('closes only the grant a report names or came under, so one short report cannot settle the device\'s other grants', function () {
        $this->freezeTime();
        $first = sgDictation($this, all: true)->assertOk()->json('grant_id');
        $this->travel(1)->minutes();
        $second = sgDictation($this, all: true)->assertOk()->json('grant_id');
        $this->travel(1)->minutes();
        $third = sgDictation($this, all: true)->assertOk()->json('grant_id');
        $captions = $this->postJson('/api/stt/token', ['use_case' => 'live_captions', 'session_id' => $this->openSession(), 'reports_all' => true])->assertOk();

        // Five minutes of dictation from the third grant on, then the first one settled as never used.
        $this->travel(6)->minutes();
        sgReport($this, ['streamed_ms' => 5 * 60_000, 'ended_at' => now()->toIso8601String()])->assertCreated();
        sgReport($this, ['streamed_ms' => 0, 'grant_id' => $first])->assertCreated();

        $by = sgGrants($this)->keyBy('id');
        expect($by[$third]->reported_ms)->toBe(5 * 60_000)
            ->and($by[$first]->reported_at)->not->toBeNull()->and($by[$first]->reported_ms)->toBe(0)
            // The second one was not named: still open, and charged once it runs out.
            ->and($by[$second]->reported_at)->toBeNull()
            ->and(sgGrants($this)->firstWhere('kind', 'captions')->reported_at)->toBeNull();
        expect($captions->json('provider'))->toBe('assemblyai')->and($captions->json('grant_id'))->toBe(sgGrants($this)->firstWhere('kind', 'captions')->id);

        $this->travel(5)->hours();
        $this->artisan('stt:charge-unreported')->assertSuccessful();
        expect(UsageLedgerEntry::query()->where('report_id', 'like', 'grant/%')->orderBy('report_id')->pluck('report_id')->all())
            ->toEqualCanonicalizing(['grant/'.$second, 'grant/'.sgGrants($this)->firstWhere('kind', 'captions')->id]);
    });

    it('takes a report by the grant it names, never another device\'s, whatever its times say', function () {
        $this->freezeTime();
        $older = sgDictation($this, all: true)->assertOk()->json('grant_id');
        $this->travel(2)->minutes();
        $newer = sgDictation($this, all: true)->assertOk()->json('grant_id');
        [, $laptop] = $this->enroll($this->device->user, platform: 'windows');
        $theirs = sgDictation($this->asToken($laptop), all: true)->assertOk()->json('grant_id');
        $this->asToken($this->token);

        // By its times this report would be the newer grant's; it names the older one.
        sgReport($this, ['streamed_ms' => 60_000, 'grant_id' => $older, 'ended_at' => now()->toIso8601String()])->assertCreated();
        // Naming the laptop's grant from this device is a report under no named grant: matched by time among its own.
        sgReport($this, ['streamed_ms' => 30_000, 'grant_id' => $theirs, 'ended_at' => now()->toIso8601String()])->assertCreated();

        expect(SttGrant::query()->find($older)->reported_ms)->toBe(60_000)
            ->and(SttGrant::query()->find($newer)->reported_ms)->toBe(30_000)
            ->and(SttGrant::query()->find($theirs)->reported_at)->toBeNull();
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

        $this->artisan('stt:charge-unreported')->assertSuccessful()->expectsOutput('0 live sessions with no usage report counted.');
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
        // Since 2.0.0-by Soniox ends each stream the key opens at what the budget leaves (here its 300 minutes).
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'temporary-api-key') && $r['expires_in_seconds'] === 600
            && $r['max_session_duration_seconds'] === 18000 && ! isset($r['single_use']));

        // $0.01 left of $1 at $0.18 an hour: 200 seconds, and five minutes more.
        app(SettingsRepository::class)->set('live_translate.monthly_usd', 1.0);
        sgSpent($this, 0, 0.99, 'game_translate');
        sgTranslate($this)->assertOk()->assertJsonPath('expires_at', now()->addSeconds(500)->toAtomString());
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'temporary-api-key') && $r['expires_in_seconds'] === 500 && $r['max_session_duration_seconds'] === 500);

        $key = sgGrants($this)->last();
        expect($key->only(['kind', 'use_case', 'provider', 'channels', 'length_seconds']))->toMatchArray(['kind' => 'translate', 'use_case' => 'game_translate', 'provider' => 'soniox', 'channels' => 1, 'length_seconds' => 500])
            // Opened at its last second, its stream may run what the budget leaves too.
            ->and($key->open_until->timestamp - now()->timestamp)->toBe(500 + 500 + 300);
    });

    it('counts a key no report came under at its lifetime, in Live Translate\'s own budget and the server\'s cost', function () {
        app(SettingsRepository::class)->set(SttGrants::CHARGE_SETTING, true);
        $this->freezeTime();
        expect(sgTranslate($this, 'watch', all: true)->assertOk()->json('grant_id'))->toBe(sgGrants($this)->sole()->id);
        $key = sgGrants($this)->sole();
        $this->travelTo($key->open_until->copy()->addMinutes(31));

        $this->artisan('stt:charge-unreported')->assertSuccessful();

        $charge = UsageLedgerEntry::query()->sole();
        expect($charge->only(['use_case', 'provider', 'duration_ms', 'channels']))->toMatchArray(['use_case' => 'watch_translate', 'provider' => 'soniox', 'duration_ms' => 600_000, 'channels' => 1])
            ->and($charge->cost_usd)->toEqualWithDelta(0.03, 1e-6)
            ->and(app(LiveTranslateBudget::class)->spentUsd($this->device->workspace_id))->toEqualWithDelta(0.03, 1e-6)
            // Since 2.0.0-cb the server's US$ limit counts it too, never a workspace's own totals or any minutes.
            ->and(app(UsageSummary::class)->toArray()['cost_usd'])->toEqual(0.03)
            ->and(app(UsageSummary::class)->toArray()['minutes'])->toEqual(0.0)
            ->and(app(UsageSummary::class)->toArray($this->device->workspace_id)['cost_usd'])->toEqual(0.0);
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

it('lets the admin turn the 15-minute sessions on and off, off on a fresh server (2.0.0-bz)', function () {
    $this->actingAs(Fx::superAdmin(), 'web');
    WebProof::remember();
    Filament::setCurrentPanel('app');
    // No row stored: the default, off.
    Setting::query()->where('key', SttGrants::SHORT_SETTING)->delete();
    app()->forgetInstance(SettingsRepository::class);
    expect(app(SttGrants::class)->shortGrants())->toBeFalse()->and(app(SttGrants::class)->longestSession())->toBe(10800);

    Livewire::test(Settings::class)->assertFormSet(['short_grants' => false])
        ->fillForm(['short_grants' => true])->call('save')->assertHasNoFormErrors();
    expect(app(SttGrants::class)->shortGrants())->toBeTrue()->and(app(SttGrants::class)->longestSession())->toBe(900);
    Livewire::test(Settings::class)->assertFormSet(['short_grants' => true])
        ->fillForm(['short_grants' => false])->call('save')->assertHasNoFormErrors();
    expect(app(SttGrants::class)->shortGrants())->toBeFalse();
});

describe('apps that report every grant (2.0.0-ca)', function () {
    it('gives every app its key while the switch is off, as on a fresh server', function () {
        Setting::query()->where('key', SttGrants::REPORTS_SETTING)->delete();
        app()->forgetInstance(SettingsRepository::class);

        expect(app(SttGrants::class)->reportsRequired())->toBeFalse();
        sgDictation($this)->assertOk();
        sgTranslate($this)->assertOk();
        $this->postJson('/api/stt/token', ['use_case' => 'live_captions', 'session_id' => $this->openSession()])->assertOk();
    });

    it('tells an app that does not report every grant to update while the switch is on, and gives it nothing', function () {
        app(SettingsRepository::class)->set(SttGrants::REPORTS_SETTING, true);

        // not_allowed: a code whose message the desktop apps from before 2.0.0-bx show as it comes (their plain codes);
        // the phone's say live captions are not available. Never a 401, which would sign the app out.
        $captions = $this->postJson('/api/stt/token', ['use_case' => 'live_captions', 'session_id' => $this->openSession()]);
        $captions->assertStatus(403)->assertJsonPath('code', 'not_allowed')->assertJsonPath('message', 'Update EchoLedger to keep using live captions.');
        sgDictation($this)->assertStatus(403)->assertJsonPath('code', 'not_allowed')->assertJsonPath('message', 'Update EchoLedger to keep using dictation.');
        sgTranslate($this)->assertStatus(403)->assertJsonPath('code', 'not_allowed')->assertJsonPath('message', 'Update EchoLedger to keep using Live Translate.');
        // No key was asked of a provider, and nothing is held or counted for the person.
        Http::assertNotSent(fn (HttpRequest $r): bool => str_contains($r->url(), 'assemblyai.com/v3/token') || str_contains($r->url(), 'temporary-api-key'));
        expect(sgGrants($this))->toHaveCount(0);
    });

    it('still gives an app that reports every grant its keys while the switch is on', function () {
        app(SettingsRepository::class)->set(SttGrants::REPORTS_SETTING, true);

        $this->postJson('/api/stt/token', ['use_case' => 'live_captions', 'session_id' => $this->openSession(), 'reports_all' => true])->assertOk();
        sgDictation($this, all: true)->assertOk();
        sgTranslate($this, all: true)->assertOk();
        expect(sgGrants($this)->pluck('reports_all')->unique()->all())->toBe([true]);
    });

    it('lets the admin turn it on and off, off on a fresh server', function () {
        $this->actingAs(Fx::superAdmin(), 'web');
        WebProof::remember();
        Filament::setCurrentPanel('app');
        Setting::query()->where('key', SttGrants::REPORTS_SETTING)->delete();
        app()->forgetInstance(SettingsRepository::class);

        Livewire::test(Settings::class)->assertFormSet(['require_reports_all' => false])
            ->fillForm(['require_reports_all' => true])->call('save')->assertHasNoFormErrors();
        expect(app(SttGrants::class)->reportsRequired())->toBeTrue()->and(app(SttGrants::class)->shortGrants())->toBeTrue();
        Livewire::test(Settings::class)->assertFormSet(['require_reports_all' => true])
            ->fillForm(['require_reports_all' => false])->call('save')->assertHasNoFormErrors();
        expect(app(SttGrants::class)->reportsRequired())->toBeFalse();
    });
});

it('lets the admin set the live sessions one person may hold and turn the charge on and off (on by default)', function () {
    $this->actingAs(Fx::superAdmin(), 'web');
    WebProof::remember(); // spend limits ask Confirm it's you (Security/AdminSpendProofTest)
    Filament::setCurrentPanel('app');

    Livewire::test(Settings::class)->assertFormSet(['open_live_sessions' => 6, 'charge_unreported' => true, 'grants_per_hour_free' => 20, 'grants_per_hour_paid' => 60])
        ->fillForm(['charge_unreported' => false])->call('save')->assertHasNoFormErrors();
    expect(app(SttGrants::class)->chargesUnreported())->toBeFalse();
    Livewire::test(Settings::class)->fillForm(['charge_unreported' => true])->call('save')->assertHasNoFormErrors();
    Livewire::test(Settings::class)->assertFormSet(['charge_unreported' => true])
        ->fillForm(['open_live_sessions' => 0])->call('save')->assertHasFormErrors(['open_live_sessions']);
    Livewire::test(Settings::class)->fillForm(['open_live_sessions' => 51])->call('save')->assertHasFormErrors(['open_live_sessions']);
    Livewire::test(Settings::class)->fillForm(['open_live_sessions' => 3, 'charge_unreported' => false])->call('save')->assertHasNoFormErrors();

    expect(app(SttGrants::class)->openMax())->toBe(3)->and(app(SttGrants::class)->chargesUnreported())->toBeFalse();
    Livewire::test(Settings::class)->assertFormSet(['open_live_sessions' => 3, 'charge_unreported' => false]);

    // The hourly limits, 10 to 500 each.
    Livewire::test(Settings::class)->fillForm(['grants_per_hour_free' => 9])->call('save')->assertHasFormErrors(['grants_per_hour_free']);
    Livewire::test(Settings::class)->fillForm(['grants_per_hour_paid' => 501])->call('save')->assertHasFormErrors(['grants_per_hour_paid']);
    Livewire::test(Settings::class)->fillForm(['grants_per_hour_free' => 12, 'grants_per_hour_paid' => 90])->call('save')->assertHasNoFormErrors();
    expect(app(SettingsRepository::class)->get(SttGrants::HOUR_SETTING_FREE))->toBe(12)->and(app(SettingsRepository::class)->get(SttGrants::HOUR_SETTING_PAID))->toBe(90);
});

describe('grants started in an hour', function () {
    it('lets a person on a free plan start 20 in any hour across devices, then waits until the oldest is an hour old', function () {
        $this->freezeTime();
        [, $laptop] = $this->enroll($this->device->user, platform: 'windows');
        foreach (range(1, 20) as $n) {
            // Each one settled, so only the hourly limit can hold them back.
            $token = $n % 2 === 0 ? $laptop : $this->token;
            $id = sgDictation($this->asToken($token), all: true)->assertOk()->json('grant_id');
            sgReport($this, ['streamed_ms' => 0, 'grant_id' => $id])->assertCreated();
            $this->travel(1)->minutes();
        }

        $refused = sgDictation($this->asToken($this->token))->assertStatus(429)->assertJsonPath('code', 'live_sessions_open');
        // The first was started 20 minutes ago: 40 minutes to wait.
        expect((int) $refused->headers->get('Retry-After'))->toBe(40 * 60);
        sgTranslate($this)->assertStatus(429);
        expect(SttGrant::query()->where('user_id', $this->device->user_id)->count())->toBe(20);

        $this->travel(41)->minutes();
        sgDictation($this)->assertOk();
    });

    it('lets a person on a paid plan start 60, and takes both limits from Admin › Settings, 10 to 500', function () {
        $this->freezeTime();
        Workspace::query()->whereKey($this->device->workspace_id)->update(['plan_id' => Plan::query()->where('key', 'pro')->value('id')]);
        app(SettingsRepository::class)->set(SttGrants::HOUR_SETTING_PAID, 12);
        $grants = app(SttGrants::class);
        expect($grants->perHour($this->device))->toBe(12);
        foreach (range(1, 12) as $_) {
            sgReport($this, ['streamed_ms' => 0, 'grant_id' => sgDictation($this, all: true)->assertOk()->json('grant_id')])->assertCreated();
        }
        sgDictation($this)->assertStatus(429);

        app(SettingsRepository::class)->set(SttGrants::HOUR_SETTING_PAID, null);
        expect($grants->perHour($this->device))->toBe(60);
        app(SettingsRepository::class)->set(SttGrants::HOUR_SETTING_PAID, 5000);
        expect($grants->perHour($this->device))->toBe(500);
        app(SettingsRepository::class)->set(SttGrants::HOUR_SETTING_FREE, 3);
        Workspace::query()->whereKey($this->device->workspace_id)->update(['plan_id' => Plan::free()->id]);
        expect($grants->perHour($this->device->fresh()))->toBe(10);
    });

    it('tells the owner once someone has started 80% of their hourly live sessions, without their name or address', function () {
        config(['echoledger.alerts.webhook_url' => 'https://alerts.example/hook', 'echoledger.alerts.cache_store' => 'array']);
        Http::fake(['alerts.example/*' => Http::response('', 204), 'streaming.assemblyai.com/v3/token*' => Http::response(['token' => 'tmp_stream_token'], 200)]);
        $this->freezeTime();
        foreach (range(1, 15) as $_) {
            sgReport($this, ['streamed_ms' => 0, 'grant_id' => sgDictation($this, all: true)->assertOk()->json('grant_id')])->assertCreated();
        }
        Http::assertNotSent(fn (HttpRequest $r): bool => str_contains($r->url(), 'alerts.example'));

        // The 16th of 20 is 80%.
        sgDictation($this, all: true)->assertOk();
        Http::assertSent(fn (HttpRequest $r): bool => str_contains($r->url(), 'alerts.example') && str_starts_with((string) $r['title'], 'One person is starting many live sessions')
            && str_contains(implode(' ', $r['lines']), "Person #{$this->device->user_id} started 16 live sessions in the last hour; the limit is 20.")
            && ! str_contains((string) json_encode($r->data()), (string) $this->device->user->email));
    });

    it('counts Live Translate keys toward that alert too', function () {
        config(['echoledger.alerts.webhook_url' => 'https://alerts.example/hook', 'echoledger.alerts.cache_store' => 'array']);
        Http::fake(['alerts.example/*' => Http::response('', 204), 'streaming.assemblyai.com/v3/token*' => Http::response(['token' => 'tmp_stream_token'], 200),
            'api.soniox.com/v1/auth/temporary-api-key' => Http::response(['api_key' => 'temp:lt-key'])]);
        $this->freezeTime();
        foreach (range(1, 15) as $_) {
            sgReport($this, ['streamed_ms' => 0, 'grant_id' => sgDictation($this, all: true)->assertOk()->json('grant_id')])->assertCreated();
        }

        // The 16th is a Live Translate key: one person could also hold all of Soniox's streams.
        sgTranslate($this, all: true)->assertOk();
        Http::assertSent(fn (HttpRequest $r): bool => str_contains($r->url(), 'alerts.example')
            && str_contains(implode(' ', $r['lines']), "Person #{$this->device->user_id} started 16 live sessions in the last hour; the limit is 20."));
    });
});

describe('the server\'s monthly US$ limit', function () {
    it('counts each open grant at its full cost until it is reported or runs out, and charges nobody for it', function () {
        $this->freezeTime();
        // 25 cents a month: one 15-minute dictation grant could cost 11.25 cents.
        app(SettingsRepository::class)->set('budget.monthly_usd', 0.25);
        expect(sgDictation($this)->assertOk()->json('grants.0.max_session_seconds'))->toBe(900);
        expect(app(SttGrants::class)->inFlightUsd())->toEqualWithDelta(0.1125, 1e-6);
        // The next one has what is left after it: 13.75 cents at $0.45 an hour is more than 15 minutes, so 15 minutes.
        expect(sgDictation($this)->assertOk()->json('grants.0.max_session_seconds'))->toBe(900);
        [, $laptop] = $this->enroll($this->device->user, platform: 'windows');
        $third = sgDictation($this->asToken($laptop))->assertOk()->json('grants.0.max_session_seconds');
        expect($third)->toBe((int) floor((0.25 - 0.225) / 0.45 * 3600) + 300);
        // Now the open grants reach the limit: no more, on any device of anyone.
        [, $other] = $this->enroll();
        sgDictation($this->asToken($other))->assertStatus(403)->assertJsonPath('code', 'budget_exceeded');
        expect(UsageLedgerEntry::query()->count())->toBe(0);

        // A report settles one: its own usage counts, the rest of its length no longer does.
        $this->asToken($this->token);
        sgReport($this, ['streamed_ms' => 60_000, 'ended_at' => now()->toIso8601String()])->assertCreated();
        expect(app(SttGrants::class)->inFlightUsd())->toBeLessThan(0.28);

        // Grants that ran out no longer count.
        $this->travel(4)->hours();
        expect(app(SttGrants::class)->inFlightUsd())->toEqual(0.0);
        sgDictation($this->asToken($other))->assertOk();
    });

    it('refuses a Live Translate key once the open speech grants reach the limit itself (2.0.0-cb)', function () {
        $this->freezeTime();
        // AI stops with transcription, and the ledger is empty: only what is on its way reaches the 25 cents.
        app(SettingsRepository::class)->set('budget.monthly_usd', 0.25);
        app(SettingsRepository::class)->set('budget.ai_stop_percent', 100);
        sgDictation($this)->assertOk();
        sgDictation($this)->assertOk();
        [, $laptop] = $this->enroll($this->device->user, platform: 'windows');
        sgDictation($this->asToken($laptop))->assertOk();

        sgTranslate($this->asToken($this->token))->assertStatus(403)->assertJsonPath('code', 'budget_exceeded')->assertJsonPath('reason', 'ai_paused');
        expect(sgGrants($this)->where('kind', 'translate')->count())->toBe(0);
    });

    it('counts open Live Translate keys against AI stops at, since 2.0.0-cb, at the longest their streams may run, never in transcription\'s', function () {
        $this->freezeTime();
        $hours = fn (int $seconds): float => $seconds / 3600 * 0.18;
        // A stream may start at the key's last second (600) and run what the budget leaves (300 minutes): 5 h 10 min.
        sgTranslate($this, all: true)->assertOk();
        expect(app(SttGrants::class)->translateInFlightUsd())->toEqualWithDelta($hours(18600), 1e-6)
            ->and(app(SttGrants::class)->inFlightUsd())->toEqual(0.0);
        // The next key, fetched while the stream runs (late in the first key's window), hands over: 510 seconds longer.
        $this->travel(510)->seconds();
        sgTranslate($this, all: true)->assertOk();
        expect(app(SttGrants::class)->translateInFlightUsd())->toEqualWithDelta($hours(19110), 1e-6);
        // One more at once from the same phone could open a second stream: in full.
        sgTranslate($this, all: true)->assertOk();
        expect(app(SttGrants::class)->translateInFlightUsd())->toEqualWithDelta($hours(19110 + 18600), 1e-6);
        // Two other phones' keys are their own, also once both phones are removed (as one phone's, the second would
        // hand over: 400 seconds after the first, late in its window).
        [$phone, $other] = $this->enroll(platform: 'android');
        sgTranslate($this->asToken($other), 'watch', all: true)->assertOk();
        $this->travel(400)->seconds();
        [$third, $thirdToken] = $this->enroll(platform: 'android');
        sgTranslate($this->asToken($thirdToken), 'watch', all: true)->assertOk();
        $phone->delete();
        $third->delete();
        expect(SttGrant::query()->whereNull('device_id')->count())->toBe(2)
            ->and(app(SttGrants::class)->translateInFlightUsd())->toEqualWithDelta($hours(19110 + 18600 * 3), 1e-6);

        // A stream's report settles the keys it came under.
        $this->asToken($this->token);
        $this->travel(5)->minutes();
        sgReport($this, ['use_case' => 'game_translate', 'provider' => 'soniox', 'streamed_ms' => 10 * 60_000, 'ended_at' => now()->toIso8601String()])->assertCreated();
        expect(app(SttGrants::class)->translateInFlightUsd())->toBeLessThan($hours(19110 + 18600 * 3) - 0.01)
            ->and(app(SttGrants::class)->inFlightUsd())->toEqual(0.0);
    });
});

it('creates and drops its table', function () {
    expect(Schema::hasTable('stt_grants'))->toBeTrue();

    $this->artisan('migrate:rollback', ['--path' => ['database/migrations/2027_01_30_000001_create_stt_grants.php']])->assertSuccessful();
    expect(Schema::hasTable('stt_grants'))->toBeFalse();

    $this->artisan('migrate')->assertSuccessful();
    expect(Schema::hasColumns('stt_grants', ['kind', 'length_seconds', 'open_until', 'reported_at', 'charged_at', 'charged_ms']))->toBeTrue();
});

it('adds and drops whether a grant\'s app reports every grant', function () {
    $migration = 'database/migrations/2027_02_01_000002_stt_grants_know_apps_that_report_all.php';
    expect(Schema::hasColumn('stt_grants', 'reports_all'))->toBeTrue();

    $this->artisan('migrate:rollback', ['--path' => [$migration]])->assertSuccessful();
    expect(Schema::hasColumn('stt_grants', 'reports_all'))->toBeFalse();

    $this->artisan('migrate', ['--path' => [$migration]])->assertSuccessful();
    expect(Schema::hasColumn('stt_grants', 'reports_all'))->toBeTrue();
});

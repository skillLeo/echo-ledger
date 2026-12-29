<?php

declare(strict_types=1);

use App\Enums\SttProviderKey;
use App\Models\CaptureSession;
use App\Models\SttGrant;
use App\Models\Transcript;
use App\Models\UsageLedgerEntry;
use App\Services\Accounts\AccountSessions;
use App\Services\SettingsRepository;
use App\Services\Usage\CaptionTime;
use App\Services\Usage\SttGrants;
use App\Services\Usage\UsageLedger;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

uses(InteractsWithDeviceApi::class);

/*
 * Live captions' time against the lines they wrote (docs/API.md "Caption time"): an app that reports clearly less than
 * its lines show is counted for the difference, in one row of the recording; every later report lowers it again. An app
 * that reports honestly, captions turned off in the middle and engines the server does not pay for are never touched.
 */

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-12-10 10:00:00', 'UTC'));
    [$this->device, $this->token] = $this->enroll(platform: 'windows');
    $this->asToken($this->token);
    $this->configureAssemblyAi();
    paidStreamingStarts();
    Http::fake(['streaming.assemblyai.com/v3/token*' => Http::response(['token' => 'tmp_stream_token'], 200)]);
});

/** An open recording that starts now. */
function ctOpen(object $test): string
{
    return $test->openSession(['started_at' => now()->toIso8601String()]);
}

/** A captions grant for the recording, on both sides unless [$channels] says otherwise; its id. */
function ctCaptions(object $test, string $session, array $channels = ['me', 'client'], bool $all = true): string
{
    return (string) $test->postJson('/api/stt/token', ['use_case' => 'live_captions', 'session_id' => $session, 'channels' => $channels, ...($all ? ['reports_all' => true] : [])])
        ->assertOk()->json('grant_id');
}

/** [$minutes] pass, and the recording ends with exactly that length. */
function ctEnd(object $test, string $session, int $minutes): void
{
    $test->travel($minutes)->minutes();
    CaptureSession::query()->withoutGlobalScopes()->findOrFail($session)->forceFill(['ended_at' => now(), 'duration_ms' => $minutes * 60_000])->save();
}

/**
 * The recording's live lines: a line of 5 seconds every 20 seconds, on each of [$channels], for each [from, to] in
 * minutes of [$parts].
 *
 * @param  list<array{0: float|int, 1: float|int}>  $parts
 */
function ctLines(object $test, string $session, array $parts, array $channels = [1, 2]): TestResponse
{
    $lines = [];
    foreach ($parts as [$from, $to]) {
        for ($at = (int) ($from * 60_000); $at < $to * 60_000; $at += 20_000) {
            foreach ($channels as $channel) {
                $lines[] = ['channel' => $channel, 'start_ms' => $at, 'end_ms' => min($at + 5_000, (int) ($to * 60_000)), 'text' => 'A line nobody may log.'];
            }
        }
        // The last line of each part ends with it.
        foreach ($channels as $channel) {
            $lines[] = ['channel' => $channel, 'start_ms' => (int) ($to * 60_000) - 1_000, 'end_ms' => (int) ($to * 60_000), 'text' => 'The last one.'];
        }
    }

    return $test->postJson("/api/sessions/{$session}/transcripts", ['kind' => 'live', 'provider' => 'assemblyai', 'segments' => $lines])->assertCreated();
}

/** The app's own report of the recording's captions. */
function ctReport(object $test, ?string $session, float $minutes, array $overrides = []): TestResponse
{
    return $test->postJson('/api/usage', ['report_id' => 'rep-'.bin2hex(random_bytes(6)), 'use_case' => 'live_captions', 'provider' => 'assemblyai', 'session_id' => $session,
        'streamed_ms' => (int) ($minutes * 60_000), 'channels' => 2, 'ended_at' => now()->toIso8601String(), ...$overrides])->assertCreated();
}

/** What the server counted itself for the recording, in minutes of both sides together; null: no row. */
function ctCounted(string $session): ?float
{
    $row = UsageLedgerEntry::query()->withoutGlobalScopes()->where('report_id', UsageLedger::captionReportId($session))->first();

    return $row === null ? null : $row->billed_ms / 60_000;
}

/** Everything counted for live captions, in minutes of both sides together. */
function ctAll(): float
{
    return UsageLedgerEntry::query()->withoutGlobalScopes()->where('use_case', 'live_captions')->sum('billed_ms') / 60_000;
}

it('counts what the lines show when the app reports nothing streamed, and says so without a word of the call', function () {
    $log = Log::spy();
    $session = ctOpen($this);
    $grant = ctCaptions($this, $session);
    ctEnd($this, $session, 30);
    ctReport($this, $session, 0, ['grant_id' => $grant]);
    ctLines($this, $session, [[0, 30]]);

    $row = UsageLedgerEntry::query()->withoutGlobalScopes()->where('source', 'server')->sole();
    expect($row->only(['user_id', 'workspace_id', 'device_id', 'capture_session_id', 'report_id', 'use_case', 'provider', 'duration_ms', 'channels', 'billed_ms', 'model', 'billable']))->toBe([
        'user_id' => $this->device->user_id, 'workspace_id' => $this->device->workspace_id, 'device_id' => $this->device->id, 'capture_session_id' => $session,
        'report_id' => 'captions/'.$session, 'use_case' => 'live_captions', 'provider' => 'assemblyai',
        'duration_ms' => 30 * 60_000, 'channels' => 2, 'billed_ms' => 60 * 60_000, 'model' => CaptionTime::MODEL, 'billable' => true,
    ])->and((float) $row->cost_usd)->toEqualWithDelta(0.45, 1e-6)
        ->and($row->occurred_at->toDateTimeString())->toBe('2026-12-10 10:00:00');
    $log->shouldHaveReceived('notice')->once()->withArgs(fn (string $line, array $numbers): bool => ! str_contains($line.json_encode($numbers), 'nobody may log')
        && $numbers === ['recording' => $session, 'lines_ms' => 60 * 60_000, 'channels' => 2, 'reported_ms' => 0, 'counted_ms' => 60 * 60_000]);
});

it('counts it too when the lines come first, no report ever comes, or the app is an older one', function () {
    $session = ctOpen($this);
    ctCaptions($this, $session, all: false);
    ctEnd($this, $session, 12);
    ctLines($this, $session, [[0, 12]]);

    expect(ctCounted($session))->toEqual(24.0);
});

it('counts only the part an app left out', function () {
    $session = ctOpen($this);
    ctCaptions($this, $session);
    ctEnd($this, $session, 30);
    ctReport($this, $session, 10);
    ctLines($this, $session, [[0, 30]]);

    expect(ctCounted($session))->toEqual(40.0)->and(ctAll())->toEqual(60.0);
});

it('leaves an honest report alone, also one that is a little shorter than its lines', function () {
    $session = ctOpen($this);
    ctCaptions($this, $session);
    ctEnd($this, $session, 30);
    // The first words were said while the stream was still connecting.
    ctReport($this, $session, 29.2);
    ctLines($this, $session, [[0, 30]]);

    expect(ctCounted($session))->toBeNull()->and(ctAll())->toEqualWithDelta(58.4, 0.001);
});

it('gives each stream of a long recording that much, but never so much that nothing is counted', function () {
    app(SettingsRepository::class)->set(SttGrants::SHORT_SETTING, true);
    $session = ctOpen($this);
    foreach (range(1, 4) as $_) {
        ctCaptions($this, $session);
        $this->travel(15)->minutes();
    }
    $this->travel(-60)->minutes();
    ctEnd($this, $session, 60);
    foreach (range(1, 4) as $_) {
        ctReport($this, $session, 14.2);
    }
    ctLines($this, $session, [[0, 60]]);
    expect(ctCounted($session))->toBeNull();

    // Sixteen grants, each settled as never used, in a recording of 16 minutes.
    manyOpenGrants();
    $this->travel(2)->hours();
    $other = ctOpen($this);
    foreach (range(1, 16) as $_) {
        ctReport($this, $other, 0, ['grant_id' => ctCaptions($this, $other)]);
        $this->travel(15)->seconds(); // one person starts at most ten sessions a minute (StreamingStartsTest)
    }
    $this->travel(-4)->minutes();
    ctEnd($this, $other, 16);
    ctLines($this, $other, [[0, 16]]);
    expect(ctCounted($other))->toEqual(32.0);
});

it('never counts the time captions were off: turned on late, or off in the middle', function () {
    $session = ctOpen($this);
    ctCaptions($this, $session);
    ctEnd($this, $session, 60);
    // Minutes 20 to 30 and 50 to 60 of an hour: honest, 20 minutes streamed.
    ctReport($this, $session, 10);
    ctReport($this, $session, 10);
    ctLines($this, $session, [[20, 30], [50, 60]]);
    expect(ctCounted($session))->toBeNull();

    // The same with nothing reported: 20 minutes on each side, not the 60 the last line's time would say.
    $this->travel(2)->hours();
    $other = ctOpen($this);
    $grant = ctCaptions($this, $other);
    ctEnd($this, $other, 60);
    ctReport($this, $other, 0, ['grant_id' => $grant]);
    ctLines($this, $other, [[20, 30], [50, 60]]);
    expect(ctCounted($other))->toEqual(40.0);
});

it('counts each side by itself: a stream that did not open again on one side is no missing time', function () {
    $session = ctOpen($this);
    ctCaptions($this, $session);
    ctEnd($this, $session, 60);
    // Five minutes of both sides, then only the microphone's stream came back.
    ctReport($this, $session, 5);
    ctReport($this, $session, 55, ['channels' => 1]);
    $both = [...array_map(fn (int $m): array => ['channel' => 1, 'start_ms' => $m * 60_000, 'end_ms' => ($m + 1) * 60_000, 'text' => 'Mine'], range(0, 59)),
        ...array_map(fn (int $m): array => ['channel' => 2, 'start_ms' => $m * 60_000, 'end_ms' => ($m + 1) * 60_000, 'text' => 'Theirs'], range(0, 4))];
    $this->postJson("/api/sessions/{$session}/transcripts", ['kind' => 'live', 'provider' => 'assemblyai', 'segments' => $both])->assertCreated();

    expect(ctCounted($session))->toBeNull()->and(ctAll())->toEqual(65.0);
});

it('takes back what a late report counts, so nothing is counted twice', function () {
    $session = ctOpen($this);
    ctCaptions($this, $session);
    ctEnd($this, $session, 30);
    ctLines($this, $session, [[0, 30]]);
    expect(ctAll())->toEqual(60.0);

    // The day after the laptop is online again: first a part, then the rest.
    $ended = now()->toIso8601String();
    $this->travel(26)->hours();
    ctReport($this, $session, 10, ['ended_at' => $ended]);
    expect(ctCounted($session))->toEqual(40.0)->and(ctAll())->toEqual(60.0);
    $last = ['report_id' => 'rep-the-rest', 'ended_at' => $ended];
    ctReport($this, $session, 20, $last);
    expect(ctCounted($session))->toBeNull()->and(ctAll())->toEqual(60.0);

    // The same report again changes nothing.
    $this->postJson('/api/usage', ['use_case' => 'live_captions', 'provider' => 'assemblyai', 'session_id' => $session, 'streamed_ms' => 20 * 60_000, 'channels' => 2, ...$last])->assertOk();
    expect(ctAll())->toEqual(60.0);
});

it('takes a late report back also when it names no recording, and when the recording\'s lines are gone', function () {
    $session = ctOpen($this);
    ctCaptions($this, $session);
    ctEnd($this, $session, 30);
    ctLines($this, $session, [[0, 30]]);
    $ended = now()->toIso8601String();
    ctReport($this, null, 10, ['ended_at' => $ended]);
    expect(ctCounted($session))->toEqual(40.0);

    Transcript::query()->where('capture_session_id', $session)->delete();
    CaptureSession::query()->withoutGlobalScopes()->findOrFail($session)->delete();
    ctReport($this, $session, 15, ['ended_at' => $ended]);
    expect(ctCounted($session))->toEqual(10.0)->and(ctAll())->toEqual(60.0);
    ctReport($this, $session, 5, ['ended_at' => $ended]);
    expect(ctCounted($session))->toBeNull()->and(ctAll())->toEqual(60.0);
});

it('takes a late report back also when nothing is left of the grants it was streamed with', function (Closure $gone) {
    $session = ctOpen($this);
    ctCaptions($this, $session);
    ctEnd($this, $session, 30);
    ctLines($this, $session, [[0, 30]]);
    $ended = now()->toIso8601String();
    expect(ctAll())->toEqual(60.0);

    $gone($this, $session);
    expect(ctCounted($session))->toEqual(60.0);
    ctReport($this, $session, 10, ['ended_at' => $ended]);
    expect(ctCounted($session))->toEqual(40.0)->and(ctAll())->toEqual(60.0);
    ctReport($this, $session, 20, ['ended_at' => $ended]);
    expect(ctCounted($session))->toBeNull()->and(ctAll())->toEqual(60.0);
})->with([
    'they were deleted with age, and the lines come once more' => [function (object $test, string $session): void {
        SttGrant::query()->delete();
        ctLines($test, $session, [[0, 30]]);
    }],
    'the computer was taken off the list and signed in again' => [function (object $test): void {
        expect(app(AccountSessions::class)->removeDevice($test->device->user, $test->device->id))->toBeTrue();
        [$test->device, $test->token] = $test->enroll($test->device->user, platform: 'windows');
        $test->asToken($test->token);
        // Captions of another recording: only then does a report of this computer count at all.
        ctCaptions($test, ctOpen($test));
        $test->travel(1)->hours();
    }],
]);

it('counts the lines once when they are sent twice', function () {
    $session = ctOpen($this);
    $grant = ctCaptions($this, $session);
    ctEnd($this, $session, 30);
    ctReport($this, $session, 0, ['grant_id' => $grant]);
    ctLines($this, $session, [[0, 20]]);
    ctLines($this, $session, [[0, 30]]);
    ctLines($this, $session, [[0, 30]]);

    expect(ctCounted($session))->toEqual(60.0)->and(UsageLedgerEntry::query()->withoutGlobalScopes()->where('source', 'server')->count())->toBe(1);
});

it('puts the charge of a grant with no report and the lines together once, whichever comes first', function () {
    app(SettingsRepository::class)->setMany([SttGrants::SHORT_SETTING => true, SttGrants::CHARGE_SETTING => true]);
    // The lines first: 14 minutes on two sides. The charge (10 minutes each) later takes its part of them.
    $session = ctOpen($this);
    $grant = SttGrant::query()->findOrFail(ctCaptions($this, $session));
    ctEnd($this, $session, 14);
    $ended = now()->toIso8601String();
    ctLines($this, $session, [[0, 14]]);
    expect(ctAll())->toEqual(28.0);
    $this->travelTo($grant->open_until->copy()->addHour());
    $this->artisan('stt:charge-unreported')->assertSuccessful();
    expect(UsageLedgerEntry::query()->where('report_id', 'grant/'.$grant->id)->sole()->billed_ms)->toBe(20 * 60_000)
        ->and(ctCounted($session))->toEqual(8.0)->and(ctAll())->toEqual(28.0);
    // Then the report itself: what goes beyond the charge, and nothing of ours is left.
    ctReport($this, $session, 14, ['grant_id' => $grant->id, 'ended_at' => $ended]);
    expect(ctCounted($session))->toBeNull()->and(ctAll())->toEqual(28.0);

    // The charge first, the lines after it.
    $other = ctOpen($this);
    $second = SttGrant::query()->findOrFail(ctCaptions($this, $other));
    ctEnd($this, $other, 14);
    $this->travelTo($second->open_until->copy()->addHour());
    $this->artisan('stt:charge-unreported')->assertSuccessful();
    ctLines($this, $other, [[0, 14]]);
    expect(ctCounted($other))->toEqual(8.0)->and(ctAll())->toEqual(56.0);
});

it('counts nothing where the server paid for nothing', function (string $case) {
    $session = ctOpen($this);
    if ($case !== 'no grant') {
        ctCaptions($this, $session);
        SttGrant::query()->update(match ($case) {
            'an engine on the device' => ['provider' => SttProviderKey::ParakeetLocal->value],
            'a grant of another kind' => ['kind' => SttGrants::KIND_DICTATION],
            'a grant from before the recording' => ['minted_at' => now()->subHour()],
            'a grant from after it' => ['minted_at' => now()->addMinutes(40)],
        });
    }
    ctEnd($this, $session, 30);
    ctLines($this, $session, [[0, 30]]);

    expect(ctCounted($session))->toBeNull()->and(ctAll())->toEqual(0.0);
})->with(['no grant', 'an engine on the device', 'a grant of another kind', 'a grant from before the recording', 'a grant from after it']);

it('never counts more than the recording is long, than its grants could stream, or than the sides they had', function () {
    // Its own length: the lines may end half a second after it.
    $session = ctOpen($this);
    ctCaptions($this, $session);
    ctEnd($this, $session, 5);
    $this->postJson("/api/sessions/{$session}/transcripts", ['kind' => 'live', 'provider' => 'assemblyai', 'segments' => [
        ['channel' => 1, 'start_ms' => 0, 'end_ms' => 300_500, 'text' => 'One'], ['channel' => 2, 'start_ms' => 0, 'end_ms' => 300_500, 'text' => 'Two'],
    ]])->assertCreated();
    expect(ctCounted($session))->toEqual(10.0);

    // One grant of 15 minutes in a recording of 40; and one side only.
    app(SettingsRepository::class)->set(SttGrants::SHORT_SETTING, true);
    $this->travel(1)->hours();
    $long = ctOpen($this);
    ctCaptions($this, $long, ['me']);
    ctEnd($this, $long, 40);
    ctLines($this, $long, [[0, 40]]);
    expect(ctCounted($long))->toEqual(15.0);

    // Two sides were open, one spoke: only that one is sure.
    $this->travel(1)->hours();
    $quiet = ctOpen($this);
    ctCaptions($this, $quiet);
    ctEnd($this, $quiet, 10);
    ctLines($this, $quiet, [[0, 10]], [1]);
    expect(ctCounted($quiet))->toEqual(10.0);
});

it('never takes another recording\'s, another person\'s or another kind of report for this one\'s', function () {
    $session = ctOpen($this);
    ctCaptions($this, $session);
    ctEnd($this, $session, 30);
    ctLines($this, $session, [[0, 30]]);

    $this->travel(3)->hours();
    $later = ctOpen($this);
    ctCaptions($this, $later);
    ctEnd($this, $later, 20);
    ctReport($this, $later, 20);
    ctReport($this, null, 20, ['use_case' => 'dictation', 'channels' => 1, 'ended_at' => now()->subHours(3)->toIso8601String()]);
    expect(ctCounted($session))->toEqual(60.0);

    // One that names no recording belongs to the last that began before it, though the first ended minutes ago.
    $this->travel(1)->hours();
    $first = ctOpen($this);
    ctCaptions($this, $first);
    ctEnd($this, $first, 10);
    ctLines($this, $first, [[0, 10]]);
    $this->travel(1)->minutes();
    $second = ctOpen($this);
    ctCaptions($this, $second);
    ctEnd($this, $second, 3);
    ctReport($this, null, 3);
    ctLines($this, $second, [[0, 3]]);
    ctLines($this, $first, [[0, 10]]);
    expect(ctCounted($first))->toEqual(20.0)->and(ctCounted($second))->toBeNull();

    // An engine on the device costs the server nothing, so its time takes nothing off.
    ctReport($this, $first, 10, ['provider' => 'parakeet_local']);
    expect(ctCounted($first))->toEqual(20.0);

    [, $token] = $this->enroll(platform: 'windows');
    $this->asToken($token);
    ctReport($this, $session, 30);
    expect(ctCounted($session))->toEqual(60.0);
});

it('keeps the lines and the report when the check itself fails', function () {
    $session = ctOpen($this);
    ctCaptions($this, $session);
    ctEnd($this, $session, 30);
    $fail = true;
    DB::listen(function ($query) use (&$fail): void {
        if ($fail && str_contains($query->sql, 'stt_grants') && str_contains($query->sql, 'between')) {
            throw new RuntimeException('the database is away');
        }
    });
    ctLines($this, $session, [[0, 30]]);
    expect(Transcript::query()->where('capture_session_id', $session)->sole()->segments)->not->toBeEmpty()->and(ctCounted($session))->toBeNull();
    // The next thing that comes repairs it.
    $fail = false;
    ctReport($this, $session, 5);
    expect(ctCounted($session))->toEqual(50.0);
});

it('adds up lines that overlap, touch and stand apart', function (array $times, int $covered) {
    expect(CaptionTime::covered($times))->toBe($covered);
})->with([
    'none' => [[], 0],
    'one' => [[[1_000, 4_000]], 3_000],
    'the first line of a late start' => [[[600_000, 605_000]], 5_000],
    'lines on top of each other, in any order' => [[[5_000, 9_000], [1_000, 6_000], [2_000, 3_000]], 8_000],
    'a minute of silence counts' => [[[0, 1_000], [61_000, 62_000]], 62_000],
    'more than a minute does not' => [[[0, 1_000], [61_001, 62_001]], 2_000],
]);

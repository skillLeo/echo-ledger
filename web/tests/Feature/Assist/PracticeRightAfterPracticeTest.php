<?php

declare(strict_types=1);

use App\Models\AssistSession;
use App\Models\Device;
use App\Services\Assist\AssistPlans;
use App\Services\Assist\PracticeSpeech;
use App\Services\Assist\RelayToken;
use App\Services\CredentialVault;
use App\Services\SettingsRepository;
use App\Services\Usage\SttGrants;
use App\Services\Usage\UsageLedger;
use App\Services\Workspaces\PlanLimits;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/Support/assist_helpers.php';
require_once __DIR__.'/../Database/Support/meeting_saves.php';

uses(ApiClient::class);

/*
 * A practice, and the next one at once (docs/API.md "POST /api/usage"). The app reports the last speech of the first some
 * seconds after its end, and by then the token of the next one holds all of the month's Practice money. Held is not spent:
 * the speech is the practice's, and never the plan's minutes. And it is paid once: the next practice's token leaves it
 * out while its report is on its way. In these tests Practice has US$5 a month, and a minute of speech costs 0.75 cents.
 */

beforeEach(function () {
    saveForEverybody($this);
    assistRelaySetUp();
    // Tokens of 15 minutes, as the released apps get them.
    app(SettingsRepository::class)->set(SttGrants::SHORT_SETTING, true);
    app(CredentialVault::class)->put('assemblyai', 'api_key', 'aai_test_key_1234567890');
    paidStreamingStarts();
    Http::fake(['streaming.eu.assemblyai.com/v3/token*' => Http::response(['token' => 'tmp_stream_token'], 200)]);
    Queue::fake();
    $this->travelTo(Carbon::parse('2026-12-15 09:00:00', 'UTC'));
});

afterEach(fn () => putBackWhatWasThere($this));

/** [$device]'s app. */
function practiceApp(object $test, Device $device): object
{
    return (fn () => $this->api(Fx::token($device)))->call($test);
}

/**
 * [$device]'s person begins a practice and, unless [$speaks] is false, is heard in it.
 *
 * @return array{0: string, 1: int} its id, and the US cents its relay token may spend
 */
function practiceBegins(object $test, Device $device, bool $speaks = true): array
{
    $start = practiceApp($test, $device)->postJson('/api/assist/sessions', ['platform' => 'desktop', 'practice' => true, 'transports' => ['relay']])->assertCreated();
    if ($speaks) {
        practiceApp($test, $device)->postJson('/api/stt/token', ['use_case' => 'practice', 'session_id' => $start->json('session.id')])->assertOk();
    }

    return [(string) $start->json('session.id'), relayClaims($start->json('relay.token'))['budget']['cents_left']];
}

function practiceEnds(object $test, Device $device, string $id): void
{
    practiceApp($test, $device)->postJson("/api/assist/sessions/{$id}/end")->assertOk();
}

/** The app reports [$minutes] of speech in the practice [$id]: what the server booked it as. */
function practiceReports(object $test, Device $device, string $id, float $minutes, string $report = 'speech-1'): string
{
    return (string) practiceApp($test, $device)->postJson('/api/usage', ['report_id' => "{$report}-{$device->id}", 'use_case' => 'practice', 'provider' => 'assemblyai', 'session_id' => $id,
        'streamed_ms' => (int) ($minutes * 60_000), 'channels' => 1, 'ended_at' => assistSessionOf($id)->ended_at?->toAtomString() ?? now()->toAtomString()])->assertCreated()->json('report.use_case');
}

/** The minutes of the plan that [$device]'s person has used this month. */
function practicePlanMinutes(Device $device): float
{
    return app(PlanLimits::class)->minutesUsed($device->workspace_id);
}

/** What is left of Practice's money, in US cents, for whoever asks now; [$except]: for that session's own next token. */
function practiceCents(Device $device, ?string $except = null): int
{
    return app(AssistPlans::class)->left($device->workspace_id, $device->user_id, true, $except)['cents_left'];
}

it('books the last speech of a practice the same, whether the next one runs already or not', function (array $day, string $booked) {
    $day += ['at' => '2026-12-15 09:00:00', 'spent' => 0.0, 'app goes away' => false, 'next after' => 5, 'reported after' => 8, 'deleted' => false, 'minutes' => 7];
    foreach ([false, true] as $isNext) {
        $this->travelTo(Carbon::parse($day['at'], 'UTC'));
        $device = assistPerson('pro');
        [$first] = practiceBegins($this, $device);
        if ($day['spent'] > 0) {
            assistSpend($first, $day['spent']);
        }
        if ($day['app goes away']) {
            // Nobody hears of it any more: the job ends it where its token ran out, after 15 minutes.
            $this->travel(1201)->seconds();
            Artisan::call('assist:sweep');
            expect(assistSessionOf($first)->seconds_used)->toBe(900);
        } else {
            $this->travel(8)->minutes();
            practiceEnds($this, $device, $first);
        }
        $over = now();
        $this->travelTo($over->copy()->addSeconds($day['next after']));
        $isNext && practiceBegins($this, $device);
        $this->travelTo($over->copy()->addSeconds($day['reported after']));
        if ($day['deleted']) {
            AssistSession::query()->withoutGlobalScopes()->findOrFail($first)->delete();
            expect(practiceApp($this, $device)->postJson('/api/usage', ['report_id' => "speech-1-{$device->id}", 'use_case' => 'practice', 'provider' => 'assemblyai', 'session_id' => $first,
                'streamed_ms' => 420_000, 'channels' => 1])->assertCreated()->json('report.use_case'))->toBe($booked);
        } else {
            expect(practiceReports($this, $device, $first, $day['minutes']))->toBe($booked, $isNext ? 'while the next one runs' : 'with no next one');
        }
        expect(practicePlanMinutes($device))->toEqual($booked === 'practice' ? 0.0 : $day['minutes'], $isNext ? 'while the next one runs' : 'with no next one');
    }
})->with([
    'some seconds after its end' => [[], 'practice'],
    'five minutes after its end' => [['reported after' => 300], 'practice'],
    'over the change of the month' => [['at' => '2026-12-31 23:51:50', 'reported after' => 15], 'practice'],
    'with the last money of the month' => [['spent' => 4.94], 'practice'],
    'later than five minutes, as its app was offline' => [['reported after' => 301], 'dictation'],
    'after its app went away and the job ended it' => [['app goes away' => true], 'dictation'],
    'for more time than it lasted' => [['minutes' => 10], 'dictation'],
    'for more money than there is' => [['spent' => 4.95], 'dictation'],
    'after it was deleted' => [['deleted' => true], 'dictation'],
]);

it('books the last speech of each of three practices in a row, also when it comes during the third', function () {
    $device = assistPerson('pro');
    [$first] = practiceBegins($this, $device);
    $this->travel(8)->minutes();
    practiceEnds($this, $device, $first);
    $this->travel(5)->seconds();
    [$second] = practiceBegins($this, $device);
    $this->travel(2)->minutes();
    practiceEnds($this, $device, $second);
    $this->travel(5)->seconds();
    [$third] = practiceBegins($this, $device);
    $this->travel(3)->seconds();

    expect(practiceReports($this, $device, $first, 7))->toBe('practice')->and(practiceReports($this, $device, $second, 2, 'speech-2'))->toBe('practice');
    $this->travel(5)->minutes();
    practiceEnds($this, $device, $third);
    expect(practiceReports($this, $device, $third, 5, 'speech-3'))->toBe('practice')->and(practicePlanMinutes($device))->toEqual(0.0)
        // 14 minutes of speech, 10.5 cents: each once.
        ->and(practiceCents($device))->toBe(489);
});

it('books it also when the next practice runs on another device, and only for the device that was heard', function () {
    $computer = assistPerson('pro');
    $phone = Fx::device($computer->user, ['workspace_id' => $computer->workspace_id, 'platform' => 'android']);
    grantStreaming($phone);
    [$first] = practiceBegins($this, $computer);
    $this->travel(8)->minutes();
    practiceEnds($this, $computer, $first);
    $this->travel(5)->seconds();
    practiceBegins($this, $phone);
    $this->travel(3)->seconds();

    expect(practiceReports($this, $phone, $first, 3))->toBe('dictation')->and(practiceReports($this, $computer, $first, 7))->toBe('practice')
        ->and(practicePlanMinutes($computer))->toEqual(3.0);
});

it('leaves a speech whose report is on its way out of the next practice\'s token, so it is paid once', function () {
    $device = assistPerson('pro');
    [$first] = practiceBegins($this, $device);
    assistSpend($first, 4.90); // 10 cents are left
    $this->travel(8)->minutes();
    practiceEnds($this, $device, $first);
    $this->travel(5)->seconds();

    // The report may say up to 9 minutes, its time and one more: 6.75 cents. Nobody else finds them free either.
    [$second, $cents] = practiceBegins($this, $device);
    expect($cents)->toBe(3)->and(practiceCents($device))->toBe(0);
    $this->travel(3)->seconds();
    expect(practiceReports($this, $device, $first, 7))->toBe('practice')->and(practiceCents($device))->toBe(0);

    // The second spends all its token gave: 4.90 and 5.25 cents and 3, within the 5 dollars. Its next token has what is left.
    $this->travel(10)->seconds();
    assistSpend($second, 0.03);
    $this->travel(13)->minutes();
    $next = practiceApp($this, $device)->postJson("/api/assist/sessions/{$second}/token")->assertOk();
    expect(relayClaims($next->json('relay.token'))['budget']['cents_left'])->toBe(1)->and(app(AssistPlans::class)->spent($device->user_id, true))->toEqualWithDelta(4.9825, 0.000001);
});

it('leaves out the rest of a speech of which a part is reported already', function () {
    $device = assistPerson('pro');
    [$first] = practiceBegins($this, $device);
    assistSpend($first, 4.90); // 10 cents are left
    $this->travel(5)->minutes();
    expect(practiceReports($this, $device, $first, 3))->toBe('practice'); // 2.25 cents
    $this->travel(3)->minutes();
    practiceEnds($this, $device, $first);
    $this->travel(5)->seconds();

    // It may still say 6 minutes, its 8 and one more less the 3: 4.5 cents of the 7.75.
    [$second, $cents] = practiceBegins($this, $device);
    expect($cents)->toBe(2)->and(practiceCents($device))->toBe(0);
    $this->travel(3)->seconds();
    expect(practiceReports($this, $device, $first, 6, 'speech-2'))->toBe('practice')->and(practicePlanMinutes($device))->toEqual(0.0);
    $this->travel(10)->seconds();
    assistSpend($second, $cents / 100);
    expect(app(AssistPlans::class)->spent($device->user_id, true))->toBeLessThanOrEqual(5.0);
});

it('leaves out the rests of two practices, each reported in parts, while the third runs', function () {
    $device = assistPerson('pro');
    $ids = [];
    foreach ([[8, 4], [3, 1]] as $n => [$minutes, $part]) {
        [$ids[$n]] = practiceBegins($this, $device);
        $n === 0 && assistSpend($ids[$n], 4.84); // 16 cents are left
        $this->travel($minutes)->minutes();
        expect(practiceReports($this, $device, $ids[$n], $part, "part-{$n}"))->toBe('practice');
        practiceEnds($this, $device, $ids[$n]);
        $this->travel(5)->seconds();
    }
    // Reported: 4 and 1 minutes, 3.75 cents. To come, at most: 5 and 3 minutes, 6 cents. 16 less 3.75 less 6.
    [$third, $cents] = practiceBegins($this, $device);
    expect($cents)->toBe(6);
    $this->travel(20)->seconds();
    expect(practiceReports($this, $device, $ids[1], 3, 'rest-1'))->toBe('practice')->and(practiceReports($this, $device, $ids[0], 5, 'rest-0'))->toBe('practice');
    assistSpend($third, $cents / 100);
    expect(app(AssistPlans::class)->spent($device->user_id, true))->toBeLessThanOrEqual(5.0)->and(practicePlanMinutes($device))->toEqual(0.0);
});

it('leaves out only what may still come, and only for five minutes', function (string $why, int $token, int $next) {
    $device = assistPerson('pro');
    [$first] = practiceBegins($this, $device, speaks: $why !== 'nobody was heard');
    assistSpend($first, 4.90);
    $this->travel(8)->minutes();
    if ($why === 'the report is there already') {
        expect(practiceReports($this, $device, $first, 7))->toBe('practice');
    }
    practiceEnds($this, $device, $first);
    if ($why === 'it was deleted') {
        AssistSession::query()->withoutGlobalScopes()->findOrFail($first)->delete();
    }
    $this->travel($why === 'it is over for more than five minutes' ? 301 : 5)->seconds();

    [$second, $cents] = practiceBegins($this, $device, speaks: false);
    $this->travel(13)->minutes();
    $again = practiceApp($this, $device)->postJson("/api/assist/sessions/{$second}/token")->assertOk();
    expect($cents)->toBe($token)->and(relayClaims($again->json('relay.token'))['budget']['cents_left'])->toBe($next);
})->with([
    'nobody was heard' => ['nobody was heard', 10, 10],
    // 7 of its 8 minutes: 2 may still come, its last one and one more. 4.75 cents less 1.5.
    'the report is there already' => ['the report is there already', 2, 4],
    'it is over for more than five minutes' => ['it is over for more than five minutes', 10, 10],
    'it was deleted' => ['it was deleted', 10, 10],
    // Its app never says anything: the next token has all of it again.
    'no report ever comes' => ['no report ever comes', 3, 10],
]);

it('touches no call\'s token: a call has money of its own', function () {
    $device = assistPerson('pro');
    [$first] = practiceBegins($this, $device);
    $this->travel(8)->minutes();
    practiceEnds($this, $device, $first);
    $this->travel(5)->seconds();
    $call = practiceApp($this, $device)->postJson('/api/assist/sessions', ['platform' => 'desktop', 'mode' => 'fast', 'transports' => ['relay']])->assertCreated();

    expect(relayClaims($call->json('relay.token'))['budget']['cents_left'])->toBe(1500)->and(practiceReports($this, $device, $first, 7))->toBe('practice')
        ->and(practicePlanMinutes($device))->toEqual(0.0);
});

it('lets the report wait while a token of the next practice is being made, so neither counts on an old look', function () {
    $device = assistPerson('pro');
    grantStreaming($device); // it may report twice: the report that had to wait was given up
    [$first] = practiceBegins($this, $device);
    assistSpend($first, 4.90);
    $this->travel(8)->minutes();
    practiceEnds($this, $device, $first);
    $this->travel(5)->seconds();
    [$second] = practiceBegins($this, $device, speaks: false);
    $report = fn (): string => app(PracticeSpeech::class)->report($device->fresh(), assistSessionOf($first), ['report_id' => 'speech-1', 'use_case' => 'practice', 'provider' => 'assemblyai',
        'session_id' => $first, 'streamed_ms' => 420_000, 'channels' => 1], app(UsageLedger::class))['entry']->use_case;
    $cents = fn (): int => relayClaims(app(RelayToken::class)->block(assistSessionOf($second))['token'])['budget']['cents_left'];

    // The token has looked for speech on its way, and is not stored yet.
    $waits = null;
    $met = meanwhile('/^select \* from practice_speech_grants where user_id = \?/', function () use (&$waits, $report): void {
        $waits = hasToWait($report);
    });
    expect($cents())->toBe(3)->and($met())->toBe(1)->and($waits)->toBeTrue();

    // Then it is counted, and the next token leaves out only the 2 minutes that may still come: 4.75 cents less 1.5.
    expect($report())->toBe('practice')->and($cents())->toBe(2)->and(practicePlanMinutes($device))->toEqual(0.0);
})->skip(fn (): bool => ! locksRows(), 'Only MariaDB and MySQL lock rows.');

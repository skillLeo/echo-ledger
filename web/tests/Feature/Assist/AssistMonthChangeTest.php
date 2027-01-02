<?php

declare(strict_types=1);

use App\Filament\Support\SettingsContext;
use App\Filament\Support\UpgradeFlow;
use App\Models\AssistSession;
use App\Models\AssistUncharged;
use App\Models\AssistUsage;
use App\Models\CaptureSession;
use App\Models\Device;
use App\Models\Plan;
use App\Services\Assist\AssistPlans;
use App\Services\Assist\AssistTransport;
use App\Services\Assist\RelayToken;
use App\Services\CredentialVault;
use App\Services\SettingsRepository;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/Support/assist_helpers.php';

uses(ApiClient::class);

/*
 * A call that is on while the month changes (docs/API_ASSIST.md "Plans"). The month's minutes start again at 00:00 on the
 * 1st by the console's clock, and each second of a call counts in the month it falls in: the new month has the call's
 * seconds since then, at every token, for a Free call's captions, the grace, the next call and the meter the person sees.
 */

beforeEach(function () {
    assistRelaySetUp();
    Queue::fake();
    // The owner's console: its months begin at 19:00 UTC.
    app(SettingsRepository::class)->set('display.timezone', 'Asia/Karachi');
});

/** The moment the console's clock says [$time]. */
function newMonthTime(string $time): Carbon
{
    return Carbon::parse($time, 'Asia/Karachi')->utc();
}

/** A call of [$device]'s person from [$from] to [$to] by the console's clock; still on without an end, its last token from [$token]. */
function newMonthCall(Device $device, string $from, ?string $to = null, ?string $token = null, bool $practice = false): AssistSession
{
    $start = newMonthTime($from);
    $end = $to === null ? null : newMonthTime($to);

    return AssistSession::query()->create(['workspace_id' => $device->workspace_id, 'user_id' => $device->user_id, 'device_id' => $device->id,
        'mode' => 'fast', 'practice' => $practice, 'platform' => 'desktop', 'status' => $end === null ? 'active' : 'ended', 'started_at' => $start,
        'last_token_at' => $token === null ? now() : newMonthTime($token), 'ended_at' => $end, 'seconds_used' => $end === null ? null : (int) $start->diffInSeconds($end)]);
}

/** The seconds [$device]'s person has used of this month's live minutes, or of Practice's. */
function newMonthUsed(Device $device, bool $practice = false): int
{
    $plans = app(AssistPlans::class);

    return $plans->allowance($device->workspace_id, $practice, $device->user_id)['seconds'] - $plans->left($device->workspace_id, $device->user_id, $practice)['seconds_left'];
}

/** The relay reports [$seconds] of [$session] lost to our own failures, which ended at [$at] (it may not say when). */
function newMonthLost(object $test, AssistSession $session, int $seconds, ?string $at): void
{
    static $n = 0;
    $path = '/api/internal/assist/uncharged';
    $body = (string) json_encode(['id' => 'lost-'.(++$n), 'session_id' => $session->id, 'seconds' => $seconds, 'reason' => 'provider_outage',
        ...($at === null ? [] : ['at' => newMonthTime($at)->toAtomString()])]);
    $test->call('POST', $path, [], [], [], test()->transformHeadersToServerVars(relayHeaders('POST', $path, $body)), $body)->assertOk()->assertJsonPath('stored', true);
}

/** An answer of [$session] that the relay gave now, in the grace after the month's live minutes. */
function newMonthGraced(string $session): void
{
    $call = assistSessionOf($session);
    AssistUsage::query()->create(['assist_session_id' => $call->id, 'workspace_id' => $call->workspace_id, 'user_id' => $call->user_id, 'suggestion_id' => 'graced-'.now()->getTimestamp(),
        'provider' => 'anthropic', 'model' => 'claude-haiku-5-5', 'mode' => 'fast', 'kind' => 'answer', 'outcome' => 'done', 'cost_usd' => 0.001, 'grace' => true, 'occurred_at' => now()]);
}

/**
 * A Free call that is on while January ends, until 00:20. Its app asks for the next token as both apps do: 2 minutes before the
 * last one ends by its own clock, which is [$fast] seconds fast, and at once when that has passed. How often it asked from 23:45
 * on, and in how many seconds of February the relay had minutes left on its token (without the grace).
 *
 * @return array{asked: int, answered: int, next: int}
 */
function newMonthApp(object $test, string $start, int $fast = 0): array
{
    $february = newMonthTime('2027-02-01 00:00');
    $test->travelTo(newMonthTime("2027-01-31 {$start}"));
    $api = (fn () => $this->api(Fx::token(assistPerson('free'))))->call($test);
    $call = ['platform' => 'desktop', 'mode' => 'fast'];
    $answer = $api->postJson('/api/assist/sessions', $call)->assertCreated();
    $id = $answer->json('session.id');
    $asked = $answered = 0;
    while (now()->lt($february->copy()->addMinutes(20)) && $asked < 60) {
        $asked += now()->gte($february->copy()->subMinutes(15)) ? 1 : 0;
        $left = relayClaims($answer->json('relay.token'))['budget']['seconds_left'];
        // An ask takes a second.
        $next = Carbon::parse($answer->json('relay.expires_at'))->subSeconds(120 + $fast)->max(now()->addSecond());
        $answered += (int) max(0, now()->max($february)->diffInSeconds(now()->addSeconds($left)->min($next)));
        $test->travelTo($next);
        $answer = $api->postJson("/api/assist/sessions/{$id}/token")->assertOk();
    }
    $api->postJson("/api/assist/sessions/{$id}/end")->assertOk();

    return ['asked' => $asked, 'answered' => $answered, 'next' => $api->postJson('/api/assist/sessions', $call)->status()];
}

describe('a call from 31 December 23:30 to 1 January 00:40, with a new token every 13 minutes', function () {
    it('takes 30 minutes from December and 40 from January: at each token, for the next call and for the meter', function (string $plan, array $left, int $used, string $meter) {
        $this->travelTo(newMonthTime('2026-12-31 23:30'));
        $device = assistPerson($plan);
        $api = $this->api(Fx::token($device));
        $answer = $api->postJson('/api/assist/sessions', ['platform' => 'desktop', 'mode' => 'fast'])->assertCreated();
        $id = (string) $answer->json('session.id');
        $told = [];
        foreach (array_keys($left) as $n => $time) {
            if ($n > 0) {
                $this->travel(13)->minutes();
                $answer = $api->postJson("/api/assist/sessions/{$id}/token")->assertOk();
            }
            expect(now('Asia/Karachi')->format('H:i'))->toBe($time)
                // The card says what the relay counts down from, and the meter the rest of the allowance.
                ->and($answer->json('plan.seconds_left'))->toBe(relayClaims($answer->json('relay.token'))['budget']['seconds_left'])
                ->and($answer->json('plan.seconds_left') + $api->getJson('/api/me/entitlements')->assertOk()->json('limits.assist_seconds.used'))->toBe($left['23:30'] * 60);
            $told[$time] = $answer->json('plan.seconds_left');
        }
        expect($told)->toBe(array_map(fn (int $minutes): int => $minutes * 60, $left));

        $this->travel(5)->minutes();
        $api->postJson("/api/assist/sessions/{$id}/end")->assertOk();
        // The call itself is as long as it was; January's meter has 40 minutes of it, or all there are.
        $api->getJson("/api/assist/sessions/{$id}")->assertOk()->assertJsonPath('seconds', 70 * 60);
        $api->getJson('/api/me/entitlements')->assertOk()->assertJsonPath('limits.assist_seconds.used', $used * 60)
            ->assertJsonPath('limits.assist_seconds.resets_at', '2027-02-01T00:00:00+05:00');
        SettingsContext::forget();
        expect(collect(UpgradeFlow::meters(new SettingsContext($device->user->fresh())))->firstWhere('id', 'plan.usage.live_assist')['value'])->toBe($meter);

        $next = $api->postJson('/api/assist/sessions', ['platform' => 'desktop', 'mode' => 'fast']);
        $plan === 'free' ? $next->assertStatus(402)->assertJsonPath('code', 'budget_exhausted') : $next->assertCreated()->assertJsonPath('plan.seconds_left', ($left['23:30'] - 40) * 60);
    })->with([
        'Free' => ['free', ['23:30' => 15, '23:43' => 2, '23:56' => 0, '00:09' => 6, '00:22' => 0, '00:35' => 0], 15, '0 of 15 min left'],
        'Pro' => ['pro', ['23:30' => 300, '23:43' => 287, '23:56' => 274, '00:09' => 291, '00:22' => 278, '00:35' => 265], 40, '260 of 300 min left'],
        'Business' => ['business', ['23:30' => 600, '23:43' => 587, '23:56' => 574, '00:09' => 591, '00:22' => 578, '00:35' => 565], 40, '560 of 600 min left'],
    ]);

    it('gives a Free call\'s captions January\'s 15 minutes and no more, and takes nothing from a plan that has its own', function (string $plan, array $expected) {
        $this->travelTo(newMonthTime('2026-12-31 23:30'));
        manyOpenGrants();
        app(SettingsRepository::class)->set('assist.connection', AssistTransport::SHARED);
        app(CredentialVault::class)->put('assemblyai', 'api_key', 'aai_test_key_1234567890');
        Http::fake(['streaming.eu.assemblyai.com/*' => Http::response(['token' => 'tmp_tok'])]);
        $device = assistPerson($plan);
        $recording = CaptureSession::factory()->open()->create(['user_id' => $device->user_id, 'device_id' => $device->id, 'workspace_id' => $device->workspace_id]);
        $api = $this->api(Fx::token($device));
        $id = $api->postJson('/api/assist/sessions', ['platform' => 'desktop', 'mode' => 'fast', 'recording_session_id' => $recording->id, 'transports' => ['http']])
            ->assertCreated()->json('session.id');

        $given = [];
        foreach (array_keys($expected) as $time) {
            $this->travelTo(newMonthTime(($time < '12:00' ? '2027-01-01 ' : '2026-12-31 ').$time));
            $api->postJson("/api/assist/sessions/{$id}/token")->assertOk();
            $answer = $api->postJson('/api/stt/token', ['use_case' => 'live_captions', 'session_id' => $recording->id, 'channels' => ['me', 'client']]);
            $given[$time] = $answer->json('grants.0.max_session_seconds') ?? $answer->json('code');
        }

        expect($given)->toBe($expected);
    })->with([
        // At most 300 seconds a grant: each next one asks again what is left.
        'Free' => ['free', ['23:30' => 300, '23:43' => 120, '23:45' => 'feature_not_in_plan', '23:56' => 'feature_not_in_plan', '00:00' => 300, '00:09' => 300,
            '00:12' => 180, '00:14' => 60, '00:15' => 'feature_not_in_plan', '00:22' => 'feature_not_in_plan', '00:35' => 'feature_not_in_plan']],
        'Pro' => ['pro', ['23:30' => 10800, '23:56' => 10800, '00:09' => 10800, '00:35' => 10800]],
        'Business' => ['business', ['23:30' => 10800, '23:56' => 10800, '00:09' => 10800, '00:35' => 10800]],
    ]);

    it('takes the grace from the month it ran in', function (string $plan) {
        Plan::query()->where('key', $plan)->update(['assist_minutes' => 15]);
        $this->travelTo(newMonthTime('2026-12-31 23:30'));
        $api = $this->api(Fx::token(assistPerson($plan)));
        $id = (string) $api->postJson('/api/assist/sessions', ['platform' => 'desktop', 'mode' => 'fast'])->assertCreated()->json('session.id');
        $token = function (string $time) use ($api, $id): array {
            $this->travelTo(newMonthTime($time));
            $claims = relayClaims($api->postJson("/api/assist/sessions/{$id}/token")->assertOk()->json('relay.token'));

            return [$claims['budget']['seconds_left'], $claims['grace_left_secs']];
        };

        // December's 15 minutes end at 23:45, its 10 minutes of grace at 23:55.
        $this->travelTo(newMonthTime('2026-12-31 23:50'));
        newMonthGraced($id);
        expect($token('2026-12-31 23:52'))->toBe([0, 180])->and($token('2026-12-31 23:56'))->toBe([0, 0])
            // January's own 15 minutes end at 00:15, and nothing of its grace is used before.
            ->and($token('2027-01-01 00:09'))->toBe([360, 600]);
        $this->travelTo(newMonthTime('2027-01-01 00:18'));
        newMonthGraced($id);
        expect($token('2027-01-01 00:22'))->toBe([0, 180])->and($token('2027-01-01 00:35'))->toBe([0, 0]);
    })->with(['Free' => 'free', 'Pro' => 'pro', 'Business' => 'business']);

    it('leaves what our own failures took out of the month they took it from, once', function () {
        $device = assistPerson('pro');
        $this->travelTo(newMonthTime('2026-12-31 23:45'));
        $call = newMonthCall($device, '2026-12-31 23:30');
        newMonthLost($this, $call, 300, '2026-12-31 23:40');
        expect(newMonthUsed($device))->toBe(10 * 60);

        // From 23:55 to 00:05, half of it in January; then two minutes at 00:10.
        $this->travelTo(newMonthTime('2027-01-01 00:12'));
        $call->update(['last_token_at' => now()]);
        newMonthLost($this, $call, 600, '2027-01-01 00:05');
        newMonthLost($this, $call, 120, '2027-01-01 00:12');
        expect(newMonthUsed($device))->toBe((12 - 5 - 2) * 60);

        // The relay doesn't say when: for the person, off the month that runs.
        $this->travelTo(newMonthTime('2027-01-01 00:20'));
        newMonthLost($this, $call, 300, null);
        expect(newMonthUsed($device))->toBe((20 - 5 - 2 - 5) * 60);
        $call->update(['status' => 'ended', 'ended_at' => now(), 'seconds_used' => 50 * 60]);
        $this->travelTo(newMonthTime('2027-01-20 12:00'));
        expect(newMonthUsed($device))->toBe((20 - 5 - 2 - 5) * 60);
    });

    it('gives back at most 30 minutes of it, as of any call', function () {
        $device = assistPerson('pro');
        $this->travelTo(newMonthTime('2027-01-01 01:10'));
        $call = newMonthCall($device, '2026-12-31 23:30');
        foreach (range(1, 4) as $n) {
            AssistUncharged::query()->create(['id' => "more-{$n}", 'assist_session_id' => $call->id, 'workspace_id' => $call->workspace_id, 'user_id' => $call->user_id,
                'seconds' => 600, 'reason' => 'provider_outage', 'occurred_at' => now()->subMinutes($n)]);
        }

        expect(newMonthUsed($device))->toBe((70 - 30) * 60);
    });
});

describe('what January has of the calls before and after midnight, at 00:40', function () {
    it('has their seconds since the month began', function (array $calls, int $seconds) {
        $device = assistPerson('pro');
        $this->travelTo(newMonthTime('2027-01-01 00:40'));
        foreach ($calls as $call) {
            newMonthCall($device, ...$call);
        }

        expect(newMonthUsed($device))->toBe($seconds)->and(newMonthUsed($device, practice: true))->toBe(0);
    })->with([
        'a call still on, and one long before' => [[['2026-12-20 10:00', '2026-12-20 11:00'], ['2026-12-31 23:30']], 2400],
        'a call that ended at 00:10' => [[['2026-12-31 23:30', '2027-01-01 00:10']], 600],
        'a call of 45 seconds, 15 of them before midnight' => [[['2026-12-31 23:59:45', '2027-01-01 00:00:30']], 30],
        'a call that ended at midnight' => [[['2026-12-31 23:30', '2027-01-01 00:00']], 0],
        'a call that ended a minute before' => [[['2026-12-31 23:30', '2026-12-31 23:59']], 0],
        'a call that began at midnight' => [[['2027-01-01 00:00', '2027-01-01 00:10']], 600],
        'two calls, the second one over midnight' => [[['2026-12-31 23:40', '2026-12-31 23:55'], ['2026-12-31 23:58', '2027-01-01 00:20']], 1200],
        'two calls, the first one over midnight' => [[['2026-12-31 23:40', '2027-01-01 00:10'], ['2027-01-01 00:12', '2027-01-01 00:20']], 1080],
        'a call that began two months ago and is on' => [[['2026-11-02 10:00']], 2400],
        'a call that began two months ago and ended then' => [[['2026-11-02 10:00', '2026-11-02 10:30']], 0],
    ]);

    it('keeps them when the call is deleted', function () {
        $device = assistPerson('pro');
        $this->travelTo(newMonthTime('2027-01-01 00:40'));
        $call = newMonthCall($device, '2026-12-31 23:30');
        $this->api(Fx::token($device))->deleteJson("/api/assist/sessions/{$call->id}")->assertNoContent();
        $this->travel(1)->hours();

        expect(AssistSession::query()->withoutGlobalScopes()->whereKey($call->id)->whereNotNull('deleted_at')->exists())->toBeTrue()
            ->and(newMonthUsed($device))->toBe(2400);
    });

    it('counts Practice from Practice\'s own minutes, and a call never from them', function () {
        $device = assistPerson('pro');
        $this->travelTo(newMonthTime('2027-01-01 00:40'));
        newMonthCall($device, '2026-12-31 23:00', '2026-12-31 23:20');
        newMonthCall($device, '2026-12-31 23:30', practice: true);

        expect(newMonthUsed($device))->toBe(0)->and(newMonthUsed($device, practice: true))->toBe(2400);
    });

    it('counts a super admin\'s time as it was, with no limit', function () {
        $device = assistPerson('pro');
        $device->user->forceFill(['is_super_admin' => true])->save();
        $this->travelTo(newMonthTime('2027-01-01 00:40'));
        newMonthCall($device, '2026-12-31 23:30');

        $this->api(Fx::token($device))->getJson('/api/me/entitlements')->assertOk()
            ->assertJsonPath('limits.assist_seconds.limit', null)->assertJsonPath('limits.assist_seconds.used', 2400);
    });

    it('counts on while the person has the suggestions paused, as on any other day', function () {
        app(SettingsRepository::class)->set('assist.connection', AssistTransport::SHARED);
        $this->travelTo(newMonthTime('2026-12-31 23:30'));
        $device = assistPerson('pro');
        $api = $this->api(Fx::token($device));
        $id = (string) $api->postJson('/api/assist/sessions', ['platform' => 'desktop', 'mode' => 'fast', 'transports' => ['http']])->assertCreated()->json('session.id');
        $left = [];
        foreach (['2026-12-31 23:45' => 'paused', '2026-12-31 23:58' => null, '2027-01-01 00:10' => null, '2027-01-01 00:20' => 'on', '2027-01-01 00:30' => null] as $time => $assist) {
            $this->travelTo(newMonthTime($time));
            $left[] = $api->postJson("/api/assist/sessions/{$id}/token")->assertOk()->json('plan.seconds_left') / 60;
            if ($assist !== null) {
                assistLive($api, $id, ['type' => 'context_update', 'settings' => ['assist' => $assist]]);
            }
        }

        expect($left)->toBe([285, 272, 290, 280, 270]);
    });

    it('has nothing of a call whose app went away in December, and minutes of one that went at midnight, before the job ends them and after', function (string $from, string $token, int $seconds, string $transport = 'relay') {
        $device = assistPerson('pro');
        $this->travelTo(newMonthTime('2027-01-01 10:00'));
        $call = newMonthCall($device, $from, token: $token);
        $call->update(['transport' => $transport]);
        expect(newMonthUsed($device))->toBe($seconds);

        Artisan::call('assist:sweep');
        expect($call->fresh()->status)->toBe('ended')->and(newMonthUsed($device))->toBe($seconds);
    })->with([
        'on for days in the list' => ['2026-12-27 10:00', '2026-12-27 10:13', 0],
        'its last token ran out at 00:01' => ['2026-12-31 23:30', '2026-12-31 23:50', 60],
        'its last token ran out at 00:02:30' => ['2026-12-31 23:30', '2026-12-31 23:59:30', 150],
        'HTTP mode, where it was good for 15 minutes' => ['2026-12-31 23:30', '2026-12-31 23:50', 300, 'http'],
    ]);
});

describe('a relay token when the month changes', function () {
    it('ends a minute after it at the latest, but lives 3 minutes at least', function (string $asked, string $ends) {
        $this->travelTo(newMonthTime('2027-01-31 23:30'));
        $api = $this->api(Fx::token(assistPerson('pro')));
        $id = $api->postJson('/api/assist/sessions', ['platform' => 'desktop', 'mode' => 'fast'])->assertCreated()->json('session.id');
        $this->travelTo(newMonthTime($asked));
        AssistSession::query()->withoutGlobalScopes()->whereKey($id)->update(['last_token_at' => now()]);
        $refreshed = $api->postJson("/api/assist/sessions/{$id}/token")->assertOk()->json('relay');
        $api->postJson("/api/assist/sessions/{$id}/end")->assertOk();
        $started = $api->postJson('/api/assist/sessions', ['platform' => 'desktop', 'practice' => true])->assertCreated()->json('relay');

        foreach ([$refreshed, $started] as $relay) {
            $claims = relayClaims($relay['token']);
            expect([$claims['iat'], $claims['exp']])->toBe([now()->getTimestamp(), newMonthTime($ends)->getTimestamp()])
                ->and($relay['expires_at'])->toBe(newMonthTime($ends)->toAtomString());
        }
    })->with([
        'on a normal day' => ['2027-02-10 23:50', '2027-02-11 00:05'],
        'at 23:45' => ['2027-01-31 23:45', '2027-02-01 00:00'],
        'at 23:46' => ['2027-01-31 23:46', '2027-02-01 00:01'],
        'at 23:50' => ['2027-01-31 23:50', '2027-02-01 00:01'],
        'at 23:58' => ['2027-01-31 23:58', '2027-02-01 00:01'],
        'a second before midnight' => ['2027-01-31 23:59:59', '2027-02-01 00:02:59'],
        'at 00:00' => ['2027-02-01 00:00', '2027-02-01 00:15'],
        'midnight in London, 05:00 on the console' => ['2027-02-01 04:55', '2027-02-01 05:10'],
    ]);

    it('lets who had used up the old month have the new one\'s minutes soon after midnight', function (string $start, int $answered) {
        $call = newMonthApp($this, $start);

        // Of February's 15 minutes; the call took them all, so there is none for the next one.
        expect($call['answered'])->toBe($answered)->and($call['asked'])->toBeLessThanOrEqual(5)->and($call['next'])->toBe(402);
    })->with([
        'a call from 23:20' => ['23:20', 900], 'from 23:27' => ['23:27', 900], 'from 23:30' => ['23:30', 900], 'from 23:33' => ['23:33', 900],
        'from 23:50, with January\'s minutes at midnight' => ['23:50', 900],
        'one whose app asks at half a minute past' => ['23:32:30', 870],
    ]);

    it('is not asked for again and again by an app whose clock is fast', function (int $fast, int $answered) {
        $call = newMonthApp($this, '23:30', $fast);

        expect($call['asked'])->toBeLessThanOrEqual(15)->and($call['answered'])->toBeGreaterThanOrEqual($answered);
    })->with([
        'ten seconds' => [10, 840], 'half a minute' => [30, 840], '50 seconds' => [50, 840],
        // From a minute on it asks again at once: then the token has its 15 minutes, as on any day.
        'a minute' => [60, 290], 'a minute and a half' => [90, 350], 'five minutes' => [300, 770],
    ]);

    it('leaves the phone that only follows the call its 15 minutes: nothing is counted from its token', function () {
        $this->travelTo(newMonthTime('2027-01-31 23:58'));
        $call = newMonthCall(assistPerson('pro'), '2027-01-31 23:30');
        $phone = app(RelayToken::class)->companion($call);

        expect($phone['expires_at'])->toBe(now()->addMinutes(15)->toAtomString())
            ->and(relayClaims($phone['token'])['budget'])->toBe(['seconds_left' => 0, 'cents_left' => 0]);
    });

    it('is not needed in HTTP mode, which counts at each message: the first question after midnight is answered', function () {
        app(SettingsRepository::class)->set('assist.connection', AssistTransport::SHARED);
        fakeAssistModels();
        $this->travelTo(newMonthTime('2027-01-31 23:30'));
        [$api, $id] = httpSession($this, 'free');
        $question = function (string $time, string $turn) use ($api, $id): array {
            $this->travelTo(newMonthTime($time));

            return assistNames(assistLive($api, $id, ['type' => 'turn_final', 'turn_id' => $turn, 'channel' => 'other', 'language' => 'en',
                'text' => 'What is your notice period?', 'start_ms' => 1000, 'end_ms' => 2000, 'silence_ms' => 700]));
        };

        expect($question('2027-01-31 23:50', 'o-1'))->not->toContain('suggestion_start')
            ->and($question('2027-02-01 00:00:10', 'o-2'))->toContain('mode_changed')->toContain('suggestion_start');
    });
});

it('asks for the month\'s calls once, by the index of the person\'s calls, and nothing more when none was on since the 1st', function () {
    [$december, $over] = [assistPerson('pro'), assistPerson('pro')];
    $this->travelTo(newMonthTime('2027-01-01 00:40'));
    newMonthCall($december, '2026-12-20 10:00', '2026-12-20 11:00');
    newMonthCall($over, '2026-12-20 10:00', '2026-12-20 11:00');
    newMonthCall($over, '2026-12-31 23:30');
    $asked = [];
    DB::listen(function (QueryExecuted $query) use (&$asked): void {
        if (preg_match('/^select .* from (assist_sessions where .*started_at|assist_uncharged)/', plainSql($query->sql), $of) === 1) {
            $asked[] = [explode(' ', $of[1])[0], $query->sql, $query->bindings];
        }
    });
    expect(newMonthUsed($december))->toBe(0)->and(array_column($asked, 0))->toBe(['assist_sessions']);
    $asked = [];
    expect(newMonthUsed($over))->toBe(2400)->and(array_column($asked, 0))->toBe(['assist_sessions', 'assist_uncharged']);

    if (onSqlite()) {
        $steps = array_column(DB::select('EXPLAIN QUERY PLAN '.$asked[0][1], $asked[0][2]), 'detail');
        $reads = array_values(array_filter($steps, fn (string $step): bool => str_contains($step, 'assist_sessions')));
        expect($reads)->toHaveCount(2)->each->toStartWith('SEARCH')->toContain('assist_sessions_user_id_started_at_index (user_id=? AND started_at');
    }
});

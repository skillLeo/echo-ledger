<?php

declare(strict_types=1);

use App\Http\Controllers\Api\SttTokenController;
use App\Models\Device;
use App\Models\Plan;
use App\Models\SttGrant;
use App\Models\Workspace;
use App\Services\CredentialVault;
use App\Services\Entitlements\Entitlements;
use App\Services\SettingsRepository;
use App\Services\Usage\EngineRoom;
use App\Services\Usage\LiveEngines;
use App\Services\Usage\StreamingStarts;
use App\Services\Usage\SttGrants;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

uses(InteractsWithDeviceApi::class);

/*
 * POST /api/stt/token when a speech engine has no room (since 2.0.0-da): the next engine takes the start before the first
 * refuses, an engine that refused at its socket is not given again within a minute, and an app hears honestly when none has
 * room. Only while Admin counts the open streams: else every answer is the one it always was.
 */

beforeEach(function () {
    $this->travelTo(now()->startOfMinute());
    [$this->device, $token] = $this->enroll();
    $this->asToken($token);
    $this->configureAssemblyAi();
    paidStreamingStarts();
    app(CredentialVault::class)->put('soniox', 'api_key', 'snx-invented-key-1234567890');
    ertCount(assemblyAi: 6, soniox: 6);
    Http::fake([
        'streaming.assemblyai.com/v3/token*' => Http::response(['token' => 'tmp_stream_token'], 200),
        'api.soniox.com/v1/auth/temporary-api-key' => Http::response(['api_key' => 'temp:ert-key']),
    ]);
});

/** Admin counts the open streams: this many at each engine, two of them kept for calls that are on. */
function ertCount(int $assemblyAi, int $soniox, bool $on = true): void
{
    foreach ([EngineRoom::SETTING => $on, EngineRoom::setting('assemblyai') => $assemblyAi, EngineRoom::setting('soniox') => $soniox, EngineRoom::RESERVE_SETTING => 2] as $key => $value) {
        app(SettingsRepository::class)->set($key, $value);
    }
}

/** [$calls] calls of other people, two streams each, at [$provider]. */
function ertOthers(string $provider, int $calls): void
{
    for ($i = 0; $i < $calls; $i++) {
        app(SttGrants::class)->note(Device::factory()->create(), SttGrants::KIND_CAPTIONS, 'live_captions', $provider, 2, 10800, 10860, true);
    }
}

/** What an app sends; [$new]: one that goes on at another engine when one is full. */
function ertAsk(object $test, string $useCase = 'live_captions', bool $new = true, array $more = [], ?string $session = null): TestResponse
{
    $body = ['use_case' => $useCase, 'language' => 'en', 'protocols' => ['soniox_rt', 'soniox_rt_header'], 'reports_all' => true];
    if ($useCase === 'live_captions') {
        $body['session_id'] = $session ?? $test->openSession();
    }

    return $test->postJson('/api/stt/token', [...$body, ...($new ? ['changes_engine' => true] : []), ...$more]);
}

function ertAsked(string $host): int
{
    return Http::recorded(fn (Request $request): bool => str_contains($request->url(), $host))->count();
}

describe('while Admin counts the open streams', function () {
    it('starts at the settings\' engine while it has room, and says that another one could take over', function () {
        ertAsk($this)->assertOk()->assertJsonPath('provider', 'assemblyai')->assertJsonPath('other_engine', true);
        expect(app(EngineRoom::class)->open('assemblyai'))->toBe(2, 'its place is counted once, by its grant');
    });

    it('sends the start to the next engine before the first refuses', function (string $useCase, bool $reserve) {
        ertOthers('assemblyai', 2);

        // Only the two places kept for calls that are on are left there: a call may take them later, a dictation never.
        ertAsk($this, $useCase)->assertOk()->assertJsonPath('provider', 'soniox')->assertJsonPath('other_engine', $reserve);
        expect(ertAsked('assemblyai.com'))->toBe(0, 'the full engine is not even asked');
    })->with([['live_captions', true], ['dictation', false]]);

    it('sends an older app there too, and tells it nothing new', function () {
        ertOthers('assemblyai', 2);

        ertAsk($this, new: false)->assertOk()->assertJsonPath('provider', 'soniox')->assertJsonMissingPath('other_engine');
    });

    it('goes the other way as well: Soniox first and full, AssemblyAI takes the start', function () {
        app(SettingsRepository::class)->set('routing.live', ['en' => ['soniox', 'assemblyai']]);
        ertOthers('soniox', 3);

        ertAsk($this)->assertOk()->assertJsonPath('provider', 'assemblyai')->assertJsonPath('other_engine', false);
        expect(ertAsked('soniox.com'))->toBe(0);
    });

    it('never gives the engine that refused at its socket again within a minute', function () {
        $session = $this->openSession();
        ertAsk($this, session: $session)->assertJsonPath('provider', 'assemblyai');
        ertAsk($this, session: $session, more: ['refused' => 'assemblyai'])->assertOk()->assertJsonPath('provider', 'soniox')->assertJsonPath('other_engine', false);
        $this->travel(EngineRoom::REFUSED_SECONDS - 5)->seconds();
        ertAsk($this, session: $session)->assertJsonPath('provider', 'soniox');
        $this->travel(10)->seconds();
        ertAsk($this, session: $session)->assertJsonPath('provider', 'assemblyai');
    });

    it('believes a refusal only for the device that tells it, and only of an engine it may change', function () {
        ertAsk($this, more: ['refused' => 'assemblyai'])->assertJsonPath('provider', 'soniox');
        ertAsk($this, more: ['refused' => 'nobody-knows-it'])->assertOk();
        [, $other] = $this->enroll();
        $this->asToken($other);
        ertAsk($this)->assertJsonPath('provider', 'assemblyai');
    });

    it('says honestly when no engine has room, and gives the start the place that comes free', function (string $useCase, string $words) {
        ertOthers('assemblyai', 2);
        ertOthers('soniox', 2);

        ertAsk($this, $useCase)->assertStatus(429)->assertJsonPath('code', 'engines_full')->assertJsonPath('message', $words)
            ->assertJsonPath('retry_after_ms', LiveEngines::RETRY_SECONDS * 1000)->assertHeader('Retry-After', (string) LiveEngines::RETRY_SECONDS);
        expect(ertAsked('assemblyai.com') + ertAsked('soniox.com'))->toBe(0);

        ertCount(assemblyAi: 6, soniox: 8);
        ertAsk($this, $useCase)->assertOk()->assertJsonPath('provider', 'soniox');
    })->with([
        ['live_captions', SttTokenController::NO_ROOM],
        ['dictation', SttTokenController::NO_ROOM_TO_SPEAK],
    ]);

    it('lets an older app wait with the answer it knows', function () {
        ertOthers('assemblyai', 2);
        ertOthers('soniox', 2);

        ertAsk($this, new: false)->assertStatus(429)->assertJsonPath('code', 'streaming_busy')->assertJsonPath('message', SttTokenController::BUSY)
            ->assertHeader('Retry-After', (string) LiveEngines::RETRY_SECONDS);
    });

    it('keeps the reserve for a call that is on: it comes back when a new one waits', function () {
        $session = $this->openSession();
        ertAsk($this, session: $session)->assertOk();
        ertOthers('assemblyai', 1);
        ertOthers('soniox', 2);

        ertAsk($this)->assertStatus(429)->assertJsonPath('code', 'engines_full');
        ertAsk($this, session: $session)->assertOk()->assertJsonPath('provider', 'assemblyai');
    });

    it('never sends an app to an engine it does not speak, or the plan does not have', function () {
        ertOthers('assemblyai', 2);

        ertAsk($this, more: ['protocols' => []])->assertStatus(429)->assertJsonPath('code', 'engines_full');
        expect(ertAsked('soniox.com'))->toBe(0);
    });

    it('tells a person first what only concerns them, also while every engine is full: nobody waits for words that never come', function (Closure $because, int $status, string $code) {
        $because($this->device);
        ertOthers('assemblyai', 2);
        ertOthers('soniox', 2);

        ertAsk($this, 'dictation', more: ['refused' => 'assemblyai'])->assertStatus($status)->assertJsonPath('code', $code);
        expect(ertAsked('assemblyai.com') + ertAsked('soniox.com'))->toBe(0);
    })->with([
        'no dictation in the plan' => [function (Device $device): void {
            $plan = Plan::query()->create(['key' => 'ert-none', 'name' => 'No live engine', 'on_offer' => false, 'sort_order' => 90, 'engines' => ['own_groq', 'on_device', 'groq'],
                'monthly_minutes' => 600, 'features' => [...array_fill_keys(Plan::FEATURES, false), 'platform_transcription' => true]]);
            Workspace::query()->whereKey($device->workspace_id)->update(['plan_id' => $plan->id]);
            app(Entitlements::class)->forget();
        }, 403, 'feature_not_in_plan'],
        'too many of their own live sessions without a report' => [function (Device $device): void {
            app(SettingsRepository::class)->set(SttGrants::SETTING, 1);
            app(SttGrants::class)->note($device, SttGrants::KIND_CAPTIONS, 'live_captions', 'soniox', 2, 10800, 10860, true);
        }, 429, 'live_sessions_open'],
    ]);

    it('waits when this minute is over at one engine and the other has no room', function (bool $new, string $code) {
        app(SettingsRepository::class)->set(StreamingStarts::SETTING, 2);
        ertAsk($this)->assertJsonPath('provider', 'assemblyai');
        ertOthers('soniox', 2);

        ertAsk($this, new: $new)->assertStatus(429)->assertJsonPath('code', $code);
    })->with([[true, 'engines_full'], [false, 'streaming_busy']]);

    it('says that another engine has room when only its reserve is left: the call is on by then, and gets it', function () {
        $session = $this->openSession();
        ertOthers('soniox', 2);

        ertAsk($this, session: $session)->assertJsonPath('provider', 'assemblyai')->assertJsonPath('other_engine', true);
        ertAsk($this, session: $session, more: ['refused' => 'assemblyai'])->assertOk()->assertJsonPath('provider', 'soniox');
    });

    it('does not promise a dictation the places of calls that are on', function () {
        ertOthers('soniox', 2);

        ertAsk($this, 'dictation')->assertJsonPath('provider', 'assemblyai')->assertJsonPath('other_engine', false);
    });

    it('remembers which engine refused, also when the person has to wait for something else first', function () {
        foreach (range(1, 3) as $one) {
            app(SttGrants::class)->note($this->device, SttGrants::KIND_CAPTIONS, 'live_captions', 'assemblyai', 1, 10800, 10860, true);
        }
        app(SettingsRepository::class)->set(SttGrants::SETTING, 1);
        ertAsk($this, more: ['refused' => 'assemblyai'])->assertStatus(429)->assertJsonPath('code', 'live_sessions_open');

        SttGrant::query()->update(['reported_at' => now()]);
        ertAsk($this)->assertOk()->assertJsonPath('provider', 'soniox');
    });

    it('keeps the places of a call for as long as its app asks the server anything, and frees them when it is gone', function () {
        ertAsk($this)->assertOk()->assertJsonPath('provider', 'assemblyai');
        foreach (range(1, 4) as $quarter) {
            $this->travel(14)->minutes();
            $this->getJson('/api/activity')->assertOk();
        }
        expect(app(EngineRoom::class)->open('assemblyai'))->toBe(2);

        $this->travel(15)->minutes();
        expect(app(EngineRoom::class)->open('assemblyai'))->toBe(0);
    });

    it('gives the place back when the engine gives no key', function () {
        Http::swap(new Factory);
        Http::fake(['*' => Http::response(['error' => 'out of order'], 500)]);

        ertAsk($this)->assertStatus(502);
        expect(app(EngineRoom::class)->open('assemblyai'))->toBe(0);
    });
});

describe('while Admin does not count them', function () {
    it('answers a new app and an old one exactly as before', function (string $useCase) {
        ertCount(assemblyAi: 6, soniox: 6, on: false);
        ertOthers('assemblyai', 20);
        $keys = ['provider', 'mode', 'expires_at', 'keyterms', 'grants', 'grant_id'];

        $old = ertAsk($this, $useCase, new: false)->assertOk()->assertJsonPath('provider', 'assemblyai');
        $new = ertAsk($this, $useCase, more: ['refused' => 'assemblyai'])->assertOk()->assertJsonPath('provider', 'assemblyai');
        expect(array_keys($new->json()))->toBe(array_keys($old->json()))
            ->and(array_diff(array_keys($old->json()), $keys))->toBe([])
            ->and(ertAsked('soniox.com'))->toBe(0);
    })->with(['live_captions', 'dictation']);
});

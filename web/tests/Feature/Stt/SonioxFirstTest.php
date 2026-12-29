<?php

declare(strict_types=1);

use App\Enums\SttProviderKey;
use App\Models\AssistSession;
use App\Models\Client;
use App\Models\Device;
use App\Models\Plan;
use App\Models\Workspace;
use App\Services\CredentialVault;
use App\Services\Entitlements\Entitlements;
use App\Services\SettingsRepository;
use App\Services\Usage\EngineRoom;
use App\Services\Usage\LiveEngines;
use App\Services\Usage\StreamingStarts;
use App\Services\Usage\SttGrants;
use App\Services\Workspaces\ChangeSwitch;
use App\Stt\SonioxFirst;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

uses(InteractsWithDeviceApi::class);

/*
| Live captions of somebody who chose Urdu, or Arabic, are heard by Soniox first, behind one switch for each language
| (ChangeSwitch: off, our test account, everyone). Whatever goes wrong at Soniox, today's engine takes the start by itself.
| Off, every request and every answer is the one it always was. All people and calls are invented.
*/

beforeEach(function () {
    $this->travelTo(now()->startOfMinute());
    [$this->device, $token] = $this->enroll();
    $this->asToken($token);
    $this->configureAssemblyAi();
    paidStreamingStarts();
    app(CredentialVault::class)->put('soniox', 'api_key', 'snx-invented-key-1234567890');
    sfRoom();
    sfEngines();
});

/** What the two engines answer: a key each, unless [$soniox] says something else. */
function sfEngines(mixed $soniox = null): void
{
    Http::swap(new Factory);
    Http::preventStrayRequests();
    Http::fake([
        'streaming.assemblyai.com/v3/token*' => Http::response(['token' => 'tmp_stream_token'], 200),
        'api.soniox.com/v1/auth/temporary-api-key' => $soniox ?? Http::response(['api_key' => 'temp:sf-key']),
    ]);
}

function sfSet(string $key, mixed $value): void
{
    app(SettingsRepository::class)->set($key, $value);
}

/** The server counts the open streams, with room for so many at each engine; two are kept for calls that are on. */
function sfRoom(int $assemblyAi = 40, int $soniox = 10, bool $on = true): void
{
    foreach ([EngineRoom::SETTING => $on, EngineRoom::setting('assemblyai') => $assemblyAi, EngineRoom::setting('soniox') => $soniox, EngineRoom::RESERVE_SETTING => 2] as $key => $value) {
        sfSet($key, $value);
    }
}

function sfSwitch(string $urdu = ChangeSwitch::OFF, string $arabic = ChangeSwitch::OFF): void
{
    sfSet(ChangeSwitch::LIVE_URDU, $urdu);
    sfSet(ChangeSwitch::LIVE_ARABIC, $arabic);
}

/** [$calls] calls of other people, two streams each, at [$provider]. */
function sfOthers(string $provider, int $calls): void
{
    for ($i = 0; $i < $calls; $i++) {
        app(SttGrants::class)->note(Device::factory()->create(), SttGrants::KIND_CAPTIONS, 'live_captions', $provider, 2, 10800, 10860, true);
    }
}

/** What an app of today sends for a call in [$language]. */
function sfAsk(object $test, ?string $language = 'ur', array $more = [], ?string $session = null): TestResponse
{
    return $test->postJson('/api/stt/token', array_filter(['use_case' => 'live_captions', 'session_id' => $session ?? $test->openSession(), 'language' => $language,
        'protocols' => ['soniox_rt_header', 'soniox_rt'], 'reports_all' => true, 'changes_engine' => true, ...$more], fn (mixed $value): bool => $value !== null));
}

function sfAsked(string $host): int
{
    return Http::recorded(fn (Request $request): bool => str_contains($request->url(), $host))->count();
}

/** What the code sent and answered before there was a switch, as it was recorded then: Fixtures/live-tokens-before-soniox-first.json. */
function sfBefore(string $name): array
{
    return json_decode((string) file_get_contents(base_path('tests/Fixtures/live-tokens-before-soniox-first.json')), true, flags: JSON_THROW_ON_ERROR)[$name];
}

/** The same of now; a grant's own id is new in every answer. */
function sfNow(TestResponse $answer): array
{
    return ['sent' => Http::recorded()->map(fn (array $pair): array => [$pair[0]->method(), $pair[0]->url(), $pair[0]->body()])->values()->all(),
        'answer' => array_diff_key($answer->json(), ['grant_id' => true])];
}

describe('with the switch on', function () {
    it('gives Soniox to who chose the language of the switch, and to nobody else', function (string $urdu, string $arabic, ?string $language, string $engine) {
        sfSwitch($urdu, $arabic);

        sfAsk($this, $language)->assertOk()->assertJsonPath('provider', $engine);
    })->with([
        'Urdu chosen' => ['everyone', 'off', 'ur', 'soniox'],
        'Urdu chosen, only the switch for Arabic on' => ['off', 'everyone', 'ur', 'assemblyai'],
        'Arabic chosen' => ['off', 'everyone', 'ar', 'soniox'],
        'Arabic chosen, only the switch for Urdu on' => ['everyone', 'off', 'ar', 'assemblyai'],
        'English' => ['everyone', 'everyone', 'en', 'assemblyai'],
        'French' => ['everyone', 'everyone', 'fr', 'assemblyai'],
        'Auto' => ['everyone', 'everyone', null, 'assemblyai'],
    ]);

    it('says that today\'s engine can take over, with a key for each side of the call', function () {
        sfSwitch('everyone');

        $answer = sfAsk($this)->assertOk()->assertJsonPath('provider', 'soniox')->assertJsonPath('other_engine', true)->assertJsonCount(2, 'grants')->json();
        expect($answer['grants'][0]['init_messages'][0]['language_hints'])->toBe(['ur', 'en'])
            ->and($answer['grants'][0]['api_key'])->toBe('temp:sf-key')
            ->and(sfAsked('assemblyai.com'))->toBe(0)
            ->and(app(EngineRoom::class)->open('soniox'))->toBe(2);
    });

    it('starts with our own test account: a customer keeps today\'s engine', function () {
        sfSwitch('test');
        sfAsk($this)->assertJsonPath('provider', 'assemblyai');

        Workspace::query()->whereKey($this->device->workspace_id)->update(['is_test' => true]);
        sfAsk($this)->assertJsonPath('provider', 'soniox');
    });

    it('counts a language as chosen on the recording or its project', function () {
        sfSwitch('everyone');
        sfAsk($this, null, session: $this->openSession(['language' => 'ur']))->assertJsonPath('provider', 'soniox');

        $project = Client::factory()->create(['user_id' => $this->device->user_id, 'workspace_id' => $this->device->workspace_id, 'language' => 'ur']);
        sfAsk($this, null, ['client_id' => $project->id])->assertJsonPath('provider', 'soniox');
    });

    it('never counts the server\'s own default as chosen', function () {
        sfSwitch('everyone');
        sfSet('default_language', 'ur');
        sfAsk($this, null)->assertJsonPath('provider', 'assemblyai');
    });
});

describe('when Soniox can\'t take it, today\'s engine does, by itself', function () {
    beforeEach(fn () => sfSwitch('everyone', 'everyone'));

    it('gives no key', function (Closure $answer) {
        sfEngines($answer());

        sfAsk($this)->assertOk()->assertJsonPath('provider', 'assemblyai')->assertJsonCount(2, 'grants');
        expect(app(EngineRoom::class)->open('soniox'))->toBe(0, 'its place is free again')
            ->and(app(EngineRoom::class)->open('assemblyai'))->toBe(2);

        // The next one doesn't wait for it again, and a minute later it is asked once more.
        $asked = sfAsked('soniox.com');
        sfAsk($this)->assertJsonPath('provider', 'assemblyai');
        expect(sfAsked('soniox.com'))->toBe($asked);
        sfEngines();
        $this->travel(61)->seconds();
        sfAsk($this)->assertJsonPath('provider', 'soniox');
    })->with([
        'out of order' => [fn () => Http::response(['error' => 'x'], 503)],
        'an account without credit' => [fn () => Http::response(['error' => 'x'], 402)],
        'an answer without a key' => [fn () => Http::response(['expires_at' => 'x'], 201)],
        'nobody answers' => [fn () => fn () => throw new ConnectionException('timed out')],
    ]);

    it('never waits long for a key', function () {
        $waits = [];
        sfEngines(function (Request $request, array $options) use (&$waits) {
            $waits[] = [$options['timeout'], $options['connect_timeout']];

            return Http::response(['api_key' => 'temp:sf-key']);
        });
        sfAsk($this)->assertJsonPath('provider', 'soniox');

        expect($waits)->toHaveCount(2);
        foreach ($waits as [$whole, $connect]) {
            expect($whole)->toBeLessThanOrEqual(SonioxFirst::KEY_SECONDS)->and($connect)->toBeLessThanOrEqual(SonioxFirst::KEY_SECONDS);
        }
    });

    it('has all its places taken', function () {
        sfRoom(soniox: 10);
        sfOthers('soniox', 4);

        sfAsk($this)->assertOk()->assertJsonPath('provider', 'assemblyai')->assertJsonPath('other_engine', true);
        expect(sfAsked('soniox.com'))->toBe(0);
    });

    it('gives the last place to one of two calls that start in the same second', function () {
        sfRoom(soniox: 6);
        sfOthers('soniox', 1);

        expect([sfAsk($this)->json('provider'), sfAsk($this)->json('provider')])->toBe(['soniox', 'assemblyai']);
    });

    it('refuses at its socket: today\'s engine at once, and for the rest of the call', function () {
        $call = $this->openSession();
        sfAsk($this, session: $call)->assertJsonPath('provider', 'soniox');
        sfAsk($this, more: ['refused' => 'soniox'], session: $call)->assertOk()->assertJsonPath('provider', 'assemblyai');

        // Hours later its next grant: no jumping back and forth in one call. A new call tries Soniox again.
        $this->travel(100)->minutes();
        sfAsk($this, session: $call)->assertJsonPath('provider', 'assemblyai');
        sfAsk($this)->assertJsonPath('provider', 'soniox');
    });

    it('takes the key and never starts, or drops at once: the same call asks again and gets today\'s engine', function (int $seconds) {
        $call = $this->openSession();
        sfAsk($this, session: $call)->assertJsonPath('provider', 'soniox');
        $this->travel($seconds)->seconds();

        sfAsk($this, session: $call)->assertOk()->assertJsonPath('provider', 'assemblyai');
        sfAsk($this)->assertJsonPath('provider', 'soniox');
    })->with(['refused at once, 5 s of wait' => [5], 'silent for 20 s, then 15 s of wait' => [40], 'the last second of the watch' => [89]]);

    it('is lost after a long time: one more try at Soniox, then today\'s engine', function () {
        $call = $this->openSession();
        sfAsk($this, session: $call)->assertJsonPath('provider', 'soniox');
        $this->travel(20)->minutes();

        sfAsk($this, session: $call)->assertJsonPath('provider', 'soniox');
        $this->travel(15)->seconds();
        sfAsk($this, session: $call)->assertJsonPath('provider', 'assemblyai');
    });

    it('is not blamed when the person changes the language', function () {
        $call = $this->openSession();
        sfAsk($this, 'ur', session: $call)->assertJsonPath('provider', 'soniox');
        $this->travel(10)->seconds();
        sfAsk($this, 'ar', session: $call)->assertJsonPath('provider', 'soniox');
    });

    it('is not blamed when a short grant hands over to the next', function () {
        // 60 seconds are the shortest grant that hands over; the next one is asked for 20 s before its end.
        Cache::flush();
        $first = app(SonioxFirst::class);
        $first->given('01J0000000000000000000CALL', 'ur', 60);
        $this->travel(40)->seconds();
        expect($first->isOver('01J0000000000000000000CALL', 'ur'))->toBeFalse();
    });

    it('has started as many as it may in a minute', function () {
        config(['echoledger.stt_fallback.limits.site' => 2]);

        sfAsk($this)->assertJsonPath('provider', 'soniox');
        sfAsk($this)->assertOk()->assertJsonPath('provider', 'assemblyai');
        expect(app(EngineRoom::class)->open('soniox'))->toBe(2);
    });

    it('fails a call whose connection is lost again and again: ten starts a minute are enough, and past them Soniox takes the call', function () {
        manyOpenGrants();
        $call = $this->openSession();
        sfAsk($this, session: $call)->assertJsonPath('provider', 'soniox');
        // Lost before it began: today's engine at once, then the app waits 5, 15 and 30 seconds before it asks again.
        foreach ([0, 5, 15, 30] as $waits) {
            $this->travel($waits)->seconds();
            sfAsk($this, session: $call)->assertOk()->assertJsonPath('provider', 'assemblyai')->assertJsonCount(2, 'grants');
        }
        // Another language in the same minute is one more start. What Soniox took does not count here: five starts, a session
        // for each side, are all ten.
        sfAsk($this, 'ar', session: $call)->assertOk()->assertJsonPath('provider', 'assemblyai');
        expect(2 * sfAsked('assemblyai.com'))->toBe(StreamingStarts::share(200))->toBe(10);

        // One more, by hand: not a no.
        sfAsk($this, 'en', session: $call)->assertOk()->assertJsonPath('provider', 'soniox');
        expect(sfAsked('assemblyai.com'))->toBe(5);
        $this->travel(10)->seconds();
        sfAsk($this, session: $call)->assertOk()->assertJsonPath('provider', 'assemblyai');
    });

    it('has no key here', function () {
        app(CredentialVault::class)->forget('soniox', 'api_key');

        sfAsk($this)->assertOk()->assertJsonPath('provider', 'assemblyai')->assertJsonPath('other_engine', false);
    });

    it('is not in the plan', function () {
        $plan = Plan::query()->create(['key' => 'sf-plan', 'name' => 'Without Soniox', 'on_offer' => false, 'sort_order' => 90, 'engines' => ['groq', 'assemblyai'],
            'monthly_minutes' => 600, 'features' => [...array_fill_keys(Plan::FEATURES, false), 'platform_transcription' => true]]);
        Workspace::query()->whereKey($this->device->workspace_id)->update(['plan_id' => $plan->id]);
        app(Entitlements::class)->forget();

        sfAsk($this)->assertOk()->assertJsonPath('provider', 'assemblyai');
    });

    it('says honestly that nobody has room when both are full', function () {
        sfRoom(assemblyAi: 6, soniox: 6);
        sfOthers('assemblyai', 2);
        sfOthers('soniox', 2);

        sfAsk($this)->assertStatus(429)->assertJsonPath('code', 'engines_full');
    });

    it('is not asked a second time in one start when the minute of today\'s engine is over as well', function () {
        sfSet(StreamingStarts::SETTING, 2);
        sfAsk($this, 'en')->assertJsonPath('provider', 'assemblyai');
        sfEngines(Http::response([], 503));

        // The no that this app keeps the sound for: at streaming_busy it would let the words of the wait go.
        sfAsk($this)->assertStatus(429)->assertJsonPath('code', 'engines_full')->assertJsonPath('retry_after_ms', LiveEngines::RETRY_SECONDS * 1000);
        expect(sfAsked('soniox.com'))->toBe(1)->and(app(EngineRoom::class)->open('soniox'))->toBe(0)->and(app(EngineRoom::class)->open('assemblyai'))->toBe(2);

        // Without the switch it is the answer it always was.
        sfSwitch();
        sfAsk($this)->assertStatus(429)->assertJsonPath('code', 'streaming_busy');
    });

    it('lost a call, the minute of today\'s engine is over and Soniox gives no second key: the sound waits', function () {
        $call = $this->openSession();
        sfAsk($this, session: $call)->assertJsonPath('provider', 'soniox');
        sfSet(StreamingStarts::SETTING, 2);
        sfAsk($this, 'en')->assertJsonPath('provider', 'assemblyai');
        sfEngines(Http::response([], 503));

        sfAsk($this, session: $call)->assertStatus(429)->assertJsonPath('code', 'engines_full');
    });
});

describe('who keeps today\'s engine, whatever the switch says', function () {
    beforeEach(fn () => sfSwitch('everyone', 'everyone'));

    it('an app that can\'t go on at another engine by itself', function (array $app) {
        sfAsk($this, more: $app)->assertOk()->assertJsonPath('provider', 'assemblyai');
        expect(sfAsked('soniox.com'))->toBe(0);
    })->with([
        'before 2.3: it doesn\'t speak Soniox\'s stream' => [['protocols' => null, 'changes_engine' => null]],
        '2.3: it does, but keeps no sound for the next engine' => [['changes_engine' => null]],
        'one that changes engines and doesn\'t speak it' => [['protocols' => []]],
    ]);

    it('everyone, while the server doesn\'t count the open streams', function () {
        sfRoom(on: false);

        sfAsk($this)->assertOk()->assertJsonPath('provider', 'assemblyai')->assertJsonMissingPath('other_engine');
    });

    it('dictation: it was not measured', function (string $language) {
        $this->postJson('/api/stt/token', ['use_case' => 'dictation', 'language' => $language, 'protocols' => ['soniox_rt_header'], 'reports_all' => true, 'changes_engine' => true])
            ->assertOk()->assertJsonPath('provider', 'assemblyai');
        expect(sfAsked('soniox.com'))->toBe(0);
    })->with(['ur', 'ar']);

    it('a call with a Call Assistant beside it: only today\'s engine hears the names of the preparation', function () {
        $call = $this->openSession();
        AssistSession::query()->create(['workspace_id' => $this->device->workspace_id, 'user_id' => $this->device->user_id, 'device_id' => $this->device->id, 'capture_session_id' => $call,
            'mode' => 'fast', 'practice' => false, 'platform' => 'desktop', 'status' => 'active', 'started_at' => now(), 'last_token_at' => now()]);

        sfAsk($this, session: $call)->assertOk()->assertJsonPath('provider', 'assemblyai');
    });

    it('a server whose live engine is another one', function () {
        app(CredentialVault::class)->put('azure', 'api_key', 'azure-invented-key-1234567890');
        sfSet('azure.endpoint', 'https://invented.cognitiveservices.azure.com');
        sfSet('azure.region', 'centralindia');
        expect(app(SonioxFirst::class)->isFirst($this->device, SttProviderKey::AzureMai, 'ur', null, true, true, null))->toBeFalse();
    });
});

describe('what the app is told, so that no word is lost', function () {
    it('says that another engine stands behind Soniox, and to keep what was said since the ask', function () {
        sfSwitch('everyone');
        $answer = sfAsk($this)->assertJsonPath('provider', 'soniox')->json();

        expect($answer['falls_back'])->toBeTrue()->and($answer['keeps_sound'])->toBeTrue();
    });

    it('keeps what was said while Soniox gave no key, and nothing stands behind today\'s engine', function () {
        sfSwitch('everyone');
        sfEngines(Http::response([], 503));

        expect(sfAsk($this)->assertJsonPath('provider', 'assemblyai')->json())->toHaveKey('keeps_sound', true)->not->toHaveKey('falls_back');
        // The minute after that Soniox is not asked: today's engine is quick, and still gets every word since the ask.
        $asked = sfAsked('soniox.com');
        expect(sfAsk($this)->assertJsonPath('provider', 'assemblyai')->json())->toHaveKey('keeps_sound', true)->not->toHaveKey('falls_back')
            ->and(sfAsked('soniox.com'))->toBe($asked);
    });

    it('keeps what was said since the ask when Soniox is full, and when it has failed this call', function () {
        sfSwitch('everyone', 'everyone');
        sfOthers('soniox', 4);
        expect(sfAsk($this, 'ar')->assertJsonPath('provider', 'assemblyai')->json())->toHaveKey('keeps_sound', true)->not->toHaveKey('falls_back')
            ->and(sfAsked('soniox.com'))->toBe(0);

        sfRoom(soniox: 40);
        $call = $this->openSession();
        sfAsk($this, session: $call)->assertJsonPath('provider', 'soniox');
        expect(sfAsk($this, session: $call)->assertJsonPath('provider', 'assemblyai')->json())->toHaveKey('keeps_sound', true)->not->toHaveKey('falls_back');
    });

    it('says neither to anybody else', function () {
        expect(sfAsk($this)->json())->not->toHaveKey('keeps_sound')->not->toHaveKey('falls_back');
        sfSwitch('everyone');
        expect(sfAsk($this, 'en')->json())->not->toHaveKey('keeps_sound')->not->toHaveKey('falls_back');
    });
});

describe('a switch that changes during a call', function () {
    it('touches nothing that runs, and the next grant follows it', function () {
        $call = $this->openSession();
        sfAsk($this, session: $call)->assertJsonPath('provider', 'assemblyai');
        sfSwitch('everyone');
        expect(app(EngineRoom::class)->open('assemblyai'))->toBe(2)->and(sfAsked('soniox.com'))->toBe(0);
        $this->travel(5)->minutes();
        sfAsk($this, session: $call)->assertJsonPath('provider', 'soniox');

        sfSwitch();
        $this->travel(5)->minutes();
        sfAsk($this, session: $call)->assertOk()->assertJsonPath('provider', 'assemblyai');
    });
});

describe('where the switch is not on', function () {
    it('sends and answers byte for byte what it did before there was a switch', function (?string $value, string $name, ?string $language, array $more, bool $counts) {
        $this->travelTo('2026-12-28 08:00:00');
        sfRoom(on: $counts);
        if ($value !== null) {
            sfSwitch($value, $value);
        }

        expect(sfNow(sfAsk($this, $language, $more)))->toBe(sfBefore($name.($counts ? ', streams counted' : ', streams not counted')));
    })->with([
        'never set' => [null], 'off' => ['off'], 'the test account only, and this is a customer' => ['test'], 'a value nobody knows' => ['yes'],
    ])->with([
        'Urdu' => ['Urdu', 'ur', []], 'Arabic' => ['Arabic', 'ar', []], 'Auto' => ['Auto', null, []], 'English' => ['English', 'en', []], 'an old app' => ['an old app', 'ur', ['changes_engine' => null]],
    ])->with(['streams counted' => [true], 'streams not counted' => [false]]);

    it('changes nothing for the other languages while it is on', function (string $name, ?string $language) {
        $this->travelTo('2026-12-28 08:00:00');
        sfSwitch('everyone', 'everyone');

        expect(sfNow(sfAsk($this, $language)))->toBe(sfBefore("{$name}, streams counted"));
    })->with([['Auto', null], ['English', 'en']]);

    it('keeps the way it already had when today\'s engine has no key, on or off', function (string $value) {
        $this->travelTo('2026-12-28 08:00:00');
        app(CredentialVault::class)->forget('assemblyai', 'api_key');
        sfSwitch($value, $value);

        expect(sfNow(sfAsk($this, 'ar')))->toBe(sfBefore('no key at today\'s engine, streams counted'));
    })->with(['off', 'everyone']);
});

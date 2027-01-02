<?php

declare(strict_types=1);

use App\Enums\SourceApp;
use App\Enums\SttProviderKey;
use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Jobs\TranscribeFinalJob;
use App\Models\AssistSession;
use App\Models\CaptureSession;
use App\Models\Device;
use App\Models\ProviderDeletion;
use App\Models\Transcript;
use App\Models\WebhookEvent;
use App\Services\CredentialVault;
use App\Services\Madad\EngineKeyCheck;
use App\Services\Madad\EngineKeys;
use App\Services\Madad\Engines;
use App\Services\ProviderCopyEraser;
use App\Services\SettingsRepository;
use App\Services\Usage\EngineRoom;
use App\Services\Usage\SttGrants;
use App\Services\Workspaces\PlanLimits;
use App\Stt\AssemblyAiClips;
use App\Stt\Audio\AudioPrep;
use App\Stt\Drivers\AssemblyAiDriver;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Api\Support\Fixtures;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

uses(InteractsWithDeviceApi::class);

/*
 * All sound at AssemblyAI goes to its European servers while `assemblyai.region` is "eu": live captions, dictation,
 * finished recordings, voice notes, the second hearing of both, and the tests of a key. A recording stays with the server that took it (its job is stored as `eu_…` when
 * that was Europe): its result, its callback and its deletion go there, whatever the setting says by then. When Europe
 * does not answer the next engine takes over; nothing goes back to the United States by itself.
 */

const EU_API = 'api.eu.assemblyai.com';
const EU_LIVE = 'streaming.eu.assemblyai.com';
const EU_SECRET = 'whsec_europe_test';

beforeEach(function () {
    [$this->device] = $this->enroll(platform: 'android');
    $this->configureAssemblyAi(EU_SECRET);
    config(['app.url' => 'https://ledger.example.com']); // public, so AssemblyAI is given an address to call back
    app(CredentialVault::class)->put('soniox', 'api_key', 'soniox_secret');
    app(SettingsRepository::class)->set(SttGrants::SHORT_SETTING, true);
    app(SettingsRepository::class)->set('routing.final', ['en' => ['assemblyai', 'groq']]);
    app(SettingsRepository::class)->set('assemblyai.region', 'eu');
    /** What AssemblyAI answers to a path, in place of its usual answer. */
    $this->answers = [];
    /** Every request that left, also one whose connection failed (Http::recorded() does not know those). */
    $this->sent = [];
    Http::fake(function (ClientRequest $request) {
        $host = (string) parse_url($request->url(), PHP_URL_HOST);
        $path = $request->method().' '.parse_url($request->url(), PHP_URL_PATH);
        test()->sent = [...test()->sent, $request->method().' '.$host.parse_url($request->url(), PHP_URL_PATH)];
        if (! str_ends_with($host, 'assemblyai.com')) {
            return $host === 'api.soniox.com'
                ? Http::response(['api_key' => 'temp:1', 'expires_at' => now()->addMinutes(10)->toIso8601String()], 201)
                : Http::response(['error' => ['message' => 'too large']], 413);
        }
        if (isset(test()->answers[$path])) {
            return (test()->answers[$path])($request);
        }

        return match ($path) {
            'GET /v3/token' => Http::response(['token' => 'tmp_live']),
            'POST /v2/upload' => Http::response(['upload_url' => "https://{$host}/upload/abc"]),
            'POST /v2/transcript' => Http::response(['id' => 'job_1', 'status' => 'queued']),
            'GET /v2/transcript/job_1' => Http::response(Fixtures::assemblyAiResult('job_1')),
            default => Http::response(['id' => 'job_1']),
        };
    });
    // Audio prep without ffmpeg: the whole file goes to Groq.
    app()->instance(AudioPrep::class, new class(app(SettingsRepository::class)) extends AudioPrep
    {
        public function available(): bool
        {
            return false;
        }
    });
});

/** @return list<string> "METHOD host/path" of each request that went to AssemblyAI, in order */
function euSent(): array
{
    return array_values(array_filter(test()->sent, fn (string $sent): bool => preg_match('~ [a-z.]*assemblyai\.com/~', $sent) === 1));
}

/** @return list<string> the requests to AssemblyAI outside Europe */
function euOutside(): array
{
    return array_values(array_filter(euSent(), fn (string $sent): bool => preg_match('~ (api|streaming)\.eu\.assemblyai\.com/~', $sent) !== 1));
}

function euLive(Device $device, string $useCase, array $extra = []): TestResponse
{
    $captions = $useCase === 'live_captions';
    $session = $captions ? CaptureSession::factory()->open()->create(['user_id' => $device->user_id, 'device_id' => $device->id]) : null;
    Sanctum::actingAs($device, Device::ABILITIES);

    return test()->postJson('/api/stt/token', ['use_case' => $useCase, 'channels' => $captions ? ['me', 'client'] : ['me'],
        ...($session !== null ? ['session_id' => $session->id] : []), ...$extra]);
}

function euPending(object $test): Transcript
{
    $session = $test->makeReadySession($test->device, Fixtures::audio(4000), ['language' => 'en', 'final_provider' => 'assemblyai']);

    return $session->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'assemblyai', 'status' => TranscriptStatus::Pending, 'language' => 'en']);
}

/** AssemblyAI calls back on the address that our start gave it. */
function euCallback(string $address, string $transcriptId, string $job = 'job_1'): TestResponse
{
    $parts = parse_url($address);

    return test()->postJson($parts['path'].'?'.$parts['query'], ['transcript_id' => $job, 'status' => 'completed'],
        [AssemblyAiDriver::WEBHOOK_HEADER => AssemblyAiDriver::webhookToken(EU_SECRET, $transcriptId)]);
}

/** The callback address in the last start that was sent. */
function euWebhookUrl(): string
{
    $starts = Http::recorded(fn (ClientRequest $r): bool => $r->method() === 'POST' && str_ends_with($r->url(), '/v2/transcript'));

    return (string) $starts->last()[0]->data()['webhook_url'];
}

it('streams live captions and dictation in Europe: the token and the address the app opens', function (string $useCase) {
    $answer = euLive($this->device, $useCase)->assertOk()->assertJsonPath('provider', 'assemblyai');

    expect(array_column($answer->json('grants'), 'ws_url'))->each->toStartWith('wss://'.EU_LIVE.'/v3/ws?')
        ->and(euSent())->toBe(['GET '.EU_LIVE.'/v3/token']);
})->with(['live_captions', 'dictation']);

it('keeps the whole life of a recording in Europe: upload, start, callback, result and deletion', function () {
    $transcript = euPending($this);

    dispatch_sync(new TranscribeFinalJob($transcript->id));
    expect($transcript->refresh()->status)->toBe(TranscriptStatus::Submitted)
        ->and($transcript->provider_job_id)->toBe('eu_job_1');

    euCallback(euWebhookUrl(), $transcript->id)->assertOk();

    expect($transcript->refresh()->status)->toBe(TranscriptStatus::Completed)
        ->and($transcript->provider_deleted_at)->not->toBeNull()
        ->and(euSent())->toBe(['POST '.EU_API.'/v2/upload', 'POST '.EU_API.'/v2/transcript', 'GET '.EU_API.'/v2/transcript/job_1', 'DELETE '.EU_API.'/v2/transcript/job_1']);
});

it('finishes and deletes a recording at the server that took it when the setting changes meanwhile', function (string $before, string $after, string $host, string $job) {
    app(SettingsRepository::class)->set('assemblyai.region', $before);
    $transcript = euPending($this);
    dispatch_sync(new TranscribeFinalJob($transcript->id));
    $callback = euWebhookUrl();
    app(SettingsRepository::class)->set('assemblyai.region', $after);

    euCallback($callback, $transcript->id)->assertOk();

    expect($transcript->refresh()->status)->toBe(TranscriptStatus::Completed)
        ->and($transcript->provider_job_id)->toBe($job)
        ->and($transcript->provider_deleted_at)->not->toBeNull()
        ->and(euSent())->toBe(["POST {$host}/v2/upload", "POST {$host}/v2/transcript", "GET {$host}/v2/transcript/job_1", "DELETE {$host}/v2/transcript/job_1"]);
})->with([
    'United States, then Europe' => ['us', 'eu', 'api.assemblyai.com', 'job_1'],
    'Europe, then back' => ['eu', 'us', EU_API, 'eu_job_1'],
]);

it('finds the result at the right server without a callback too (stt:reconcile)', function (string $job, string $host) {
    $transcript = euPending($this);
    $transcript->update(['status' => TranscriptStatus::Submitted, 'provider_job_id' => $job, 'submitted_at' => now()->subHour(), 'attempt_started_at' => now()->subHour()]);

    $this->artisan('stt:reconcile')->assertSuccessful();

    expect($transcript->refresh()->status)->toBe(TranscriptStatus::Completed)
        ->and(euSent())->toBe(["GET {$host}/v2/transcript/job_1", "DELETE {$host}/v2/transcript/job_1"]);
})->with([['job_1', 'api.assemblyai.com'], ['eu_job_1', EU_API]]);

it('deletes a queued copy at the server that has it', function (string $job, string $host) {
    app(ProviderCopyEraser::class)->schedule(SttProviderKey::AssemblyAi, $job, null);
    $this->travel(10)->minutes();

    expect(app(ProviderCopyEraser::class)->retryDue())->toBe(1)
        ->and(euSent())->toBe(["DELETE {$host}/v2/transcript/job_1"])
        ->and(ProviderDeletion::query()->count())->toBe(0);
})->with([['job_1', 'api.assemblyai.com'], ['eu_job_1', EU_API]]);

it('deletes the copy of a job nobody waits for in Europe, when Europe calls back about it', function () {
    $transcript = euPending($this);
    dispatch_sync(new TranscribeFinalJob($transcript->id));
    $callback = euWebhookUrl();
    // Another engine has the recording by now.
    $transcript->refresh()->update(['provider' => 'groq', 'provider_job_id' => null, 'status' => TranscriptStatus::Completed]);

    euCallback($callback, $transcript->id)->assertOk();
    expect(ProviderDeletion::query()->pluck('provider_job_id')->all())->toBe(['eu_job_1']);
    $this->travel(10)->minutes();
    app(ProviderCopyEraser::class)->retryDue();

    expect(euOutside())->toBe([])->and(euSent())->toContain('DELETE '.EU_API.'/v2/transcript/job_1');
});

it('takes a callback that comes before the answer to our start, and does not lose the recording', function () {
    Queue::fake();
    $transcript = euPending($this);
    $transcript->update(['status' => TranscriptStatus::Processing]);

    euCallback('https://x.test/api/webhooks/stt/assemblyai?rid='.$transcript->id.'&region=eu', $transcript->id)->assertOk();

    expect(WebhookEvent::query()->sole()->payload['transcript_id'])->toBe('eu_job_1')
        ->and($transcript->refresh()->status)->toBe(TranscriptStatus::Processing)
        ->and(ProviderDeletion::query()->count())->toBe(0)
        ->and(euOutside())->toBe([]);
});

/** Every way in which Europe can fail to answer. */
dataset('Europe does not answer', [
    'no connection' => [fn () => throw new ConnectionException('timed out')],
    'busy' => [fn () => Http::response(['error' => 'overloaded'], 503)],
    'refused' => [fn () => Http::response(['error' => 'not available in this region'], 403)],
    'the key is not known there' => [fn () => Http::response(['error' => 'Invalid API key'], 401)],
    'an answer without what we need' => [fn () => Http::response(['ok' => true])],
    'sent on to the United States' => [fn (ClientRequest $r) => Http::response('', 307, ['Location' => str_replace('.eu.', '.', $r->url())])],
]);

it('streams from the next engine when Europe does not answer, never from the United States', function (Closure $answer) {
    $this->answers['GET /v3/token'] = $answer;

    foreach (['live_captions', 'dictation'] as $useCase) {
        $grants = euLive($this->device, $useCase, ['protocols' => ['soniox_rt']])->assertOk()->assertJsonPath('provider', 'soniox')->json('grants');
        expect(array_column($grants, 'ws_url'))->each->toStartWith('wss://stt-rt.soniox.com/');
    }

    expect(euOutside())->toBe([]);
})->with('Europe does not answer');

it('reports that Europe is down although the next engine took the start', function () {
    Exceptions::fake();
    $this->answers['GET /v3/token'] = fn () => Http::response(['error' => 'overloaded'], 503);

    euLive($this->device, 'live_captions', ['protocols' => ['soniox_rt']])->assertOk()->assertJsonPath('provider', 'soniox');

    Exceptions::assertReported(RequestException::class);
    Exceptions::assertReportedCount(1);
});

it('tells an older app that does not speak the next engine what it hears today, and never sends it to the United States', function () {
    $this->answers['GET /v3/token'] = fn () => Http::response(['error' => 'overloaded'], 503);

    euLive($this->device, 'live_captions')->assertStatus(502)->assertJsonPath('code', 'provider_error');

    expect(euSent())->toBe(['GET '.EU_LIVE.'/v3/token']);
});

describe('while Admin counts the open streams', function () {
    beforeEach(function () {
        foreach ([EngineRoom::SETTING => true, EngineRoom::setting('assemblyai') => 6, EngineRoom::setting('soniox') => 6, EngineRoom::RESERVE_SETTING => 2] as $key => $value) {
            app(SettingsRepository::class)->set($key, $value);
        }
        $this->answers['GET /v3/token'] = fn () => Http::response(['error' => 'overloaded'], 503);
    });

    it('takes a place at the next engine when Europe gives no key, and keeps none in Europe', function () {
        euLive($this->device, 'live_captions', ['protocols' => ['soniox_rt'], 'changes_engine' => true])
            ->assertOk()->assertJsonPath('provider', 'soniox');

        expect(app(EngineRoom::class)->open('soniox'))->toBe(2)
            ->and(app(EngineRoom::class)->open('assemblyai'))->toBe(0)
            ->and(euOutside())->toBe([]);
    });

    it('says honestly that no engine has room when Europe gives no key and the next one is full', function (bool $new, string $code) {
        for ($i = 0; $i < 2; $i++) {
            app(SttGrants::class)->note(Device::factory()->create(), SttGrants::KIND_CAPTIONS, 'live_captions', 'soniox', 2, 10800, 10860, true);
        }

        euLive($this->device, 'live_captions', ['protocols' => ['soniox_rt'], ...($new ? ['changes_engine' => true] : [])])
            ->assertStatus(429)->assertJsonPath('code', $code);

        expect(app(EngineRoom::class)->open('soniox'))->toBe(4)
            ->and(app(EngineRoom::class)->open('assemblyai'))->toBe(0)
            ->and(array_filter($this->sent, fn (string $sent): bool => str_contains($sent, 'soniox')))->toBe([])
            ->and(euOutside())->toBe([]);
    })->with([[true, 'engines_full'], [false, 'streaming_busy']]);

    it('does not send an app back and forth when the next engine then refuses it too', function () {
        $ask = ['protocols' => ['soniox_rt'], 'changes_engine' => true];
        euLive($this->device, 'dictation', $ask)->assertOk()->assertJsonPath('provider', 'soniox');

        euLive($this->device, 'dictation', [...$ask, 'refused' => 'soniox'])->assertStatus(429)->assertJsonPath('code', 'engines_full');

        expect(euOutside())->toBe([]);
    });
});

it('gives a finished recording to the next engine when Europe does not answer, never to the United States', function (Closure $answer, string $path) {
    app(CredentialVault::class)->put('groq', 'api_key', 'gsk_test');
    app(CredentialVault::class)->forget('soniox', 'api_key'); // Groq is the last one that is left
    $this->answers[$path] = $answer;
    $transcript = euPending($this);

    dispatch_sync(new TranscribeFinalJob($transcript->id));

    $hosts = array_values(array_unique(array_map(fn (string $sent): string => explode('/', explode(' ', $sent)[1])[0], $this->sent)));
    expect(euOutside())->toBe([])
        ->and($hosts)->toBe([EU_API, 'api.groq.com'])
        ->and($transcript->refresh()->provider)->toBe('groq');
})->with('Europe does not answer')->with(['the upload' => 'POST /v2/upload', 'the start' => 'POST /v2/transcript']);

it('tests the key in Europe, the one for calls too', function () {
    app(EngineKeys::class)->saveKey('assemblyai', 'call_key', null);

    app(EngineKeyCheck::class)->checkOwn('assemblyai');
    app(EngineKeyCheck::class)->check('assemblyai');

    expect(euSent())->toBe(['GET '.EU_API.'/v2/transcript', 'GET '.EU_API.'/v2/transcript']);
});

it('leaves everything as it was while the setting is "us"', function () {
    app(SettingsRepository::class)->set('assemblyai.region', 'us');
    $transcript = euPending($this);

    $grants = euLive($this->device, 'live_captions', ['protocols' => ['soniox_rt']])->assertOk()->json('grants');
    dispatch_sync(new TranscribeFinalJob($transcript->id));

    expect(array_column($grants, 'ws_url'))->each->toStartWith('wss://streaming.assemblyai.com/v3/ws?')
        ->and($transcript->refresh()->provider_job_id)->toBe('job_1')
        ->and(euWebhookUrl())->toEndWith('/api/webhooks/stt/assemblyai?rid='.$transcript->id);

    // AssemblyAI down: the answer of today, not the next engine. Two minutes on, so this device has its share of starts again.
    $this->travel(2)->minutes();
    $this->answers['GET /v3/token'] = fn () => Http::response(['error' => 'overloaded'], 503);
    euLive($this->device, 'dictation', ['protocols' => ['soniox_rt']])->assertStatus(502)->assertJsonPath('code', 'provider_error');
});

/*
| Every way, and the guard for a new one. tools/where-our-sound-goes.test.mjs looks for a fixed address in every folder, and
| services/madad-engines proves the address behind the "eu" that the call server is given.
*/

/** The address that an app was given to send live sound to. */
function euOpens(TestResponse $answer): array
{
    return array_column($answer->assertOk()->json('grants'), 'ws_url');
}

/**
 * Each way to AssemblyAI through its own door: what it does, which gives back the places it handed on (an address for an app,
 * the place for the call server), and the requests that leave here.
 *
 * @return array<string, array{0: Closure(): list<string>, 1: list<string>}>
 */
function euWays(): array
{
    $token = ['GET '.EU_LIVE.'/v3/token'];
    $start = ['POST '.EU_API.'/v2/upload', 'POST '.EU_API.'/v2/transcript'];
    $run = function (array $session = []): array {
        $transcript = euPending(test());
        $transcript->captureSession->update($session);
        dispatch_sync(new TranscribeFinalJob($transcript->id));

        return [];
    };

    return [
        'live captions' => [fn (): array => euOpens(euLive(test()->device, 'live_captions')), $token],
        'dictation' => [fn (): array => euOpens(euLive(test()->device, 'dictation')), $token],
        'speech in a practice' => [function (): array {
            $device = test()->device;
            app(PlanLimits::class)->plan($device->workspace_id)->update(['practice_minutes' => 600, 'practice_usd' => 10]);
            $practice = AssistSession::query()->create(['workspace_id' => $device->workspace_id, 'user_id' => $device->user_id, 'device_id' => $device->id, 'mode' => 'fast',
                'practice' => true, 'platform' => 'desktop', 'status' => 'active', 'started_at' => now()->subMinute(), 'last_token_at' => now()]);

            return euOpens(euLive($device, 'practice', ['session_id' => $practice->id]));
        }, $token],
        'a finished recording' => [fn (): array => $run(), $start],
        'a voice note' => [fn (): array => $run(['source_app' => SourceApp::VoiceNote]), $start],
        'its text, when Europe calls back' => [function () use ($run): array {
            $run();
            euCallback(euWebhookUrl(), Transcript::query()->sole()->id)->assertOk();

            return [];
        }, [...$start, 'GET '.EU_API.'/v2/transcript/job_1', 'DELETE '.EU_API.'/v2/transcript/job_1']],
        'its text, without a call back' => [function () use ($run): array {
            $run();
            test()->travel(1)->hours();
            test()->artisan('stt:reconcile')->assertSuccessful();

            return [];
        }, [...$start, 'GET '.EU_API.'/v2/transcript/job_1', 'DELETE '.EU_API.'/v2/transcript/job_1']],
        'the second hearing of a line of a recording' => [function (): array {
            config(['echoledger.double_check.assemblyai' => true]);
            $clips = app(AssemblyAiClips::class);
            expect($clips->isOn())->toBeTrue();
            $clip = (string) tempnam(sys_get_temp_dir(), 'eu-clip');
            file_put_contents($clip, 'RIFF');
            $clips->answer($clips->send(euPending(test()), $clip));
            unlink($clip);
            test()->travel(10)->minutes();
            app(ProviderCopyEraser::class)->retryDue();

            return [];
        }, [...$start, 'GET '.EU_API.'/v2/transcript/job_1', 'DELETE '.EU_API.'/v2/transcript/job_1']],
        'the second hearing of a line in a call' => [function (): array {
            // Its row is closed for customers today; here it is open.
            config(['madad.MA-14a.to_do' => [], 'madad.MA-04d.engines_not_allowed' => []]);
            app(EngineKeys::class)->saveKey('assemblyai', 'call_key', null);
            $engines = app(Engines::class);
            $engines->setTrainingOff('assemblyai', today()->toDateString(), 0);
            $engines->set('assemblyai-sync', true, 4000, 0);

            return [$engines->give()['engines']['assemblyai-sync']['region'] ?? 'no place'];
        }, []],
        'the test of our key' => [function (): array {
            app(EngineKeyCheck::class)->checkOwn('assemblyai');

            return [];
        }, ['GET '.EU_API.'/v2/transcript']],
        'the test of the key for calls' => [function (): array {
            app(EngineKeys::class)->saveKey('assemblyai', 'call_key', null);
            app(EngineKeyCheck::class)->check('assemblyai');

            return [];
        }, ['GET '.EU_API.'/v2/transcript']],
    ];
}

/** Europe is chosen and can be read, and the two ways in which nobody can say what was chosen. */
dataset('the setting', [
    'Europe' => [fn () => null],
    'nothing is stored' => [fn () => DB::table('settings')->where('key', 'assemblyai.region')->delete()],
    'a value nobody knows' => [fn () => app(SettingsRepository::class)->set('assemblyai.region', 'EU ')],
]);

it('uses only European addresses', function (string $way, Closure $stored) {
    $stored();
    app()->forgetScopedInstances();
    [$do, $requests] = euWays()[$way];

    $given = $do();

    expect(euSent())->toBe($requests)->and([...$requests, ...$given])->not->toBe([])
        ->and(array_filter($given, fn (string $place): bool => $place !== 'eu' && ! str_starts_with($place, 'wss://'.EU_LIVE.'/v3/ws?')))->toBe([]);
})->with(array_keys(euWays()))->with('the setting');

it('sends nothing to the United States while the settings cannot be read', function (string $way) {
    // The settings then count as on a new server (SettingsRepository::all()), for the whole job.
    $transcript = euPending($this);
    app()->forgetScopedInstances();
    DB::connection()->beforeExecuting(function (string $query): void {
        if (str_contains(plainSql($query), 'from settings')) {
            throw new RuntimeException('The database is busy.');
        }
    });

    $way === 'dictation' ? euOpens(euLive($this->device, 'dictation')) : dispatch_sync(new TranscribeFinalJob($transcript->id));

    expect(euSent())->not->toBe([])->and(euOutside())->toBe([]);
})->with(['dictation', 'a finished recording']);

/**
 * The methods of AssemblyAiDriver from which something leaves, found in its own code: who takes Laravel's client, the request with
 * the key (to(), http()), or one of the others that do.
 *
 * @return list<string>
 */
function euSends(): array
{
    $class = new ReflectionClass(AssemblyAiDriver::class);
    $lines = (array) file((string) $class->getFileName());
    $bodies = [];
    foreach ($class->getMethods() as $method) {
        // From the line behind its name: a method does not count because of its own name.
        $bodies[$method->getName()] = implode('', array_slice($lines, $method->getStartLine(), $method->getEndLine() - $method->getStartLine()));
    }
    $sends = ['Http::'];
    do {
        $known = count($sends);
        foreach ($bodies as $name => $body) {
            if (! in_array("->{$name}(", $sends, true) && array_any($sends, fn (string $call): bool => str_contains($body, $call))) {
                $sends[] = "->{$name}(";
            }
        }
    } while (count($sends) > $known);

    return array_values(array_intersect(array_keys($bodies), array_map(fn (string $call): string => trim($call, '->('), $sends)));
}

it('knows every method with which the driver sends something: a new one gets its own way above first', function () {
    expect(euSends())->toBe(['to', 'http', 'streamingGrant', 'submitFinal', 'fetchResult', 'deleteRemote']);
});

it('knows every place in the website that sends something to an engine: a new one gets its own way above first', function () {
    $ways = [
        'Console/Commands/ReconcileTranscripts.php' => ['its text, without a call back'],
        'Http/Controllers/Api/SttTokenController.php' => ['live captions', 'dictation', 'speech in a practice'],
        'Jobs/ProcessSttWebhookJob.php' => ['its text, when Europe calls back'],
        'Jobs/TranscribeFinalJob.php' => ['a finished recording', 'a voice note'],
        'Services/Madad/EngineKeyCheck.php' => ['the test of our key', 'the test of the key for calls'],
        'Services/Madad/Engines.php' => ['the second hearing of a line in a call'],
        'Services/ProviderCopyEraser.php' => ['its text, when Europe calls back', 'the second hearing of a line of a recording'],
        'Stt/AssemblyAiClips.php' => ['the second hearing of a line of a recording'],
    ];
    // Who calls one of the driver's methods that send, and who asks it for an address or a place to hand it on.
    $asks = '/->('.implode('|', array_diff(euSends(), ['to', 'http'])).')\(|AssemblyAiDriver::(api|region)\(/';
    // These two send nothing: they look whether what the privacy page says is true.
    $onlyLook = ['Support/CallSoundOnSite.php', 'Support/SoundInEurope.php'];
    $found = [];
    foreach (File::allFiles(app_path()) as $file) {
        $path = $file->getRelativePathname();
        // Not the engines themselves, nor what asks Soniox by its name.
        $lines = array_filter((array) file($file->getPathname()), fn (string $line): bool => ! str_contains($line, 'driver(SttProviderKey::Soniox)') && preg_match($asks, $line) === 1);
        if ($lines !== [] && ! str_starts_with($path, 'Stt/Drivers/') && ! in_array($path, $onlyLook, true)) {
            $found[] = $path;
        }
    }
    sort($found);

    expect($found)->toBe(array_keys($ways))
        ->and(array_values(array_diff(array_keys(euWays()), array_merge(...array_values($ways)))))->toBe([]);
});

it('chooses each address by the region, never by a fixed one', function () {
    $driver = (string) file_get_contents(app_path('Stt/Drivers/AssemblyAiDriver.php'));
    // The four addresses stand in the two tables and nowhere else, and Laravel's client is taken in one place, to().
    preg_match_all('/^ *(.*?) = .*assemblyai\.com.*$/m', $driver, $tables);
    expect($tables[1])->toBe(['private const API', 'private const STREAM_HOSTS'])->and(substr_count($driver, 'assemblyai.com'))->toBe(4)
        ->and(substr_count($driver, 'Http::'))->toBe(1);

    preg_match_all('/(?:self::(?:API|STREAM_HOSTS)\[|self::api\(|\$this->(?:to|http)\()([^\])]*)[\])]/', $driver, $chosen);
    $callers = implode('', array_map(fn ($file): string => (string) file_get_contents($file->getPathname()), File::allFiles(app_path())));
    preg_match_all('/AssemblyAiDriver::api\((.*?)\)[,;: ]/', $callers, $asked);

    expect(count($chosen[1]))->toBeGreaterThan(10)->and(array_values(array_unique($chosen[1])))->toBe(['$region'])
        ->and(array_values(array_unique($asked[1])))->toBe(['AssemblyAiDriver::region($this->settings)']);
});

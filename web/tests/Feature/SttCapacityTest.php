<?php

declare(strict_types=1);

use App\Models\AssistSession;
use App\Models\CaptureSession;
use App\Models\Device;
use App\Services\CredentialVault;
use App\Services\SettingsRepository;
use App\Services\Usage\AdmittedStart;
use App\Services\Usage\StreamingStarts;
use App\Services\Workspaces\PlanLimits;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

/**
 * Speech-to-text capacity on launch day (CA-A9). AssemblyAI starts 5 new live sessions a minute on its Free plan and
 * refuses the next with close 1008. The server counts them for the whole site (StreamingStarts) and, past them, gives
 * an app that speaks Soniox's stream (`protocols: ["soniox_rt"]`) a Soniox grant in the same shape instead of making it
 * wait; an app AssemblyAI refused anyway asks with `fallback: "soniox"`. An older app, a language Soniox doesn't take
 * here, no Soniox key or a Soniox that gives no key: the start waits its turn (429 streaming_busy, Retry-After and
 * `retry_after_ms`), never an error the card shows. Each provider's minutes are billed at its own price.
 */
beforeEach(function () {
    app(CredentialVault::class)->put('assemblyai', 'api_key', 'aai_secret');
    app(CredentialVault::class)->put('soniox', 'api_key', 'soniox_secret');
    // The launch account: AssemblyAI's Free plan, as the setting stays.
    app(SettingsRepository::class)->set(StreamingStarts::SETTING, 5);
    $this->sonioxDown = false;
    $this->sonioxKeys = 0;
    Http::fake([
        'streaming.assemblyai.com/v3/token*' => Http::response(['token' => 'aai_tmp'], 200),
        'api.soniox.com/v1/auth/temporary-api-key' => function (ClientRequest $request) {
            if (test()->sonioxDown) {
                return Http::response(['error_message' => 'unavailable'], 503);
            }

            return Http::response(['api_key' => 'temp:'.(++test()->sonioxKeys), 'expires_at' => now()->addMinutes(10)->toIso8601String()], 201);
        },
    ]);
    $this->travelTo(now()->startOfMinute());
});

/** A live captions request of [$device]'s open recording, both sides of the call. */
function capacityCaptions(Device $device, array $extra = []): array
{
    $session = CaptureSession::factory()->open()->create(['user_id' => $device->user_id, 'device_id' => $device->id]);

    return ['use_case' => 'live_captions', 'session_id' => $session->id, 'channels' => ['me', 'client'], ...$extra];
}

function capacityAsk(Device $device, array $body): TestResponse
{
    Sanctum::actingAs($device, Device::ABILITIES);

    return test()->postJson('/api/stt/token', $body);
}

/** The token requests sent to [$host]. */
function capacitySent(string $host): int
{
    return Http::recorded(fn (ClientRequest $request): bool => str_contains($request->url(), $host))->count();
}

/** This clock minute's count of new AssemblyAI sessions for the whole site. */
function capacityCount(): int
{
    return (int) Cache::get(AdmittedStart::accountKey('assemblyai', intdiv(now()->getTimestamp(), 60)), 0);
}

it('connects 20 live caption starts within 60 seconds: AssemblyAI takes its 5 a minute, Soniox all the rest', function () {
    $providers = [];
    foreach (range(1, 20) as $_) {
        $device = Device::factory()->create();
        $response = capacityAsk($device, capacityCaptions($device, ['protocols' => ['soniox_rt']]));

        $response->assertOk()->assertJsonCount(2, 'grants');
        $provider = $response->json('provider');
        $providers[] = $provider;
        expect(array_column($response->json('grants'), 'protocol'))->each->toBe($provider === 'soniox' ? 'soniox_rt' : 'assemblyai_v3');
        $this->travel(3)->seconds();
    }

    // Each start of captions opens a session for each side: two starts are four AssemblyAI sessions, a third would be six.
    expect(array_slice($providers, 0, 2))->toBe(['assemblyai', 'assemblyai'])
        ->and(array_count_values($providers))->toBe(['assemblyai' => 2, 'soniox' => 18]);
    $this->travel(-3)->seconds();
    expect(capacityCount())->toBe(4)
        ->and(capacitySent('streaming.assemblyai.com'))->toBe(2)
        ->and(capacitySent('api.soniox.com'))->toBe(36, 'a temporary key for each side of each Soniox start');
});

it('gives Soniox the same answer shape, with the key in the first frame and never the account key', function () {
    foreach (range(1, 2) as $_) {
        $device = Device::factory()->create();
        capacityAsk($device, capacityCaptions($device))->assertOk()->assertJsonPath('provider', 'assemblyai');
    }
    $device = Device::factory()->create();
    $response = capacityAsk($device, capacityCaptions($device, ['protocols' => ['soniox_rt', 'something_newer'], 'language' => 'ur']));

    $response->assertOk()->assertHeader('Cache-Control', 'no-store, private')
        ->assertJsonStructure(['provider', 'mode', 'expires_at', 'keyterms', 'grants' => [['channel', 'transport', 'protocol', 'ws_url', 'redeem_by', 'max_session_seconds', 'audio', 'init_messages']]])
        ->assertJsonPath('provider', 'soniox')->assertJsonPath('mode', 'cloud')
        ->assertJsonPath('grants.0.ws_url', 'wss://stt-rt.soniox.com/transcribe-websocket')
        ->assertJsonPath('grants.0.init_messages.0.model', 'stt-rt-v5')
        ->assertJsonPath('grants.0.init_messages.0.language_hints', ['ur', 'en'])
        ->assertJsonPath('grants.1.channel', 'client');
    expect($response->json('grants.0.init_messages.0.api_key'))->not->toBe($response->json('grants.1.init_messages.0.api_key'))
        ->and($response->getContent())->not->toContain('soniox_secret')->not->toContain('aai_secret');
    // Soniox's starts never count against AssemblyAI's minute.
    expect(capacityCount())->toBe(4);
});

it('moves a start AssemblyAI refused as busy to Soniox at once, and counts the rest of its minute as full', function () {
    $this->travelTo(now()->startOfMinute()->addSeconds(58));
    $first = Device::factory()->create();
    capacityAsk($first, capacityCaptions($first, ['protocols' => ['soniox_rt']]))->assertOk()->assertJsonPath('provider', 'assemblyai');
    // A new clock minute: this server's count starts again, AssemblyAI's own window may not.
    $this->travel(3)->seconds();
    $second = Device::factory()->create();
    $body = capacityCaptions($second, ['protocols' => ['soniox_rt']]);
    capacityAsk($second, $body)->assertOk()->assertJsonPath('provider', 'assemblyai');

    // AssemblyAI refuses the second's stream (close 1008); after its retries the app asks for the fallback.
    capacityAsk($second, [...$body, 'fallback' => 'soniox'])->assertOk()->assertJsonPath('provider', 'soniox')
        ->assertJsonPath('grants.0.protocol', 'soniox_rt');
    expect(capacityCount())->toBe(5, 'the minute is full now');

    // So the next app goes straight to Soniox and an older one waits, instead of meeting the same refusal.
    $third = Device::factory()->create();
    capacityAsk($third, capacityCaptions($third, ['protocols' => ['soniox_rt']]))->assertOk()->assertJsonPath('provider', 'soniox');
    $older = Device::factory()->create();
    capacityAsk($older, capacityCaptions($older))->assertStatus(429)->assertJsonPath('code', 'streaming_busy');
    expect(capacitySent('streaming.assemblyai.com'))->toBe(2);

    // The next minute AssemblyAI takes starts again.
    $this->travel(60)->seconds();
    $later = Device::factory()->create();
    capacityAsk($later, capacityCaptions($later))->assertOk()->assertJsonPath('provider', 'assemblyai');
});

it('takes the hint alone for that start: a device with no AssemblyAI token moves no one else', function () {
    $stranger = Device::factory()->create();
    capacityAsk($stranger, capacityCaptions($stranger, ['fallback' => 'soniox']))->assertOk()->assertJsonPath('provider', 'soniox');
    expect(capacityCount())->toBe(0);

    $next = Device::factory()->create();
    capacityAsk($next, capacityCaptions($next))->assertOk()->assertJsonPath('provider', 'assemblyai');
});

it('keeps an older app waiting its turn past the limit, with Retry-After in the body too, and Soniox never asked', function () {
    $this->travelTo(now()->startOfMinute()->addSeconds(10));
    foreach (range(1, 2) as $_) {
        $device = Device::factory()->create();
        capacityAsk($device, capacityCaptions($device))->assertOk();
    }
    $older = Device::factory()->create();
    $waiting = capacityAsk($older, capacityCaptions($older, ['protocols' => ['some_other_protocol']]));

    $waiting->assertStatus(429)->assertJsonPath('code', 'streaming_busy')->assertJsonPath('retry_after_ms', 50_000);
    expect((int) $waiting->headers->get('Retry-After'))->toBe(50)
        ->and(capacitySent('api.soniox.com'))->toBe(0);
});

it('waits its turn when Soniox cannot take the start: a language it does not take here, no key, switched off', function () {
    config(['echoledger.stt_fallback.soniox_languages' => ['en']]);
    foreach (range(1, 2) as $_) {
        $device = Device::factory()->create();
        capacityAsk($device, capacityCaptions($device))->assertOk();
    }

    $urdu = Device::factory()->create();
    capacityAsk($urdu, capacityCaptions($urdu, ['protocols' => ['soniox_rt'], 'language' => 'ur']))
        ->assertStatus(429)->assertJsonPath('code', 'streaming_busy')->assertJsonPath('retry_after_ms', 60_000);
    $english = Device::factory()->create();
    capacityAsk($english, capacityCaptions($english, ['protocols' => ['soniox_rt'], 'language' => 'en']))->assertOk()->assertJsonPath('provider', 'soniox');

    config(['echoledger.stt_fallback.enabled' => false]);
    $off = Device::factory()->create();
    capacityAsk($off, capacityCaptions($off, ['protocols' => ['soniox_rt']]))->assertStatus(429);

    config(['echoledger.stt_fallback.enabled' => true]);
    app(CredentialVault::class)->forget('soniox', 'api_key');
    $noKey = Device::factory()->create();
    capacityAsk($noKey, capacityCaptions($noKey, ['fallback' => 'soniox']))->assertStatus(429)->assertJsonPath('code', 'streaming_busy');
    expect(capacitySent('api.soniox.com'))->toBe(2, 'only the English start asked Soniox');
});

it('waits a few seconds, never fails, when Soniox gives no key, and logs counts only', function () {
    Log::spy();
    foreach (range(1, 2) as $_) {
        $device = Device::factory()->create();
        capacityAsk($device, capacityCaptions($device))->assertOk();
    }
    $this->sonioxDown = true;
    $device = Device::factory()->create();
    $body = capacityCaptions($device, ['protocols' => ['soniox_rt']]);
    $waiting = capacityAsk($device, $body);

    $waiting->assertStatus(429)->assertJsonPath('code', 'streaming_busy')->assertJsonPath('retry_after_ms', 5_000);
    expect((int) $waiting->headers->get('Retry-After'))->toBe(5)->and(capacityCount())->toBe(4);
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => str_contains($message, 'Soniox gave no streaming key')
        && ! str_contains(json_encode($context), $body['session_id']) && ! str_contains(json_encode($context), 'soniox_secret'));

    $this->sonioxDown = false;
    capacityAsk($device, $body)->assertOk()->assertJsonPath('provider', 'soniox');
});

it('bills each provider at its own price: Soniox minutes at Soniox\'s, outside Live Translate\'s budget', function () {
    $aai = Device::factory()->create();
    $aaiBody = capacityCaptions($aai);
    capacityAsk($aai, $aaiBody)->assertOk()->assertJsonPath('provider', 'assemblyai');
    app(StreamingStarts::class)->fill('assemblyai');
    $soniox = Device::factory()->create();
    $sonioxBody = capacityCaptions($soniox, ['protocols' => ['soniox_rt']]);
    capacityAsk($soniox, $sonioxBody)->assertOk()->assertJsonPath('provider', 'soniox');

    $report = function (Device $device, array $body, string $provider): TestResponse {
        Sanctum::actingAs($device, Device::ABILITIES);

        return test()->postJson('/api/usage', ['report_id' => 'cap-'.$provider.'-1', 'use_case' => 'live_captions', 'provider' => $provider,
            'session_id' => $body['session_id'], 'streamed_ms' => 3_600_000, 'channels' => 2]);
    };
    // An hour later (a report counts only for time the device could have streamed since its token).
    $this->travel(61)->minutes();
    $sonioxReport = $report($soniox, $sonioxBody, 'soniox')->assertCreated();
    $aaiReport = $report($aai, $aaiBody, 'assemblyai')->assertCreated();

    // An hour of both sides: 2 hours at US$0.12 on Soniox, at US$0.45 on AssemblyAI.
    expect($sonioxReport->json('report.cost_usd'))->toBe(0.24)->and($sonioxReport->json('report.provider'))->toBe('soniox')
        ->and($aaiReport->json('report.cost_usd'))->toBe(0.9)
        ->and($sonioxReport->json('live_translate.used_usd'))->toEqual(0);
    $this->assertDatabaseHas('usage_ledger', ['report_id' => 'cap-soniox-1', 'provider' => 'soniox', 'use_case' => 'live_captions', 'model' => 'stt-rt-v5', 'billed_ms' => 7_200_000]);
});

it('moves a practice\'s speech, a Call Assistant stream, to Soniox too, billed to Practice at Soniox\'s price', function () {
    $device = Device::factory()->create();
    app(PlanLimits::class)->plan($device->workspace_id)->update(['practice_minutes' => 600, 'practice_usd' => 10]);
    $practice = AssistSession::query()->create(['workspace_id' => $device->workspace_id, 'user_id' => $device->user_id, 'device_id' => $device->id,
        'mode' => 'fast', 'practice' => true, 'platform' => 'desktop', 'status' => 'active', 'started_at' => now()->subMinutes(70), 'last_token_at' => now()]);
    app(StreamingStarts::class)->fill('assemblyai');

    capacityAsk($device, ['use_case' => 'practice', 'session_id' => $practice->id])->assertStatus(429)->assertJsonPath('code', 'streaming_busy');
    $grant = capacityAsk($device, ['use_case' => 'practice', 'session_id' => $practice->id, 'protocols' => ['soniox_rt']]);
    $grant->assertOk()->assertJsonPath('provider', 'soniox')->assertJsonCount(1, 'grants')->assertJsonPath('grants.0.channel', 'me');

    $this->travel(70)->minutes();
    $practice->update(['last_token_at' => now()]);
    $report = $this->postJson('/api/usage', ['report_id' => 'cap-practice-1', 'use_case' => 'practice', 'provider' => 'soniox',
        'session_id' => $practice->id, 'streamed_ms' => 3_600_000, 'channels' => 1]);
    $report->assertCreated();
    $this->assertDatabaseHas('usage_ledger', ['report_id' => 'cap-practice-1', 'provider' => 'soniox', 'use_case' => 'practice', 'billed_ms' => 0, 'cost_usd' => 0.12]);
});

it('takes protocols as a list of names and the hint as soniox only', function () {
    $device = Device::factory()->create();
    capacityAsk($device, capacityCaptions($device, ['fallback' => 'deepgram']))->assertStatus(422)->assertJsonValidationErrors('fallback');
    capacityAsk($device, capacityCaptions($device, ['protocols' => 'soniox_rt']))->assertStatus(422)->assertJsonValidationErrors('protocols');
    capacityAsk($device, capacityCaptions($device, ['protocols' => [str_repeat('x', 40)]]))->assertStatus(422);
    // Below the limit an app that speaks Soniox still streams from AssemblyAI.
    capacityAsk($device, capacityCaptions($device, ['protocols' => ['soniox_rt']]))->assertOk()->assertJsonPath('provider', 'assemblyai');
});

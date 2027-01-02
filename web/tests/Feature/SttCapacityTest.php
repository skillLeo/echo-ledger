<?php

declare(strict_types=1);

use App\Enums\SttUseCase;
use App\Models\AssistSession;
use App\Models\CaptureSession;
use App\Models\Device;
use App\Models\UsageLedgerEntry;
use App\Models\User;
use App\Services\CredentialVault;
use App\Services\SettingsRepository;
use App\Services\Usage\AdmittedStart;
use App\Services\Usage\FallbackStarts;
use App\Services\Usage\StreamingGrants;
use App\Services\Usage\StreamingStarts;
use App\Services\Usage\SttGrants;
use App\Services\Workspaces\PlanLimits;
use App\Services\Workspaces\Workspaces;
use App\Stt\Data\StreamingGrant;
use App\Stt\Data\StreamingRequest;
use App\Stt\SonioxFallback;
use Carbon\CarbonImmutable;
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
 *
 * Guarded so no device can shut everyone else out or take Soniox keys at will: the hint counts only within two minutes
 * of that device's own AssemblyAI start, once, against its own share, and raises the site's minute by that start at
 * most once in 10 minutes per device and person, never past the limit; a Soniox key goes only to a device held back or
 * refused in the last minute, once, within Soniox's own starts a minute per device, person, workspace and site, and
 * opens its stream within 60 seconds.
 */
beforeEach(function () {
    // Since 2.0.0-bz the 15-minute grants of 2.0.0-by are Admin's streaming.short_grants, off until the release; these tests are written for them on.
    app(SettingsRepository::class)->set(SttGrants::SHORT_SETTING, true);
    app(CredentialVault::class)->put('assemblyai', 'api_key', 'aai_secret');
    app(CredentialVault::class)->put('soniox', 'api_key', 'soniox_secret');
    // The launch account: AssemblyAI's Free plan, as the setting stays.
    app(SettingsRepository::class)->set(StreamingStarts::SETTING, 5);
    $this->sonioxDown = false;
    $this->sonioxNoKey = false;
    $this->sonioxKeys = 0;
    Http::fake([
        'streaming.eu.assemblyai.com/v3/token*' => Http::response(['token' => 'aai_tmp'], 200),
        'api.soniox.com/v1/auth/temporary-api-key' => function (ClientRequest $request) {
            if (test()->sonioxDown) {
                return Http::response(['error_message' => 'unavailable'], 503);
            }
            if (test()->sonioxNoKey) {
                return Http::response(['expires_at' => now()->addMinute()->toIso8601String()], 201);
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

/** AssemblyAI's minute is used up: the site's count at its limit. */
function capacityFull(): void
{
    Cache::put(AdmittedStart::accountKey('assemblyai', intdiv(now()->getTimestamp(), 60)), 5, 120);
}

/** [$device]'s AssemblyAI start, then AssemblyAI refusing it as busy: what StreamingStarts::refused() answers. */
function capacityRefused(Device $device): ?int
{
    capacityAsk($device, capacityCaptions($device))->assertOk()->assertJsonPath('provider', 'assemblyai');

    return app(StreamingStarts::class)->refused((int) $device->user_id, (string) $device->id, 'assemblyai');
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
        ->and(capacitySent('streaming.eu.assemblyai.com'))->toBe(2)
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
        ->assertJsonPath('grants.0.init_messages.0.model', 'stt-rt-v6')
        ->assertJsonPath('grants.0.init_messages.0.language_hints', ['ur', 'en'])
        ->assertJsonPath('grants.1.channel', 'client');
    expect($response->json('grants.0.init_messages.0.api_key'))->not->toBe($response->json('grants.1.init_messages.0.api_key'))
        ->and($response->getContent())->not->toContain('soniox_secret')->not->toContain('aai_secret');
    // Each key opens a stream within a minute, the shortest Soniox's key takes for it, and only the real-time stream.
    $response->assertJsonPath('expires_at', now()->addSeconds(15)->toAtomString())->assertJsonPath('grants.1.redeem_by', now()->addSeconds(15)->toAtomString());
    $keyRequests = Http::recorded(fn (ClientRequest $request): bool => str_contains($request->url(), 'api.soniox.com'))->map(fn (array $sent): array => $sent[0]->data())->values();
    // Since 2.0.0-by each key opens one stream, which Soniox ends at the grant's length (15 minutes here) itself.
    expect($keyRequests->all())->toBe(array_fill(0, 2, ['usage_type' => 'transcribe_websocket', 'expires_in_seconds' => 15, 'single_use' => true, 'max_session_duration_seconds' => 900]));
    // Soniox's starts never count against AssemblyAI's minute.
    expect(capacityCount())->toBe(4);
});

it('writes the model Soniox was granted with into the usage ledger, also when the settings name another one by then', function () {
    capacityFull();
    $device = Device::factory()->create();
    $asked = capacityCaptions($device, ['protocols' => ['soniox_rt']]);
    $model = capacityAsk($device, $asked)->assertOk()->assertJsonPath('provider', 'soniox')->json('grants.0.init_messages.0.model');
    config(['echoledger.stt_fallback.soniox_model' => 'stt-rt-of-tomorrow']);

    test()->postJson('/api/usage', ['report_id' => 'granted-model', 'use_case' => 'live_captions', 'provider' => 'soniox', 'session_id' => $asked['session_id'],
        'streamed_ms' => 60_000, 'channels' => 2])->assertCreated();
    expect($model)->toBeString()->not->toBe('stt-rt-of-tomorrow')
        ->and(UsageLedgerEntry::query()->where('report_id', 'granted-model')->sole()->model)->toBe($model);
});

it('gives an app that sends the key with the connection a soniox_rt_header grant, its key beside the first frame (2.0.0-ck)', function () {
    capacityFull();
    $device = Device::factory()->create();
    $response = capacityAsk($device, capacityCaptions($device, ['protocols' => ['soniox_rt_header', 'soniox_rt'], 'language' => 'ur']));

    $response->assertOk()->assertJsonPath('provider', 'soniox');
    foreach ($response->json('grants') as $grant) {
        expect($grant['protocol'])->toBe('soniox_rt_header')->and($grant['api_key'])->toStartWith('temp:')
            ->and($grant['init_messages'][0])->not->toHaveKey('api_key')->and($grant['init_messages'][0]['model'])->toBe('stt-rt-v6');
    }
    expect($response->json('grants.0.api_key'))->not->toBe($response->json('grants.1.api_key'))
        ->and($response->getContent())->not->toContain('soniox_secret');
});

it('from Soniox\'s cutoff streams from Soniox only for an app that sends the key with the connection; any other waits its turn', function () {
    config(['echoledger.soniox_key_in_message_until' => '2027-01-15T00:00:00Z']);
    $inMessage = ['protocols' => ['soniox_rt']];
    $onConnect = ['protocols' => ['soniox_rt_header', 'soniox_rt']];

    // The last second before it: as before.
    $this->travelTo(CarbonImmutable::parse('2027-01-14T23:59:59Z'));
    capacityFull();
    $older = Device::factory()->create();
    capacityAsk($older, capacityCaptions($older, $inMessage))->assertOk()->assertJsonPath('provider', 'soniox')->assertJsonPath('grants.0.protocol', 'soniox_rt');

    // From it: Soniox would refuse the key in the first message, so that app's start waits; no key is asked for it.
    $this->travelTo(CarbonImmutable::parse('2027-01-15T00:00:00Z'));
    capacityFull();
    $asked = capacitySent('api.soniox.com');
    $later = Device::factory()->create();
    capacityAsk($later, capacityCaptions($later, $inMessage))->assertStatus(429)->assertJsonPath('code', 'streaming_busy');
    expect(capacitySent('api.soniox.com'))->toBe($asked)
        ->and(SonioxFallback::spokenBy(null, SonioxFallback::HINT))->toBeFalse()
        ->and(SonioxFallback::spokenBy(['soniox_rt'], SonioxFallback::HINT))->toBeFalse();
    $current = Device::factory()->create();
    capacityAsk($current, capacityCaptions($current, $onConnect))->assertOk()->assertJsonPath('provider', 'soniox')
        ->assertJsonPath('grants.0.protocol', 'soniox_rt_header');
});

it('moves a start AssemblyAI refused as busy to Soniox at once, and counts that start in its minute', function () {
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
    expect(capacityCount())->toBe(4, 'its own start and the refused one');

    // So the next app goes to Soniox and an older one waits, instead of meeting the same refusal.
    $third = Device::factory()->create();
    capacityAsk($third, capacityCaptions($third, ['protocols' => ['soniox_rt']]))->assertOk()->assertJsonPath('provider', 'soniox');
    $older = Device::factory()->create();
    capacityAsk($older, capacityCaptions($older))->assertStatus(429)->assertJsonPath('code', 'streaming_busy');
    expect(capacitySent('streaming.eu.assemblyai.com'))->toBe(2);

    // The next minute AssemblyAI takes starts again.
    $this->travel(60)->seconds();
    $later = Device::factory()->create();
    capacityAsk($later, capacityCaptions($later))->assertOk()->assertJsonPath('provider', 'assemblyai');
});

it('ignores the hint of a device AssemblyAI did not start: admitted as any other start, the minute not moved', function () {
    $stranger = Device::factory()->create();
    capacityAsk($stranger, capacityCaptions($stranger, ['fallback' => 'soniox']))->assertOk()->assertJsonPath('provider', 'assemblyai');
    expect(capacityCount())->toBe(2, 'its own start only');

    $next = Device::factory()->create();
    capacityAsk($next, capacityCaptions($next))->assertOk()->assertJsonPath('provider', 'assemblyai');
    expect(capacitySent('api.soniox.com'))->toBe(0);
});

it('takes the busy hint only within two minutes of an AssemblyAI start of that same device, and only once', function () {
    $starts = app(StreamingStarts::class);
    $device = Device::factory()->create();
    $other = Device::factory()->create();
    capacityAsk($device, capacityCaptions($device))->assertOk()->assertJsonPath('provider', 'assemblyai');

    // Another device's hint is no refusal, nor this one's once the window has passed.
    expect($starts->refused((int) $other->user_id, (string) $other->id, 'assemblyai'))->toBeNull();
    $this->travel(StreamingStarts::HINT_WINDOW_SECONDS + 1)->seconds();
    expect($starts->refused((int) $device->user_id, (string) $device->id, 'assemblyai'))->toBeNull();

    // In time it counts, and leaves the device one Soniox start; the same start again counts no more.
    expect(capacityRefused($device))->toBe(59)
        ->and($starts->refused((int) $device->user_id, (string) $device->id, 'assemblyai'))->toBeNull()
        ->and(capacityCount())->toBe(4);
});

it('counts a refused start against the device\'s own share, so it cannot take the minute from anyone else', function () {
    // A limit of 8: a device's share is 4 sessions.
    app(SettingsRepository::class)->set(StreamingStarts::SETTING, 8);
    $device = Device::factory()->create();
    expect(capacityRefused($device))->toBeInt()->and(capacityCount())->toBe(4);

    // Its share is used (its start and the refused one): it waits, while someone else still starts on AssemblyAI.
    capacityAsk($device, capacityCaptions($device))->assertStatus(429)->assertJsonPath('code', 'streaming_busy');
    $other = Device::factory()->create();
    capacityAsk($other, capacityCaptions($other))->assertOk()->assertJsonPath('provider', 'assemblyai');
});

it('raises the site\'s minute for refusals at most once in 10 minutes per device and per person, never past the limit', function () {
    app(SettingsRepository::class)->set(StreamingStarts::SETTING, 40);
    $device = Device::factory()->create();
    expect(capacityRefused($device))->toBeInt()->and(capacityCount())->toBe(4, 'its start and the refused one');

    // The same device again, or another device of the same person: their starts count, the refusals no more.
    $this->travel(1)->seconds();
    expect(capacityRefused($device))->toBeInt()->and(capacityCount())->toBe(6);
    $phone = Device::factory()->create(['user_id' => $device->user_id]);
    expect(capacityRefused($phone))->toBeInt()->and(capacityCount())->toBe(8);
    // Someone else's refusal counts.
    $other = Device::factory()->create();
    expect(capacityRefused($other))->toBeInt()->and(capacityCount())->toBe(12);
    // Ten minutes on, the first device's does again.
    $this->travel(StreamingStarts::REFUSAL_EVERY_SECONDS)->seconds();
    expect(capacityRefused($device))->toBeInt()->and(capacityCount())->toBe(4);

    // Never past the limit: with 5, two starts are 4 sessions and a refusal fills the minute, no further.
    $this->travel(60)->seconds();
    app(SettingsRepository::class)->set(StreamingStarts::SETTING, 5);
    $first = Device::factory()->create();
    capacityAsk($first, capacityCaptions($first))->assertOk();
    $last = Device::factory()->create();
    expect(capacityRefused($last))->toBeInt()->and(capacityCount())->toBe(5);
});

it('gives a Soniox key only to a device held back or refused in the last minute, once', function () {
    $fallback = app(SonioxFallback::class);
    $device = Device::factory()->create();
    $request = new StreamingRequest(SttUseCase::LiveCaptions, ['me', 'client'], 16000, null, []);

    // No start held back or refused: no key asked for, the start waits.
    expect($fallback->grant($device, $request, 30, false))->toBe(30)->and(capacitySent('api.soniox.com'))->toBe(0);

    // Held back, but over a minute ago.
    capacityFull();
    capacityAsk($device, capacityCaptions($device))->assertStatus(429);
    $this->travel(StreamingStarts::FALLBACK_TICKET_SECONDS + 1)->seconds();
    expect($fallback->grant($device, $request, 30, false))->toBe(30)->and(capacitySent('api.soniox.com'))->toBe(0);

    // Held back just now: one grant, and only one.
    capacityFull();
    capacityAsk($device, capacityCaptions($device))->assertStatus(429);
    expect($fallback->grant($device, $request, 30, false))->toBeInstanceOf(StreamingGrant::class)
        ->and($fallback->grant($device, $request, 30, false))->toBe(30)
        ->and(capacitySent('api.soniox.com'))->toBe(2, 'a key for each side of the one start');

    // Refused as busy by AssemblyAI: one grant too.
    $this->travel(60)->seconds();
    $refused = Device::factory()->create();
    expect(capacityRefused($refused))->toBeInt()
        ->and($fallback->grant($refused, $request, 30, true))->toBeInstanceOf(StreamingGrant::class)
        ->and($fallback->grant($refused, $request, 30, true))->toBe(30);
});

it('keeps Soniox starts within their own limits a minute: per device, person, workspace and the whole site', function () {
    capacityFull();
    $soniox = fn (Device $device): TestResponse => capacityAsk($device, capacityCaptions($device, ['protocols' => ['soniox_rt']]));

    // A device: 4 sessions, two starts of both sides; the third waits for the next minute, Soniox never asked.
    $laptop = Device::factory()->create();
    $soniox($laptop)->assertOk()->assertJsonPath('provider', 'soniox');
    $soniox($laptop)->assertOk()->assertJsonPath('provider', 'soniox');
    $soniox($laptop)->assertStatus(429)->assertJsonPath('code', 'streaming_busy')->assertJsonPath('retry_after_ms', 60_000);
    expect(capacitySent('api.soniox.com'))->toBe(4);

    // A person: 6 sessions, so their phone starts once more, not twice.
    $phone = Device::factory()->create(['user_id' => $laptop->user_id]);
    $soniox($phone)->assertOk()->assertJsonPath('provider', 'soniox');
    $soniox($phone)->assertStatus(429)->assertJsonPath('code', 'streaming_busy');

    // A workspace (4 here): two people's starts, not a third's.
    config(['echoledger.stt_fallback.limits.workspace' => 4]);
    $team = Device::factory()->create();
    [$mate, $third] = array_map(function () use ($team): Device {
        $member = User::factory()->create();
        app(Workspaces::class)->addMember($team->workspace, $member);
        app(Workspaces::class)->switchTo($member, $team->workspace);

        return Device::factory()->create(['user_id' => $member->id]);
    }, [1, 2]);
    expect([$mate->workspace_id, $third->workspace_id])->toBe([$team->workspace_id, $team->workspace_id]);
    $soniox($team)->assertOk()->assertJsonPath('provider', 'soniox');
    $soniox($mate)->assertOk()->assertJsonPath('provider', 'soniox');
    $soniox($third)->assertStatus(429)->assertJsonPath('code', 'streaming_busy');

    // The whole site (12 here, 10 used): one more start, then everyone waits.
    config(['echoledger.stt_fallback.limits.site' => 12]);
    $one = Device::factory()->create();
    $two = Device::factory()->create();
    $soniox($one)->assertOk()->assertJsonPath('provider', 'soniox');
    $soniox($two)->assertStatus(429)->assertJsonPath('code', 'streaming_busy');
    expect(capacitySent('api.soniox.com'))->toBe(12);

    // The next minute they all start again.
    $this->travel(60)->seconds();
    capacityFull();
    $soniox($two)->assertOk()->assertJsonPath('provider', 'soniox');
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

it('never caps Soniox starts below one start of captions: a cap of 1 counts as 2', function () {
    config(['echoledger.stt_fallback.limits' => ['device' => 1, 'user' => 1, 'workspace' => 0, 'site' => 'many']]);
    expect(FallbackStarts::limits())->toBe(['device' => 2, 'user' => 2, 'workspace' => 30, 'site' => 120]);

    capacityFull();
    $device = Device::factory()->create();
    capacityAsk($device, capacityCaptions($device, ['protocols' => ['soniox_rt']]))->assertOk()->assertJsonPath('provider', 'soniox');
    capacityAsk($device, capacityCaptions($device, ['protocols' => ['soniox_rt']]))->assertStatus(429)->assertJsonPath('code', 'streaming_busy');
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
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => str_contains($message, 'the fallback engine gave no streaming key')
        && ! str_contains(json_encode($context), $body['session_id']) && ! str_contains(json_encode($context), 'soniox_secret'));

    $this->sonioxDown = false;
    capacityAsk($device, $body)->assertOk()->assertJsonPath('provider', 'soniox');
});

it('waits a few seconds too when Soniox answers without a key', function () {
    capacityFull();
    $this->sonioxNoKey = true;
    $device = Device::factory()->create();
    $body = capacityCaptions($device, ['protocols' => ['soniox_rt']]);

    capacityAsk($device, $body)->assertStatus(429)->assertJsonPath('code', 'streaming_busy')->assertJsonPath('retry_after_ms', 5_000);
    $this->sonioxNoKey = false;
    capacityAsk($device, $body)->assertOk()->assertJsonPath('provider', 'soniox');
});

it('bills Soniox minutes as AssemblyAI\'s live minutes, at Soniox\'s price and outside Live Translate\'s budget', function () {
    $aai = Device::factory()->create();
    $aaiBody = capacityCaptions($aai);
    capacityAsk($aai, $aaiBody)->assertOk()->assertJsonPath('provider', 'assemblyai');
    capacityFull();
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
    $this->assertDatabaseHas('usage_ledger', ['report_id' => 'cap-soniox-1', 'provider' => 'soniox', 'use_case' => 'live_captions', 'model' => 'stt-rt-v6', 'billed_ms' => 7_200_000]);
    // The person's minutes: the same 120 either way.
    $limits = app(PlanLimits::class);
    expect($limits->minutesUsed($soniox->workspace_id))->toEqual(120)->and($limits->minutesUsed($aai->workspace_id))->toEqual(120);
});

it('counts a Soniox stream only for the time since its grant, as an AssemblyAI one', function () {
    $aai = Device::factory()->create();
    $aaiBody = capacityCaptions($aai);
    capacityAsk($aai, $aaiBody)->assertOk()->assertJsonPath('provider', 'assemblyai');
    capacityFull();
    $soniox = Device::factory()->create();
    $sonioxBody = capacityCaptions($soniox, ['protocols' => ['soniox_rt']]);
    capacityAsk($soniox, $sonioxBody)->assertOk()->assertJsonPath('provider', 'soniox');

    // Ten minutes later both report an hour: each counts what it could have streamed, the same.
    $this->travel(10)->minutes();
    $billed = [];
    foreach (['assemblyai' => [$aai, $aaiBody], 'soniox' => [$soniox, $sonioxBody]] as $provider => [$device, $body]) {
        Sanctum::actingAs($device, Device::ABILITIES);
        $billed[$provider] = $this->postJson('/api/usage', ['report_id' => 'cap-since-'.$provider, 'use_case' => 'live_captions', 'provider' => $provider,
            'session_id' => $body['session_id'], 'streamed_ms' => 3_600_000, 'channels' => 2])->assertCreated()->json('report.billed_ms');
    }
    expect($billed['soniox'])->toBe($billed['assemblyai'])->toBe(2 * (10 * 60 + StreamingGrants::SLACK_SECONDS) * 1000)
        ->and(app(PlanLimits::class)->minutesUsed($soniox->workspace_id))->toEqual(app(PlanLimits::class)->minutesUsed($aai->workspace_id));
});

it('moves a practice\'s speech, a Call Assistant stream, to Soniox too, billed to Practice at Soniox\'s price', function () {
    $device = Device::factory()->create();
    app(PlanLimits::class)->plan($device->workspace_id)->update(['practice_minutes' => 600, 'practice_usd' => 10]);
    $practice = AssistSession::query()->create(['workspace_id' => $device->workspace_id, 'user_id' => $device->user_id, 'device_id' => $device->id,
        'mode' => 'fast', 'practice' => true, 'platform' => 'desktop', 'status' => 'active', 'started_at' => now()->subMinutes(70), 'last_token_at' => now()]);
    capacityFull();

    capacityAsk($device, ['use_case' => 'practice', 'session_id' => $practice->id])->assertStatus(429)->assertJsonPath('code', 'streaming_busy');
    $grant = capacityAsk($device, ['use_case' => 'practice', 'session_id' => $practice->id, 'protocols' => ['soniox_rt']]);
    $grant->assertOk()->assertJsonPath('provider', 'soniox')->assertJsonCount(1, 'grants')->assertJsonPath('grants.0.channel', 'me');

    // Ten minutes under its 15-minute grant (2.0.0-by): 2 cents at US$0.12 an hour.
    $this->travel(10)->minutes();
    $practice->update(['last_token_at' => now()]);
    $report = $this->postJson('/api/usage', ['report_id' => 'cap-practice-1', 'use_case' => 'practice', 'provider' => 'soniox',
        'session_id' => $practice->id, 'streamed_ms' => 600_000, 'channels' => 1]);
    $report->assertCreated();
    $this->assertDatabaseHas('usage_ledger', ['report_id' => 'cap-practice-1', 'provider' => 'soniox', 'use_case' => 'practice', 'billed_ms' => 0, 'cost_usd' => 0.02]);
});

it('takes protocols as a list of names and the hint as soniox only', function () {
    $device = Device::factory()->create();
    capacityAsk($device, capacityCaptions($device, ['fallback' => 'deepgram']))->assertStatus(422)->assertJsonValidationErrors('fallback');
    capacityAsk($device, capacityCaptions($device, ['protocols' => 'soniox_rt']))->assertStatus(422)->assertJsonValidationErrors('protocols');
    capacityAsk($device, capacityCaptions($device, ['protocols' => [str_repeat('x', 40)]]))->assertStatus(422);
    // Below the limit an app that speaks Soniox still streams from AssemblyAI.
    capacityAsk($device, capacityCaptions($device, ['protocols' => ['soniox_rt']]))->assertOk()->assertJsonPath('provider', 'assemblyai');
});

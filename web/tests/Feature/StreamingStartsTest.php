<?php

declare(strict_types=1);

use App\Filament\Admin\Pages\Settings;
use App\Models\CaptureSession;
use App\Models\Device;
use App\Models\User;
use App\Services\Accounts\WebProof;
use App\Services\CredentialVault;
use App\Services\SettingsRepository;
use App\Services\SettingsTransfer;
use App\Services\Usage\StreamingStarts;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

/**
 * AssemblyAI refuses an account's new streaming sessions past its limit per minute (close 1008, "Too many concurrent
 * sessions"). The server counts the sessions each token starts, per device, per person and for the account, and holds
 * a start back (429 `streaming_busy` with Retry-After) before the provider would refuse it: no device or person past
 * their share (half the account's minute, at least two and at most ten), checked first, then the account's limit. A grant that fails
 * gives its starts back. Counts only are logged. These tests run with a free account's limit (5 a minute, share 2).
 */
beforeEach(function () {
    app(CredentialVault::class)->put('assemblyai', 'api_key', 'aai_secret');
    app(SettingsRepository::class)->set(StreamingStarts::SETTING, 5);
    // The provider gives tokens; a test sets how many of the next token requests fail first, and what else happens then.
    $this->failingGrants = 0;
    $this->whileFailing = null;
    Http::fake(function () {
        if (test()->failingGrants > 0) {
            test()->failingGrants--;
            if (test()->whileFailing !== null) {
                (test()->whileFailing)();
            }

            return Http::response(['error' => 'busy'], 500);
        }

        return Http::response(['token' => 'tmp_tok'], 200);
    });
    $this->travelTo(now()->startOfMinute()->addSeconds(10));
});

function captionsFor(Device $device): array
{
    $session = CaptureSession::factory()->open()->create(['user_id' => $device->user_id, 'device_id' => $device->id]);

    return ['use_case' => 'live_captions', 'session_id' => $session->id, 'channels' => ['me', 'client']];
}

function askAs(Device $device, array $body): TestResponse
{
    Sanctum::actingAs($device, Device::ABILITIES);

    return test()->postJson('/api/stt/token', $body);
}

it('holds back the start that would pass the account limit, before the provider is asked', function () {
    $people = Device::factory()->count(3)->create();
    askAs($people[0], captionsFor($people[0]))->assertOk();
    askAs($people[1], captionsFor($people[1]))->assertOk();
    // Two sessions each: a third person's start would be the account's sixth new session this minute.
    $queued = askAs($people[2], captionsFor($people[2]));

    $queued->assertStatus(429)->assertJsonPath('code', 'streaming_busy');
    expect((int) $queued->headers->get('Retry-After'))->toBe(50);
    expect($queued->json('message'))->not->toContain('AssemblyAI')->not->toContain('concurrent');
    // The provider was asked for two tokens, never for the third.
    Http::assertSentCount(2);
});

it('keeps one person hammering to their share, so a second person still starts', function () {
    $hammering = Device::factory()->create();
    $body = captionsFor($hammering);
    askAs($hammering, $body)->assertOk();
    foreach (range(1, 10) as $_) {
        askAs($hammering, $body)->assertStatus(429)->assertJsonPath('code', 'streaming_busy');
    }
    // A second device of the same person is held by the person's share too.
    $sameUser = Device::factory()->create(['user_id' => $hammering->user_id]);
    askAs($sameUser, captionsFor($sameUser))->assertStatus(429);

    $other = Device::factory()->create();
    askAs($other, captionsFor($other))->assertOk();
    Http::assertSentCount(2);
});

it('gives the starts of a failed grant back', function () {
    $this->failingGrants = 1;
    $device = Device::factory()->create();
    $body = captionsFor($device);

    askAs($device, $body)->assertStatus(502)->assertJsonPath('code', 'provider_error');
    // Had the failed grant counted, this start would pass the person's share (2) and wait.
    askAs($device, $body)->assertOk();
});

it('holds a start back for a moment, never a server error, while the count is busy', function () {
    // A lock's wait runs on the clock, so the clock runs here.
    $this->travelBack();
    $device = Device::factory()->create();
    $busy = Cache::lock('streaming-starts:assemblyai:lock', 10);
    expect($busy->get())->toBeTrue();

    $held = askAs($device, captionsFor($device));

    $held->assertStatus(429)->assertJsonPath('code', 'streaming_busy');
    expect($held->headers->get('Retry-After'))->toBe((string) StreamingStarts::LOCK_BUSY_RETRY);
    Http::assertNothingSent();
    $busy->release();
    askAs($device, captionsFor($device))->assertOk();
});

it('answers with the failed grant\'s own error when its starts cannot be given back', function () {
    $this->travelBack();
    Log::spy();
    $device = Device::factory()->create();
    // The grant fails, and meanwhile the count is held elsewhere, so the give-back cannot take it.
    $this->failingGrants = 1;
    $this->whileFailing = fn () => Cache::lock('streaming-starts:assemblyai:lock', 10)->get();

    askAs($device, captionsFor($device))->assertStatus(502)->assertJsonPath('code', 'provider_error');

    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context = []): bool => $message === 'Live sessions not given back after a failed grant'
        && $context['sessions'] === 2 && ! str_contains(json_encode($context), 'aai_secret'))->once();
});

it('counts every person against the one provider account', function () {
    $people = Device::factory()->count(4)->create();
    askAs($people[0], captionsFor($people[0]))->assertOk();
    askAs($people[1], captionsFor($people[1]))->assertOk();
    askAs($people[2], ['use_case' => 'dictation'])->assertOk();

    askAs($people[3], captionsFor($people[3]))->assertStatus(429)->assertJsonPath('code', 'streaming_busy');
});

it('starts again in the next minute', function () {
    $device = Device::factory()->create();
    $body = captionsFor($device);
    askAs($device, $body)->assertOk();
    askAs($device, $body)->assertStatus(429);

    $this->travel(51)->seconds();

    askAs($device, $body)->assertOk();
});

it('gives each device and person half the account, never less than one start of captions and never more than ten', function () {
    expect(StreamingStarts::SHARE_MAX)->toBe(10)
        ->and(StreamingStarts::share(10000))->toBe(10)
        ->and(StreamingStarts::share(200))->toBe(10)
        ->and(StreamingStarts::share(60))->toBe(10)
        ->and(StreamingStarts::share(21))->toBe(10)
        ->and(StreamingStarts::share(20))->toBe(10)
        ->and(StreamingStarts::share(19))->toBe(9)
        ->and(StreamingStarts::share(5))->toBe(2)
        ->and(StreamingStarts::share(3))->toBe(2)
        ->and(StreamingStarts::share(2))->toBe(2)
        ->and(StreamingStarts::share(1))->toBe(1);
});

it('throttles one device to thirty tokens a minute with Retry-After, whatever the account allows', function () {
    app(SettingsRepository::class)->set(StreamingStarts::SETTING, 10000);
    manyOpenGrants();
    $device = Device::factory()->create();
    $body = ['use_case' => 'live_captions', 'session_id' => captionsFor($device)['session_id'], 'channels' => ['me']];
    foreach (range(1, 30) as $n) {
        // Past the device's own share the start waits its turn; the request counts all the same.
        $n <= StreamingStarts::SHARE_MAX ? askAs($device, $body)->assertOk() : askAs($device, $body)->assertStatus(429)->assertJsonPath('code', 'streaming_busy');
    }

    $throttled = askAs($device, $body)->assertStatus(429)->assertJsonPath('code', 'rate_limited');
    expect((int) $throttled->headers->get('Retry-After'))->toBeGreaterThan(0)->toBeLessThanOrEqual(60);
});

it('lets a paid account start many sessions a minute, thirty calls of thirty people', function () {
    app(SettingsRepository::class)->set(StreamingStarts::SETTING, 60);
    foreach (Device::factory()->count(30)->create() as $device) {
        askAs($device, captionsFor($device))->assertOk();
    }
    $late = Device::factory()->create();
    askAs($late, captionsFor($late))->assertStatus(429)->assertJsonPath('code', 'streaming_busy');
});

it('gives one person on a bad connection ten sessions a minute, on all devices together, however much the account has', function (int $limit) {
    app(SettingsRepository::class)->set(StreamingStarts::SETTING, $limit);
    manyOpenGrants();
    $computer = Device::factory()->create();
    $phone = Device::factory()->create(['user_id' => $computer->user_id]);
    // A call, three reconnects (the app waits 5, 15 and 30 seconds before them), and two dictations on the phone.
    $call = captionsFor($computer);
    foreach (range(1, 4) as $_) {
        askAs($computer, $call)->assertOk();
    }
    foreach (range(1, 2) as $_) {
        askAs($phone, ['use_case' => 'dictation'])->assertOk();
    }

    askAs($phone, ['use_case' => 'dictation'])->assertStatus(429)->assertJsonPath('code', 'streaming_busy');
    askAs($computer, $call)->assertStatus(429)->assertJsonPath('code', 'streaming_busy');
    // Everybody else has the rest of the minute.
    foreach (Device::factory()->count(5)->create() as $other) {
        askAs($other, captionsFor($other))->assertOk();
    }
    $this->travel(51)->seconds();
    askAs($computer, $call)->assertOk();
})->with([20, 60, 200]);

it('counts nothing for a token that was refused', function () {
    app(SettingsRepository::class)->set('captions.channels', 'off');
    $device = Device::factory()->create();
    $body = captionsFor($device);
    foreach (range(1, 6) as $_) {
        askAs($device, $body)->assertOk()->assertJsonPath('mode', 'off');
    }

    app(SettingsRepository::class)->set('captions.channels', 'both');
    askAs($device, $body)->assertOk()->assertJsonPath('mode', 'cloud');
});

it('logs the counts and nothing else', function () {
    Log::spy();
    $device = Device::factory()->create();
    $body = captionsFor($device);
    askAs($device, $body)->assertOk();
    askAs($device, $body)->assertStatus(429);

    $contexts = [];
    Log::shouldHaveReceived('info')->withArgs(function (string $message, array $context = []) use (&$contexts): bool {
        if (! str_starts_with($message, 'Live sessions')) {
            return false;
        }
        $contexts[] = $context;

        return true;
    });
    Log::shouldHaveReceived('notice')->withArgs(function (string $message, array $context = []) use (&$contexts): bool {
        if (! str_starts_with($message, 'Live sessions')) {
            return false;
        }
        $contexts[] = $context;

        return true;
    });
    expect($contexts)->not->toBeEmpty();
    foreach ($contexts as $context) {
        expect(array_keys($context))->toEqualCanonicalizing(['provider', 'sessions', 'device_starts', 'user_starts', 'account_starts', 'share', 'limit'])
            ->and(json_encode($context))->not->toContain('tmp_tok')->not->toContain($body['session_id']);
    }
});

it('reads the account limit from the admin setting, within bounds', function () {
    $settings = app(SettingsRepository::class);
    $settings->set(StreamingStarts::SETTING, null);
    expect(app(StreamingStarts::class)->accountLimit())->toBe(StreamingStarts::ACCOUNT_DEFAULT)
        ->and(StreamingStarts::ACCOUNT_DEFAULT)->toBe(5, 'AssemblyAI\'s Free plan, the launch account (CA-A9)')
        ->and(SettingsRepository::DEFAULTS[StreamingStarts::SETTING])->toBe(StreamingStarts::ACCOUNT_DEFAULT);
    $settings->set('assemblyai.streaming_starts_per_minute', 200);
    expect(app(StreamingStarts::class)->accountLimit())->toBe(200);
    $settings->set('assemblyai.streaming_starts_per_minute', 0);
    expect(app(StreamingStarts::class)->accountLimit())->toBe(StreamingStarts::ACCOUNT_DEFAULT);
    // One a minute would never admit a start of captions (a session for each side): two is the least.
    $settings->set('assemblyai.streaming_starts_per_minute', 1);
    expect(app(StreamingStarts::class)->accountLimit())->toBe(StreamingStarts::ACCOUNT_DEFAULT);
    $settings->set('assemblyai.streaming_starts_per_minute', 2);
    expect(app(StreamingStarts::class)->accountLimit())->toBe(2)
        ->and(StreamingStarts::share(2))->toBe(2);
    $settings->set('assemblyai.streaming_starts_per_minute', 'lots');
    expect(app(StreamingStarts::class)->accountLimit())->toBe(StreamingStarts::ACCOUNT_DEFAULT);
});

it('is set in Admin › Settings › AssemblyAI and imported only as a whole number in range', function () {
    $admin = User::factory()->create(['is_super_admin' => true]);
    $this->actingAs($admin);
    WebProof::remember(); // Settings asks Confirm it's you (Admin/AdminChangesProofTest)
    Filament\Facades\Filament::setCurrentPanel('admin');

    Livewire\Livewire::test(Settings::class)
        ->assertSet('data.assemblyai_streaming_starts_per_minute', 5)
        ->set('data.assemblyai_streaming_starts_per_minute', 200)->call('save')->assertHasNoErrors();
    expect(app(SettingsRepository::class)->get(StreamingStarts::SETTING))->toBe(200);

    $read = fn (mixed $v): array => app(SettingsTransfer::class)->read(json_encode(['format' => SettingsTransfer::FORMAT, 'settings' => [StreamingStarts::SETTING => $v]]));
    expect($read(200))->toBe([StreamingStarts::SETTING => 200])
        ->and($read(0))->toBe([])->and($read(1))->toBe([])->and($read(2))->toBe([StreamingStarts::SETTING => 2])
        ->and($read('200'))->toBe([])->and($read(StreamingStarts::ACCOUNT_MAX + 1))->toBe([]);
});

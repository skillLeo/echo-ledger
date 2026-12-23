<?php

declare(strict_types=1);

use App\Enums\SttUseCase;
use App\Filament\Admin\Pages\Settings;
use App\Models\AuditEvent;
use App\Models\CaptureSession;
use App\Models\Device;
use App\Models\UsageLedgerEntry;
use App\Models\User;
use App\Services\CredentialVault;
use App\Services\SettingsRepository;
use App\Services\SettingsTransfer;
use App\Stt\Data\StreamingRequest;
use App\Stt\Drivers\AssemblyAiDriver;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

beforeEach(function () {
    $this->provesOnSignIn = true; // admin changes ask Confirm it's you (Admin/AdminProofTest)
});

/*
 * Live captions on Universal-3.6 Pro followed speech by 30 to 60 s: the grant set no turn settings, so the server's
 * slower preset decided when a line ended. The grant now asks for the fastest preset (mode=min_latency) and its turn
 * silences, and keeps the chosen languages (Urdu included) in UpdateConfiguration.
 */

beforeEach(fn () => paidStreamingStarts());

function captionLatencyGrant(array $body = []): array
{
    app(CredentialVault::class)->put('assemblyai', 'api_key', 'aai_test_key');
    Http::fake(['*' => Http::response(['token' => 'tmp_tok'], 200)]);
    $device = Device::factory()->create();
    Sanctum::actingAs($device, Device::ABILITIES);
    $session = CaptureSession::factory()->open()->create(['user_id' => $device->user_id, 'device_id' => $device->id]);

    $response = test()->postJson('/api/stt/token', ['use_case' => 'live_captions', 'session_id' => $session->id, 'channels' => ['me', 'client'], ...$body]);
    $response->assertOk()->assertJsonPath('provider', 'assemblyai');

    return $response->json();
}

/** @return array<string, string> */
function captionWsQuery(string $url): array
{
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

    return $query;
}

it('asks Universal-3.6 Pro for the fastest turn preset by default, on every channel', function () {
    $grant = captionLatencyGrant();

    expect($grant['grants'])->toHaveCount(2);
    foreach ($grant['grants'] as $channel) {
        $q = captionWsQuery($channel['ws_url']);
        expect($q['speech_model'])->toBe('universal-3-6-pro')
            ->and($q['mode'])->toBe('min_latency')
            ->and($q['min_turn_silence'])->toBe('80')
            ->and($q['max_turn_silence'])->toBe('640')
            ->and($q['token'])->toBe('tmp_tok')
            // Not a Pro parameter (Universal-Streaming only, absent from the current spec): never sent.
            ->and($q)->not->toHaveKey('end_of_turn_confidence_threshold')
            ->and($q)->not->toHaveKey('format_turns');
    }
});

it('keeps Urdu steering on the low-latency stream', function () {
    $grant = captionLatencyGrant(['language' => 'ur']);

    $q = captionWsQuery($grant['grants'][0]['ws_url']);
    expect($q['speech_model'])->toBe('universal-3-6-pro')->and($q['mode'])->toBe('min_latency');
    $update = collect($grant['grants'][0]['init_messages'])->firstWhere('type', 'UpdateConfiguration');
    expect($update)->not->toBeNull()->and($update['language_codes'])->toContain('ur');
});

it('follows the caption speed chosen in Admin › Settings', function (string $mode, int $min, int $max) {
    app(SettingsRepository::class)->set('assemblyai.streaming_mode', $mode);

    $q = captionWsQuery(captionLatencyGrant()['grants'][0]['ws_url']);

    expect($q['mode'])->toBe($mode)
        ->and((int) $q['min_turn_silence'])->toBe($min)
        ->and((int) $q['max_turn_silence'])->toBe($max);
})->with([
    'balanced' => ['balanced', 128, 1280],
    'max_accuracy' => ['max_accuracy', 512, 2560],
]);

it('falls back to the fastest preset for an unknown stored value', function () {
    app(SettingsRepository::class)->set('assemblyai.streaming_mode', 'warp_speed');

    $q = captionWsQuery(captionLatencyGrant()['grants'][0]['ws_url']);

    expect($q['mode'])->toBe('min_latency')->and($q['max_turn_silence'])->toBe('640');
});

it('steers languages and sets presets on Universal-3.6 Pro and 3.7 Realtime (Fast English) only', function () {
    $driver = app(AssemblyAiDriver::class);

    expect(AssemblyAiDriver::streamingSupportsLanguages('universal-3-6-pro'))->toBeTrue()
        ->and(AssemblyAiDriver::streamingSupportsLanguages('assemblyai-stt-3-7-realtime'))->toBeTrue()
        ->and(AssemblyAiDriver::streamingSupportsLanguages('assemblyai-stt-3-7-realtime-agent'))->toBeFalse()
        ->and(AssemblyAiDriver::streamingSupportsLanguages('universal-streaming-english'))->toBeFalse()
        ->and($driver->turnSettings('universal-3-6-pro'))->toHaveKey('mode')
        ->and($driver->turnSettings('assemblyai-stt-3-7-realtime'))->toMatchArray(['mode' => 'min_latency', 'min_turn_silence' => 320])
        ->and($driver->turnSettings('assemblyai-stt-3-7-realtime-agent'))->not->toHaveKey('mode');
});

it('waits at least 128 ms of silence while the Call Assistant listens, and keeps a slower setting (V23-32)', function (string $mode, ?int $fastest, int $plain, int $assist) {
    $settings = app(SettingsRepository::class);
    $settings->set('assemblyai.streaming_mode', $mode);
    if ($fastest !== null) {
        $settings->set('assemblyai.fastest_min_silence_ms', $fastest);
    }
    $driver = app(AssemblyAiDriver::class);

    expect($driver->turnSettings('universal-3-6-pro')['min_turn_silence'])->toBe($plain)
        ->and($driver->turnSettings('universal-3-6-pro', true)['min_turn_silence'])->toBe($assist)
        // Only the end of a line changes: the preset and its longest silence stay.
        ->and(array_diff_key($driver->turnSettings('universal-3-6-pro', true), ['min_turn_silence' => 0]))->toBe(array_diff_key($driver->turnSettings('universal-3-6-pro'), ['min_turn_silence' => 0]))
        // Fast English never ends a line before 320 ms either way.
        ->and($driver->turnSettings(AssemblyAiDriver::FAST_ENGLISH_MODEL, true)['min_turn_silence'])->toBe(max(320, $assist));
})->with([
    'fastest' => ['min_latency', null, 80, 128],
    'fastest at 50 ms' => ['min_latency', 50, 50, 128],
    'fastest set slower' => ['min_latency', 200, 200, 200],
    'balanced' => ['balanced', null, 128, 128],
    'max_accuracy' => ['max_accuracy', null, 512, 512],
]);

it('puts the assistant\'s turn silence in the grant it mints for the assistant\'s captions only', function () {
    app(CredentialVault::class)->put('assemblyai', 'api_key', 'aai_test_key');
    Http::fake(['*' => Http::response(['token' => 'tmp_tok'], 200)]);
    $driver = app(AssemblyAiDriver::class);
    $grant = fn (bool $assist) => $driver->streamingGrant(new StreamingRequest(SttUseCase::LiveCaptions, ['me', 'client'], 16000, null, ['Mehran Foods'], $assist));

    foreach ([false => '80', true => '128'] as $assist => $silence) {
        $minted = $grant((bool) $assist);
        foreach ($minted->grants as $channel) {
            expect(captionWsQuery($channel['ws_url'])['min_turn_silence'])->toBe($silence)
                ->and($channel['init_messages'][0])->toBe(['type' => 'UpdateConfiguration', 'keyterms_prompt' => ['Mehran Foods']]);
        }
    }
});

it('imports only a known caption speed from a settings file', function () {
    $transfer = app(SettingsTransfer::class);
    $read = fn (mixed $v): array => $transfer->read(json_encode(['format' => SettingsTransfer::FORMAT, 'settings' => ['assemblyai.streaming_mode' => $v, 'assemblyai.region' => 'eu']]));

    expect($read('balanced'))->toBe(['assemblyai.streaming_mode' => 'balanced', 'assemblyai.region' => 'eu'])
        ->and($read('warp_speed'))->toBe(['assemblyai.region' => 'eu'])
        ->and($read(['min_latency']))->toBe(['assemblyai.region' => 'eu'])
        ->and($read(5))->toBe(['assemblyai.region' => 'eu']);
});

it('saves the caption speed from Admin › Settings and refuses an unknown one', function () {
    $admin = User::factory()->create(['is_super_admin' => true]);
    $this->actingAs($admin);
    Filament::setCurrentPanel('admin');

    expect(app(SettingsRepository::class)->get('assemblyai.streaming_mode'))->toBe('min_latency');

    Livewire::test(Settings::class)
        ->assertSet('data.assemblyai_streaming_mode', 'min_latency')
        ->set('data.assemblyai_streaming_mode', 'nope')
        ->call('save')
        ->assertHasErrors(['data.assemblyai_streaming_mode']);

    Livewire::test(Settings::class)
        ->set('data.assemblyai_streaming_mode', 'balanced')
        ->call('save')
        ->assertHasNoErrors();

    expect(app(SettingsRepository::class)->get('assemblyai.streaming_mode'))->toBe('balanced');
});

describe('Fastest\'s quiet before a line may end (target: words on screen within a second)', function () {
    it('is 80 ms by default and follows the admin\'s value, only under Fastest', function () {
        expect(captionWsQuery(captionLatencyGrant()['grants'][0]['ws_url'])['min_turn_silence'])->toBe('80');

        app(SettingsRepository::class)->set('assemblyai.fastest_min_silence_ms', 50);
        expect(captionWsQuery(captionLatencyGrant()['grants'][0]['ws_url'])['min_turn_silence'])->toBe('50');

        app(SettingsRepository::class)->set('assemblyai.streaming_mode', 'balanced');
        expect(captionWsQuery(captionLatencyGrant()['grants'][0]['ws_url'])['min_turn_silence'])->toBe('128');
    });

    it('never goes under the provider\'s floor of 50 or over 600, and reads anything else as 80', function (mixed $stored, int $sent) {
        app(SettingsRepository::class)->set('assemblyai.fastest_min_silence_ms', $stored);

        expect(captionWsQuery(captionLatencyGrant()['grants'][0]['ws_url'])['min_turn_silence'])->toBe((string) $sent);
    })->with([
        'under the floor' => [10, 50],
        'over the ceiling' => [5000, 600],
        'not a number' => ['soon', 80],
        'a number as text' => ['120', 120],
    ]);

    it('is set in Admin › Settings under Fastest, and refused out of range', function () {
        $admin = User::factory()->create(['is_super_admin' => true]);
        $this->actingAs($admin);
        Filament::setCurrentPanel('admin');

        Livewire::test(Settings::class)
            ->assertSet('data.assemblyai_fastest_min_silence_ms', 80)
            ->set('data.assemblyai_fastest_min_silence_ms', 40)->call('save')->assertHasErrors(['data.assemblyai_fastest_min_silence_ms'])
            ->set('data.assemblyai_fastest_min_silence_ms', 601)->call('save')->assertHasErrors(['data.assemblyai_fastest_min_silence_ms'])
            ->set('data.assemblyai_fastest_min_silence_ms', 60)->call('save')->assertHasNoErrors();
        expect(app(SettingsRepository::class)->get('assemblyai.fastest_min_silence_ms'))->toBe(60);

        // Under another speed the field is hidden: saving keeps the stored 60, never the default.
        Livewire::test(Settings::class)->set('data.assemblyai_streaming_mode', 'balanced')->call('save')->assertHasNoErrors();
        expect(app(SettingsRepository::class)->get('assemblyai.streaming_mode'))->toBe('balanced')
            ->and(app(SettingsRepository::class)->get('assemblyai.fastest_min_silence_ms'))->toBe(60);
        Livewire::test(Settings::class)->call('save')->assertHasNoErrors();
        expect(app(SettingsRepository::class)->get('assemblyai.fastest_min_silence_ms'))->toBe(60);

        // A settings file under Balanced with its own Fastest value: the file's value is saved.
        $file = UploadedFile::fake()->createWithContent('settings.json', json_encode(['format' => SettingsTransfer::FORMAT, 'version' => 1,
            'settings' => ['assemblyai.streaming_mode' => 'balanced', 'assemblyai.fastest_min_silence_ms' => 70]]));
        Livewire::test(Settings::class)->callAction('importSettings', ['file' => $file])->assertNotified('Settings imported');
        expect(app(SettingsRepository::class)->get('assemblyai.fastest_min_silence_ms'))->toBe(70);
        // One that names no Fastest value keeps the stored one.
        $file = UploadedFile::fake()->createWithContent('settings.json', json_encode(['format' => SettingsTransfer::FORMAT, 'version' => 1,
            'settings' => ['assemblyai.streaming_mode' => 'max_accuracy']]));
        Livewire::test(Settings::class)->callAction('importSettings', ['file' => $file])->assertNotified('Settings imported');
        expect(app(SettingsRepository::class)->get('assemblyai.streaming_mode'))->toBe('max_accuracy')
            ->and(app(SettingsRepository::class)->get('assemblyai.fastest_min_silence_ms'))->toBe(70);
    });

    it('imports only whole milliseconds between 50 and 600 from a settings file', function () {
        $read = fn (mixed $v): array => app(SettingsTransfer::class)->read(json_encode(['format' => SettingsTransfer::FORMAT, 'settings' => ['assemblyai.fastest_min_silence_ms' => $v]]));

        expect($read(90))->toBe(['assemblyai.fastest_min_silence_ms' => 90])
            ->and($read(20))->toBe([])->and($read(900))->toBe([])->and($read('90'))->toBe([]);
    });
});

describe('the streaming model', function () {
    it('offers only Universal-3.6 Pro, reads a stored Universal-Streaming model as it, and says so in the activity log on save', function () {
        app(SettingsRepository::class)->set('assemblyai.streaming_model', 'universal-streaming-english');

        expect(captionWsQuery(captionLatencyGrant(['language' => 'en'])['grants'][0]['ws_url'])['speech_model'])->toBe('universal-3-6-pro');

        $admin = User::factory()->create(['is_super_admin' => true]);
        // The console's guard again: the grant above made the device's token guard the default one.
        $this->actingAs($admin, 'web');
        Filament::setCurrentPanel('admin');
        Livewire::test(Settings::class)->assertSet('data.assemblyai_streaming_model', 'universal-3-6-pro')->call('save')->assertHasNoErrors();

        expect(app(SettingsRepository::class)->get('assemblyai.streaming_model'))->toBe('universal-3-6-pro')
            ->and(AuditEvent::query()->where('summary', 'AssemblyAI streaming model universal-streaming-english is no longer offered: read as Universal-3.6 Pro')->exists())->toBeTrue();
        Livewire::test(Settings::class)->set('data.assemblyai_streaming_model', 'universal-streaming-multilingual')->call('save')
            ->assertHasErrors(['data.assemblyai_streaming_model']);
    });
});

describe('Fast English captions', function () {
    it('is off by default: English stays on Universal-3.6 Pro', function () {
        expect(captionWsQuery(captionLatencyGrant(['language' => 'en'])['grants'][0]['ws_url'])['speech_model'])->toBe('universal-3-6-pro');
    });

    it('streams English-only recordings on AssemblyAI-STT-3.7 Realtime with its own floor, and nothing else', function () {
        app(SettingsRepository::class)->set('assemblyai.fast_english', true);

        $grant = captionLatencyGrant(['language' => 'en']);
        $q = captionWsQuery($grant['grants'][0]['ws_url']);
        expect($q)->toMatchArray(['speech_model' => 'assemblyai-stt-3-7-realtime', 'mode' => 'min_latency', 'min_turn_silence' => '320', 'max_turn_silence' => '640'])
            ->and(collect($grant['grants'][0]['init_messages'])->firstWhere('type', 'UpdateConfiguration')['language_codes'])->toBe(['en']);

        // Urdu (with English words), a mixed Urdu and English spelling, Arabic and Automatic stay on 3.6 Pro.
        foreach (['ur', 'ur+en', 'ar', null] as $language) {
            $q = captionWsQuery(captionLatencyGrant(array_filter(['language' => $language]))['grants'][0]['ws_url']);
            expect($q['speech_model'])->toBe('universal-3-6-pro');
        }
    });

    it('is a toggle in Admin › Settings, saved and imported as a yes or no', function () {
        $admin = User::factory()->create(['is_super_admin' => true]);
        $this->actingAs($admin);
        Filament::setCurrentPanel('admin');

        Livewire::test(Settings::class)->assertSet('data.assemblyai_fast_english', false)
            ->set('data.assemblyai_fast_english', true)->call('save')->assertHasNoErrors();
        expect(app(SettingsRepository::class)->get('assemblyai.fast_english'))->toBeTrue();
    });
});

describe('Fast English captions, the record and the import', function () {
    it('records the model the grant used in the usage ledger: 3.7 Realtime under Fast English, 3.6 Pro otherwise', function () {
        app(SettingsRepository::class)->set('assemblyai.fast_english', true);
        app(CredentialVault::class)->put('assemblyai', 'api_key', 'aai_test_key');
        Http::fake(['*' => Http::response(['token' => 'tmp_tok'], 200)]);
        $device = Device::factory()->create();
        Sanctum::actingAs($device, Device::ABILITIES);
        $report = function (string $language, string $ref) use ($device): ?string {
            $session = CaptureSession::factory()->open()->create(['user_id' => $device->user_id, 'device_id' => $device->id]);
            test()->postJson('/api/stt/token', ['use_case' => 'live_captions', 'session_id' => $session->id, 'channels' => ['me'], 'language' => $language])->assertOk();
            test()->postJson('/api/usage', ['report_id' => $ref, 'use_case' => 'live_captions', 'provider' => 'assemblyai', 'session_id' => $session->id,
                'streamed_ms' => 60000, 'channels' => 1])->assertCreated();

            return UsageLedgerEntry::query()->where('report_id', $ref)->value('model');
        };

        expect($report('en', 'report-en-1'))->toBe('assemblyai-stt-3-7-realtime')
            ->and($report('ur', 'report-ur-1'))->toBe('universal-3-6-pro');
    });

    it('imports Fast English captions only as a real yes or no', function () {
        $read = fn (mixed $v): array => app(SettingsTransfer::class)->read(json_encode(['format' => SettingsTransfer::FORMAT, 'settings' => ['assemblyai.fast_english' => $v]]));

        expect($read(true))->toBe(['assemblyai.fast_english' => true])
            ->and($read(false))->toBe(['assemblyai.fast_english' => false])
            ->and($read('false'))->toBe([])->and($read('true'))->toBe([])->and($read(1))->toBe([]);
    });
});

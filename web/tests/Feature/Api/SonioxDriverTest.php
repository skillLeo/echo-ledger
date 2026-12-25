<?php

declare(strict_types=1);

use App\Enums\RecordingRole;
use App\Enums\SttUseCase;
use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Jobs\TranscribeFinalJob;
use App\Models\Recording;
use App\Models\Transcript;
use App\Services\CredentialVault;
use App\Services\LiveTranslate\LiveTranslateBudget;
use App\Services\SettingsRepository;
use App\Stt\Data\FinalJobRequest;
use App\Stt\Data\StreamingRequest;
use App\Stt\Drivers\SonioxDriver;
use App\Stt\Exceptions\InvalidWebhookSignature;
use App\Stt\Exceptions\ProviderJobFailed;
use App\Stt\SonioxFallback;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Api\Support\Fixtures;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

uses(InteractsWithDeviceApi::class);

/*
 * The Soniox driver (v1.1.2), against recorded request and response shapes from soniox.com/docs/stt/api-reference:
 * file upload, transcription request (model, language_hints, context terms, webhook auth header), status polling,
 * tokens turned into Me / Client segments, webhook verification and deletion of the provider copy.
 */

beforeEach(function () {
    [$this->device] = $this->enroll(platform: 'windows');
    app(CredentialVault::class)->put('soniox', 'api_key', 'soniox_test_key_1234567890');
    app(CredentialVault::class)->put('soniox', 'webhook_secret', 'whsec_soniox_secret');
    config(['app.url' => 'https://ledger.example.com']);
});

/** Soniox tokens for "Hello there." spoken from $startMs: word pieces, the second word split in two. */
function sonioxTokens(int $startMs, string $first = 'Hello', string $second = 'there.'): array
{
    return [
        ['text' => $first, 'start_ms' => $startMs, 'end_ms' => $startMs + 300, 'confidence' => 0.98],
        ['text' => ' '.mb_substr($second, 0, 3), 'start_ms' => $startMs + 400, 'end_ms' => $startMs + 600, 'confidence' => 0.91],
        ['text' => mb_substr($second, 3), 'start_ms' => $startMs + 600, 'end_ms' => $startMs + 800, 'confidence' => 0.95],
    ];
}

function fakeSoniox(array &$log, string $status = 'completed', ?array $transcripts = null): void
{
    $jobs = 0;
    $files = 0;
    Http::fake(function (HttpRequest $request) use (&$log, &$jobs, &$files, $status, $transcripts) {
        $path = parse_url($request->url(), PHP_URL_PATH);
        $log[] = $request->method().' '.$path;
        if ($request->method() === 'POST' && $path === '/v1/files') {
            return Http::response(['id' => 'file-'.(++$files)], 201);
        }
        if ($request->method() === 'POST' && $path === '/v1/transcriptions') {
            return Http::response(['id' => 'job-'.(++$jobs), 'status' => 'queued'], 201);
        }
        if ($request->method() === 'GET' && preg_match('#^/v1/transcriptions/(job-\d)$#', $path, $m) === 1) {
            return Http::response(['id' => $m[1], 'status' => $status, 'error_message' => $status === 'error' ? 'Audio could not be decoded.' : null], 200);
        }
        if ($request->method() === 'GET' && preg_match('#^/v1/transcriptions/job-(\d)/transcript$#', $path, $m) === 1) {
            $body = $transcripts[(int) $m[1] - 1] ?? ['text' => 'Hello there.', 'tokens' => sonioxTokens(0)];

            return Http::response(['id' => 'job-'.$m[1], ...$body], 200);
        }

        return Http::response(null, 204);
    });
}

function sonioxTranscript(object $test, array $session = [], bool $channels = false): Transcript
{
    $s = $test->makeReadySession($test->device, Fixtures::audio(4000), ['final_provider' => 'soniox', ...$session]);
    if ($channels) {
        $test->makeReadyRecording($s, Fixtures::audio(2000, 'CH1'), ['role' => RecordingRole::Channel1->value, 'channels' => 1, 'mime' => 'audio/wav']);
        $test->makeReadyRecording($s, Fixtures::audio(2000, 'CH2'), ['role' => RecordingRole::Channel2->value, 'channels' => 1, 'mime' => 'audio/wav']);
    }

    return $s->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'soniox', 'status' => TranscriptStatus::Pending, 'language' => $session['language'] ?? null]);
}

it('uploads the stereo file once, asks for speaker separation and the language, and signs the webhook', function () {
    $log = [];
    fakeSoniox($log);
    $transcript = sonioxTranscript($this, ['language' => 'en+ur']);

    dispatch_sync(new TranscribeFinalJob($transcript->id));

    $create = null;
    Http::assertSent(function (HttpRequest $r) use (&$create): bool {
        if ($r->method() === 'POST' && str_ends_with($r->url(), '/v1/transcriptions')) {
            $create = $r->data();
        }

        return true;
    });
    expect($log)->toBe(['POST /v1/files', 'POST /v1/transcriptions'])
        ->and($create)->toMatchArray([
            'model' => 'stt-async-v6', 'file_id' => 'file-1', 'language_hints' => ['ur', 'en'], 'language_hints_strict' => true,
            'enable_speaker_diarization' => true, 'webhook_auth_header_name' => SonioxDriver::WEBHOOK_HEADER,
            'webhook_auth_header_value' => SonioxDriver::webhookToken('whsec_soniox_secret', $transcript->id),
        ])
        ->and($create['webhook_url'])->toBe("https://ledger.example.com/api/webhooks/stt/soniox?rid={$transcript->id}")
        ->and($create)->not->toHaveKey('enable_language_identification');
    expect($transcript->refresh()->provider_job_id)->toBe('job-1')->and($transcript->provider_transcript_id)->toBe('file-1')
        ->and($transcript->status)->toBe(TranscriptStatus::Submitted);
    Http::assertSent(fn (HttpRequest $r): bool => ! str_ends_with($r->url(), '/v1/files') || $r->hasHeader('Authorization', 'Bearer soniox_test_key_1234567890'));
});

it('detects the language for automatic and sends the client keyterms as context terms', function () {
    $body = app(SonioxDriver::class)->transcriptionBody('file-1', new FinalJobRequest(
        sonioxTranscript($this), $this->makeReadySession($this->device, Fixtures::audio(100)), Recording::query()->firstOrFail(),
        'x', null, null, null, null, ['Farah Khan', 'EchoLedger'], null, null,
    ), false, 'rid-1');

    expect($body['enable_language_identification'])->toBeTrue()
        ->and($body['language_hints'])->toBe(['en', 'ur', 'ar']) // steered to what Auto may pick, not strict
        ->and($body)->not->toHaveKey('language_hints_strict')
        ->and($body['context'])->toBe(['terms' => ['Farah Khan', 'EchoLedger']])
        ->and($body)->not->toHaveKey('webhook_url');
});

it('sends each channel file as its own job when the device uploaded them, and keeps Me and Client apart', function () {
    $log = [];
    fakeSoniox($log, 'completed', [
        ['text' => 'Hello there.', 'tokens' => sonioxTokens(0)],
        ['text' => 'جی ہاں۔', 'tokens' => sonioxTokens(2000, 'جی', 'ہاں۔')],
    ]);
    $transcript = sonioxTranscript($this, ['language' => 'ur'], channels: true);

    dispatch_sync(new TranscribeFinalJob($transcript->id));
    $transcript->refresh();
    expect($transcript->provider_job_id)->toBe('job-1,job-2')->and($transcript->provider_transcript_id)->toBe('file-1,file-2');

    $result = app(SonioxDriver::class)->fetchResult($transcript);

    expect($result->segments)->toHaveCount(2)
        ->and($result->segments[0]->channel)->toBe(1)->and($result->segments[0]->speaker)->toBe('Me')
        ->and($result->segments[0]->text)->toBe('Hello there.')
        ->and($result->segments[0]->words)->toHaveCount(2)
        ->and($result->segments[1]->speaker)->toBe('Client')->and($result->segments[1]->text)->toBe('جی ہاں۔')
        ->and($result->language)->toBe('ur')
        ->and($result->meta['audio_channels'])->toBe(2);
});

it('labels diarized speakers of a single stereo job and joins word pieces into words', function () {
    $tokens = [
        ['text' => 'Hel', 'start_ms' => 0, 'end_ms' => 100, 'speaker' => '1'],
        ['text' => 'lo', 'start_ms' => 100, 'end_ms' => 200, 'speaker' => '1'],
        ['text' => ' Ali', 'start_ms' => 250, 'end_ms' => 400, 'speaker' => '1'],
        ['text' => 'Salaam', 'start_ms' => 3000, 'end_ms' => 3400, 'speaker' => '2'],
        ['text' => '<end>', 'start_ms' => 3400, 'end_ms' => 3400, 'speaker' => '2'],
    ];

    $result = app(SonioxDriver::class)->normalize([['text' => 'Hello Ali Salaam', 'tokens' => $tokens]]);

    expect(array_map(fn ($s) => [$s->channel, $s->speaker, $s->text], $result->segments))->toBe([
        [1, 'Speaker 1', 'Hello Ali'],
        [2, 'Speaker 2', 'Salaam'],
    ]);
});

it('gives each line the language most of its words were heard in, and none when Soniox names none (since 2.0.0-o)', function () {
    $tokens = [
        ['text' => 'Hel', 'start_ms' => 0, 'end_ms' => 100, 'speaker' => '1', 'language' => 'en'],
        ['text' => 'lo', 'start_ms' => 100, 'end_ms' => 200, 'speaker' => '1', 'language' => 'en'],
        ['text' => ' جی', 'start_ms' => 250, 'end_ms' => 400, 'speaker' => '1', 'language' => 'ur'],
        ['text' => ' ok', 'start_ms' => 450, 'end_ms' => 600, 'speaker' => '1', 'language' => 'en'],
        ['text' => 'ٹھیک', 'start_ms' => 3000, 'end_ms' => 3400, 'speaker' => '2', 'language' => 'hi'],
        ['text' => ' ہے', 'start_ms' => 3400, 'end_ms' => 3700, 'speaker' => '2', 'language' => 'ur'],
        ['text' => ' Silence', 'start_ms' => 9000, 'end_ms' => 9400, 'speaker' => '1'],
    ];

    $result = app(SonioxDriver::class)->normalize([['text' => 'x', 'tokens' => $tokens]]);

    expect(array_map(fn ($s) => [$s->text, $s->language], $result->segments))->toBe([
        ['Hello جی ok', 'en'],
        ['ٹھیک ہے', 'ur'],
        ['Silence', null],
    ])->and($result->segmentsArray()[2])->not->toHaveKey('language');
});

it('waits until every job is done and reports a failed one', function () {
    $log = [];
    fakeSoniox($log, 'processing');
    $transcript = Transcript::query()->create(['capture_session_id' => $this->makeReadySession($this->device, Fixtures::audio(100))->id,
        'kind' => TranscriptKind::Final, 'provider' => 'soniox', 'status' => TranscriptStatus::Processing, 'provider_job_id' => 'job-1,job-2']);

    expect(app(SonioxDriver::class)->fetchResult($transcript))->toBeNull();

    $this->resetHttpFakes();
    Http::fake(['api.soniox.com/v1/transcriptions/*' => Http::response(['id' => 'job-1', 'status' => 'error', 'error_message' => 'Audio could not be decoded.'], 200)]);
    expect(fn () => app(SonioxDriver::class)->fetchResult($transcript))->toThrow(ProviderJobFailed::class, 'Audio could not be decoded.');
});

it('accepts only webhooks that carry the token for that recording', function () {
    $driver = app(SonioxDriver::class);
    $good = Request::create('/api/webhooks/stt/soniox?rid=T1', 'POST', [], [], [], ['HTTP_'.strtoupper(str_replace('-', '_', SonioxDriver::WEBHOOK_HEADER)) => SonioxDriver::webhookToken('whsec_soniox_secret', 'T1')], json_encode(['id' => 'job-1', 'status' => 'completed']));

    $envelope = $driver->verifyWebhook($good);
    expect($envelope->transcriptRef)->toBe('T1')->and($envelope->status)->toBe('completed')->and($envelope->jobId)->toBeNull();

    $forged = Request::create('/api/webhooks/stt/soniox?rid=T2', 'POST', [], [], [], ['HTTP_'.strtoupper(str_replace('-', '_', SonioxDriver::WEBHOOK_HEADER)) => SonioxDriver::webhookToken('whsec_soniox_secret', 'T1')], json_encode(['id' => 'job-1', 'status' => 'completed']));
    expect(fn () => $driver->verifyWebhook($forged))->toThrow(InvalidWebhookSignature::class);
});

it('completes the transcript from the webhook and deletes the jobs and the files at Soniox', function () {
    $log = [];
    fakeSoniox($log);
    $transcript = sonioxTranscript($this, ['language' => 'en']);
    dispatch_sync(new TranscribeFinalJob($transcript->id));

    $this->postJson("/api/webhooks/stt/soniox?rid={$transcript->id}", ['id' => 'job-1', 'status' => 'completed'],
        [SonioxDriver::WEBHOOK_HEADER => SonioxDriver::webhookToken('whsec_soniox_secret', $transcript->id)])->assertOk();

    expect($transcript->refresh()->status)->toBe(TranscriptStatus::Completed)->and($transcript->text)->toContain('Hello there.');
    expect($log)->toContain('DELETE /v1/transcriptions/job-1')->toContain('DELETE /v1/files/file-1');
});

it('grants a fallback live stream per channel, each with its own temporary key in the first frame (CA-A9)', function () {
    $this->freezeTime();
    $keys = 0;
    Http::fake(['api.soniox.com/v1/auth/temporary-api-key' => function (HttpRequest $request) use (&$keys) {
        // A key only for one real-time stream, opened within a minute (since 2.0.0-by: one stream; with no length, none).
        expect($request->data())->toBe(['usage_type' => 'transcribe_websocket', 'expires_in_seconds' => 15, 'single_use' => true])
            ->and($request->header('Authorization')[0])->toBe('Bearer soniox_test_key_1234567890');

        return Http::response(['api_key' => 'temp:key-'.(++$keys), 'expires_at' => now()->addMinutes(10)->toIso8601String()], 201);
    }]);

    $grant = app(SonioxDriver::class)->streamingGrant(new StreamingRequest(SttUseCase::LiveCaptions, ['me', 'client'], 16000, 'ur', ['Farah Khan', 'Acme']))->toArray();

    expect($grant['provider'])->toBe('soniox')->and($grant['mode'])->toBe('cloud')->and($grant['keyterms'])->toBe(['Farah Khan', 'Acme'])
        ->and($grant['expires_at'])->toBe(now()->addSeconds(15)->toAtomString())
        ->and($grant['grants'][0]['redeem_by'])->toBe(now()->addSeconds(15)->toAtomString())
        ->and($grant['grants'])->toHaveCount(2);
    expect($grant['grants'][0])->toMatchArray([
        'channel' => 'me', 'transport' => 'websocket', 'protocol' => 'soniox_rt',
        'ws_url' => 'wss://stt-rt.soniox.com/transcribe-websocket', 'max_session_seconds' => null,
        'audio' => ['encoding' => 'pcm_s16le', 'sample_rate' => 16000, 'channels' => 1, 'frame_ms' => 50],
    ]);
    // Urdu comes with English; the key terms are the stream's context.
    expect($grant['grants'][0]['init_messages'])->toBe([[
        'api_key' => 'temp:key-1', 'model' => 'stt-rt-v6', 'audio_format' => 'pcm_s16le', 'sample_rate' => 16000,
        'num_channels' => 1, 'enable_endpoint_detection' => true, 'language_hints' => ['ur', 'en'],
        'context' => ['terms' => ['Farah Khan', 'Acme']],
    ]]);
    expect($grant['grants'][1]['channel'])->toBe('client')->and($grant['grants'][1]['init_messages'][0]['api_key'])->toBe('temp:key-2');
    // The account's own key never reaches the app.
    expect(json_encode($grant))->not->toContain('soniox_test_key_1234567890');

    // Auto: the Auto languages as hints, no key terms, no context.
    $auto = app(SonioxDriver::class)->streamingGrant(new StreamingRequest(SttUseCase::Dictation, ['me'], 16000, null, []))->toArray();
    expect($auto['grants'][0]['init_messages'][0]['language_hints'])->toBe(['en', 'ur', 'ar'])
        ->and($auto['grants'][0]['init_messages'][0])->not->toHaveKey('context');
});

it('asks for the models that answer now when Settings or the server file still name the closed ones', function () {
    $log = [];
    fakeSoniox($log);
    app(SettingsRepository::class)->set('soniox.async_model', 'stt-async-v5');
    config(['echoledger.stt_fallback.soniox_model' => 'stt-rt-v5']);

    dispatch_sync(new TranscribeFinalJob(sonioxTranscript($this)->id));

    Http::assertSent(fn (HttpRequest $r): bool => $r->method() === 'POST' && str_ends_with($r->url(), '/v1/transcriptions') && $r['model'] === 'stt-async-v6');
    expect(SonioxFallback::model())->toBe('stt-rt-v6')->and(app(LiveTranslateBudget::class)->defaults()['model'])->toBe('stt-rt-v6');
});

it('gives an app that sends the key with the connection its key beside the first frame, never in it (2.0.0-ck)', function () {
    $this->freezeTime();
    $keys = 0;
    Http::fake(['api.soniox.com/v1/auth/temporary-api-key' => function () use (&$keys) {
        return Http::response(['api_key' => 'temp:key-'.(++$keys), 'expires_at' => now()->addMinutes(10)->toIso8601String()], 201);
    }]);

    $grant = app(SonioxDriver::class)->streamingGrant(new StreamingRequest(SttUseCase::LiveCaptions, ['me', 'client'], 16000, 'ur', ['Acme'], keyOnConnect: true))->toArray();

    foreach ($grant['grants'] as $i => $one) {
        expect($one)->toMatchArray(['protocol' => 'soniox_rt_header', 'api_key' => 'temp:key-'.($i + 1), 'ws_url' => 'wss://stt-rt.soniox.com/transcribe-websocket'])
            ->and($one['init_messages'])->toBe([[
                'model' => 'stt-rt-v6', 'audio_format' => 'pcm_s16le', 'sample_rate' => 16000, 'num_channels' => 1,
                'enable_endpoint_detection' => true, 'language_hints' => ['ur', 'en'], 'context' => ['terms' => ['Acme']],
            ]]);
    }
    expect(json_encode($grant))->not->toContain('soniox_test_key_1234567890');

    // An app before it: the key in the first frame, and no key field beside it.
    $older = app(SonioxDriver::class)->streamingGrant(new StreamingRequest(SttUseCase::Dictation, ['me'], 16000, 'en', []))->toArray()['grants'][0];
    expect($older['protocol'])->toBe('soniox_rt')->and($older)->not->toHaveKey('api_key')
        ->and($older['init_messages'][0]['api_key'])->toBe('temp:key-3');
});

it('names in every channel\'s grant the longest session the person has left, which the app ends there', function () {
    Http::fake(['api.soniox.com/v1/auth/temporary-api-key' => Http::response(['api_key' => 'temp:key', 'expires_at' => now()->addMinutes(1)->toIso8601String()], 201)]);

    $grant = app(SonioxDriver::class)->streamingGrant(new StreamingRequest(SttUseCase::LiveCaptions, ['me', 'client'], 16000, 'ur', [], maxSessionSeconds: 2100))->toArray();

    expect(array_column($grant['grants'], 'max_session_seconds'))->toBe([2100, 2100]);
    // Since 2.0.0-by Soniox itself ends each key's one stream there, whatever the app does.
    Http::assertSentCount(2);
    Http::assertSent(fn (HttpRequest $r) => $r['max_session_duration_seconds'] === 2100 && $r['single_use'] === true);
});

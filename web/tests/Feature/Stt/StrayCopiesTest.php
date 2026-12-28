<?php

declare(strict_types=1);

use App\Enums\SttProviderKey;
use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Jobs\EngineFallbackJob;
use App\Jobs\ProcessSttWebhookJob;
use App\Jobs\TranscribeFinalJob;
use App\Models\CaptureSession;
use App\Models\ProviderDeletion;
use App\Models\Transcript;
use App\Models\WebhookEvent;
use App\Services\CredentialVault;
use App\Services\ProviderCopyEraser;
use App\Stt\Drivers\AssemblyAiDriver;
use App\Stt\Drivers\ElevenLabsSignature;
use App\Stt\Drivers\SonioxDriver;
use App\Stt\LanguageRouter;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Api\Support\Fixtures;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

uses(InteractsWithDeviceApi::class);

/*
 * A copy a speech company keeps of a job we do not know it took: its answer to our start was lost or unreadable, so no
 * transcript names the job. Only the company's signed callback does, and then the copy is deleted
 * (App\Services\ProviderCopyEraser::settle and eraseStray).
 */

const STRAY_SECRET = 'whsec_stray_copies';

/** The company's signed callback about $job for the recording's transcript $rid. */
function strayCallback(SttProviderKey $company, string $rid, string $job, ?string $copyId = 'tr_1', array $extra = []): TestResponse
{
    $test = test();
    if ($company === SttProviderKey::ElevenLabs) {
        $body = (string) json_encode([
            'type' => 'speech_to_text_transcription',
            'data' => ['request_id' => $job, 'webhook_metadata' => ['transcript_id' => $rid], 'transcription' => [
                'transcription_id' => $copyId, 'language_code' => 'en',
                'words' => [['text' => 'Hello.', 'start' => 0.0, 'end' => 0.4, 'type' => 'word', 'logprob' => -0.1]],
            ]],
            ...$extra,
        ]);
        $headers = ['elevenlabs-signature' => ElevenLabsSignature::sign($body, STRAY_SECRET, now()->getTimestamp()), 'Content-Type' => 'application/json', 'Accept' => 'application/json'];

        return $test->call('POST', '/api/webhooks/stt/elevenlabs', [], [], [], $test->transformHeadersToServerVars($headers), $body);
    }

    return $company === SttProviderKey::Soniox
        ? $test->postJson("/api/webhooks/stt/soniox?rid={$rid}", ['id' => $job, 'status' => 'completed', ...$extra], [SonioxDriver::WEBHOOK_HEADER => SonioxDriver::webhookToken(STRAY_SECRET, $rid)])
        : $test->postJson("/api/webhooks/stt/assemblyai?rid={$rid}", ['transcript_id' => $job, 'status' => 'completed', ...$extra], [AssemblyAiDriver::WEBHOOK_HEADER => AssemblyAiDriver::webhookToken(STRAY_SECRET, $rid)]);
}

/** Where a company is asked to delete the copy of `job_1` (at ElevenLabs its copy `tr_1`). */
function strayAddress(SttProviderKey $company): string
{
    return match ($company) {
        SttProviderKey::AssemblyAi => '/v2/transcript/job_1',
        SttProviderKey::Soniox => '/v1/transcriptions/job_1',
        default => '/v1/speech-to-text/transcripts/tr_1',
    };
}

beforeEach(function () {
    Queue::fake();
    Sleep::fake();
    config(['app.url' => 'https://ledger.example.com']);
    foreach (['assemblyai', 'elevenlabs', 'soniox'] as $company) {
        app(CredentialVault::class)->put($company, 'api_key', "{$company}_test_key_1234567890");
        app(CredentialVault::class)->put($company, 'webhook_secret', STRAY_SECRET);
    }
    app(CredentialVault::class)->put('elevenlabs', 'webhook_id', 'wh_1');
    elevenLabsHearsCustomers();
    $this->deletes = [];
    Http::fake(function (HttpRequest $request) {
        if ($request->method() !== 'DELETE') {
            return ($this->other ?? fn () => Http::response([], 500))($request);
        }
        $this->deletes[] = (string) parse_url($request->url(), PHP_URL_PATH);

        return Http::response([], 200);
    });
    $this->transcript = fn (SttProviderKey $engine, TranscriptStatus $status, array $attributes = []): Transcript => CaptureSession::factory()->create()->transcripts()->create([
        'kind' => TranscriptKind::Final, 'provider' => $engine->value, 'status' => $status, 'language' => 'en', ...$attributes,
    ]);
    $this->queued = fn (): array => ProviderDeletion::query()->orderBy('id')->get()->map(fn (ProviderDeletion $row): array => [$row->provider, $row->provider_job_id, $row->provider_transcript_id])->all();
    // What stt:reconcile deletes once the queued copies are due.
    $this->clean = function (): array {
        $this->travel(ProviderCopyEraser::FIRST_RETRY_MINUTES)->minutes();
        $this->artisan('stt:reconcile')->assertSuccessful();

        return $this->deletes;
    };
});

$companies = fn (): array => ['AssemblyAI' => [SttProviderKey::AssemblyAi], 'ElevenLabs' => [SttProviderKey::ElevenLabs], 'Soniox' => [SttProviderKey::Soniox]];

describe('a job whose start was answered too late', function () use ($companies) {
    it('has its copy deleted when the callback comes after the next engine took the recording', function (SttProviderKey $company) {
        [$device] = $this->enroll();
        $session = $this->makeReadySession($device, Fixtures::audio(4000), ['language' => 'en', 'final_provider' => $company->value]);
        $transcript = $session->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => $company->value, 'status' => TranscriptStatus::Pending, 'language' => 'en']);
        // The upload is answered; the company takes the job, and its answer is lost.
        $this->other = fn (HttpRequest $request) => match (true) {
            str_ends_with($request->url(), '/v2/upload') => Http::response(['upload_url' => 'https://cdn.assemblyai.com/upload/abc']),
            str_ends_with($request->url(), '/v1/files') => Http::response(['id' => 'file_1'], 201),
            default => throw new ConnectionException('cURL error 28: Operation timed out'),
        };
        app()->call([new TranscribeFinalJob($transcript->id), 'handle']);
        expect($transcript->refresh()->provider_job_id)->toBeNull();
        (new EngineFallbackJob($transcript->id))->handle(app(LanguageRouter::class));
        $next = $transcript->refresh()->provider;
        expect($next)->not->toBe($company->value);
        $this->deletes = []; // Soniox: the uploaded file, whose id was known

        strayCallback($company, $transcript->id, 'job_1')->assertOk()->assertExactJson(['received' => true, 'ignored' => 'unknown transcript']);

        expect($this->deletes)->toBe([], 'a callback is answered at once')
            ->and(($this->clean)())->toBe([strayAddress($company)])
            ->and(ProviderDeletion::query()->count())->toBe(0)->and(WebhookEvent::query()->count())->toBe(0);
        // The next engine's transcript is as it was: nothing of its own is deleted.
        expect($transcript->refresh()->provider)->toBe($next)->and($transcript->provider_deleted_at)->toBeNull();
    })->with($companies);

    it('has its copy deleted when no other engine took over', function (SttProviderKey $company) {
        $transcript = ($this->transcript)($company, TranscriptStatus::Failed);

        strayCallback($company, $transcript->id, 'job_1')->assertOk();

        expect(($this->clean)())->toBe([strayAddress($company)])->and($transcript->refresh()->status)->toBe(TranscriptStatus::Failed)
            ->and(WebhookEvent::query()->sole()->payload)->toBeNull('the body can hold the words of the call');
    })->with($companies);

    it('has its copy deleted when the callback came before we gave up waiting for the answer', function (SttProviderKey $company) {
        $transcript = ($this->transcript)($company, TranscriptStatus::Processing);

        strayCallback($company, $transcript->id, 'job_1')->assertOk();
        expect(($this->queued)())->toBe([], 'the start may still be answered')->and(WebhookEvent::query()->sole()->processed_at)->toBeNull();
        $this->travel(20)->minutes();
        expect(($this->clean)())->toBe([]);

        $transcript->update(['provider' => 'groq', 'status' => TranscriptStatus::Completed]); // the next engine wrote it
        $this->travel(ProviderCopyEraser::EARLY_CALLBACK_MINUTES)->minutes();
        $this->artisan('stt:reconcile')->assertSuccessful();

        expect(($this->queued)())->toBe([[$company->value, 'job_1', null]])->and(($this->clean)())->toBe([strayAddress($company)])
            ->and(WebhookEvent::query()->sole()->status)->toBe('processed')->and(WebhookEvent::query()->sole()->payload)->toBeNull();
    })->with(['AssemblyAI' => [SttProviderKey::AssemblyAi], 'Soniox' => [SttProviderKey::Soniox]]);

    it('is found behind a callback whose recording still waits, and behind one that cannot be read', function () {
        $waiting = ($this->transcript)(SttProviderKey::AssemblyAi, TranscriptStatus::Submitted, ['provider_job_id' => 'job_7', 'submitted_at' => now()]);
        $given = ($this->transcript)(SttProviderKey::Soniox, TranscriptStatus::Completed);
        $event = fn (string $company, string $key, Transcript $transcript, array $payload): WebhookEvent => WebhookEvent::query()->create(['provider' => $company, 'idempotency_key' => $key,
            'transcript_id' => $transcript->id, 'status' => 'received', 'payload' => $payload]);
        $first = $event('assemblyai', 'k1', $waiting, ['transcript_id' => 'job_7', 'status' => 'completed']);
        DB::table('webhook_events')->where('id', $event('soniox', 'k2', $given, ['id' => 'job_8'])->id)->update(['payload' => 'not encrypted']);
        $event('assemblyai', 'k3', $given, ['transcript_id' => 'job_1', 'status' => 'completed']);
        $this->travel(ProviderCopyEraser::EARLY_CALLBACK_MINUTES + 1)->minutes();

        app(ProviderCopyEraser::class)->settleEarlyCallbacks();

        expect(($this->queued)())->toBe([['assemblyai', 'job_1', null]])->and($first->refresh()->processed_at)->toBeNull('its result is still wanted');
    });

    it('is not read into a recording that another engine has by the time the callback is worked on', function (?string $job) {
        $transcript = ($this->transcript)(SttProviderKey::ElevenLabs, TranscriptStatus::Processing);
        $event = WebhookEvent::query()->create(['provider' => 'elevenlabs', 'idempotency_key' => 'k1', 'transcript_id' => $transcript->id, 'status' => 'received', 'payload' => [
            'type' => 'speech_to_text_transcription', 'data' => ['request_id' => 'job_1', 'transcription' => ['transcription_id' => 'tr_1', 'words' => []]],
        ]]);
        $transcript->update(['provider' => 'soniox', 'status' => $status = $job === null ? TranscriptStatus::Processing : TranscriptStatus::Submitted, 'provider_job_id' => $job]);

        app()->call([new ProcessSttWebhookJob($event->id), 'handle']);

        expect($transcript->refresh()->status)->toBe($status)->and($transcript->provider_job_id)->toBe($job)
            ->and(($this->queued)())->toBe([['elevenlabs', 'job_1', 'tr_1']]);
    })->with(['its job is known' => ['job_2'], 'its start is not answered yet' => [null]]);
});

describe('a recording that is gone', function () use ($companies) {
    it('has the copy of a job deleted that its company names later', function (SttProviderKey $company) {
        $transcript = ($this->transcript)($company, TranscriptStatus::Processing);
        $transcript->captureSession->delete();

        strayCallback($company, $transcript->id, 'job_1')->assertOk()->assertJsonPath('ignored', 'unknown transcript');

        expect(($this->clean)())->toBe([strayAddress($company)]);
    })->with($companies);

    it('is no recording that waits for its job', function () {
        $transcript = ($this->transcript)(SttProviderKey::AssemblyAi, TranscriptStatus::Submitted, ['provider_job_id' => 'job_1', 'submitted_at' => now()]);
        $transcript->captureSession->delete();

        strayCallback(SttProviderKey::AssemblyAi, $transcript->id, 'job_1')->assertOk()->assertJsonPath('ignored', 'unknown transcript');

        expect(($this->queued)())->toBe([['assemblyai', 'job_1', null]]);
    });

    it('keeps one line per copy, and a callback sent again does not put its delete off', function () {
        $rid = (string) Str::ulid();
        strayCallback(SttProviderKey::AssemblyAi, $rid, 'job_1')->assertOk();
        $due = ProviderDeletion::query()->sole()->next_attempt_at;

        $this->travel(3)->minutes();
        strayCallback(SttProviderKey::AssemblyAi, $rid, 'job_1')->assertOk();
        expect(ProviderDeletion::query()->sole()->next_attempt_at->equalTo($due))->toBeTrue();

        // A delete that was refused and waits for hours is asked for sooner: the company has just said that it is done.
        ProviderDeletion::query()->sole()->update(['next_attempt_at' => now()->addHours(6), 'attempts' => 8]);
        strayCallback(SttProviderKey::AssemblyAi, $rid, 'job_1')->assertOk();
        expect(($this->clean)())->toBe(['/v2/transcript/job_1']);
    });
});

describe('what is never deleted', function () {
    it('leaves the job of another recording alone while that one waits for it', function (string $jobs) {
        $waiting = ($this->transcript)(SttProviderKey::Soniox, TranscriptStatus::Submitted, ['provider_job_id' => $jobs, 'submitted_at' => now()]);

        strayCallback(SttProviderKey::Soniox, (string) Str::ulid(), 'job_1')->assertOk();

        expect(($this->queued)())->toBe([])->and(($this->clean)())->toBe([])->and($waiting->refresh()->status)->toBe(TranscriptStatus::Submitted);
    })->with(['its only job' => ['job_1'], 'one of two channels' => ['job_0,job_1']]);

    it('leaves a job alone that another system started at ElevenLabs with the same webhook', function (string $ref) {
        strayCallback(SttProviderKey::ElevenLabs, $ref, 'job_1')->assertOk()->assertJsonPath('ignored', 'unknown transcript');

        expect(($this->queued)())->toBe([]);
    })->with(['none' => [''], 'not one of our ids' => ['invoice-reader-17']]);

    it('queues nothing for a job that failed at ElevenLabs', function () {
        strayCallback(SttProviderKey::ElevenLabs, (string) Str::ulid(), 'job_1', null, ['type' => 'webhook_error', 'error_message' => 'The audio file is silent.'])->assertOk();

        expect(($this->queued)())->toBe([]);
    });

    it('takes no address for an id', function (string $id) {
        strayCallback(SttProviderKey::AssemblyAi, (string) Str::ulid(), $id)->assertOk();

        expect(($this->queued)())->toBe([]);
    })->with(['..', '../../v2/account', 'http://169.254.169.254/x', 'job 1', "job_1\n", 'files/file_1', 'job_1,job_2']);

    it('needs the company\'s signature', function () {
        $this->postJson('/api/webhooks/stt/assemblyai?rid='.Str::ulid(), ['transcript_id' => 'job_1', 'status' => 'completed'], [AssemblyAiDriver::WEBHOOK_HEADER => 'made-up'])->assertUnauthorized();

        expect(($this->queued)())->toBe([]);
    });
});

describe('a second job of the same recording', function () {
    it('is answered 409 as before, and its copy is deleted while the first goes on', function () {
        $transcript = ($this->transcript)(SttProviderKey::AssemblyAi, TranscriptStatus::Submitted, ['provider_job_id' => 'job_2', 'submitted_at' => now()]);

        strayCallback(SttProviderKey::AssemblyAi, $transcript->id, 'job_1')->assertStatus(409);

        expect(($this->clean)())->toBe(['/v2/transcript/job_1'])->and($transcript->refresh()->status)->toBe(TranscriptStatus::Submitted)->and($transcript->provider_deleted_at)->toBeNull();
    });

    it('is deleted at Soniox too, where a recording of two channels has two jobs', function () {
        $transcript = ($this->transcript)(SttProviderKey::Soniox, TranscriptStatus::Submitted, ['provider_job_id' => 'job_2,job_3', 'provider_transcript_id' => 'file_2,file_3', 'submitted_at' => now()]);

        strayCallback(SttProviderKey::Soniox, $transcript->id, 'job_1')->assertOk();

        expect(($this->clean)())->toBe(['/v1/transcriptions/job_1'])->and($transcript->refresh()->status)->toBe(TranscriptStatus::Submitted);
    });

    it('does not write the transcript when it was given up for a run in another language', function () {
        $transcript = ($this->transcript)(SttProviderKey::ElevenLabs, TranscriptStatus::Processing, ['language' => 'ur']);
        app(ProviderCopyEraser::class)->schedule(SttProviderKey::ElevenLabs, 'job_1', null); // as every restart does

        strayCallback(SttProviderKey::ElevenLabs, $transcript->id, 'job_1')->assertOk();

        expect($transcript->refresh()->status)->toBe(TranscriptStatus::Processing)->and($transcript->text)->toBeNull()
            ->and(($this->clean)())->toBe(['/v1/speech-to-text/transcripts/tr_1']);
    });
});

describe('a copy whose id ElevenLabs tells us late', function () {
    it('is deleted once a callback names it, after its job was given up', function (?string $deletedAt) {
        $transcript = ($this->transcript)(SttProviderKey::ElevenLabs, TranscriptStatus::Failed, ['provider_job_id' => 'job_1', 'provider_deleted_at' => $deletedAt, 'submitted_at' => now()->subHours(7)]);
        if ($deletedAt === null) {
            expect(app(ProviderCopyEraser::class)->eraseAndMark($transcript))->toBeFalse()->and($transcript->refresh()->provider_deleted_at)->toBeNull();
        }

        strayCallback(SttProviderKey::ElevenLabs, $transcript->id, 'job_1')->assertOk();

        expect(($this->clean)())->toBe(['/v1/speech-to-text/transcripts/tr_1'])->and($transcript->refresh()->provider_deleted_at)->not->toBeNull()
            ->and($transcript->status)->toBe(TranscriptStatus::Failed)->and(ProviderDeletion::query()->count())->toBe(0);
    })->with(['nobody could ask' => [null], 'written as deleted by an earlier version' => ['2026-12-01 10:00:00']]);

    it('is deleted once a callback names it, when the answer to its start could not be read and the recording was given up', function (string $answer) {
        [$device] = $this->enroll();
        $session = $this->makeReadySession($device, Fixtures::audio(4000), ['language' => 'en', 'final_provider' => 'elevenlabs']);
        $transcript = $session->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'elevenlabs', 'status' => TranscriptStatus::Pending, 'language' => 'en']);
        $this->other = fn () => Http::response($answer);
        app()->call([new TranscribeFinalJob($transcript->id), 'handle']);
        // The next engine would take the recording at once (EngineFallbackJob); this server has no other.
        expect($transcript->refresh()->status)->toBe(TranscriptStatus::Failed);

        strayCallback(SttProviderKey::ElevenLabs, $transcript->id, 'job_1')->assertOk();

        expect(($this->clean)())->toBe(['/v1/speech-to-text/transcripts/tr_1'])->and(ProviderDeletion::query()->count())->toBe(0)
            ->and($transcript->refresh()->status)->toBe(TranscriptStatus::Failed)->and($transcript->text)->toBeNull();
    })->with(['nothing' => [''], 'cut off' => ['{"message": "Request acc'], 'no ids' => ['{"message": "Request accepted"}']]);

    it('is never written as deleted for a transcript without a job', function (?string $job) {
        $transcript = ($this->transcript)(SttProviderKey::ElevenLabs, TranscriptStatus::Failed, ['provider_job_id' => $job]);

        expect(app(ProviderCopyEraser::class)->eraseAndMark($transcript))->toBeFalse()->and($transcript->refresh()->provider_deleted_at)->toBeNull()->and($this->deletes)->toBe([]);
    })->with(['none' => [null], 'an empty one' => ['']]);
});

it('deletes the files too when Soniox names a job that was given up', function () {
    $transcript = ($this->transcript)(SttProviderKey::Soniox, TranscriptStatus::Failed, ['provider_job_id' => 'job_1', 'provider_transcript_id' => 'file_1', 'submitted_at' => now()->subHours(7)]);

    strayCallback(SttProviderKey::Soniox, $transcript->id, 'job_1')->assertOk();

    expect(($this->queued)())->toBe([['soniox', 'job_1', 'file_1']])->and(($this->clean)())->toBe(['/v1/transcriptions/job_1', '/v1/files/file_1'])
        ->and($transcript->refresh()->provider_deleted_at)->not->toBeNull();
});

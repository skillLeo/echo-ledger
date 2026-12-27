<?php

declare(strict_types=1);

use App\Enums\SessionStatus;
use App\Enums\TranscriptErrorCode;
use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Jobs\EngineFallbackJob;
use App\Jobs\TranscribeFinalJob;
use App\Models\UsageLedgerEntry;
use App\Services\CredentialVault;
use App\Services\ProviderCopyEraser;
use App\Stt\Drivers\ElevenLabsSignature;
use App\Stt\LanguageRouter;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Api\Support\Fixtures;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

uses(InteractsWithDeviceApi::class);

/*
 * A company's callback can be here before its answer to our start is: ElevenLabs' callback holds the whole result, so the
 * recording is written from it at once. The answer that comes after it must not open the finished transcript again.
 */

const LATE_ANSWER_SECRET = 'whsec_late_answer';

beforeEach(function () {
    Queue::fake();
    config(['app.url' => 'https://ledger.example.com']);
    foreach (['elevenlabs', 'soniox'] as $company) {
        app(CredentialVault::class)->put($company, 'api_key', "{$company}_test_key_1234567890");
    }
    app(CredentialVault::class)->put('elevenlabs', 'webhook_secret', LATE_ANSWER_SECRET);
    app(CredentialVault::class)->put('elevenlabs', 'webhook_id', 'wh_1');
    elevenLabsHearsCustomers();
    [$device] = $this->enroll();
    $session = $this->makeReadySession($device, Fixtures::audio(4000), ['language' => 'en', 'final_provider' => 'elevenlabs']);
    $this->transcript = $session->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'elevenlabs', 'status' => TranscriptStatus::Pending, 'language' => 'en']);
    $this->deletes = [];
    /** Starts the recording's job; $first runs at the company between our start and its answer, which can also be lost. */
    $this->start = function (?Closure $first, ?Closure $answer = null): void {
        Http::fake(function (HttpRequest $request) use ($first, $answer) {
            if ($request->method() === 'DELETE') {
                $this->deletes[] = (string) parse_url($request->url(), PHP_URL_PATH);

                return Http::response([], 200);
            }
            if ($request->method() !== 'POST') {
                return Http::response([], 404); // the copy is gone
            }
            $first?->__invoke();

            return $answer !== null ? $answer() : Http::response(['message' => 'Request accepted', 'request_id' => 'job_1', 'transcription_id' => 'tr_1']);
        });
        app()->call([new TranscribeFinalJob($this->transcript->id), 'handle']);
        $this->transcript->refresh();
    };
    $this->callback = function (array $body): void {
        $body = (string) json_encode(array_replace_recursive(['data' => ['request_id' => 'job_1', 'webhook_metadata' => ['transcript_id' => $this->transcript->id]]], $body));
        $headers = ['elevenlabs-signature' => ElevenLabsSignature::sign($body, LATE_ANSWER_SECRET, now()->getTimestamp()), 'Content-Type' => 'application/json', 'Accept' => 'application/json'];
        $this->call('POST', '/api/webhooks/stt/elevenlabs', [], [], [], $this->transformHeadersToServerVars($headers), $body)->assertOk();
    };
    /** The company's callback with the whole result. */
    $this->finish = function (): void {
        ($this->callback)(['type' => 'speech_to_text_transcription', 'data' => ['transcription' => ['transcription_id' => 'tr_1', 'language_code' => 'en',
            'words' => [['text' => 'Hello.', 'start' => 0.0, 'end' => 0.4, 'type' => 'word', 'logprob' => -0.1]]]]]);
        expect($this->transcript->fresh()->status)->toBe(TranscriptStatus::Completed);
    };
});

/** What our start can get instead of the company's answer, though the company took the job. */
dataset('lost answers', [
    'a time-out' => [fn () => throw new ConnectionException('cURL error 28: Operation timed out'), TranscriptErrorCode::ProviderUnreachable],
    'a 502 from its door' => [fn () => Http::response('Bad gateway', 502), TranscriptErrorCode::ProviderRejected],
    'an answer nobody can read' => [fn () => throw new RuntimeException('no JSON'), TranscriptErrorCode::Interrupted],
]);

it('leaves a transcript finished that the callback wrote before the start was answered', function () {
    ($this->start)($this->finish);
    expect($this->transcript->status)->toBe(TranscriptStatus::Completed);

    // Hours later it is still finished, and the company was asked to delete its copy.
    $this->travel(7)->hours();
    $this->artisan('stt:reconcile')->assertSuccessful();
    expect($this->transcript->refresh()->status)->toBe(TranscriptStatus::Completed)->and($this->transcript->text)->toBe('Speaker: Hello.')
        ->and($this->transcript->error_code)->toBeNull()->and(array_unique($this->deletes))->toBe(['/v1/speech-to-text/transcripts/tr_1']);
});

it('leaves a recording with the next engine when the callback said first that the job failed', function () {
    ($this->start)(function () {
        ($this->callback)(['type' => 'webhook_error', 'error_message' => 'The file could not be read.']);
        (new EngineFallbackJob($this->transcript->id))->handle(app(LanguageRouter::class));
    });

    expect($this->transcript->provider)->toBe('soniox')->and($this->transcript->status)->toBe(TranscriptStatus::Pending)->and($this->transcript->provider_job_id)->toBeNull();
    // It costs nothing, and nothing is counted.
    expect(UsageLedgerEntry::query()->count())->toBe(0);
    // The answer named a copy: it is asked for.
    $this->travel(ProviderCopyEraser::FIRST_RETRY_MINUTES)->minutes();
    app(ProviderCopyEraser::class)->retryDue();
    expect($this->deletes)->toBe(['/v1/speech-to-text/transcripts/tr_1']);
});

it('waits for the callback as before when the answer comes first', function () {
    ($this->start)(null);

    expect($this->transcript->status)->toBe(TranscriptStatus::Submitted)->and($this->transcript->provider_job_id)->toBe('job_1')
        ->and($this->transcript->provider_transcript_id)->toBe('tr_1')->and($this->transcript->submitted_at)->not->toBeNull()->and($this->deletes)->toBe([]);
});

it('leaves a transcript finished that the callback wrote when the answer to the start was lost', function (Closure $answer) {
    ($this->start)($this->finish, $answer);

    expect($this->transcript->status)->toBe(TranscriptStatus::Completed)->and($this->transcript->text)->toBe('Speaker: Hello.')
        ->and($this->transcript->error_code)->toBeNull()->and($this->transcript->captureSession->status)->not->toBe(SessionStatus::Failed);
    Queue::assertNotPushed(EngineFallbackJob::class);
})->with('lost answers');

it('fails and goes to the next engine as before when no callback came', function (Closure $answer, TranscriptErrorCode $code) {
    ($this->start)(null, $answer);

    expect($this->transcript->status)->toBe(TranscriptStatus::Failed)->and($this->transcript->error_code)->toBe($code->value)
        ->and($this->transcript->captureSession->status)->toBe(SessionStatus::Failed);
    Queue::assertPushed(EngineFallbackJob::class, 1);
})->with('lost answers');

it('leaves a later run of the same engine alone, whatever the first start is told', function (?Closure $answer) {
    // The callback's result made the recording run again (in another language, say), and that run has just begun.
    ($this->start)(function () {
        $now = $this->transcript->fresh();
        $now->update(['meta' => [...($now->meta ?? []), ...$now->earlierRuns()], 'attempts' => 1]);
    }, $answer);

    expect($this->transcript->status)->toBe(TranscriptStatus::Processing)->and($this->transcript->provider_job_id)->toBeNull();
    Queue::assertNotPushed(EngineFallbackJob::class);
    // The company works on the job it named, and nobody waits for it: its cost is counted, with no minutes of the plan.
    expect(UsageLedgerEntry::query()->get()->map(fn (UsageLedgerEntry $r): array => [$r->report_id, $r->billed_ms, $r->cost_usd > 0])->all())
        ->toBe($answer === null ? [["final/{$this->transcript->id}/job_1", 0, true]] : []);
})->with(['an answer' => [null], 'none' => [fn () => throw new ConnectionException('cURL error 28: Operation timed out')]]);

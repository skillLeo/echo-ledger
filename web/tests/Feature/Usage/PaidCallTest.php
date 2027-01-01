<?php

declare(strict_types=1);

use Anthropic\Client;
use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APIException;
use Anthropic\Core\Exceptions\InternalServerException;
use Anthropic\Core\Exceptions\RateLimitException;
use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Models\CaptureSession;
use App\Models\UsageLedgerEntry;
use App\Services\ClientAi\ClaudeClientAi;
use App\Services\CredentialVault;
use App\Services\Titles\ClaudeTitleWriter;
use App\Services\Titles\TitleWriter;
use App\Services\TranscriptStore;
use App\Services\Usage\PaidCall;
use App\Stt\Data\NormalizedTranscript;
use App\Stt\Data\Segment;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Sleep;
use Psr\Http\Message\RequestInterface;
use Tests\Feature\Api\Support\Fixtures;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

uses(InteractsWithDeviceApi::class);

/*
 * A background model call is sent once (PaidCall): a request that timed out may already be billed, so it is never sent
 * again by itself, and it is counted at its worst case for the person the job pays for. Only what the provider turned
 * away unworked (429, 529, no connection) is sent again.
 */

/**
 * The provider's side, one step per request: an HTTP status, 'ok' (an answer), 'timeout' (no answer after sending) or
 * 'refused' (no connection made). Every request that reaches it is kept in `sent`.
 */
final class ScriptedAnthropic
{
    /** @var list<RequestInterface> */
    public array $sent = [];

    /** How many seconds it takes for each step. */
    public int $takes = 0;

    /** @param  list<int|string>  $steps */
    public function __construct(public array $steps, private readonly string $text = '{"title":"Laptop sizes"}') {}

    public function client(string $key): Client
    {
        return new Client(apiKey: $key, requestOptions: ['middleware' => [function (RequestInterface $request): Response {
            $this->sent[] = $request;
            $step = array_shift($this->steps) ?? 'ok';
            test()->travel($this->takes)->seconds();

            return match ($step) {
                'timeout' => throw new NetworkTimeoutException('Operation timed out', $request),
                'refused' => throw new ConnectException('Connection refused', $request),
                'ok' => new Response(200, ['Content-Type' => 'application/json'], (string) json_encode([
                    'id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-haiku-5-5', 'stop_reason' => 'end_turn',
                    'stop_sequence' => null, 'content' => [['type' => 'text', 'text' => $this->text]],
                    'usage' => ['input_tokens' => 300, 'output_tokens' => 20, 'cache_read_input_tokens' => 0, 'cache_creation_input_tokens' => 0],
                ])),
                default => new Response((int) $step, ['Content-Type' => 'application/json', 'Retry-After' => '1'], (string) json_encode([
                    'type' => 'error', 'error' => ['type' => 'overloaded_error', 'message' => 'Busy'],
                ])),
            };
        }]]);
    }
}

/** The real title writer, with Anthropic played by [$provider]. */
function scriptedTitleWriter(ScriptedAnthropic $provider): ClaudeTitleWriter
{
    return new class(app(CredentialVault::class), $provider) extends ClaudeTitleWriter
    {
        public function __construct(CredentialVault $vault, private readonly ScriptedAnthropic $provider)
        {
            parent::__construct($vault);
        }

        protected function client(string $key): Client
        {
            return $this->provider->client($key);
        }
    };
}

/** A finished voice note with no title, so its automatic title is asked for (on the queue, run at once in tests). */
function untitledVoiceNote(object $test): CaptureSession
{
    $session = $test->makeReadySession($test->device, Fixtures::audio(4000), ['source_app' => 'voice_note', 'language' => 'en']);
    $transcript = $session->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'groq', 'status' => TranscriptStatus::Processing, 'language' => 'en']);
    app(TranscriptStore::class)->complete($transcript, new NormalizedTranscript('Me: Which laptop, 16 or 32 GB?', [new Segment(1, 'Me', 0, 4000, 'Which laptop, 16 or 32 GB?')], 'en'));

    return $session->refresh();
}

/** @return list<UsageLedgerEntry> */
function lostTries(): array
{
    return UsageLedgerEntry::query()->withoutGlobalScopes()->where('report_id', 'like', 'lost/%')->get()->all();
}

beforeEach(function () {
    [$this->device, $this->token] = $this->enroll(platform: 'android');
    $this->asToken($this->token);
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
    Sleep::fake();
});

it('sends a timed-out request once and bills that try, at its worst case, to the recording\'s owner', function () {
    $provider = new ScriptedAnthropic(['timeout']);
    app()->instance(TitleWriter::class, scriptedTitleWriter($provider));

    $session = untitledVoiceNote($this);

    // Before, the SDK sent it 3 times; the job's own way out (the first words) still names the recording.
    expect($provider->sent)->toHaveCount(1)
        ->and($session->title)->toBe('Which laptop, 16 or 32 GB');
    $lost = lostTries();
    expect($lost)->toHaveCount(1)
        ->and($lost[0]->only(['user_id', 'workspace_id', 'capture_session_id', 'use_case', 'provider', 'model', 'output_tokens', 'billable']))->toBe([
            'user_id' => $session->user_id, 'workspace_id' => $session->workspace_id, 'capture_session_id' => $session->id,
            'use_case' => 'auto_title', 'provider' => 'claude', 'model' => 'claude-haiku-5-5', 'output_tokens' => ClaudeTitleWriter::MAX_OUTPUT, 'billable' => true,
        ])
        ->and($lost[0]->input_tokens)->toBeGreaterThan(0)
        ->and((float) $lost[0]->cost_usd)->toBeGreaterThan(0.0);
    Sleep::assertNeverSlept();
});

it('counts every try of a job that is run again after a timeout', function () {
    $provider = new ScriptedAnthropic(['timeout', 'timeout']);
    $writer = scriptedTitleWriter($provider);

    foreach ([1, 2] as $try) {
        expect(fn () => PaidCall::forPayer($this->device->user_id, $this->device->workspace_id, null, null, fn () => $writer->title('Which laptop?', 'en')))
            ->toThrow(APIConnectionException::class);
    }

    expect($provider->sent)->toHaveCount(2)->and(lostTries())->toHaveCount(2);
});

it('sends again only what the provider turned away unworked: 429, 529 and no connection', function () {
    $provider = new ScriptedAnthropic([429, 529]);
    $writer = scriptedTitleWriter($provider);

    $answer = PaidCall::forPayer($this->device->user_id, $this->device->workspace_id, null, null, fn () => $writer->title('Which laptop?', 'en'));

    expect($answer['title'])->toBe('Laptop sizes')->and($provider->sent)->toHaveCount(3)->and(lostTries())->toBe([]);
    Sleep::assertSleptTimes(2);

    $refused = new ScriptedAnthropic(['refused']);
    expect(scriptedTitleWriter($refused)->title('Which laptop?', 'en')['title'])->toBe('Laptop sizes')
        ->and($refused->sent)->toHaveCount(2);
});

it('stops after two more tries, and never sends a server error again or bills it', function () {
    $busy = new ScriptedAnthropic([429, 429, 429, 'ok']);
    expect(fn () => PaidCall::forPayer($this->device->user_id, $this->device->workspace_id, null, null, fn () => scriptedTitleWriter($busy)->title('Hi', 'en')))
        ->toThrow(RateLimitException::class);
    expect($busy->sent)->toHaveCount(PaidCall::RETRIES + 1);

    $broken = new ScriptedAnthropic([500, 'ok']);
    expect(fn () => PaidCall::forPayer($this->device->user_id, $this->device->workspace_id, null, null, fn () => scriptedTitleWriter($broken)->title('Hi', 'en')))
        ->toThrow(InternalServerException::class);
    expect($broken->sent)->toHaveCount(1)->and(lostTries())->toBe([]);
});

it('sends nothing again once the time is over that a job has besides one question', function (int|string $step, int $takes, int $tries) {
    Sleep::fake(syncWithCarbon: true);
    $this->freezeTime();
    $provider = new ScriptedAnthropic(array_fill(0, 3, $step));
    $provider->takes = $takes;
    $began = now();

    expect(fn () => scriptedTitleWriter($provider)->title('Hi', 'en'))->toThrow(APIException::class);
    // Each question may take its whole time, and all of them together one question and what the jobs leave for it.
    expect($provider->sent)->toHaveCount($tries)->and($began->diffInSeconds(now()))->toBeLessThanOrEqual(PaidCall::AGAIN_SECONDS + $takes);
})->with([
    'no room, said at once' => [529, 0, 3], 'said soon' => [429, 3, 3], 'said late' => [529, 20, 2], 'said nearly at the limit' => [429, 59, 1],
    'no connection within its ten seconds' => ['refused', 10, 3],
]);

it('bills nobody for a timeout outside a paying job, and still sends it once', function () {
    $provider = new ScriptedAnthropic(['timeout', 'ok']);

    expect(fn () => scriptedTitleWriter($provider)->title('Hi', 'en'))->toThrow(APIConnectionException::class);

    expect($provider->sent)->toHaveCount(1)->and(lostTries())->toBe([]);
});

it('bills a lost project AI try as that purpose, so it counts against the project credits', function () {
    $provider = new ScriptedAnthropic(['timeout']);
    $ai = new class(app(CredentialVault::class), $provider) extends ClaudeClientAi
    {
        public function __construct(CredentialVault $vault, private readonly ScriptedAnthropic $provider)
        {
            parent::__construct($vault);
        }

        protected function client(string $key): Client
        {
            return $this->provider->client($key);
        }
    };

    expect(fn () => PaidCall::forPayer($this->device->user_id, $this->device->workspace_id, null, null, fn () => $ai->suggestFixes('Acme', ['Kubernetes'], ['We run Cooper Nettis'])))
        ->toThrow(RuntimeException::class, ClaudeClientAi::UNAVAILABLE);

    $lost = lostTries();
    expect($provider->sent)->toHaveCount(1)->and($lost)->toHaveCount(1)
        ->and($lost[0]->use_case)->toBe('client_fixes')->and($lost[0]->output_tokens)->toBe(ClaudeClientAi::MAX_OUTPUT['fixes'])
        ->and($lost[0]->model)->toBe(ClaudeClientAi::MODEL);
});

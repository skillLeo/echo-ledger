<?php

declare(strict_types=1);

use Anthropic\Core\Exceptions\APIStatusException;
use Anthropic\Core\Exceptions\RateLimitException;
use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Jobs\TranscribeFinalJob;
use App\Services\Assist\ClaudeAssistAskAi;
use App\Services\Assist\ClaudeAssistPrepAi;
use App\Services\Assist\ClaudeAssistReportAi;
use App\Services\Assist\Http\Ai\AnthropicModels;
use App\Services\Assist\Http\Ai\ModelFailure;
use App\Services\Assist\Http\Ai\ModelRequest;
use App\Services\Assist\Http\Prompt\Prompt;
use App\Services\ChunkedUploadService;
use App\Services\ClientAi\ClaudeClientAi;
use App\Services\CredentialVault;
use App\Services\Madad\CompanyRoom;
use App\Services\Madad\EngineKeys;
use App\Services\Screens\ClaudeScreenDescriber;
use App\Services\SettingsRepository;
use App\Services\Titles\ClaudeTitleWriter;
use App\Services\TranscriptStore;
use App\Services\Views\ClaudeTranscriptConverter;
use App\Stt\Audio\AudioPrep;
use App\Stt\SttManager;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Tests\Feature\Api\Support\Fixtures;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

/*
| The room of calls at a company (App\Services\Madad\CompanyRoom): under half of what the company allows, and nothing at all
| while it tells the server itself "too many". The customers' transcripts come first.
*/

require_once dirname(__DIR__).'/Assist/Support/assist_helpers.php';
require_once __DIR__.'/Support/madad_routes.php';
require_once __DIR__.'/Support/call_tickets.php';

uses(InteractsWithDeviceApi::class);

/** Claude's side, below the company's own SDK: every request gets [$status], with a wait of four minutes. */
function claudeAnswers(int $status): ClientInterface
{
    return new class($status) implements ClientInterface
    {
        public function __construct(private readonly int $status) {}

        public function sendRequest(RequestInterface $request): ResponseInterface
        {
            return new Response($this->status, ['Content-Type' => 'application/json', 'Retry-After' => '240'], '{"type":"error","error":{"type":"rate_limit_error","message":"Slow down."}}');
        }
    };
}

/** One request of [$caller], one of the server's own classes that ask Claude, with its real client. */
function askClaude(string $caller, int $status): void
{
    (new ReflectionMethod($caller, 'client'))->invoke(app($caller), 'sk-ant-test-0123456789')->beta->messages->create(
        maxTokens: 10, messages: [['role' => 'user', 'content' => 'Hi']], model: 'claude-haiku-5-5',
        requestOptions: ['transporter' => claudeAnswers($status), 'maxRetries' => 0],
    );
}

dataset('who asks Claude', [
    'titles' => ClaudeTitleWriter::class, 'views' => ClaudeTranscriptConverter::class, 'screens' => ClaudeScreenDescriber::class, 'projects' => ClaudeClientAi::class,
    'questions' => ClaudeAssistAskAi::class, 'prep' => ClaudeAssistPrepAi::class, 'reports' => ClaudeAssistReportAi::class,
]);

beforeEach(function (): void {
    config(['madad.open' => true]);
    $this->freezeSecond();
    $this->waits = fn (string $company): int => app(CompanyRoom::class)->of($company)['wait_seconds'];
});

it('keeps all relays together under half of each limit', function (int $relays): void {
    config(['madad.MA-14a.relays' => $relays]);
    foreach (config('madad.MA-14a.limits') as $company => $limits) {
        $room = app(CompanyRoom::class)->of($company);
        foreach (['at_once', 'streams', 'a_minute', 'a_day'] as $limit) {
            isset($limits[$limit])
                ? expect($room[$limit] * $relays * 2)->toBeLessThan($limits[$limit])->and($room[$limit])->toBe(intdiv($limits[$limit] - 1, 2 * $relays))
                : expect($room[$limit])->toBeNull();
        }
    }
})->with([1, 2, 3]);

it('names no number for a company nobody read a limit of', function (): void {
    expect(app(CompanyRoom::class)->of('gemini'))->toBe(['at_once' => null, 'streams' => null, 'a_minute' => null, 'a_day' => null, 'wait_seconds' => 0]);
});

it('waits after a 429 of the server\'s own request, only at that company', function (string $url, string $company): void {
    app(CredentialVault::class)->put('groq', 'api_key', 'our-own-key-at-groq-0001');
    Http::fake(['*' => Http::response(['error' => 'slow down'], 429, ['retry-after' => '300'])]);
    Http::withToken('our-own-key-at-groq-0001')->post($url, ['x' => 1]);

    foreach (array_keys(EngineKeys::COMPANIES) as $one) {
        expect(($this->waits)($one))->toBe($one === $company ? 300 : 0, $one);
    }
})->with([
    ['https://api.soniox.com/v1/files', 'soniox'], ['https://api.eu.soniox.com/v1/files', 'soniox'], ['https://api.groq.com/openai/v1/audio/transcriptions', 'groq'],
    ['https://api.elevenlabs.io/v1/speech-to-text', 'elevenlabs'], ['https://api.eu.assemblyai.com/v2/upload', 'assemblyai'],
    ['https://generativelanguage.googleapis.com/v1beta/models', 'gemini'], ['https://southeastasia.api.cognitive.microsoft.com/speechtotext', 'azure_mai'],
    ['https://api.openai.com/v1/audio/transcriptions', 'openai'], ['https://api.echonova.ai/v1/x', 'echonova'], ['https://api.munsit.com/api/v1/x', 'munsit'],
    ['https://api.anthropic.com/v1/messages', 'anthropic'], ['https://echoledger.cognitiveservices.azure.com/speechtotext', 'azure_mai'],
    'another address of Google' => ['https://oauth2.googleapis.com/token', ''],
    'only looks like it' => ['https://api.soniox.com.example.org/v1', ''],
    'ends with the same letters' => ['https://notgroq.com/v1', ''],
]);

it('waits after a 429 of Claude, which is asked through the company\'s own SDK, and the caller hears it as before', function (string $caller): void {
    expect(fn () => askClaude($caller, 529))->toThrow(APIStatusException::class);
    expect(($this->waits)('anthropic'))->toBe(0);

    expect(fn () => askClaude($caller, 429))->toThrow(RateLimitException::class, 'Slow down.');
    foreach (array_keys(EngineKeys::COMPANIES) as $one) {
        expect(($this->waits)($one))->toBe($one === 'anthropic' ? 240 : 0, $one);
    }
})->with('who asks Claude');

it('waits after a 429 of an answer that is streamed', function (): void {
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-0123456789');
    $request = new ModelRequest('claude-haiku-5-5', 'anthropic', new Prompt([['role' => 'user', 'kind' => 'now', 'text' => 'Hi', 'cache' => false]]), 10, [], 2.5, 10.0);

    expect(fn () => iterator_to_array((new AnthropicModels(app(CredentialVault::class), claudeAnswers(429)))->stream($request), false))
        ->toThrow(fn (ModelFailure $e) => expect($e->reason)->toBe(ModelFailure::RATE_LIMITED));
    expect(($this->waits)('anthropic'))->toBe(240);
});

it('hears every client of Claude there is, also one that is new', function (): void {
    $made = [];
    foreach (File::allFiles(app_path()) as $file) {
        preg_match_all('/new Client\(apiKey:.*/', $file->getContents(), $found);
        array_push($made, ...$found[0]);
    }

    // One place makes them all (AiClient). EveryQuestionEndsTest sees one that is made anywhere else, however it is written.
    expect($made)->toHaveCount(1)->and($made[0])->toContain('CompanyRoom::listener()');
});

it('does not wait after any other answer', function (int $status): void {
    Http::fake(['*' => Http::response([], $status, ['retry-after' => '300'])]);
    Http::get('https://api.soniox.com/v1/files');

    expect(($this->waits)('soniox'))->toBe(0);
})->with([200, 400, 401, 402, 500, 503]);

it('waits at least 60 seconds, at most a day, and a shorter wait never ends a longer one', function (): void {
    $room = app(CompanyRoom::class);
    $room->busy('soniox', null);
    expect(($this->waits)('soniox'))->toBe(60);
    $room->busy('soniox', 600);
    $room->busy('soniox', 5);
    expect(($this->waits)('soniox'))->toBe(600);
    $this->travel(599)->seconds();
    expect(($this->waits)('soniox'))->toBe(1);
    $this->travel(1)->seconds();
    expect(($this->waits)('soniox'))->toBe(0);
    $room->busy('soniox', 10 * 86_400);
    expect(($this->waits)('soniox'))->toBe(86_400);
});

it('hears nothing of a key a customer brought along, nor while the door is shut', function (): void {
    app(CredentialVault::class)->put('groq', 'api_key', 'our-own-key-at-groq-0001');
    Http::fake(['*' => Http::response([], 429)]);

    Http::withToken('a-key-of-a-customer-0002')->post('https://api.groq.com/openai/v1/audio/transcriptions');
    expect(($this->waits)('groq'))->toBe(0);

    config(['madad.open' => false]);
    Http::withToken('our-own-key-at-groq-0001')->post('https://api.groq.com/openai/v1/audio/transcriptions');
    expect(fn () => askClaude(ClaudeTitleWriter::class, 429))->toThrow(RateLimitException::class);
    config(['madad.open' => true]);
    expect(($this->waits)('groq'))->toBe(0)->and(($this->waits)('anthropic'))->toBe(0);

    Http::withToken('our-own-key-at-groq-0001')->post('https://api.groq.com/openai/v1/audio/transcriptions');
    expect(($this->waits)('groq'))->toBe(60);
});

it('is never in the way of the server\'s own request', function (): void {
    Http::fake(['*' => Http::response(['error' => 'slow down'], 429)]);
    Cache::shouldReceive('get')->andThrow(new RuntimeException('The cache is away.'));

    expect(Http::get('https://api.soniox.com/v1/files')->status())->toBe(429);
    expect(fn () => askClaude(ClaudeTitleWriter::class, 429))->toThrow(RateLimitException::class, 'Slow down.');
});

it('lets a customer\'s transcript wait and go through as today, and tells the relay to wait at this company only', function (): void {
    Queue::fake();
    assistRelaySetUp();
    madadOpen(base_path('routes/madad'));
    callTicketsSetUp();
    [$device] = $this->enroll(platform: 'android');
    app(CredentialVault::class)->put('groq', 'api_key', 'our-own-key-at-groq-0001');
    app(SettingsRepository::class)->set('routing.final', ['ur' => ['groq'], 'auto' => ['groq'], 'en' => ['groq']]);
    // No ffmpeg: Groq gets the whole file in one request.
    app()->instance(AudioPrep::class, new class(app(SettingsRepository::class)) extends AudioPrep
    {
        public function available(): bool
        {
            return false;
        }
    });
    $heard = 'آپ کل کی meeting reschedule کر دیں';
    Http::fakeSequence('api.groq.com/*')
        ->push(['error' => ['message' => 'Rate limit reached', 'code' => 'rate_limit_exceeded']], 429, ['retry-after' => '90'])
        ->push(['task' => 'transcribe', 'language' => 'urdu', 'text' => $heard, 'words' => [],
            'segments' => [['id' => 0, 'start' => 1.0, 'end' => 3.5, 'text' => $heard, 'avg_logprob' => -0.2, 'compression_ratio' => 1.3, 'no_speech_prob' => 0.01]]]);
    $session = $this->makeReadySession($device, Fixtures::audio(4000), ['language' => 'ur', 'final_provider' => 'groq']);
    $transcript = $session->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'groq', 'status' => TranscriptStatus::Pending, 'language' => 'ur',
        'meta' => ['route' => ['used' => 'groq', 'wanted' => 'groq', 'language' => 'ur', 'fallback' => false]]]);
    $run = function (?string $token = null) use ($transcript): void {
        (new TranscribeFinalJob($transcript->id, $token))->handle(app(SttManager::class), app(ChunkedUploadService::class), app(TranscriptStore::class));
        $transcript->refresh();
    };
    $waits = fn (): array => array_map(fn (array $room): int => $room['wait_seconds'], callQuestion('GET', '/api/internal/madad/engines')->assertOk()->json('companies'));
    expect($waits())->toBe(['azure_mai' => 0, 'groq' => 0, 'gemini' => 0, 'anthropic' => 0]);

    $run();
    expect($transcript->status)->toBe(TranscriptStatus::Pending)->and($transcript->meta['route']['retry_reason'])->toBe('rate_limited')
        ->and($waits())->toBe(['azure_mai' => 0, 'groq' => 90, 'gemini' => 0, 'anthropic' => 0]);

    $this->travel(90)->seconds();
    $run(Queue::pushed(TranscribeFinalJob::class, fn (TranscribeFinalJob $job): bool => $job->retryToken !== null)->last()->retryToken);
    expect($transcript->status)->toBe(TranscriptStatus::Completed)->and($waits())->toBe(['azure_mai' => 0, 'groq' => 0, 'gemini' => 0, 'anthropic' => 0]);
});

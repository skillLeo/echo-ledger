<?php

declare(strict_types=1);

use Anthropic\Client as AnthropicClient;
use App\Models\CaptureSession;
use App\Models\Device;
use App\Services\ClientAi\ClaudeClientAi;
use App\Services\ClientAi\ClientAi;
use App\Services\CredentialVault;
use App\Services\InterfaceFlags;
use App\Services\Titles\ClaudeTitleWriter;
use App\Services\Titles\TitleWriter;
use App\Services\Views\ClaudeTranscriptConverter;
use App\Services\Views\TranscriptConverter;
use App\Stt\Audio\AudioPrep;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use Psr\Http\Message\RequestInterface;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Feature\Api\Support\Fixtures;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

use function Pest\Laravel\partialMock;

/*
| What NothingChangesTest writes down of the server while every switch of Madad is off. Only classes that the server had
| before Madad are named here: the same two files also run on a server without it, and tools/compare-answers.php says where
| the two differ.
*/

/** Every switch of Madad. All others are on for everyone here, as after the launch. */
const MADAD_SWITCHES = ['gt_captions', 'gt_doubt', 'gt_voice', 'gt_read_only', 'md_window', 'md_ear2', 'md_check', 'md_people', 'md_agreed', 'md_page', 'md_sign', 'gt_numbers', 'md_ear2_me', 'md_every_line', 'madad_trial'];

/** The companies' answers, made up: what the server asked them stands in [asked]. */
final class PretendCompanies
{
    /** @var list<array{string, mixed}> what was asked, in order: [method and address, body] */
    public static array $asked = [];

    /** The job as the engine got it: where it says that it is done, and with which header. */
    public static ?stdClass $job = null;

    public static function listen(): void
    {
        [self::$asked, self::$job] = [[], null];
        Http::fake(function (Request $request) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            $isSound = str_contains(implode($request->header('Content-Type')), 'octet-stream') || str_contains($path, '/upload');
            if ($request->method() === 'POST' && $path === '/v2/transcript') {
                self::$job = json_decode($request->body());
            }
            self::$asked[] = [$request->method().' '.$request->url(), $isSound ? 'sound' : plainAnswer(json_decode($request->body()) ?? $request->body())];

            return match (true) {
                $path === '/v3/token' => Http::response(['token' => 'tmp_stream_token', 'expires_in_seconds' => 60]),
                $path === '/v2/upload' => Http::response(['upload_url' => 'https://cdn.assemblyai.com/upload/abc']),
                $request->method() === 'POST' && $path === '/v2/transcript' => Http::response(['id' => 'job_1', 'status' => 'queued']),
                str_starts_with($path, '/v2/transcript/') => Http::response($request->method() === 'DELETE' ? ['id' => 'job_1', 'status' => 'deleted'] : self::heard()),
                default => Http::response(['error' => 'not in this test'], 404),
            };
        });
        app()->bind(ClientAi::class, PretendClientAi::class);
        app()->bind(TranscriptConverter::class, PretendConverter::class);
        app()->bind(TitleWriter::class, PretendTitleWriter::class);
    }

    /** What the engine heard: a price, a day, and a name with a digit. */
    private static function heard(): array
    {
        $line = fn (string $channel, int $start, string $text): array => ['channel' => $channel, 'start' => $start, 'end' => $start + 2_000, 'text' => $text, 'confidence' => 0.98, 'words' => []];

        return ['id' => 'job_1', 'status' => 'completed', 'audio_channels' => 2, 'language_code' => 'en', 'audio_duration' => 60, 'utterances' => [
            $line('1', 0, 'Hello, this is about the website for Studio 54.'),
            $line('2', 3_000, 'The price is fifteen thousand rupees.'),
            $line('1', 6_000, 'Good, we launch on 5 November.'),
            $line('2', 9_000, 'I will send the pictures to 10Pearls tomorrow.'),
        ]];
    }

    /** The AI's client, with only the network played. It gets one number wrong wherever it writes. */
    public static function client(): AnthropicClient
    {
        return new AnthropicClient(apiKey: 'sk-ant-test-1234567890', requestOptions: ['middleware' => [static function (RequestInterface $request): PsrResponse {
            $body = json_decode((string) $request->getBody());
            self::$asked[] = [$request->getMethod().' '.$request->getUri(), plainAnswer($body)];
            $wants = array_keys((array) ($body->output_config->format->schema->properties ?? []));
            $json = match (true) {
                in_array('lines', $wants, true) => ['lines' => array_map(static fn (object $line): array => ['index' => $line->index, 'misheard' => [],
                    'roman' => $line->text, 'english' => $line->text, 'urdu' => str_contains($line->text, 'price') ? 'قیمت 50,000 روپے ہے' : 'یہ ایک جملہ ہے'],
                    json_decode($body->messages[0]->content)->lines)],
                in_array('title', $wants, true) => ['title' => 'Website for the studio'],
                in_array('asked_for', $wants, true) => ['asked_for' => [['text' => 'A website', 'lines' => [0], 'verify' => false]], 'changes' => [], 'new_items' => [],
                    'decisions' => [['text' => 'Launch on 15 November', 'lines' => [2], 'verify' => false]], 'to_confirm' => [['text' => 'The pictures', 'lines' => [3], 'verify' => true]],
                    'numbers' => [['text' => '15,000 rupees', 'lines' => [1], 'verify' => false]], 'my_actions' => []],
                in_array('goal', $wants, true) => ['goal' => 'A website', 'scope' => [], 'constraints' => [], 'deadlines' => ['Launch on 25 November'], 'budget' => ['25,000 rupees'], 'people' => [], 'glossary' => []],
                in_array('fixes', $wants, true) => ['fixes' => []],
                default => null,
            };
            $text = $json === null ? 'The price is 25,000 rupees.' : json_encode($json, JSON_UNESCAPED_UNICODE);

            return new PsrResponse(200, ['Content-Type' => 'application/json'], (string) json_encode(['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => $body->model,
                'stop_reason' => 'end_turn', 'stop_sequence' => null, 'content' => [['type' => 'text', 'text' => $text, 'citations' => null]],
                'usage' => ['input_tokens' => 100, 'output_tokens' => 20, 'cache_read_input_tokens' => 0, 'cache_creation_input_tokens' => 0]]));
        }]]);
    }
}

final class PretendClientAi extends ClaudeClientAi
{
    protected function client(string $key): AnthropicClient
    {
        return PretendCompanies::client();
    }
}

final class PretendConverter extends ClaudeTranscriptConverter
{
    protected function client(string $key): AnthropicClient
    {
        return PretendCompanies::client();
    }
}

final class PretendTitleWriter extends ClaudeTitleWriter
{
    protected function client(string $key): AnthropicClient
    {
        return PretendCompanies::client();
    }
}

/** An answer without what differs in every run: ids, tokens, signatures, sizes of sealed text. Empty lists and objects stay apart. */
function plainAnswer(mixed $value): mixed
{
    if ($value instanceof stdClass) {
        $fields = get_object_vars($value);

        return $fields === [] ? 'an empty object' : [...array_map(plainAnswer(...), $fields), ...array_fill_keys(array_keys(array_intersect_key($fields, ['disk_free_bytes' => 0])), 'OF THIS COMPUTER')];
    }
    if (is_array($value)) {
        return array_map(plainAnswer(...), $value);
    }

    return is_string($value) ? (string) preg_replace(
        ['/\b0[0-7][0-9A-HJKMNP-TV-Z]{24}\b/i', '/\b[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}\b/i', '~(?<![\w/+-])[\w/+-]{40,}={0,2}~', '/(expires(?:=|%3D))\d+/i', '/\b\d+\|RANDOM/'],
        ['ULID', 'UUID', 'RANDOM', '$1TIME', 'RANDOM'], $value) : $value;
}

/** The shape of an answer: its keys, and what kind of value each has. */
function shapeOfAnswer(mixed $value): mixed
{
    if (is_array($value) && $value !== []) {
        if (! array_is_list($value)) {
            ksort($value);

            return array_map(shapeOfAnswer(...), $value);
        }

        // The elements of a list together: every shape there is, once.
        return ['each' => array_values(array_unique(array_map(shapeOfAnswer(...), $value), SORT_REGULAR))];
    }

    return match (true) {
        $value === [] => 'an empty list',
        $value === null => 'nothing',
        is_bool($value) => 'yes or no',
        is_int($value), is_float($value) => 'a number',
        in_array($value, ['an empty object'], true) => $value,
        default => 'text',
    };
}

/** The server as it starts, or as after the launch: every flag but Madad's on for everyone. */
function standsAs(bool $launched): void
{
    if (! $launched) {
        flagsOnRun() && test()->markTestSkipped(FLAGS_ON_RUN);

        return;
    }
    foreach (array_diff(InterfaceFlags::all(), MADAD_SWITCHES) as $flag) {
        app(InterfaceFlags::class)->set($flag, true, 0, [], [], 'everyone');
    }
}

/**
 * One call from its start to its notes, as an app of today makes it, and what came of it: each answer, how many questions
 * to the database it took, what the companies were asked, and what stands in each table afterwards.
 *
 * @param  object  $test  a test with InteractsWithDeviceApi
 * @return array{answers: array<string, mixed>, questions: array<string, int>, asked: list<array{string, mixed}>, rows: array<string, list<array<string, mixed>>>, 'rows after it is deleted': array<string, list<array<string, mixed>>>}
 */
function oneCallOfToday(object $test, Device $device, string $token): array
{
    foreach (['assemblyai' => 'aai_test_key_1234567890', 'anthropic' => 'sk-ant-test-1234567890'] as $company => $key) {
        app(CredentialVault::class)->put($company, 'api_key', $key);
    }
    app(CredentialVault::class)->put('assemblyai', 'webhook_secret', 'whsec_test_secret');
    config(['app.url' => 'https://app.example.com']); // an address that an engine can reach, so that it is told where to say "done"
    PretendCompanies::listen();
    $answers = $questions = [];
    $n = 0;
    DB::listen(static function () use (&$n): void {
        $n++;
    });
    $step = function (string $name, string $method, string $path, array $body = []) use ($test, $token, &$answers, &$questions, &$n): mixed {
        app()->forgetScopedInstances();
        $n = 0;
        $answer = $test->asToken($token)->json($method, $path, $body);
        $questions[$name] = $n;
        $answers[$name] = ['status' => $answer->getStatusCode(), 'answer' => plainAnswer(json_decode((string) $answer->getContent()))];

        return json_decode((string) $answer->getContent(), true);
    };

    $step('config', 'GET', '/api/config');
    $project = $step('a project', 'POST', '/api/clients', ['name' => 'Studio 54', 'language' => 'en'])['data']['id'] ?? CaptureSession::query()->value('client_id');
    foreach (['Farah Khan', '10Pearls', 'Q3'] as $term) {
        $step("a word: {$term}", 'POST', '/api/vocabulary/keyterms', ['term' => $term, 'client_id' => $project]);
    }
    $open = $step('a call starts', 'POST', '/api/sessions', Fixtures::openSessionBody(['client_id' => $project, 'started_at' => now()->toIso8601ZuluString(), 'client_ref' => '00000000-0000-4000-8000-000000000001']));
    $call = $open['session']['id'];
    $step('its captions', 'POST', '/api/stt/token', ['use_case' => 'live_captions', 'session_id' => $call, 'channels' => ['me', 'client'], 'sample_rate' => 16000]);
    $sound = Fixtures::audio(4_000);
    $done = $step('it ends', 'POST', "/api/sessions/{$call}/finish", Fixtures::finishBody($sound, ['ended_at' => now()->addMinute()->toIso8601ZuluString(), 'duration_ms' => 60_000]));
    $recording = $done['recordings'][0]['id'];
    $test->asToken($token)->uploadAll($recording, $sound, (int) $done['recordings'][0]['upload']['chunk_size_bytes'])->assertSuccessful();
    $step('its sound is here', 'POST', "/api/recordings/{$recording}/complete");
    $test->flushHeaders();
    // The engine says that it is done, where and how it was told to.
    $job = PretendCompanies::$job;
    $test->withHeaders([$job->webhook_auth_header_name => $job->webhook_auth_header_value])->postJson((string) $job->webhook_url, ['transcript_id' => 'job_1', 'status' => 'completed'])->assertOk();
    $test->flushHeaders();
    $session = $step('the recording', 'GET', "/api/sessions/{$call}");
    $transcript = collect($session['session']['transcripts'] ?? $session['transcripts'] ?? $session['data']['transcripts'] ?? [])->firstWhere('kind', 'final')['id']
        ?? unscoped(fn (): mixed => DB::table('transcripts')->where('capture_session_id', $call)->where('kind', 'final')->value('id'));
    $step('its text', 'GET', "/api/transcripts/{$transcript}");
    $step('its translation, asked for', 'POST', "/api/transcripts/{$transcript}/views");
    $step('its translation', 'GET', "/api/transcripts/{$transcript}/views");
    $step('its notes, asked for', 'POST', "/api/sessions/{$call}/notes");
    $step('its notes', 'GET', "/api/sessions/{$call}/notes");
    $step('the brief, asked for', 'POST', "/api/clients/{$project}/brief/refresh");
    $step('the project', 'GET', "/api/clients/{$project}/workspace");
    $step('a question about the project', 'POST', "/api/clients/{$project}/ask", ['question' => 'What is the price?', 'language' => 'en']);
    $step('a question about the call', 'POST', "/api/sessions/{$call}/ask", ['question' => 'What is the price?', 'language' => 'en']);
    $step('a question about everything', 'POST', '/api/ask', ['question' => 'What is the price?', 'language' => 'en']);
    $step('copy for AI', 'GET', "/api/clients/{$project}/bundle?notes=5");
    $step('the library', 'GET', '/api/library?limit=100');
    $step('the badge', 'GET', '/api/badge');
    // A server has ffmpeg, and then this answer also looks for a key of each engine that hears a clip: the same on every machine.
    partialMock(AudioPrep::class, static fn (MockInterface $audio) => $audio->shouldReceive('ffmpeg')->andReturn('/usr/bin/ffmpeg'));
    $step('what I may do', 'GET', '/api/me/entitlements');
    $rows = rowsOfTables();
    $step('it is deleted', 'DELETE', "/api/sessions/{$call}");

    return ['answers' => $answers, 'questions' => $questions, 'asked' => array_map(static fn (array $one): array => [plainAnswer($one[0]), $one[1]], PretendCompanies::$asked),
        'rows' => $rows, 'rows after it is deleted' => rowsOfTables()];
}

/** Every table that has rows, each row without what differs in every run: some rows are older than the test's clock. */
function rowsOfTables(): array
{
    $rows = [];
    foreach (Schema::getTableListing(schemaQualified: false) as $table) {
        if (! in_array($table, ['migrations', 'cache', 'sqlite_sequence'], true)) {
            $rows[$table] = array_map(static function (object $row): array {
                $fields = array_filter((array) $row, static fn (mixed $v): bool => $v !== null);

                return [...(array) plainAnswer($row), ...array_fill_keys(array_keys(array_intersect_key($fields, ['created_at' => 0, 'updated_at' => 0, 'password' => 0, 'remember_token' => 0])), 'SET')];
            }, DB::table($table)->get()->all());
        }
    }
    ksort($rows);

    return array_filter($rows);
}

/**
 * Every address of the apps, asked by a person of today for things that are not there, one after the other and each with
 * nothing kept of the one before.
 *
 * @return array<string, array{status: int, answer: mixed}>
 */
function addressesOfToday(object $test, string $token): array
{
    Http::fake(['*' => Http::response([], 404)]);
    $said = [];
    foreach (Route::getRoutes()->getRoutes() as $route) {
        if (! str_starts_with($route->uri(), 'api/')) {
            continue;
        }
        $path = '/'.preg_replace(['/\{(index|n|rule|suggestion|part|screen)\??\}/', '/\{[^}]+\}/'], ['1', Fx::MISSING_ID], $route->uri());
        foreach (array_diff($route->methods(), ['HEAD', 'OPTIONS']) as $method) {
            Cache::flush();
            app()->forgetScopedInstances();
            DB::beginTransaction();
            try {
                /** @var TestResponse $answer */
                $answer = $test->asToken($token)->json($method, $path);
                $said["{$method} {$route->uri()}"] = ['status' => $answer->getStatusCode(),
                    'answer' => $answer->baseResponse instanceof StreamedResponse ? 'a stream' : plainAnswer(json_decode((string) $answer->getContent()))];
            } finally {
                DB::rollBack();
            }
        }
    }
    ksort($said);

    return $said;
}

/**
 * What a page shows: its words, and where its links lead.
 *
 * @return array{status: int, words: list<string>, links: list<string>}
 */
function pageOfToday(TestResponse $answer): array
{
    $page = new DOMDocument;
    @$page->loadHTML('<?xml encoding="utf-8"?>'.($answer->getContent() ?: '<p></p>'), LIBXML_NOERROR);
    $find = new DOMXPath($page);
    $clean = static fn (?string $text): string => plainAnswer(trim((string) preg_replace('/\s+/u', ' ', (string) $text)));
    $words = $links = [];
    foreach ($find->query('//body//text()[not(ancestor::script) and not(ancestor::style)]') as $text) {
        $words[] = $clean($text->textContent);
    }
    foreach ($find->query('//*[@placeholder or @title or @aria-label]') as $element) {
        array_push($words, ...array_map(fn (string $name): string => $clean($element->getAttribute($name)), ['placeholder', 'title', 'aria-label']));
    }
    foreach ($find->query('//a[@href]') as $link) {
        $links[] = $clean((string) parse_url($link->getAttribute('href'), PHP_URL_PATH));
    }

    return ['status' => $answer->getStatusCode(), 'words' => array_values(array_filter($words, static fn (string $w): bool => preg_match('/\p{L}/u', $w) === 1)),
        'links' => array_values(array_unique(array_filter($links)))];
}

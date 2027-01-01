<?php

declare(strict_types=1);

use Anthropic\Client as Company;
use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APIStatusException;
use Anthropic\Core\Exceptions\APITimeoutException;
use App\Http\Controllers\Api\Assist\AssistSessionController;
use App\Jobs\BuildAssistPrepJob;
use App\Jobs\DescribeScreenJob;
use App\Jobs\ExtractClientFileJob;
use App\Jobs\MakeAssistReportJob;
use App\Jobs\MakeAutoTitleJob;
use App\Jobs\MakeCallNotesJob;
use App\Jobs\MakeNameFormsJob;
use App\Jobs\MakePageDraftJob;
use App\Jobs\MakeSuggestedFixesJob;
use App\Jobs\MakeTranscriptViewsJob;
use App\Jobs\ReadAssistPrepItemJob;
use App\Jobs\RefreshClientBriefJob;
use App\Jobs\WriteSentencesJob;
use App\Models\AssistPrep;
use App\Models\AssistSession;
use App\Models\AssistTurn;
use App\Models\AssistUsage;
use App\Models\CallNote;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientBrief;
use App\Models\Device;
use App\Models\UsageLedgerEntry;
use App\Services\Assist\AssistPlans;
use App\Services\Assist\AssistPrepFailed;
use App\Services\Assist\AssistReportFailed;
use App\Services\Assist\AssistTransport;
use App\Services\Assist\ClaudeAssistAskAi;
use App\Services\Assist\ClaudeAssistPrepAi;
use App\Services\Assist\ClaudeAssistReportAi;
use App\Services\Assist\Http\Ai\AnthropicModels;
use App\Services\Assist\Http\Ai\Deadline as StreamDeadline;
use App\Services\Assist\Http\Ai\ModelFailure;
use App\Services\Assist\Http\Ai\ModelRequest;
use App\Services\Assist\Http\Ai\TimedTransport;
use App\Services\Assist\Http\Prompt\Prompt;
use App\Services\ClientAi\ClaudeClientAi;
use App\Services\ClientAi\ClientWorkspace;
use App\Services\CredentialVault;
use App\Services\Documents\PdfTool;
use App\Services\Madad\Agreed\Draft\ClaudeOtherWords;
use App\Services\Madad\Agreed\Draft\ClaudePageWriter;
use App\Services\Madad\Agreed\Draft\ClaudeSecondReader;
use App\Services\Madad\Agreed\Draft\PageQuestion;
use App\Services\Madad\AiSteps;
use App\Services\Madad\Facts\Line;
use App\Services\Madad\Pack\NameForms;
use App\Services\Madad\Pack\NameWriter;
use App\Services\Madad\Pack\Sentences;
use App\Services\Madad\Pack\SentenceWriter;
use App\Services\Madad\Reading\ClaudeFactModel;
use App\Services\Madad\Reading\NotRead;
use App\Services\Madad\Reading\PageWords;
use App\Services\Madad\Reading\Paying;
use App\Services\Madad\Voice\ClaudeVoiceModel;
use App\Services\Screens\ClaudeScreenDescriber;
use App\Services\Screens\ScreenDescriptions;
use App\Services\SettingsRepository;
use App\Services\Titles\ClaudeTitleWriter;
use App\Services\Usage\AiClient;
use App\Services\Usage\Deadline;
use App\Services\Usage\PaidCall;
use App\Services\Views\ClaudeTranscriptConverter;
use GuzzleHttp\Client as Http;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\ConnectTimeoutException;
use GuzzleHttp\Exception\NetworkException;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Exception\ResponseTimeoutException;
use GuzzleHttp\Exception\TransferException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Http\Discovery\ClassDiscovery;
use Http\Discovery\Strategy\DiscoveryStrategy;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\Finder\SplFileInfo;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;
use Tests\Support\PretendAi\PretendAi;

uses(ApiClient::class, InteractsWithDeviceApi::class);

require_once dirname(__DIR__).'/Api/Support/screen_helpers.php';
require_once dirname(__DIR__).'/Assist/Support/assist_helpers.php';
require_once dirname(__DIR__).'/Madad/Support/reading_on.php';
require_once dirname(__DIR__).'/Madad/Support/page_world.php';
require_once dirname(__DIR__).'/Madad/Support/photos.php';

/*
 * Every question to Claude ends at its limit, answer or not. The company's package takes a `timeout` and does not keep to
 * it, so a question that hung never ended: it held a worker, and everybody waited behind it for texts and notes. Here every
 * class that asks sends its real question through its real client, to a company on this computer that hangs (PretendAi).
 */

beforeEach(function () {
    [$this->device] = $this->enroll(platform: 'android');
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
    readingOn();
    Sleep::fake();
    $this->ai = null;
});

afterEach(function () {
    $this->ai?->stop();
});

/**
 * Every question of every class that asks Claude: the class, how many seconds of a Deadline it gets here (null: the question
 * brings its own limit of one second), what a lost one is booked as by the class itself (null: whoever asks books it), and the question.
 *
 * @return array<string, array{class-string, float|null, string|null, Closure}>
 */
function questionsToClaude(): array
{
    $second = static fn (array $worst, Closure $call): array => $call(1000);

    return [
        'the report of a live call' => [ClaudeAssistReportAi::class, 1.0, null, fn (ClaudeAssistReportAi $ai) => $ai->write(['questions' => []])],
        'a question about a live call' => [ClaudeAssistAskAi::class, 1.0, null, fn (ClaudeAssistAskAi $ai) => $ai->ask(['question' => 'When?'])],
        'Get ready: a file' => [ClaudeAssistPrepAi::class, 1.0, null, fn (ClaudeAssistPrepAi $ai) => $ai->pdfText('%PDF-1.4', 'cv.pdf')],
        'Get ready: a photo' => [ClaudeAssistPrepAi::class, 1.0, null, fn (ClaudeAssistPrepAi $ai) => $ai->imageText('a photo', 'image/png', 'cv.png')],
        'Get ready: the preparation' => [ClaudeAssistPrepAi::class, 1.0, null, fn (ClaudeAssistPrepAi $ai) => $ai->build(['meeting' => 'interview'], 'claude-haiku-5-5')],
        'a title' => [ClaudeTitleWriter::class, 1.0, 'auto_title', fn (ClaudeTitleWriter $ai) => $ai->title('Which laptop, 16 or 32 GB?', 'en')],
        'a screen' => [ClaudeScreenDescriber::class, 1.0, ScreenDescriptions::USE_CASE, fn (ClaudeScreenDescriber $ai) => $ai->describe('a picture', 'image/png')],
        'the views of a transcript' => [ClaudeTranscriptConverter::class, 1.0, 'show_as', fn (ClaudeTranscriptConverter $ai) => $ai->convert(['Theek hai'], 'ur', ['english'])],
        'Roman Urdu word by word' => [ClaudeTranscriptConverter::class, 1.0, 'show_as', fn (ClaudeTranscriptConverter $ai) => $ai->romanWords([['ٹھیک', 'ہے']], 'ur')],
        'the notes of a call' => [ClaudeClientAi::class, 1.0, 'client_notes', fn (ClaudeClientAi $ai) => $ai->callNotes('Acme', [], [['i' => 0, 't' => '0:00', 'speaker' => 'You', 'text' => 'Hi']], 'en')],
        'the brief of a project' => [ClaudeClientAi::class, 1.0, 'client_brief', fn (ClaudeClientAi $ai) => $ai->brief('Acme', [['title' => 'Scope', 'text' => 'A website']], [])],
        'a file of a project' => [ClaudeClientAi::class, 1.0, 'client_file', fn (ClaudeClientAi $ai) => $ai->pdfText('%PDF-1.4', 'scope.pdf')],
        'a photo of a project' => [ClaudeClientAi::class, 1.0, 'client_file', fn (ClaudeClientAi $ai) => $ai->photoText('a photo', 'scope.jpg')],
        'suggested fixes' => [ClaudeClientAi::class, 1.0, 'client_fixes', fn (ClaudeClientAi $ai) => $ai->suggestFixes('Acme', ['Laravel'], [['i' => 0, 'text' => 'We use La ravel']])],
        'Ask' => [ClaudeClientAi::class, 1.0, 'client_ask', fn (ClaudeClientAi $ai) => $ai->ask('Call', [], [], [['title' => 'Call', 'blocks' => ['[0:00] You: Hi']]], 'When?', 'en')],
        'the lines that matter for an Ask' => [ClaudeClientAi::class, 1.0, 'client_ask_find', fn (ClaudeClientAi $ai) => $ai->find('When?', "1 You: Hi\n")],
        'names in other letters' => [NameWriter::class, null, NameForms::USE_CASE, fn (NameWriter $ai) => $ai->write(['Khalid'], 1000)],
        'the sentences before a call' => [SentenceWriter::class, null, Sentences::USE_CASE, fn (SentenceWriter $ai) => $ai->write([], 'claude-opus-5-5', 1000)],
        'a page after a call' => [PageQuestion::class, null, 'client_page_write', fn (PageQuestion $ai) => $ai->ask('client_page_write', ClaudePageWriter::MODEL, 'low', 'Write.', 'POINTS', ['type' => 'object'], 100, 60.0, $second)],
        'a photo of a paper' => [PageWords::class, 1.0, 'client_page', function (PageWords $ai): never {
            $lost = null;
            $ai->ofPhoto(phonePhoto(), function (array $worst, Closure $call) use (&$lost): array {
                try {
                    return $call();
                } catch (Throwable $e) {
                    throw $lost = $e; // its reader goes on without the words of this page
                }
            });
            throw $lost ?? new LogicException('The photo was read.');
        }],
        'the facts of a call' => [ClaudeFactModel::class, null, Paying::STEP, fn (ClaudeFactModel $ai) => $ai->read('call', [new Line('L1', 'The website is five thousand riyals.', 'me')], [], $second)],
        'what somebody says to a page' => [ClaudeVoiceModel::class, null, Paying::STEP, function (ClaudeVoiceModel $ai) use ($second): array {
            $w = pageWorld();

            return $ai->point($w['door']->page($w['page']), 'james', 'The price should be 4,500.', 'en', $second);
        }],
        'an answer in a live call' => [AnthropicModels::class, null, null, fn (AnthropicModels $ai) => iterator_to_array($ai->stream(
            new ModelRequest('claude-haiku-5-5', 'anthropic', new Prompt([['role' => 'user', 'kind' => 'now', 'text' => 'Hi', 'tokens' => 1, 'cache' => false]]), 10, [], 1.0, 1.0)), false)],
    ];
}

/**
 * Asks [$question] of [$place], which [$test]'s person pays for.
 *
 * @return array{float, Throwable|null} how many seconds it took, and how it ended
 */
function askedOfClaude(object $test, string $place, ?float $within, Closure $question): array
{
    $ask = fn (): mixed => PaidCall::forPayer($test->device->user_id, $test->device->workspace_id, null, null, fn (): mixed => $question(app($place)));
    $error = null;
    $began = microtime(true);
    try {
        $within === null ? $ask() : Deadline::within($within, $ask);
    } catch (Throwable $e) {
        $error = $e;
    }

    return [microtime(true) - $began, $error];
}

/** Whether [$e] tells whoever asked [$place] what a lost answer tells: nobody answered, and it may have been paid for. */
function saysLost(string $place, ?Throwable $e): bool
{
    return match (true) {
        $e instanceof AssistReportFailed => $e->unknownCost && $e->usage === null && $e->getMessage() === ClaudeAssistReportAi::UNAVAILABLE,
        $e instanceof AssistPrepFailed => $e->code() === 'prep_unavailable',
        // A page after a call says that it took too long; the two that are streamed, that nobody was there.
        $e instanceof NotRead => $e->asked && $e->later && $e->why === ($place === PageQuestion::class ? 'time' : 'busy'),
        $e instanceof ModelFailure => in_array($e->reason, [ModelFailure::UNAVAILABLE, ModelFailure::TIMEOUT], true),
        $place === ClaudeClientAi::class => $e?->getMessage() === ClaudeClientAi::UNAVAILABLE && PaidCall::lostOnTheWay($e),
        default => $e instanceof APITimeoutException && PaidCall::lostOnTheWay($e),
    };
}

dataset('questions to Claude', questionsToClaude(...));

it('ends at its limit when the company never answers, asks once, and is counted as lost', function (string $place, ?float $within, ?string $booked, Closure $question) {
    $this->ai = (new PretendAi)->start('hangs');

    [$took, $error] = askedOfClaude($this, $place, $within, $question);

    expect($took)->toBeGreaterThan(0.5)->toBeLessThan(4.0)
        ->and(saysLost($place, $error))->toBeTrue($error === null ? 'no error' : $error::class.': '.$error->getMessage())
        ->and($this->ai->asked())->toHaveCount(1)
        ->and(UsageLedgerEntry::query()->withoutGlobalScopes()->where('report_id', 'like', 'lost/%')->pluck('use_case')->all())->toBe($booked === null ? [] : [$booked]);
})->with('questions to Claude');

it('ends at its limit when the answer stops in the middle', function (string $question, string $error, ?string $why) {
    $this->ai = (new PretendAi)->start('stops');
    [$place, $within, , $asks] = questionsToClaude()[$question];

    [$took, $ended] = askedOfClaude($this, $place, $within, $asks);

    expect($took)->toBeGreaterThan(0.5)->toBeLessThan(4.0)->and($ended)->toBeInstanceOf($error)->and($why === null ? null : $ended->why ?? $ended->reason)->toBe($why);
})->with([
    'an answer in one piece' => ['a title', APITimeoutException::class, null],
    'the facts of a call' => ['the facts of a call', NotRead::class, 'time'],
    'what somebody says to a page' => ['what somebody says to a page', NotRead::class, 'time'],
    'an answer in a live call' => ['an answer in a live call', ModelFailure::class, ModelFailure::TIMEOUT],
]);

it('ends at its limit when the head of the answer comes in pieces and never to its end', function (string $question) {
    $this->ai = (new PretendAi)->start('pieces');
    [$place, $within, , $asks] = questionsToClaude()[$question];

    [$took, $error] = askedOfClaude($this, $place, $within, $asks);

    expect($took)->toBeGreaterThan(0.5)->toBeLessThan(4.0)->and(saysLost($place, $error))->toBeTrue();
})->with(['a title', 'the facts of a call', 'what somebody says to a page', 'an answer in a live call']);

it('ends at its limit when the answer falls silent shortly before, and not a whole silence later', function () {
    $this->ai = (new PretendAi)->start('fades');
    $ask = fn (ClaudeFactModel $ai) => $ai->read('call', [new Line('L1', 'The website is five thousand riyals.', 'me')], [], fn (array $worst, Closure $call): array => $call(3600));

    [$took, $error] = askedOfClaude($this, ClaudeFactModel::class, null, $ask);

    // 3.6 seconds for all of it, and the last sign came after 1.8 of them.
    expect($took)->toBeGreaterThan(3.5)->toBeLessThan(5.0)->and($error)->toBeInstanceOf(NotRead::class)->and($error->why)->toBe('time');
});

it('takes an answer that breaks off for none', function (string $question, string $error, string $why) {
    $this->ai = (new PretendAi)->start('breaks_off');
    [$place, $within, , $asks] = questionsToClaude()[$question];

    [$took, $ended] = askedOfClaude($this, $place, $within, $asks);

    expect($took)->toBeLessThan(0.9)->and($ended)->toBeInstanceOf($error)->and($ended->why ?? $ended->reason)->toBe($why);
})->with([
    'the facts of a call' => ['the facts of a call', NotRead::class, 'busy'],
    'an answer in a live call' => ['an answer in a live call', ModelFailure::class, ModelFailure::UNAVAILABLE],
]);

it('takes an answer that breaks off for none also when its last words and its end come at the same moment', function () {
    $this->ai = (new PretendAi)->start('breaks_off');
    $body = (new TimedTransport(new StreamDeadline(5.0, 5.0)))->sendRequest(new Request('POST', getenv('ANTHROPIC_BASE_URL').'/v1/messages', [], '{"stream": true}'))->getBody();
    usleep(500_000); // both are there by then
    $words = '';
    $read = function () use ($body, &$words): void {
        while (! $body->eof()) {
            $words .= $body->read(8192);
        }
    };

    expect($read)->toThrow(TransferException::class)->and($words)->toContain('It costs');
});

it('goes nowhere else when the company sends it on: that is a failed answer, and nothing is booked', function (string $question, Closure $isFailed) {
    $this->ai = (new PretendAi)->start('elsewhere');
    [$place, $within, , $asks] = questionsToClaude()[$question];

    [$took, $error] = askedOfClaude($this, $place, $within, $asks);

    // It would follow twenty times, each time with the whole limit again, and with our key.
    expect($took)->toBeLessThan(4.0)->and($this->ai->asked())->toHaveCount(1)->and($isFailed($error))->toBeTrue($error === null ? 'no error' : $error::class.': '.$error->getMessage())
        ->and(UsageLedgerEntry::query()->withoutGlobalScopes()->count())->toBe(0);
})->with([
    'a title' => ['a title', fn (?Throwable $e): bool => $e instanceof APIStatusException && $e->status === 307 && ! PaidCall::lostOnTheWay($e)],
    'the report of a live call' => ['the report of a live call', fn (?Throwable $e): bool => $e instanceof AssistReportFailed && ! $e->unknownCost && $e->usage === null],
    'the notes of a call' => ['the notes of a call', fn (?Throwable $e): bool => $e?->getMessage() === ClaudeClientAi::UNAVAILABLE && ! PaidCall::lostOnTheWay($e)],
    'Get ready' => ['Get ready: the preparation', fn (?Throwable $e): bool => $e instanceof AssistPrepFailed && $e->usage === null],
    'the facts of a call' => ['the facts of a call', fn (?Throwable $e): bool => $e instanceof NotRead && $e->why === 'refused'],
    'an answer in a live call' => ['an answer in a live call', fn (?Throwable $e): bool => $e instanceof ModelFailure],
]);

it('ends a stream also where the host has switched off what cURL needs for it', function (string $says) {
    $this->ai = (new PretendAi)->start($says);
    $began = microtime(true);
    $read = function (): void {
        $deadline = new StreamDeadline(1.0, 1.0);
        // A client of its own: PHP's stream carries the answer, as it does there.
        $body = (new TimedTransport($deadline, new Http))->sendRequest(new Request('POST', getenv('ANTHROPIC_BASE_URL').'/v1/messages', [], '{"stream": true}'))->getBody();
        while (! $body->eof()) {
            $body->read(8192);
            $deadline->working();
        }
    };

    expect($read)->toThrow(RuntimeException::class)->and(microtime(true) - $began)->toBeGreaterThan(0.9)->toBeLessThan(4.0);
})->with(['hangs', 'stops']);

it('ends also while a large file is still on its way', function () {
    // Nobody reads what is sent here.
    $server = stream_socket_server('tcp://127.0.0.1:0');
    putenv('ANTHROPIC_BASE_URL=http://'.stream_socket_get_name($server, false));
    try {
        [$took, $error] = askedOfClaude($this, ClaudeClientAi::class, 1.0, fn (ClaudeClientAi $ai) => $ai->pdfText('%PDF-1.4'.str_repeat('x', 6_000_000), 'scope.pdf'));
    } finally {
        putenv('ANTHROPIC_BASE_URL');
        fclose($server);
    }

    expect($took)->toBeGreaterThan(0.5)->toBeLessThan(4.0)->and(saysLost(ClaudeClientAi::class, $error))->toBeTrue();
});

/** @return array{float, float} how many seconds the transport of [$client] gives a question, and its connection */
function limitsOf(Company $client): array
{
    $transport = (fn (): ClientInterface => $this->options->transporter)->call($client);

    return [(float) $transport->getConfig('timeout'), (float) $transport->getConfig('connect_timeout')];
}

it('gives every question as long as it had, and no longer', function (string $place, float $seconds) {
    expect(limitsOf((new ReflectionMethod($place, 'client'))->invoke(app($place), 'a key')))->toBe([$seconds, 10.0]);
})->with([
    'the report of a live call' => [ClaudeAssistReportAi::class, 300.0], 'a question about a live call' => [ClaudeAssistAskAi::class, 60.0], 'Get ready' => [ClaudeAssistPrepAi::class, 150.0],
    'a title' => [ClaudeTitleWriter::class, 60.0], 'a screen' => [ClaudeScreenDescriber::class, 120.0], 'the views' => [ClaudeTranscriptConverter::class, 300.0],
    'notes, brief, files and fixes' => [ClaudeClientAi::class, 300.0], 'the pages of a paper' => [PageWords::class, 120.0],
]);

it('starts in Admin with no less time for a question than its own class gives it, and keeps the number of an admin', function (string $step, int $starts, array $asks) {
    expect(app(AiSteps::class)->usual($step)['timeout_ms'])->toBe($starts);
    foreach ($asks as $class) {
        $of = new ReflectionClass($class);
        $own = $of->hasConstant('SECONDS') ? $of->getConstant('SECONDS') : $of->getDefaultProperties()['seconds'];
        expect($starts / 1000)->toBeGreaterThanOrEqual($own, $class);
    }

    app(AiSteps::class)->set($step, true, 20_000, 3, 30, 1);
    expect(app(AiSteps::class)->row($step)['timeout_ms'])->toBe(20_000);
})->with([
    'before a call' => ['before_call', 60_000, [NameWriter::class, SentenceWriter::class]],
    'after a call' => ['after_call', 290_000, [ClaudeFactModel::class, ClaudePageWriter::class, ClaudeSecondReader::class, ClaudeOtherWords::class, ClaudeVoiceModel::class]],
]);

it('takes no more than what is left for an answer, and at least a second', function () {
    $this->freezeTime();
    $limits = fn (float $seconds): array => limitsOf(AiClient::within($seconds, 'a key'));

    expect($limits(60.0))->toBe([60.0, 10.0])
        ->and(Deadline::within(20, fn (): array => $limits(60.0)))->toBe([20.0, 10.0])
        ->and(Deadline::within(7, fn (): array => $limits(60.0)))->toBe([7.0, 7.0])
        ->and(Deadline::within(0.2, fn (): array => $limits(60.0)))->toBe([1.0, 1.0])
        ->and(Deadline::within(20, fn (): array => $limits(0.6)))->toBe([0.6, 0.6]);
});

/** Stands where the package looks for its transport, as in a test that lets nothing out (PrivateDoorsWire). */
final class PutInItsPlace implements ClientInterface, DiscoveryStrategy
{
    public static function getCandidates($type): array
    {
        return $type === ClientInterface::class ? [['class' => self::class]] : [];
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        throw new LogicException('Nothing is sent here.');
    }
}

it('leaves a transport that was put in the place of the package\'s own', function () {
    $before = [...ClassDiscovery::getStrategies()];
    ClassDiscovery::prependStrategy(PutInItsPlace::class);
    try {
        $transport = (fn (): ClientInterface => $this->options->transporter)->call(AiClient::within(60.0, 'a key'));
    } finally {
        ClassDiscovery::setStrategies($before);
    }

    expect($transport)->toBeInstanceOf(PutInItsPlace::class);
});

it('says of an answer that did not come in time that it was late, and of nothing else', function (Closure $breaks, bool $isLate, bool $isMaybePaid) {
    $client = AiClient::over(new class($breaks) implements ClientInterface
    {
        public function __construct(private readonly Closure $breaks) {}

        public function sendRequest(RequestInterface $request): ResponseInterface
        {
            throw ($this->breaks)($request);
        }
    }, 'a key');
    $error = null;
    try {
        $client->beta->messages->create(maxTokens: 10, messages: [['role' => 'user', 'content' => 'Hi']], model: 'claude-haiku-5-5');
    } catch (APIConnectionException $e) {
        $error = $e;
    }

    expect($error)->not->toBeNull()->and($error instanceof APITimeoutException)->toBe($isLate)->and(PaidCall::mayBeBilled($error))->toBe($isMaybePaid)->and(PaidCall::unworked($error))->toBe(! $isMaybePaid);
})->with([
    'no answer' => [fn (RequestInterface $asked) => new NetworkTimeoutException('Operation timed out', $asked), true, true],
    'half an answer' => [fn (RequestInterface $asked) => new ResponseTimeoutException('Operation timed out', $asked, new Response), true, true],
    'the line broke' => [fn (RequestInterface $asked) => new NetworkException('Connection reset', $asked), false, true],
    // Nobody heard the question: PaidCall asks again, as before.
    'no connection in time' => [fn (RequestInterface $asked) => new ConnectTimeoutException('Connection timed out', $asked), false, false],
    'no connection' => [fn (RequestInterface $asked) => new ConnectException('Connection refused', $asked), false, false],
]);

/** A finished call of [$device]'s person in Urdu, without a title, filed under [$project]. */
function unansweredCall(Device $device, ?Client $project = null): CaptureSession
{
    $session = Fx::session($device->user, $device, ['status' => 'completed', 'title' => null, 'workspace_id' => $device->workspace_id, 'client_id' => $project?->id]);
    Fx::transcript($session, 'انوائس کل صبح آئے گی')->forceFill(['language' => 'ur'])->save();

    return $session->fresh();
}

/** A live call of [$device]'s person that ended, and its report as the job made it. */
function unansweredLiveCall(Device $device): AssistSession
{
    $session = AssistSession::query()->withoutGlobalScopes()->create(['workspace_id' => $device->workspace_id, 'user_id' => $device->user_id, 'device_id' => $device->id,
        'mode' => 'fast', 'plan' => 'business', 'practice' => false, 'platform' => 'android', 'status' => 'active', 'started_at' => now()->subMinutes(5)]);
    foreach ([['other', 'When does the invoice come?'], ['me', 'It comes tomorrow morning.']] as $n => [$channel, $text]) {
        AssistTurn::query()->create(['assist_session_id' => $session->id, 'client_ref' => "t{$n}", 'channel' => $channel, 'start_ms' => $n * 3000, 'end_ms' => $n * 3000 + 2000, 'text' => $text]);
    }
    AssistSessionController::close($session, now());

    return $session->fresh();
}

it('shows a person what a failed answer shows, and books only the one that may have been paid', function (Closure $sees) {
    assistRelaySetUp();
    app(SettingsRepository::class)->set('assist.connection', AssistTransport::SHARED);
    $booked = fn (): float => (float) UsageLedgerEntry::query()->withoutGlobalScopes()->sum('cost_usd') + (float) AssistUsage::query()->sum('cost_usd');
    $this->ai = (new PretendAi)->start('broken');
    $failed = $sees->call($this, assistPerson('business'));
    expect($this->ai->asked())->not->toBe([])->and($booked())->toBe(0.0);

    $this->ai->says('hangs');
    $this->ai->forget();
    $hung = Deadline::within(1.0, fn (): array => $sees->call($this, assistPerson('business')));

    expect($hung)->toBe($failed)->and($this->ai->asked())->toHaveCount(1)->and($booked())->toBeGreaterThan(0.0);
})->with([
    'a title: the first words' => [function (Device $device): array {
        $call = unansweredCall($device);
        MakeAutoTitleJob::dispatchSync($call->id);

        return [$call->fresh()->title];
    }],
    'a screen without a description' => [function (Device $device): array {
        $screen = keepScreen(unansweredCall($device), screenPicture());
        DescribeScreenJob::dispatchSync($screen->id);

        return $screen->fresh()->only(['description', 'described_at']);
    }],
    'the views' => [function (Device $device): array {
        $words = unansweredCall($device)->finalTranscript()->first();
        MakeTranscriptViewsJob::dispatchSync($words->id);

        return Arr::only($words->fresh()->meta['views'], ['status', 'error']);
    }],
    'the notes of a call' => [function (Device $device): array {
        $call = unansweredCall($device, Fx::client($device->user, 'Mehran Foods'));
        MakeCallNotesJob::dispatchSync($call->id);

        return CallNote::query()->withoutGlobalScopes()->where('capture_session_id', $call->id)->sole()->only(['status', 'error']);
    }],
    'the brief of a project' => [function (Device $device): array {
        $project = Fx::client($device->user, 'Mehran Foods');
        app(ClientWorkspace::class)->addInstructions($project, 'A website with five pages', 'Scope', $device->user_id);

        return ClientBrief::query()->withoutGlobalScopes()->where('client_id', $project->id)->sole()->only(['status', 'error']);
    }],
    'a file of a project' => [function (Device $device): array {
        $pdf = UploadedFile::fake()->createWithContent('scope.pdf', "%PDF-1.4\nSCOPE\n%%EOF");

        return app(ClientWorkspace::class)->addFile(Fx::client($device->user, 'Mehran Foods'), $pdf, $device->user_id)->fresh()->only(['status', 'error']);
    }],
    'Ask' => [function (Device $device): array {
        $call = unansweredCall($device);
        $answer = $this->api(Fx::token($device))->postJson("/api/sessions/{$call->id}/ask", ['question' => 'When does the invoice come?']);

        return [$answer->status(), $answer->json('code'), $answer->json('message')];
    }],
    'the report of a live call' => [function (Device $device): array {
        $call = unansweredLiveCall($device);
        (new MakeAssistReportJob($call->id))->handle();

        return [$call->fresh()->report_status, Arr::only($call->fresh()->report['ai'], ['status', 'reason'])];
    }],
    'a question about a live call' => [function (Device $device): array {
        $call = unansweredLiveCall($device);
        $answer = $this->api(Fx::token($device))->postJson("/api/assist/sessions/{$call->id}/ask", ['question' => 'When does the invoice come?']);

        return [$answer->status(), $answer->json('code'), $answer->json('message')];
    }],
    'Get ready' => [function (Device $device): array {
        Storage::fake('recordings');
        $api = $this->api(Fx::token($device));
        $prep = $api->postJson('/api/assist/preps', ['meeting_type' => 'interview'])->json('id');
        $api->postJson("/api/assist/preps/{$prep}/items", ['section' => 'job', 'text' => 'Sales Executive at Mehran Foods.'])->assertCreated();
        $api->postJson("/api/assist/preps/{$prep}/prepare", [])->assertStatus(202);

        return AssistPrep::query()->withoutGlobalScopes()->findOrFail($prep)->only(['prep_status', 'prep_error']);
    }],
]);

it('has Get ready count a question without an answer at the most it can have cost, marked as estimated', function (Closure $asks, int $in, int $out) {
    $this->ai = (new PretendAi)->start('hangs');
    [, $error] = askedOfClaude($this, ClaudeAssistPrepAi::class, 1.0, $asks);

    expect($error)->toBeInstanceOf(AssistPrepFailed::class)->and($error->usage)->toMatchArray(['model' => 'claude-haiku-5-5', 'estimated' => true])
        // The instructions come on top of what is read.
        ->and($error->usage['tokens']['input'])->toBeGreaterThan($in)->toBeLessThan($in + 3000)->and($error->usage['tokens'])->toMatchArray(['cached' => 0, 'written' => 0, 'output' => $out]);
})->with([
    // By its pages, not by the letters its file has on the way.
    'a part of a PDF: ten pages' => [fn (ClaudeAssistPrepAi $ai) => $ai->pdfText('%PDF-1.4'.str_repeat('x', 900_000), 'cv.pdf'), 16_000, 16_000],
    'a photo' => [fn (ClaudeAssistPrepAi $ai) => $ai->imageText(str_repeat('x', 900_000), 'image/png', 'cv.png'), 1_600, 16_000],
    'a long text' => [fn (ClaudeAssistPrepAi $ai) => $ai->digest(str_repeat('abc', 20_000)), 20_000, 1_000],
    'the preparation' => [fn (ClaudeAssistPrepAi $ai) => $ai->build(['meeting' => 'interview', 'job' => str_repeat('abc', 20_000)], 'claude-haiku-5-5'), 20_000, 6_000],
]);

it('has Get ready count nothing for a question that nobody heard', function () {
    putenv('ANTHROPIC_BASE_URL=http://127.0.0.1:1');
    try {
        [, $error] = askedOfClaude($this, ClaudeAssistPrepAi::class, 1.0, fn (ClaudeAssistPrepAi $ai) => $ai->digest('Sales Executive'));
    } finally {
        putenv('ANTHROPIC_BASE_URL');
    }

    expect($error)->toBeInstanceOf(AssistPrepFailed::class)->and($error->usage)->toBeNull();
});

it('books what Get ready lost for the person, as a failed preparation that is no used one', function () {
    assistRelaySetUp();
    app(SettingsRepository::class)->set('assist.connection', AssistTransport::SHARED);
    $this->ai = (new PretendAi)->start('hangs');
    $device = assistPerson('business');
    $api = $this->api(Fx::token($device));
    $prep = $api->postJson('/api/assist/preps', ['meeting_type' => 'interview'])->json('id');
    $api->postJson("/api/assist/preps/{$prep}/items", ['section' => 'job', 'text' => 'Sales Executive at Mehran Foods.'])->assertCreated();
    Deadline::within(1.0, fn () => $api->postJson("/api/assist/preps/{$prep}/prepare", [])->assertStatus(202));

    $row = AssistUsage::query()->where('kind', 'prep_build')->sole();
    expect($row->only(['user_id', 'assist_prep_id', 'outcome', 'estimated', 'output_tokens']))->toBe(['user_id' => $device->user_id, 'assist_prep_id' => $prep, 'outcome' => 'error', 'estimated' => true, 'output_tokens' => 6000])
        ->and((float) $row->cost_usd)->toBeGreaterThan(0.0)
        ->and((float) UsageLedgerEntry::query()->withoutGlobalScopes()->where('use_case', 'assist_prep')->sole()->cost_usd)->toBe((float) $row->cost_usd)
        ->and(app(AssistPlans::class)->prepBuildsUsed($device->user_id, $device->workspace_id))->toBe(0.0);
});

it('leaves every job more time than its question may take', function (string $job, float $seconds, int $besides) {
    expect((new ReflectionClass($job))->getDefaultProperties()['timeout'])->toBeGreaterThan($seconds + $besides);
})->with(function (): array {
    // What was turned away without work is asked again for so long, and then one question may take its whole time.
    $again = PaidCall::AGAIN_SECONDS;

    // One question each. Behind the notes of a call come its fixes: two that both take all their time are longer than that job, as before.
    return [
        'a title' => [MakeAutoTitleJob::class, 60.0, $again], 'a screen' => [DescribeScreenJob::class, 120.0, $again], 'the views' => [MakeTranscriptViewsJob::class, 300.0, $again],
        'notes' => [MakeCallNotesJob::class, 300.0, $again], 'fixes' => [MakeSuggestedFixesJob::class, 300.0, $again], 'a brief' => [RefreshClientBriefJob::class, 300.0, $again], 'a file' => [ExtractClientFileJob::class, 300.0, $again],
        'names' => [MakeNameFormsJob::class, AiSteps::LONGER_MS['before_call'] / 1000, $again], 'sentences' => [WriteSentencesJob::class, AiSteps::LONGER_MS['before_call'] / 1000, $again],
        'a page after a call' => [MakePageDraftJob::class, 150.0, $again],
        // These ask once, whatever happens; a PDF is counted and cut before.
        'a report' => [MakeAssistReportJob::class, 300.0, 0], 'Get ready' => [BuildAssistPrepJob::class, 150.0, 0], 'Get ready: a file' => [ReadAssistPrepItemJob::class, 150.0, 2 * PdfTool::TIMEOUT],
    ];
});

/** What a class may take from the company's package: nobody can ask anything with it. */
const ASKS_NOTHING = ['Anthropic\Core\Exceptions\\', 'Anthropic\ErrorType', 'Anthropic\Lib\Streaming\MessageAccumulator', 'Anthropic\Core\Contracts\BaseStream'];

/** Where the company's address may stand: two only say who is meant by it, and one asks there whether a key is known, within ten seconds. */
const KNOWS_THE_ADDRESS = ['app/Services/Health/AlarmKind.php', 'app/Services/Madad/CompanyRoom.php', 'app/Services/Madad/EngineKeyCheck.php'];

/** @return list<Node> what [$source] says, each name as the whole one that is meant */
function readCode(string $source): array
{
    return (new NodeTraverser(new NameResolver))->traverse((new ParserFactory)->createForNewestSupportedVersion()->parse($source) ?? []);
}

/**
 * Where [$source] could ask the company past AiClient: with its package, by any name and in any form, with a transport of its own, or at its
 * address. What a function says that it gives back is none of it: somebody has to have made that.
 *
 * @return list<string> the line, and what stands there
 */
function asksPastAiClient(string $source): array
{
    [$nodes, $finder, $given, $found] = [readCode($source), new NodeFinder, [], []];
    foreach ($finder->find($nodes, static fn (Node $node): bool => $node instanceof Node\UseItem || $node instanceof Node\FunctionLike) as $node) {
        $quiet = $node instanceof Node\UseItem ? $node->name : $node->getReturnType();
        $given += $quiet === null ? [] : array_fill_keys(array_map(spl_object_id(...), $finder->findInstanceOf($quiet, Node\Name::class)), true);
    }
    foreach ($finder->find($nodes, static fn (Node $node): bool => $node instanceof Node\Name || $node instanceof Node\Scalar\String_ || $node instanceof Node\InterpolatedStringPart) as $node) {
        $says = $node instanceof Node\Name ? $node->toString() : $node->value;
        $isOne = $node instanceof Node\Name
            ? ! isset($given[spl_object_id($node)]) && str_starts_with($says, 'Anthropic\\') && ! array_any(ASKS_NOTHING, static fn (string $harmless): bool => str_starts_with($says, $harmless))
            : preg_match('~Anthropic\\\\|anthropic\.com|/v1/messages|^(?:streaming)?transporter$~i', $says) === 1;
        if ($isOne) {
            $found[] = $node->getStartLine().': '.$says;
        }
    }

    return $found;
}

/** Whether [$source] has its client from AiClient, whatever it calls that. */
function asksThroughAiClient(string $source): bool
{
    [$nodes, $finder] = [readCode($source), new NodeFinder];
    $isIt = static fn (mixed $name): bool => $name instanceof Node\Name && $name->toString() === AiClient::class;

    return $finder->findFirst($nodes, static fn (Node $node): bool => match (true) {
        $node instanceof Node\Expr\StaticCall => $isIt($node->class) && ! ($node->name instanceof Node\Identifier && $node->name->toString() === 'only'),
        $node instanceof Node\Expr\ClassConstFetch, $node instanceof Node\Expr\New_ => $isIt($node->class),
        default => false,
    }) !== null;
}

/** @return array<string, string> every source of the application, by its path */
function sourcesOfTheApp(): array
{
    return collect(['app', 'bootstrap', 'config', 'database', 'routes'])->flatMap(static fn (string $folder): array => File::allFiles(base_path($folder)))->filter(static fn (SplFileInfo $file): bool => $file->getExtension() === 'php')
        ->mapWithKeys(static fn (SplFileInfo $file): array => [substr($file->getPathname(), strlen(base_path()) + 1) => $file->getContents()])->all();
}

it('lets nobody ask Claude past AiClient', function () {
    $past = [];
    foreach (Arr::except(sourcesOfTheApp(), 'app/Services/Usage/AiClient.php') as $path => $source) {
        $found = preg_match('~anthropic|transporter|/v1/messages~i', $source) === 1 ? asksPastAiClient($source) : [];
        $isKnown = static fn (string $one): bool => in_array($path, KNOWS_THE_ADDRESS, true) && preg_match('/^\d+: (?:api)?\.?anthropic\.com$/', $one) === 1;
        $past += array_filter([$path => array_values(array_filter($found, static fn (string $one): bool => ! $isKnown($one)))]);
    }

    expect($past)->toBe([], 'Take the client from AiClient: what is asked with it ends at its limit.');
});

it('sees whoever could ask past AiClient, however it is written', function (string $source, bool $isOne) {
    expect(asksPastAiClient('<?php '.$source) !== [])->toBe($isOne);
})->with([
    'as all of them were' => ['use Anthropic\Client; $ai = new Client(apiKey: $key, requestOptions: ["timeout" => 60.0]);', true],
    'over several lines' => ["use Anthropic\\Client;\n\$ai = new Client(\n    \$key,\n);", true],
    'by another name' => ['use Anthropic\Client as Company; $ai = new Company($key);', true],
    'by the name of the package' => ['use Anthropic as Company; $ai = new Company\Client($key);', true],
    'by its whole name' => ['$ai = new \Anthropic\Client($key);', true],
    'from the container' => ['use Anthropic\Client; $ai = app(Client::class);', true],
    'from the container by a string' => ['$ai = app("Anthropic\\\\Client");', true],
    'by a name in a variable' => ['$name = \'Anthropic\Client\'; $ai = new $name($key);', true],
    'filled into a constructor' => ['use Anthropic\Client; class Mine { public function __construct(private Client $ai) {} }', true],
    'filled into a method' => ['use Anthropic\Client; class Mine { public function handle(?Client $ai) { $ai->beta->messages->create(); } }', true],
    'kept in a property' => ['use Anthropic\Client; class Mine { private Client $ai; }', true],
    'a class of its own' => ['class Mine extends \Anthropic\Client {}', true],
    'another door of the package' => ['$ai = \Anthropic\Vertex\Client::fromEnvironment("me");', true],
    'its own transport for one question' => ['AiClient::within(60.0, $key)->beta->messages->create(requestOptions: ["transporter" => new \GuzzleHttp\Client]);', true],
    'by hand at the address' => ['\Illuminate\Support\Facades\Http::timeout(0)->post("https://api.anthropic.com/v1/messages");', true],
    'by hand, the address put together' => ['$http->post("https://{$host}/v1/messages");', true],
    'a project' => ['use App\Models\Client; $project = new Client(["name" => "Acme"]);', false],
    'one from AiClient' => ['use Anthropic\Client; class Mine { function client(string $key): Client { return AiClient::within(60.0, $key); } }', false],
    'its errors' => ['use Anthropic\Core\Exceptions\APIStatusException; try { ask(); } catch (APIStatusException $e) { say($e); }', false],
    'a word about it' => ['// As \Anthropic\Client sends it to https://api.anthropic.com/v1/messages.', false],
]);

it('asks above with every class that has a client', function () {
    $tested = array_unique(array_column(questionsToClaude(), 0));
    $asks = array_keys(array_filter(Arr::except(sourcesOfTheApp(), 'app/Services/Usage/AiClient.php'), static fn (string $source): bool => str_contains($source, 'AiClient') && asksThroughAiClient($source)));
    $classes = array_map(static fn (string $path): string => 'App'.strtr(substr($path, 3, -4), '/', '\\'), $asks);

    $missing = array_filter($classes, static fn (string $class): bool => ! array_any($tested, static fn (string $one): bool => is_a($one, $class, true)));
    expect(array_values($missing))->toBe([], 'A new class asks Claude: add a question of it to questionsToClaude().')->and($asks)->toHaveCount(count($tested));
});

it('knows who has a client from AiClient, whatever it is called there', function (string $source, bool $isOne) {
    expect(asksThroughAiClient('<?php '.$source))->toBe($isOne);
})->with([
    'by its name' => ['use App\Services\Usage\AiClient; $ai = AiClient::within(60.0, $key);', true],
    'by another name' => ['use App\Services\Usage\AiClient as Door; $ai = Door::over($transport, $key);', true],
    'by its whole name' => ['$ai = \App\Services\Usage\AiClient::within(60.0, $key);', true],
    'as something to call' => ['use App\Services\Usage\AiClient; $make = [AiClient::class, "within"];', true],
    'the one who shuts the other ways' => ['use App\Services\Usage\AiClient; AiClient::only($app);', false],
    'nobody' => ['use App\Services\Usage\AiClient; // AiClient::within(60.0, $key)', false],
]);

/** A class that wants Laravel to fill in the company's client. */
final class WantsAClient
{
    public function __construct(public readonly Company $ai) {}
}

it('has Laravel fill in no client, and say where they are made', function (string $class) {
    expect(fn () => app($class))->toThrow(LogicException::class, 'Take the client from '.AiClient::class);
})->with(['its name' => Company::class, 'a class that wants one' => WantsAClient::class]);

it('takes no bare Guzzle client for a stream: it has no limit', function () {
    expect(fn () => AiClient::over(new Http, 'a key'))->toThrow(LogicException::class);
});

it('never takes no time at all for a limit, which would be none', function (float $seconds) {
    expect(limitsOf(AiClient::within($seconds, 'a key')))->toBe([0.5, 0.5]);
})->with([0.0, -3.0]);

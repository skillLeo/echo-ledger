<?php

declare(strict_types=1);

use App\Services\CredentialVault;
use App\Services\Madad\AiSteps;
use App\Services\Madad\Facts\Lines;
use App\Services\Madad\Reading\Claims;
use App\Services\Madad\Reading\ClaudeFactModel;
use App\Services\Madad\Reading\NotRead;
use GuzzleHttp\Client as Http;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Str;
use Psr\Http\Message\RequestInterface;
use Symfony\Component\Process\Process;

require_once __DIR__.'/Support/reading_on.php';
require_once __DIR__.'/Support/claude_says.php';
require_once dirname(__DIR__, 4).'/tools/madad-facts/KeptAnswers.php';

/*
| The line between the product and Claude when made-up calls are measured with the real one (tools/madad-facts/real.sh). It is
| about money and a key: a question is paid once, never more than the highest cost, and the key is in no file and no message.
| All calls, prices and answers are invented, and nothing leaves this computer.
*/

const REAL_KEY = 'sk-ant-made-up-9876543210';

beforeEach(function (): void {
    readingOn();
    app(CredentialVault::class)->put('anthropic', 'api_key', KeptAnswers::NO_KEY);
    $this->folder = sys_get_temp_dir().'/real-answers-'.bin2hex(random_bytes(6));
    $this->sent = [];
    $this->slept = [];
});

afterEach(fn () => (new Filesystem)->deleteDirectory($this->folder));

/** @param  list<mixed>  $answers  what the company sends, one after the other; a question more than that fails the test */
function realLine(array $answers = [], ?string $key = REAL_KEY, float $most = 1.0, ?int $room = 1000, array $again = []): KeptAnswers
{
    $test = test();
    $kept = new KeptAnswers($test->folder, $key, $most, $room, $again, function (RequestInterface $request) use (&$answers, $test) {
        $test->sent = [...$test->sent, $request];
        $answer = array_shift($answers) ?? throw new LogicException('One question too many.');

        return $answer instanceof Closure ? $answer($request) : $answer;
    }, function (int $seconds) use ($test): void {
        $test->slept = [...$test->slept, $seconds];
    });
    $kept->call = 'made-up-1';

    return $kept;
}

/** Asks with the product's own class; a word when it takes nothing from the answer, null when no question may go out. */
function realAsk(KeptAnswers $kept, string $says = 'The website is five thousand riyals.'): Claims|string|null
{
    $model = new ClaudeFactModel(app(CredentialVault::class), app(AiSteps::class), new Http(['handler' => $kept]));
    try {
        return $model->read('call', Lines::ofCall([['speaker' => 'Me', 'text' => $says, 'start_ms' => 0, 'end_ms' => 1000]]), [], fn (array $worst, Closure $call): array => $call(200_000));
    } catch (NotRead $e) {
        return $e->why;
    } catch (NoMoreQuestions) {
        return null;
    }
}

/** A good answer: 1,500 tokens read and 700 written, so US$0.02. */
function realAnswer(): Response
{
    return claudeAnswer(claudeFacts([['L1', 'The website is five thousand riyals', 'price', 'N1']]));
}

function realFiles(): string
{
    return implode("\n", array_map(file_get_contents(...), glob(test()->folder.'/*.json')));
}

it('pays a question once, and gives the kept answer whenever it is asked again', function (): void {
    $kept = realLine([realAnswer()]);
    $first = realAsk($kept);
    expect($first)->toBeInstanceOf(Claims::class)->and($first->claims)->toHaveCount(1)->and($kept->sum())->toMatchArray(['questions' => 1, 'not_whole' => 0, 'in' => 1500, 'out' => 700])->and($kept->sum()['usd'])->toEqualWithDelta(0.02, 1e-9);
    $kept->close();

    // Another day, without a key and without money.
    $later = realLine(key: null, most: 0.0);
    expect(realAsk($later))->toEqual($first)->and($later->why)->toBeNull()->and($later->asked)->toBe(0)->and($this->sent)->toHaveCount(1);
});

it('sends the real key and the smaller room, and writes the key down nowhere', function (): void {
    $kept = realLine([realAnswer()]);
    realAsk($kept);

    expect(implode(' ', array_merge(...array_values($this->sent[0]->getHeaders()))))->toContain(REAL_KEY)->not->toContain(KeptAnswers::NO_KEY)
        ->and(json_decode((string) $this->sent[0]->getBody(), true)['max_tokens'])->toBe(1000)
        ->and((string) $this->sent[0]->getUri())->toStartWith('https://api.anthropic.com/')
        ->and(realFiles())->not->toContain(REAL_KEY)->toContain('The website is five thousand riyals');
});

it('sends nothing that could go over the highest cost, what was paid before counted too', function (): void {
    $kept = realLine([realAnswer()], most: 0.045);
    expect(realAsk($kept))->toBeInstanceOf(Claims::class)
        // 0.02 are gone, and the next one could cost 0.02 for its room and about 0.01 for its words.
        ->and(realAsk($kept, 'The app is three thousand riyals.'))->toBeNull()->and($kept->stopped)->toContain('The highest cost is near')->and($kept->why)->toBe('not asked yet')
        ->and($this->sent)->toHaveCount(1)->and($kept->sum()['questions'])->toBe(1);
});

it('asks anew when one word of the question is another one, and not when only the room is', function (): void {
    $kept = realLine([realAnswer(), claudeAnswer(claudeFacts([], []))]);
    realAsk($kept);
    realAsk($kept, 'The website is six thousand riyals.');
    expect($this->sent)->toHaveCount(2);
    $kept->close();
    expect(realAsk(realLine(room: 5000)))->toBeInstanceOf(Claims::class)->and($this->sent)->toHaveCount(2);
});

it('counts a question whose answer never came with the most it can cost, and asks it again only when somebody says so', function (Closure $breaks): void {
    $kept = realLine([$breaks()]);
    realAsk($kept);
    $worst = $kept->sum()['usd'];
    expect($worst)->toBeGreaterThan(0.02)->and($kept->sum()['not_whole'])->toBe(1)->and($kept->why)->toBe('its answer never came whole');
    $kept->close();

    $next = realLine();
    expect(realAsk($next))->not->toBeInstanceOf(Claims::class)->and($next->why)->toBe('its answer never came whole')->and($this->sent)->toHaveCount(1);
    $next->close();

    $again = realLine([realAnswer()], again: ['made-up-1']);
    expect(realAsk($again))->toBeInstanceOf(Claims::class)->and($again->sum()['usd'])->toEqualWithDelta($worst + 0.02, 1e-9)->and($again->sum()['not_whole'])->toBe(0);
})->with([
    'the line breaks' => [fn (): Closure => fn (RequestInterface $request) => throw new RequestException('It said '.REAL_KEY, $request)],
    'it stops in the middle' => [fn (): Closure => fn () => claudeStream([claudeBegins()])],
    'an error of its own' => [fn (): Closure => fn () => claudeRefuses(500, 'api_error')],
]);

it('stops for good when the key or the credit is refused, and pays nothing', function (int $status, string $type, string $says): void {
    $kept = realLine([new Response($status, [], (string) json_encode(['error' => ['type' => $type, 'message' => $says]]))]);
    expect(realAsk($kept))->toBeNull()->and($kept->stopped)->toStartWith('STOP ALL TESTS')->not->toContain(REAL_KEY)->not->toContain('website')
        ->and($kept->sum())->toMatchArray(['questions' => 0, 'usd' => 0])
        ->and(realAsk($kept, 'The app is three thousand riyals.'))->toBeNull()->and($this->sent)->toHaveCount(1);
})->with([
    'the key' => [401, 'authentication_error', 'invalid x-api-key '.REAL_KEY],
    'the bill' => [402, 'billing_error', 'The website is five thousand riyals'],
    'no credit left' => [400, 'invalid_request_error', 'Your credit balance is too low to access the API.'],
]);

it('waits when there are too many questions, and goes on with the same one', function (): void {
    $kept = realLine([new Response(429, ['retry-after' => '7'], '{"error": {"type": "rate_limit_error"}}'), new Response(529, [], '{"error": {"type": "overloaded_error"}}'), realAnswer()]);
    expect(realAsk($kept))->toBeInstanceOf(Claims::class)->and($this->slept)->toBe([7, 10])->and($kept->sum()['usd'])->toEqualWithDelta(0.02, 1e-9);
});

it('pays nothing without internet', function (): void {
    $kept = realLine([fn (RequestInterface $request) => throw new ConnectException('No way to '.REAL_KEY, new Request('POST', 'https://api.anthropic.com'))]);
    expect(realAsk($kept))->toBeNull()->and($kept->stopped)->toBe('The company cannot be reached.')->and($kept->sum()['questions'])->toBe(0);
});

it('has a call read once more when the whole answer is there and the product had only waited too long', function (): void {
    $kept = realLine([realAnswer()]);
    expect($kept->isOnlyLate('busy'))->toBeFalse('nothing was asked yet');
    realAsk($kept);
    expect($kept->isOnlyLate('busy'))->toBeTrue()->and($kept->isOnlyLate('time'))->toBeFalse()->and($kept->isOnlyLate('error'))->toBeFalse()->and($kept->isOnlyLate(null))->toBeFalse();

    // The second reading comes from the folder.
    expect(realAsk($kept))->toBeInstanceOf(Claims::class)->and($this->sent)->toHaveCount(1);
});

it('does not read again what never came whole, or what may not be asked', function (): void {
    $kept = realLine([new Response(200, [], "event: message_start\ndata: {}\n\n")]);
    realAsk($kept);
    expect($kept->why)->toBe('its answer never came whole')->and($kept->isOnlyLate('busy'))->toBeFalse();
    $kept->close();

    $none = realLine(key: null);
    realAsk($none, 'The printer is one thousand riyals.');
    expect($none->why)->toBe('not asked yet')->and($none->isOnlyLate('busy'))->toBeFalse();
});

it('lets only one run use the answers, so that no two spend the same money', function (): void {
    $kept = realLine();
    expect(fn () => realLine())->toThrow(NoMoreQuestions::class, 'Another run uses this folder.');
    $kept->close();
    expect(realLine())->toBeInstanceOf(KeptAnswers::class);
});

it('reads the short calls from its one line in the shell to the end, with a pretend company', function (): void {
    mkdir($this->folder, 0o700);
    // A door that is free at this moment, as the system says it: a number by chance can be another program's.
    $free = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) Str::afterLast((string) stream_socket_get_name($free, false), ':');
    fclose($free);
    $company = new Process([PHP_BINARY, '-S', "127.0.0.1:{$port}", __DIR__.'/Support/claude_server.php'], env: ['PRETEND_SEEN' => $this->folder.'/seen.txt']);
    $company->start();
    $tries = 0;
    while (@fsockopen('127.0.0.1', $port) === false && $tries++ < 100) {
        usleep(50_000);
    }
    $run = fn (array $words, string $key): Process => tap(new Process(['sh', dirname(__DIR__, 4).'/tools/madad-facts/real.sh', 'short', ...$words, "--server=http://127.0.0.1:{$port}"],
        env: ['MADAD_CLAUDE_TEST_KEY' => $key, 'REAL_FOLDER' => $this->folder], timeout: 120))->run();

    $first = $run(['1.50', '--only=short-en-01,short-ur-5'], REAL_KEY);
    $seen = file("{$this->folder}/seen.txt", FILE_IGNORE_NEW_LINES);
    expect($first->getOutput())->toContain('2 calls: 2 read, 0 not read, 0 not asked yet')->toContain('Asked now: 2')->and($first->getOutput().$first->getErrorOutput())->not->toContain(REAL_KEY)
        ->and($seen)->toHaveCount(2)->and($seen[0])->toContain(REAL_KEY)->toContain('6000')->toContain('claude-opus-5-5');

    // Without a key: the two again from their answers, and nothing goes out for the others.
    $second = $run(['0', '--only=short-en-01,short-en-02,short-ur-5'], '');
    expect($second->getOutput())->toContain('3 calls: 2 read, 0 not read, 1 not asked yet')->toContain('Asked now: 0')->and(file("{$this->folder}/seen.txt"))->toHaveCount(2);

    $third = $run(['0.05', '--only=short-en-01,short-en-02'], REAL_KEY);
    expect($third->getOutput())->toContain('STOPPED: The highest cost is near')->and(file("{$this->folder}/seen.txt"))->toHaveCount(2);
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->folder.'/facts', FilesystemIterator::SKIP_DOTS)) as $file) {
        expect((string) file_get_contents($file->getPathname()))->not->toContain(REAL_KEY);
    }
    $company->stop();
});

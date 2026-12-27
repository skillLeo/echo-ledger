<?php

declare(strict_types=1);

use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Str;
use Psr\Http\Message\RequestInterface;
use Symfony\Component\Process\Process;

require_once __DIR__.'/Support/page_pdf.php';
require_once dirname(__DIR__, 4).'/tools/madad-facts/KeptAnswers.php';

/*
| tools/madad-facts/more.sh from its one line in the shell to its table, with a pretend company: the sentences of the page before a
| call, and papers. And the part of KeptAnswers that only they need: an answer that comes all at once, and pictures in a question.
| Everything is invented, and nothing leaves this computer.
*/

const MORE_KEY = 'sk-ant-made-up-1234509876';

beforeEach(function (): void {
    $this->folder = sys_get_temp_dir().'/real-more-'.bin2hex(random_bytes(6));
    mkdir($this->folder, 0o700);
});

afterEach(function (): void {
    ($this->company ?? null)?->stop();
    (new Filesystem)->deleteDirectory($this->folder);
});

/** The pretend company, and a way to start the shell line with it. @return Closure(list<string>, string): string what it printed */
function moreRuns(): Closure
{
    $test = test();
    // A door that is free at this moment, as the system says it: a number by chance can be another program's.
    $free = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) Str::afterLast((string) stream_socket_get_name($free, false), ':');
    fclose($free);
    $test->company = new Process([PHP_BINARY, '-S', "127.0.0.1:{$port}", __DIR__.'/Support/claude_server_more.php'], env: ['PRETEND_SEEN' => $test->folder.'/seen.txt']);
    $test->company->start();
    for ($tries = 0; @fsockopen('127.0.0.1', $port) === false && $tries < 100; $tries++) {
        usleep(50_000);
    }

    return static function (array $words, string $key) use ($test, $port): string {
        $run = new Process(['sh', dirname(__DIR__, 4).'/tools/madad-facts/more.sh', ...$words, "--server=http://127.0.0.1:{$port}"],
            env: ['MADAD_CLAUDE_TEST_KEY' => $key, 'REAL_FOLDER' => $test->folder, 'OLD_CALLS' => $test->folder.'/sheets'], timeout: 180);
        $run->run();

        return $run->getOutput().$run->getErrorOutput();
    };
}

/** @return list<string> the questions that the company saw */
function moreSeen(): array
{
    return is_file(test()->folder.'/seen.txt') ? file(test()->folder.'/seen.txt', FILE_IGNORE_NEW_LINES) : [];
}

/** The key stands in no file of the run. */
function moreKeepsNoKey(): void
{
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(test()->folder, FilesystemIterator::SKIP_DOTS)) as $file) {
        $file->getFilename() === 'seen.txt' || expect((string) file_get_contents($file->getPathname()))->not->toContain(MORE_KEY);
    }
}

it('counts the sentences that pass the check, and pays a question once', function (): void {
    $run = moreRuns();
    $first = $run(['before', '0.50', '--only=before-01'], MORE_KEY);
    // 1,000 tokens read at 4 dollars a million and 500 written at 20: 1.4 cents.
    expect($first)->toContain('Sentences that pass the check | 1 of 2 written')->toContain('factsOf (en) 1')->toContain('US cents for one question | 1.40')->toContain('asked now 1')->not->toContain(MORE_KEY)
        ->and(moreSeen())->toHaveCount(1)->and(moreSeen()[0])->toContain(MORE_KEY)->toContain('claude-opus-5-5');

    $second = $run(['before', '0', '--only=before-01,before-02'], '');
    expect($second)->toContain('1 of 2 written')->toContain('asked now 0')->toContain('1 projects have no answer')->and(moreSeen())->toHaveCount(1);

    // The next question could cost more than is left.
    expect($run(['before', '0.02', '--only=before-02'], MORE_KEY))->toContain('STOPPED: The highest cost is near')->and(moreSeen())->toHaveCount(1);
    moreKeepsNoKey();
});

it('reads a paper with its picture to the end and counts its facts', function (): void {
    requirePoppler();
    mkdir($this->folder.'/sheets/open', 0o700, true);
    file_put_contents($this->folder.'/sheets/open/paper-1.pdf', pagePdf([plainLines()]));
    $sheet = ['id' => 'paper-1', 'source' => 'document', 'recording' => 'pdf', 'language' => 'en', 'kind' => 'offer', 'title' => 'Offer', 'start' => '2026-08-12T09:00', 'currency' => 'SAR', 'client' => 'nobody', 'file' => 'paper-1.pdf',
        'people' => [], 'topics' => ['website' => ['names' => ['website']]], 'traps' => [],
        'lines' => [['n' => 1, 'page' => 1, 'ref' => 'P1:L1', 'who' => 'me', 'text' => 'This offer is for the website of the shop in Riyadh.'], ['n' => 2, 'page' => 1, 'ref' => 'P1:L2', 'who' => 'me', 'text' => 'The price is 5,000 riyals per month.']],
        'facts' => [['id' => 'price', 'n' => 2, 'kind' => 'price', 'topic' => 'website', 'status' => 'offered', 'quote' => '5,000 riyals per month', 'value' => ['kind' => 'amount', 'value' => 5000, 'unit' => 'riyal', 'per' => 'month']]]];
    file_put_contents($this->folder.'/sheets/open/paper-1.json', json_encode($sheet));
    // A call is no paper.
    file_put_contents($this->folder.'/sheets/open/call-1.json', json_encode([...$sheet, 'id' => 'call-1', 'source' => 'call']));

    $run = moreRuns();
    $first = $run(['papers', '1.00'], MORE_KEY);
    expect($first)->toContain('1 papers: 1 read, 0 not read. Asked now: 2.')->toContain('facts right: 1 of 1')->toContain('papers read: 1 of 1, 1 pages')->not->toContain(MORE_KEY)
        ->and(moreSeen())->toHaveCount(2)->and(implode('', moreSeen()))->toContain('claude-haiku-5-5')->toContain('claude-opus-5-5');
    expect($run(['papers', '0'], ''))->toContain('Asked now: 0.')->toContain('facts right: 1 of 1')->and(moreSeen())->toHaveCount(2);
    moreKeepsNoKey();
});

it('gives a table as the Excel file a project takes, with the head of its column at every price', function (): void {
    mkdir($this->folder.'/sheets/open', 0o700, true);
    file_put_contents($this->folder.'/sheets/open/paper-2.csv', "\u{FEFF}Work,Old price in riyals,New price in riyals\nWebsite,\"4,500\",\"5,000\"\n");
    file_put_contents($this->folder.'/sheets/open/paper-2.json', json_encode(['id' => 'paper-2', 'source' => 'document', 'recording' => 'table', 'sheet' => 'Rates', 'language' => 'en', 'kind' => 'offer', 'title' => 'Prices',
        'start' => '2026-08-12T09:00', 'currency' => 'SAR', 'client' => 'Cedar Lane', 'file' => 'paper-2.csv', 'people' => [], 'topics' => ['website' => ['names' => ['website']]], 'traps' => [],
        'lines' => [['n' => 1, 'page' => 1, 'ref' => 'Rates!R1', 'who' => 'me', 'text' => 'Work | Old price | New price']], 'facts' => []]));

    moreRuns()(['papers', '1.00'], MORE_KEY);
    $kept = glob($this->folder.'/papers/answers/paper-2-*.json');
    expect(moreSeen())->toHaveCount(1)->and($kept)->toHaveCount(1);
    $asked = json_decode((string) file_get_contents($kept[0]), true)['question']['messages'][0]['content'];
    expect($asked)->toContain('Rates!C2')->toContain('New price in riyals: 5,000')->not->toContain('Website,');
    moreKeepsNoKey();
});

/** A question that is not a stream, with [$pictures] pictures of 300,000 letters. */
function moreQuestion(int $pictures): Request
{
    $picture = ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => 'image/png', 'data' => str_repeat('A', 300_000)]];

    return new Request('POST', 'https://api.anthropic.com/v1/messages', ['X-Api-Key' => KeptAnswers::NO_KEY],
        (string) json_encode(['model' => 'claude-haiku-5-5', 'max_tokens' => 1000, 'messages' => [['role' => 'user', 'content' => [['type' => 'text', 'text' => 'Page 1:'], ...array_fill(0, $pictures, $picture)]]]]));
}

it('prices a picture as a picture and not as its letters, and keeps an answer that comes at once', function (): void {
    $asked = 0;
    $company = function (RequestInterface $request, array $how) use (&$asked): Response {
        $asked++;
        expect($how['timeout'])->toBeGreaterThan(200, 'the line is silent until the whole answer is there');

        return new Response(200, ['Content-Type' => 'application/json'], '{"type":"message","stop_reason":"end_turn","content":[],"usage":{"input_tokens":3000,"output_tokens":100}}');
    };
    // Two pictures: at most 2 x 4,800 tokens at 0.10 a million and 1,000 written at 0.50. As letters they would be 200,000 tokens.
    $kept = new KeptAnswers($this->folder, MORE_KEY, 0.002, send: $company);
    $kept->call = 'one';
    $reply = $kept(moreQuestion(2), [])->wait();
    expect($reply->getHeaderLine('Content-Type'))->toBe('application/json')->and($kept->why)->toBeNull()->and($kept->sum())->toMatchArray(['questions' => 1, 'not_whole' => 0, 'in' => 3000, 'out' => 100])
        ->and(round($kept->sum()['usd'], 6))->toBe(0.00035);
    expect((string) $kept(moreQuestion(2), [])->wait()->getBody())->toContain('end_turn')->and($asked)->toBe(1);
    $kept->close();

    // Cut off on the way: not whole, and it counts with the most it can cost.
    $kept = new KeptAnswers($this->folder.'/cut', MORE_KEY, 0.01, send: static fn (): Response => new Response(200, [], '{"type":"message","stop_re'));
    $kept->call = 'two';
    $kept(moreQuestion(1), [])->wait();
    expect($kept->why)->not->toBeNull()->and($kept->sum()['not_whole'])->toBe(1)->and($kept->sum()['usd'])->toBeGreaterThan(0.0009);
});

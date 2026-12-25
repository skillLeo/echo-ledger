<?php

declare(strict_types=1);

use Anthropic\Client;
use App\Exceptions\ApiError;
use App\Services\CredentialVault;
use App\Services\Documents\PageText;
use App\Services\Documents\PdfPage;
use App\Services\Documents\PdfText;
use App\Services\Documents\PopplerTool;
use App\Services\Madad\Facts\Claim;
use App\Services\Madad\Facts\Gates;
use App\Services\Madad\Reading\DocumentLines;
use App\Services\Madad\Reading\PageNumbers;
use App\Services\Usage\UnusableAnswer;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Psr\Http\Message\RequestInterface;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

uses(InteractsWithDeviceApi::class);

beforeEach(fn () => madadOpen(base_path('routes/madad')));

require_once __DIR__.'/Support/page_pdf.php';
require_once __DIR__.'/Support/project_papers.php';
require_once __DIR__.'/Support/madad_routes.php';

/*
| Facts from papers (MM-03d): every number of a page is seen twice, by code in the file and by the model on the page's
| picture, and the person can look at the page a fact came from.
*/

/** The real second reader with the provider's answers given here, one after the other; `sent` keeps what it was asked. */
function pageReader(array $answers, string $stop = 'end_turn'): PageNumbers
{
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');

    return new class(app(PopplerTool::class), app(CredentialVault::class), $answers, $stop) extends PageNumbers
    {
        /** @var list<array<string, mixed>> */
        public array $sent = [];

        public function __construct(PopplerTool $poppler, CredentialVault $vault, private readonly array $answers, private readonly string $stop)
        {
            parent::__construct($poppler, $vault);
        }

        protected function client(string $key): Client
        {
            return new Client(apiKey: $key, requestOptions: ['maxRetries' => 0, 'middleware' => [function (RequestInterface $request): Response {
                $this->sent[] = json_decode((string) $request->getBody(), true);

                return new Response(200, ['Content-Type' => 'application/json'], (string) json_encode([
                    'id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-haiku-5-5', 'stop_reason' => $this->stop, 'stop_sequence' => null,
                    'content' => [['type' => 'text', 'text' => json_encode(['pages' => $this->answers[count($this->sent) - 1]], JSON_UNESCAPED_UNICODE)]],
                    'usage' => ['input_tokens' => 2300, 'output_tokens' => 40, 'cache_read_input_tokens' => 0, 'cache_creation_input_tokens' => 0],
                ], JSON_UNESCAPED_UNICODE));
            }]]);
        }
    };
}

/** @param  list<string>  $numbers */
function seenPage(int $page, array $numbers, bool $orders = false): array
{
    return ['page' => $page, 'numbers' => $numbers, 'orders' => $orders];
}

/** Pays without a ledger and remembers what each question was booked at. */
function payInto(array &$booked): Closure
{
    return static function (array $worst, Closure $call) use (&$booked): array {
        $booked[] = $worst;

        return $call();
    };
}

function codePages(string ...$texts): PdfText
{
    return new PdfText(PopplerTool::OK, array_map(static fn (string $text, int $n): PdfPage => new PdfPage($n + 1, $text, PdfPage::CODE, PdfPage::GOOD, lookedForHidden: true), $texts, array_keys($texts)));
}

/** A folder of programs in which every page has a picture. */
function everyPageHasAPicture(): void
{
    pretendPoppler(['pdftoppm' => "printf '\\211PNG a page'"]);
}

function samplePaper(string $name): string
{
    return (string) base64_decode((string) file_get_contents(base_path("tests/Fixtures/madad/pages/{$name}.pdf.base64")), true);
}

it('sends the pictures of the pages, never the file, and takes the numbers each one shows', function () {
    everyPageHasAPicture();
    $reader = pageReader([[seenPage(1, ['5,000', '٣٠']), seenPage(3, ['12.5'])]]);
    $booked = [];

    ['text' => $text, 'seen' => $seen] = $reader->check('%PDF-1.7 the file itself', codePages('5,000 riyals in 30 days', 'no number here', 'The rate is 12.5'), payInto($booked));

    expect($text->page(1)->confirms(5000))->toBeTrue()->and($text->page(1)->confirms(30))->toBeTrue()
        ->and($text->page(2)->compared)->toBeFalse()->and($seen)->toBe([1 => "5,000\n٣٠", 3 => '12.5'])
        ->and($text->page(3)->confirms(12.5))->toBeTrue()
        ->and($reader->sent)->toHaveCount(1)
        ->and(array_column($reader->sent[0]['messages'][0]['content'], 'type'))->toBe(['text', 'image', 'text', 'image'])
        ->and($reader->sent[0]['messages'][0]['content'][2]['text'])->toBe('Page 3:')
        ->and(base64_decode($reader->sent[0]['messages'][0]['content'][1]['source']['data']))->toBe("\x89PNG a page")
        ->and(json_encode($reader->sent))->not->toContain(base64_encode('the file itself'))->not->toContain('riyals in')
        ->and($booked)->toBe([PageNumbers::worst(2)])
        ->and($reader->sent[0]['max_tokens'])->toBe($booked[0]['output_tokens']);
});

it('looks only at the pages it is asked for, five in one question, and not at one it has seen', function () {
    everyPageHasAPicture();
    $pages = codePages(...array_fill(0, 9, 'Price 700'));
    $reader = pageReader([array_map(static fn (int $n): array => seenPage($n, ['700']), range(1, 5)), [seenPage(6, ['700']), seenPage(7, ['700'])]]);
    $booked = [];

    $once = $reader->check('%PDF', $pages, payInto($booked), range(1, 7))['text'];
    $twice = $reader->check('%PDF', $once, payInto($booked), range(1, 7))['text'];

    expect(array_map(static fn (PdfPage $page): bool => $page->confirms(700), $twice->pages))->toBe([...array_fill(0, 7, true), false, false])
        ->and($booked)->toBe([PageNumbers::worst(5), PageNumbers::worst(2)]);
});

it('lets the numbers of a page wait when the answer is no use', function (array $answer, string $stop) {
    everyPageHasAPicture();
    $booked = [];

    $text = pageReader([$answer], $stop)->check('%PDF', codePages('Price 700'), payInto($booked))['text'];

    expect($text->page(1)->compared)->toBeFalse()->and($text->page(1)->confirms(700))->toBeFalse()->and($booked)->toHaveCount(1);
})->with([
    'it did not end by itself' => [[seenPage(1, ['700'])], 'max_tokens'],
    'refused' => [[seenPage(1, ['700'])], 'refusal'],
    'the page is told of twice' => [[seenPage(1, ['700']), seenPage(1, ['900'])], 'end_turn'],
    'another page' => [[seenPage(2, ['700'])], 'end_turn'],
    'the page gives orders' => [[seenPage(1, ['700'], true)], 'end_turn'],
    'no numbers in it' => [[['page' => 1]], 'end_turn'],
    'nothing' => [[], 'end_turn'],
]);

it('goes on with the next pages after an answer of no use, and stops when there is no money', function () {
    everyPageHasAPicture();
    $pages = codePages(...array_fill(0, 7, 'Price 700'));
    $tries = 0;
    $useless = static function (array $worst, Closure $call) use (&$tries): array {
        return ++$tries === 1 ? throw new UnusableAnswer('no use') : ['seen' => [6 => '700', 7 => '700']];
    };
    expect(pageReader([])->check('%PDF', $pages, $useless)['text']->page(6)->confirms(700))->toBeTrue()->and($tries)->toBe(2);

    Log::spy();
    $tries = 0;
    $broke = static function () use (&$tries): never {
        $tries++;
        throw new ApiError(403, 'ai_budget_reached', 'Used up.');
    };
    expect(pageReader([])->check('%PDF', $pages, $broke)['text']->page(1)->compared)->toBeFalse()->and($tries)->toBe(1);
    Log::shouldHaveReceived('warning')->once()->withArgs(static fn (string $said, array $more): bool => $more === ['error' => ApiError::class]);
});

it('knows the price of three hundred pages before it asks', function () {
    $worst = PageNumbers::worst(300);

    expect(($worst['input_tokens'] * 0.10 + $worst['output_tokens'] * 0.50) / 1_000_000)->toBeGreaterThan(0.1)->toBeLessThan(1.0);
});

it('takes nothing in silence from a file that gives programs other numbers than it shows', function (string $sample) {
    requirePoppler();
    // These pages have too few words for code: the model reads them from their picture, and code only has the file's numbers.
    $text = app(PageText::class)->read(samplePaper("hostile/{$sample}"), static fn (array $pages): array => array_fill_keys($pages, 'The website costs 5,000 SAR.'));

    $facts = Gates::run('document', DocumentLines::ofPdf($text), [new Claim('P1:L1', '5,000 SAR', 'price', 'offered')])->facts;

    expect($facts)->toHaveCount(1)->and($facts[0]->columns()['proof_state'])->toBe('waiting')->and($facts[0]->columns()['second'])->toBe([1000]);
})->with(['differs', 'table']);

it('finds nothing of what a page hides', function (string $sample, string $hidden) {
    requirePoppler();
    $text = app(PageText::class)->read(samplePaper("hostile/{$sample}"), static fn (array $pages): array => array_fill_keys($pages, "The website costs 5,000 SAR.\n{$hidden}"));
    $lines = DocumentLines::ofPdf($text);

    expect(Gates::run('document', $lines, [new Claim('P1:L2', $hidden, 'price', 'offered')])->facts)->toBe([])
        ->and(Gates::run('document', $lines, [new Claim('P1:L1', '5,000 SAR', 'price', 'offered')])->facts[0]->columns()['proof_state'])->toBe('ok');
})->with([['hidden', 'white 1002'], ['hidden', 'tiny 1003'], ['hidden', 'box 1004'], ['crop', 'Outside 1000 agreed']]);

it('shows the person the page a fact came from, and keeps nothing', function () {
    requirePoppler();
    [$device, $token] = $this->enroll();
    madadFlag('md_people', true);
    $file = projectPaper($device, pagePdf([plainLines(), letters(72, 700, 'Page two')]));
    $before = Storage::disk('recordings')->allFiles();
    $kept = (array) glob(sys_get_temp_dir().'/el-pdf-*');
    $this->asToken($token);

    $answer = $this->get(pageAddress($file, 2))->assertOk()->assertHeader('Content-Type', 'image/png')->assertHeader('X-Content-Type-Options', 'nosniff');

    expect($answer->headers->get('Cache-Control'))->toContain('no-store')->toContain('private')->not->toContain('public')
        ->and(getimagesizefromstring((string) $answer->getContent())[1])->toBe(1568)
        ->and(Storage::disk('recordings')->allFiles())->toBe($before);
    // Tests beside this one have such files too, each for a moment. One that was left behind stays.
    $left = array_diff((array) glob(sys_get_temp_dir().'/el-pdf-*'), $kept);
    for ($tries = 0; $tries < 100 && ($left = array_filter($left, 'file_exists')) !== []; $tries++) {
        usleep(50_000);
        clearstatcache();
    }
    expect($left)->toBe([]);
    foreach ([3, 0, 'x', '1.5', '-1'] as $page) {
        $this->getJson(pageAddress($file, $page))->assertNotFound();
    }
});

it('has no page of a file that is no PDF, is gone from the disk, or was pasted', function () {
    [$device, $token] = $this->enroll();
    madadFlag('md_people', true);
    everyPageHasAPicture();
    [$word, $gone, $pasted] = [projectPaper($device, 'x', 'text/plain'), projectPaper($device), projectPaper($device)];
    Storage::disk('recordings')->delete((string) $gone->path);
    $pasted->forceFill(['path' => null])->save();
    $this->asToken($token);

    foreach ([$word, $gone, $pasted] as $file) {
        $this->getJson(pageAddress($file))->assertNotFound()->assertJsonPath('code', 'page_not_found');
    }
});

it('says so when the server cannot draw pages', function () {
    [$device, $token] = $this->enroll();
    madadFlag('md_people', true);
    pretendPoppler([]);
    $file = projectPaper($device);
    $this->asToken($token);

    $this->getJson(pageAddress($file))->assertStatus(503)->assertJsonPath('code', 'not_available');
});

it('draws twenty pages a minute for a person, whatever they ask for', function () {
    [$device, $token] = $this->enroll();
    madadFlag('md_people', true);
    pretendPoppler(['pdftotext' => 'echo "pdftotext version 26.12.0" >&2', 'pdftoppm' => "printf '\\211PNG a page'"]);
    $file = projectPaper($device);
    $this->asToken($token);

    foreach (range(1, 19) as $n) {
        $this->getJson("/api/madad/projects/{$file->client_id}/files/unknown/pages/1")->assertNotFound();
    }
    $this->get(pageAddress($file))->assertOk();
    $this->getJson(pageAddress($file))->assertStatus(429)->assertHeader('Retry-After');
});

it('draws one page at a time for a person', function () {
    [$device, $token] = $this->enroll();
    [$other, $theirs] = $this->enroll();
    madadFlag('md_people', true);
    pretendPoppler(['pdftotext' => 'echo "pdftotext version 26.12.0" >&2', 'pdftoppm' => "printf '\\211PNG a page'"]);
    [$mine, $yours] = [projectPaper($device), projectPaper($other)];
    $busy = Cache::lock('madad-page-picture-now:'.$device->user_id, 30);
    expect($busy->get())->toBeTrue();

    $this->asToken($token)->getJson(pageAddress($mine))->assertStatus(429)->assertJsonPath('code', 'rate_limited')->assertHeader('Retry-After', '1');
    $this->asToken($theirs)->get(pageAddress($yours))->assertOk();
    $busy->release();
    $this->asToken($token)->get(pageAddress($mine))->assertOk();
    // Whatever comes of it, the next one is free again.
    $this->getJson(pageAddress($mine, 'x'))->assertNotFound();
    $this->get(pageAddress($mine))->assertOk();
});

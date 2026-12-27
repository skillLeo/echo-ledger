<?php

declare(strict_types=1);

use App\Jobs\MakeAgreedPaperJob;
use App\Models\ClientAgreementPaper;
use App\Models\InterfaceFlag;
use App\Services\InterfaceFlags;
use App\Services\Madad\Agreed\Kind;
use App\Services\Madad\Agreed\Page;
use App\Services\Madad\Agreed\PageLook;
use App\Services\Madad\PageSwitch;
use App\Services\Madad\Papers\AgreedPapers;
use App\Services\Madad\Papers\CheckSwitch;
use App\Services\Madad\Papers\PaperPdf;
use App\Services\Madad\Papers\PaperText;
use App\Services\Madad\Papers\PaperWord;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;

/*
| A page after a call as a file (docs/MADAD_API.md, AG-10): the PDF of an agreed page is made once and kept, Word is open text, and
| /check says whether a PDF is the original. Invented people and words only.
*/

require_once __DIR__.'/Support/page_world.php';
require_once __DIR__.'/Support/page_pdf.php';

beforeEach(function (): void {
    Livewire::flushState();
    Mail::fake();
    madadOpen(base_path('routes/madad'));
    pageSwitch(true);
    $this->travelTo('2027-01-05 11:55:00');
});

/** The page that checks a file, on for somebody. Until the list of switches names `md_page`, its own class says yes here. */
function checkSwitch(bool $on): void
{
    if (in_array(PageSwitch::FLAG, InterfaceFlags::all(), true)) {
        madadFlag(PageSwitch::FLAG, $on);

        return;
    }
    // Read each time it is asked: a test sends many requests with one controller.
    config(['madad.check_switch_in_tests' => $on]);
    app()->bind(CheckSwitch::class, fn (): CheckSwitch => new class(app(InterfaceFlags::class)) extends CheckSwitch
    {
        public function isOn(): bool
        {
            return config('madad.open') === true && config('madad.check_switch_in_tests') === true;
        }
    });
}

/** The key of a page that everybody said yes to. */
function agreedPaper(array $w, array $names = ['james' => 'James Carter']): string
{
    $keys = [];
    foreach ($names as $person => $name) {
        test()->travel(17)->minutes();
        pagePress($keys[] = pageLink($w, $person), ['answer' => 'yes', 'name' => $name])->assertOk();
    }

    return $keys[0];
}

function pageNow(array $w): Page
{
    return $w['door']->page($w['page']) ?? throw new LogicException('No page.');
}

/** What a person reads in a PDF, sheet after sheet, as poppler finds it. */
function pdfReads(string $pdf): string
{
    requirePoppler();
    $made = Process::input($pdf)->run(['pdftotext', '-raw', '-enc', 'UTF-8', '-', '-']);

    return trim((string) preg_replace(['/[\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '/\s+/u'], ['', ' '], $made->output()));
}

/** @return array{0: string, 1: list<string>} the XML of a Word file, and what each of its paragraphs says */
function wordReads(string $docx): array
{
    $path = tempnam(storage_path('framework/testing'), 'word');
    file_put_contents($path, $docx);
    $zip = new ZipArchive;
    expect($zip->open($path, ZipArchive::CHECKCONS))->toBeTrue();
    $xml = (string) $zip->getFromName('word/document.xml');
    $zip->close();
    unlink($path);
    $document = new DOMDocument;
    expect($document->loadXML($xml))->toBeTrue();

    return [$xml, array_values(array_filter(array_map(static fn (DOMElement $p): string => $p->textContent, iterator_to_array($document->getElementsByTagName('p')))))];
}

/** @param  array<string, mixed>  $with */
function checkFile(string $bytes, array $with = []): TestResponse
{
    return test()->post('/check', ['file' => UploadedFile::fake()->createWithContent('page.pdf', $bytes), ...$with]);
}

function plainText(string $text): string
{
    return (string) preg_replace('/[\x{2066}-\x{2069}]/u', '', $text);
}

it('makes the PDF of an agreed page one time and gives the same file every time', function () {
    $w = pageWorld();
    $key = pageLink($w);
    expect(ClientAgreementPaper::acrossPeople()->count())->toBe(0);
    $this->travel(17)->minutes();
    pagePress($key, ['answer' => 'yes', 'name' => 'James Carter'])->assertOk();

    $paper = ClientAgreementPaper::acrossPeople()->sole();
    $first = pageGet($key, '/pdf')->assertOk();
    $this->travel(3)->hours();
    $second = pageGet($key, '/pdf')->assertOk();

    expect($first->getContent())->toBe($second->getContent())->toStartWith('%PDF-')
        ->and(hash('sha256', $first->getContent()))->toBe($paper->sha256)
        ->and($first->headers->get('Content-Type'))->toBe('application/pdf')
        ->and($first->headers->get('Content-Disposition'))->toBe('inline; filename="agreed-page-v1-'.PaperText::code(pageNow($w)->fingerprint()).'.pdf"')
        ->and($first->headers->get('Cache-Control'))->toContain('no-store')
        ->and(ClientAgreementPaper::acrossPeople()->count())->toBe(1);
    // The database holds nobody's words in the open.
    expect((string) DB::table('client_agreement_papers')->value('file'))->not->toContain('%PDF');
});

it('makes the same bytes again when the kept file is lost', function () {
    $w = pageWorld();
    agreedPaper($w);
    $kept = ClientAgreementPaper::acrossPeople()->sole();
    DB::table('client_agreement_papers')->delete();
    $this->travel(40)->days();

    $again = app(AgreedPapers::class)->make($w['page'], $w['client']->id, (int) $w['client']->workspace_id, (int) $w['user']->id);

    expect($again?->sha256)->toBe($kept->sha256)->and($again?->file)->toBe($kept->file);
});

it('never changes or deletes a kept file by itself, and it goes with its project', function () {
    $w = pageWorld();
    agreedPaper($w);
    $paper = ClientAgreementPaper::acrossPeople()->sole();

    expect(fn () => $paper->update(['version' => 2]))->toThrow(LogicException::class)
        ->and(fn () => $paper->delete())->toThrow(LogicException::class);
    DB::table('client_agreements')->where('id', $w['page'])->delete();
    expect(ClientAgreementPaper::acrossPeople()->count())->toBe(0);
});

it('says on paper what the page says, in its order and in both languages, and who said yes', function () {
    $w = pageWorld();
    agreedPaper($w);
    $page = pageNow($w);
    $paper = PaperText::of($page, 'UTC');

    foreach (['en', 'ar'] as $lang) {
        $look = new PageLook($page, 'khalid', $lang);
        expect($paper->title[$lang])->toBe($look->title())
            ->and(array_map(fn (array $group): string => $group['title'][$lang], $paper->groups))->toBe(array_column($look->groups(), 'title'))
            ->and(array_map(fn (array $group): array => array_map(fn (array $line): string => $line[$lang]['says'], $group['lines']), $paper->groups))
            ->toBe(array_map(fn (array $group): array => array_column($group['lines'], 'says'), $look->groups()));
    }
    $code = PaperText::code($page->fingerprint());
    expect($paper->languages)->toBe(['en', 'ar'])
        ->and($paper->kind)->toBe(['en' => 'Confirmed summary · Version 1', 'ar' => 'ملخص مؤكَّد · النسخة 1'])
        ->and(array_map(fn (array $row): string => implode(' — ', $row), $paper->proof))->toBe([
            'Khalid Al Amri — Sent version 1 · 5 January 2027, 2:55 PM in Riyadh',
            'James Carter — Typed “James Carter” and said yes · 5 January 2027, 12:12 PM in London',
            'Check this file — '.preg_replace('~^https?://~', '', url('/check')).' · code '.$code,
        ])
        ->and($code)->toMatch('/^[0-9A-HJKMNP-TV-Z]{4}-[0-9A-HJKMNP-TV-Z]{4}$/');

    $reads = pdfReads(ClientAgreementPaper::acrossPeople()->sole()->file);
    foreach (['Confirmed summary · Version 1', $paper->title['en'], $paper->call['en'], $code, 'Page 1 of 1', 'English and Arabic say the same.', 'Typed “James Carter” and said yes'] as $text) {
        expect($reads)->toContain($text);
    }
    expect($reads)->not->toContain('sheets')->not->toContain('group')->not->toContain('PAGENO');
});

/** A page that everybody said yes to, or signed, without a database. */
function agreedPage(array $body, Kind $kind = Kind::Confirm): Page
{
    [$owner, $other] = array_column($body['people'], 'id');
    $page = Page::draft($body, $owner, [$other], $kind);
    $kind === Kind::Confirm ?: $page->sign($owner, $page->fingerprint(), 'The Owner', 'o', time() - 300, true);
    $page->send($page->fingerprint(), time());
    $kind === Kind::Confirm ? $page->yes($other, $page->fingerprint(), 'The Other', 'p', time() + 60) : $page->sign($other, $page->fingerprint(), 'The Other', 'p', time() + 60, true);

    return $page;
}

function sheetsOf(string $pdf): int
{
    return (int) preg_match_all('~/Type /Page\b~', $pdf);
}

it('fits every page of the shared table on one sheet, with its proof', function (string $name, Kind $kind) {
    $pdf = PaperPdf::make(PaperText::of(agreedPage(pageBody($name), $kind), 'UTC'));

    expect(sheetsOf($pdf))->toBe(1);
})->with([['website', Kind::Confirm], ['two', Kind::Confirm], ['goods', Kind::Confirm], ['odd', Kind::Confirm], ['terms', Kind::Agreement]]);

/** @return list<string> every size of letters that a PDF uses */
function sizesOf(string $pdf): array
{
    preg_match_all('~stream\r?\n(.*?)\r?\nendstream~s', $pdf, $streams);
    $sizes = [];
    foreach ($streams[1] as $stream) {
        preg_match_all('~/F\d+ ([\d.]+) Tf~', (string) @gzuncompress($stream), $found);
        array_push($sizes, ...$found[1]);
    }
    sort($sizes);

    return array_values(array_unique($sizes));
}

it('breaks a word that is too long for its column, and no letter gets smaller or leaves the sheet', function () {
    requirePoppler();
    $link = 'https://files.example.com/sites/Website/Shared%20Documents/'.str_repeat('Pictures%2FFish%2D', 9).'end';
    $body = pageBody();
    $body['points'][] = ['id' => 'link', 'group' => 'tasks', 'who' => 'james', 'text' => ['en' => "Puts the pictures into {$link}", 'ar' => "يضع الصور في {$link}"]];
    $body['title'] = ['en' => 'Site '.str_repeat('Harbor', 14), 'ar' => 'موقع '.str_repeat('Harbor', 14)];
    $page = Page::draft($body, 'khalid', ['james']);
    $page->send($page->fingerprint(), time());
    $page->yes('james', $page->fingerprint(), str_repeat('Carter', 18), 'p', time() + 60);

    $pdf = PaperPdf::make(PaperText::of($page, 'UTC'));
    $words = Process::input($pdf)->run(['pdftotext', '-bbox', '-', '-'])->output();
    preg_match_all('/<word xMin="([\d.]+)" yMin="[\d.]+" xMax="([\d.]+)"/', $words, $at);

    expect(sizesOf($pdf))->toBe(sizesOf(PaperPdf::make(PaperText::of(agreedPage(pageBody()), 'UTC'))))
        ->and(substr_count(str_replace(' ', '', pdfReads($pdf)), $link))->toBeGreaterThan(0)
        ->and(str_replace(' ', '', pdfReads($pdf)))->toContain(str_repeat('Carter', 18))
        ->and(min(array_map(floatval(...), $at[1])))->toBeGreaterThan(44.0)
        ->and(max(array_map(floatval(...), $at[2])))->toBeLessThan(551.0); // A sheet is 595 wide, with 45 free on each side.
});

it('puts the proof of a long page on its last sheet, and counts the sheets', function () {
    $body = pageBody();
    foreach (range(1, 28) as $n) {
        $body['points'][] = ['id' => "more{$n}", 'group' => 'tasks', 'who' => 'james', 'text' => ['en' => "Sends part {$n} of the pictures for the pages about fish, bread and fruit", 'ar' => "إرسال الجزء {$n} من الصور لصفحات السمك والخبز والفواكه"]];
    }
    $pdf = PaperPdf::make(PaperText::of(agreedPage($body), 'UTC'));
    $sheets = sheetsOf($pdf);
    $reads = pdfReads($pdf);

    expect($sheets)->toBeGreaterThan(1)->and($reads)->toContain("Page 1 of {$sheets}")->toContain("Page {$sheets} of {$sheets}")
        ->and(substr_count($reads, 'Check this file'))->toBe(1)
        ->and(strrpos($reads, 'Check this file'))->toBeGreaterThan(strpos($reads, 'Page '.($sheets - 1).' of'));
});

it('names the signatures of an agreement, and the languages and columns of a page', function () {
    $signed = PaperText::of(agreedPage(pageBody('terms'), Kind::Agreement), 'UTC');
    $arabic = PaperText::of(agreedPage(pageBody('goods')), 'Asia/Riyadh');

    expect($signed->kind['en'])->toBe('Signed agreement · Version 1')
        ->and(array_map(fn (array $row): string => Str::before($row[1], ' · '), $signed->proof))->toBe(['Signed as “The Owner”', 'Sent version 1', 'Signed as “The Other”', PaperText::checkAddress()])
        ->and($arabic->languages)->toBe(['ar'])->and($arabic->foot)->toBe('كتبه مدد من المكالمة وراجعه الطرفان.');
});

it('gives a page that is not agreed as text only: no proof, no answer of somebody else, and nothing is kept', function () {
    $w = pageWorld('two', ['james', 'helen']);
    $key = pageLink($w, 'james');
    pagePress(pageLink($w, 'helen'), ['answer' => 'yes', 'name' => 'Helen Moss'])->assertOk();

    $pdf = pageGet($key, '/pdf')->assertOk();
    $reads = pdfReads($pdf->getContent());
    [, $word] = wordReads(pageGet($key, '/word')->assertOk()->getContent());

    expect($pdf->headers->get('Content-Disposition'))->toStartWith('inline; filename="page-v1-')
        ->and($reads)->toContain('Not agreed yet')->toContain('A yes is only possible on the page, not in this file.')->toContain('Summary to confirm · Version 1')
        ->not->toContain('Helen Moss')->not->toContain('said yes ·')->not->toContain('/check')
        ->and(implode(' ', $word))->not->toContain('Helen Moss')
        ->and(app(AgreedPapers::class)->check(hash('sha256', $pdf->getContent()), AgreedPapers::markIn($pdf->getContent())))->toBe(['is' => 'unknown', 'version' => null])
        ->and(ClientAgreementPaper::acrossPeople()->count())->toBe(0);
});

it('names what somebody asked for when their changes became the agreed page', function () {
    $w = pageWorld();
    $w['door']->press($w['page'], fn (Page $page, int $at) => $page->ask('james', $page->fingerprint(), [['id' => 'c1', 'kind' => 'change', 'why' => 'said', 'line' => 'price', 'value' => ['money' => 450000, 'unit' => 'SAR']]], 'James Carter', 'p1', $at));
    $this->travel(5)->minutes();
    $w['door']->press($w['page'], fn (Page $page, int $at) => $page->reply([$page->answerOf('james')['data']['changes'][0]['id'] => 'accept'], $page->standing(), $at));
    $page = pageNow($w);
    expect($page->state()->isAgreed())->toBeTrue()->and($page->version())->toBe(2);

    $proof = PaperText::of($page, 'UTC')->proof;

    expect($proof[0][1])->toStartWith('Sent version 2 · ')->and($proof[1])->toBe(['James Carter', 'Asked for these changes and said yes to the page with them · 5 January 2027, 11:55 AM in London']);
});

it('keeps what somebody wrote as it is: no code of theirs or of the PDF maker runs', function () {
    $w = pageWorld();
    agreedPaper($w, ['james' => '<b>J</b> {DATE Y} {PAGENO} :at &amp; Łukasz राहुल']);
    $paper = ClientAgreementPaper::acrossPeople()->sole();

    expect(str_replace("\u{2060}", '', pdfReads($paper->file)))->toContain('Typed “<b>J</b> {DATE Y} {PAGENO} :at &amp; Łukasz राहुल” and said yes')
        ->and(implode(' ', wordReads(PaperWord::make(PaperText::of(pageNow($w), 'UTC')))[1]))->toContain('Typed “<b>J</b> {DATE Y} {PAGENO} :at &amp; Łukasz राहुल” and said yes');
});

it('writes a name in other letters with a face that has them, and joins Arabic inside an English line', function (string $name, string $face) {
    $body = pageBody();
    $body['title'] = ['en' => "Site for {$name}", 'ar' => "موقع {$name}"];
    $made = Process::input(PaperPdf::make(PaperText::of(agreedPage($body), 'UTC')))->run('pdffonts -');

    expect($made->output())->toContain($face);
})->with([['राहुल शर्मा', 'FreeSerif'], ['王小明', 'Sun-ExtA'], ['మోహన్', 'Pothana'], ['지훈', 'UnBatang']]);

it('keeps both brackets of a pair on the side where a browser has them', function (string $text, string $lang, string $marked) {
    $made = (new ReflectionMethod(PaperPdf::class, 'brackets'))->invoke(null, $text, $lang);

    expect(str_replace(["\u{200E}", "\u{200F}"], ['<', '>'], $made))->toBe($marked);
})->with([
    'Latin letters after Latin ones in an Arabic line' => ['شركة Harbor (UK)', 'ar', 'شركة Harbor <(<UK<)<'],
    'Latin letters after Arabic ones there' => ['متجر (Shopify)', 'ar', 'متجر >(>Shopify>)>'],
    'Arabic in it, whatever is before' => ['Harbor (نصف)', 'ar', 'Harbor >(>نصف>)>'],
    'a number goes with what is before it' => ['Harbor (50%) و(50%)', 'ar', 'Harbor <(<50%<)< و>(>50%>)>'],
    'an English line' => ['Shop [new] for هاربر [old] (قديمة)', 'en', 'Shop <[<new<]< for هاربر <[<old<]< <(<قديمة<)<'],
    'nothing to say' => ['A ( · ) B', 'en', 'A ( · ) B'],
]);

it('puts the PDFs of a project into the export of its person, and says when one cannot be opened', function () {
    $w = pageWorld();
    agreedPaper($w);
    $paper = ClientAgreementPaper::acrossPeople()->sole();
    $of = fn (): array => iterator_to_array(AgreedPapers::ofProject($w['client']->id, (int) $w['user']->id));

    expect(array_values($of()))->toBe([$paper->file])->and(array_keys($of())[0])->toMatch('/^agreed-page-v1-[0-9a-z]{6}\.pdf$/')
        ->and(iterator_to_array(AgreedPapers::ofProject($w['client']->id, (int) $w['user']->id + 1)))->toBe([]);
    DB::table('client_agreement_papers')->update(['file' => 'not a sealed file']);
    expect(array_values($of()))->toBe([null]);
});

it('writes Word as open text in the order of the page, from right to left where it is read so', function () {
    $w = pageWorld();
    $key = agreedPaper($w);
    $answer = pageGet($key, '/word')->assertOk();
    [$xml, $word] = wordReads($answer->getContent());
    $paper = PaperText::of(pageNow($w), 'UTC');

    expect($answer->headers->get('Content-Disposition'))->toStartWith('attachment; filename="agreed-page-v1-')->toEndWith('.docx"')
        ->and($word[0])->toBe('This is a text to work with. A yes is only possible on the page, not in this file.')
        ->and(implode(' ', $word))->not->toContain('/check')->toContain('Khalid Al Amri: Sent version 1')
        ->and(substr_count($xml, 'w:cs="Arial"'))->toBe(substr_count($xml, '<w:r>'))
        ->and($xml)->toContain('<w:bidi/>')->toContain('<w:rtl/>')->toContain('w:bidi="ar-SA"')->not->toMatch('/[\x{2066}-\x{2069}]/u');
    $at = 0;
    foreach ($paper->groups as $group) {
        foreach ($group['lines'] as $line) {
            foreach (['en', 'ar'] as $lang) {
                $here = array_search(true, array_map(fn (string $p): bool => str_contains($p, plainText($line[$lang]['says'])), array_slice($word, $at)), true);
                expect($here)->not->toBeFalse($line[$lang]['says']);
                $at += (int) $here;
            }
        }
    }
});

it('opens a file only as the page itself opens: behind its link, its lock and its switch', function () {
    $w = pageWorld();
    $key = agreedPaper($w);
    foreach (['/pdf', '/word'] as $rest) {
        pageGet(str_repeat('a', 22), $rest)->assertNotFound();
    }
    // The first 24 hours are over: the four digits are asked for on the page.
    $this->travel(25)->hours();
    pageGet($key, '/pdf')->assertRedirect(url("/m/a/{$key}"));
    pageGet($key, '/word')->assertRedirect(url("/m/a/{$key}"));
    pagePost($key.'/pdf', [])->assertRedirect(url("/m/a/{$key}"));
    $this->travelBack();
    pageSwitch(false);
    foreach (['/pdf', '/word'] as $rest) {
        pageGet($key, $rest)->assertNotFound();
    }
    pagePost($key.'/pdf', [])->assertNotFound();
});

it('makes nothing when an address is only opened, and makes a missing PDF when it is asked for', function () {
    $w = pageWorld();
    $key = agreedPaper($w);
    DB::table('client_agreement_papers')->delete();

    pageGet($key, '/pdf?lang=en')->assertOk()->assertSee('Your PDF comes in a moment')->assertSee('Get the PDF')->assertHeaderMissing('Refresh');
    pageGet($key, '/pdf?look=3')->assertOk()->assertHeader('Refresh');
    pageGet($key, '/pdf?look=99')->assertOk()->assertSee('Your PDF is not ready yet')->assertHeaderMissing('Refresh');
    expect(ClientAgreementPaper::acrossPeople()->count())->toBe(0);

    pagePost($key.'/pdf', [])->assertOk()->assertHeader('Refresh', '2; url='.url("/m/a/{$key}/pdf").'?lang=en&look=2')->assertDontSee('Get the PDF');
    expect(ClientAgreementPaper::acrossPeople()->count())->toBe(1);
    expect(pageGet($key, '/pdf')->assertOk()->getContent())->toStartWith('%PDF-');
});

it('asks for the PDF after each answer of a person, and one that waits is enough', function () {
    Queue::fake();
    $w = pageWorld('two', ['james', 'helen']);
    pagePress(pageLink($w, 'james'), ['answer' => 'yes', 'name' => 'James Carter'])->assertOk();
    pagePress(pageLink($w, 'helen'), ['answer' => 'yes', 'name' => 'Helen Moss'])->assertOk();
    Queue::assertPushed(MakeAgreedPaperJob::class, 1);
    Queue::assertPushed(MakeAgreedPaperJob::class, fn (MakeAgreedPaperJob $job): bool => $job->pageId === $w['page'] && $job->uniqueId() === $w['page']);
});

it('keeps an answer when its PDF cannot be made', function () {
    $w = pageWorld();
    app()->bind(AgreedPapers::class, fn () => throw new RuntimeException('No room.'));

    pagePress(pageLink($w), ['answer' => 'yes', 'name' => 'James Carter'])->assertOk();

    expect(pageNow($w)->state()->isAgreed())->toBeTrue();
});

it('makes nothing for a page of somebody else', function () {
    $w = pageWorld();
    agreedPaper($w);
    DB::table('client_agreement_papers')->delete();
    $other = pageWorld();

    expect(app(AgreedPapers::class)->make($w['page'], $other['client']->id, (int) $other['client']->workspace_id, (int) $other['user']->id))->toBeNull()
        ->and(app(AgreedPapers::class)->find($w['page'], 1, $other['client']->id, (int) $other['user']->id))->toBeNull();
});

it('knows the original, and finds one changed letter', function () {
    checkSwitch(true);
    $w = pageWorld();
    $pdf = pageGet(agreedPaper($w), '/pdf')->getContent();
    $before = DB::table('client_agreement_papers')->get()->all();

    checkFile($pdf, ['lang' => 'en'])->assertOk()->assertSee('This is the original')->assertSee('Version 1.')->assertDontSee('James')->assertDontSee('Khalid');
    // Any one byte of it, wherever it is; in the mark itself the file is not even known any more.
    foreach ([20, intdiv(strlen($pdf), 3), intdiv(strlen($pdf), 2), strlen($pdf) - 5] as $at) {
        $changed = $pdf;
        $changed[$at] = $changed[$at] === 'x' ? 'y' : 'x';
        checkFile($changed, ['lang' => 'en'])->assertOk()->assertSee('This file was changed')->assertDontSee('This is the original');
    }
    checkFile($pdf.' ', ['lang' => 'en'])->assertSee('This file was changed');
    // Another program changed it and wrote it anew: all of it is different but the first of its two numbers.
    $mark = AgreedPapers::markIn($pdf);
    checkFile("%PDF-1.7\n1 0 obj\nother\nendobj\ntrailer\n<</Size 9/ID[<".strtoupper((string) $mark).'><'.md5('new').'>]>>', ['lang' => 'en'])->assertSee('This file was changed');
    checkFile('%PDF-1.4 something else', ['lang' => 'en'])->assertSee('We do not know this file');
    checkFile(pageGet(pageLink(pageWorld()), '/pdf')->getContent(), ['lang' => 'en'])->assertSee('We do not know this file');
    expect(DB::table('client_agreement_papers')->get()->all())->toEqual($before);
});

it('takes the SHA-256 and the mark that a browser found, and says the same', function () {
    checkSwitch(true);
    $w = pageWorld();
    $pdf = pageGet(agreedPaper($w), '/pdf')->getContent();
    [$sha256, $mark] = [hash('sha256', $pdf), AgreedPapers::markIn($pdf)];

    expect($mark)->toMatch('/^[0-9a-f]{32}$/');
    $this->post('/check', ['sha256' => $sha256, 'mark' => $mark])->assertOk()->assertSee('This is the original');
    $this->post('/check', ['sha256' => str_repeat('0', 64), 'mark' => $mark])->assertOk()->assertSee('This file was changed');
    $this->post('/check', ['sha256' => str_repeat('0', 64), 'mark' => ''])->assertOk()->assertSee('We do not know this file');
    $this->post('/check', ['sha256' => ['x'], 'mark' => ['y'], 'file' => 'z'])->assertStatus(422)->assertSee('Please choose the PDF first.');
});

it('shows the page that checks a file only while the pages are on, in three languages, and keeps nothing', function () {
    checkSwitch(false);
    $this->get('/check')->assertNotFound();
    $this->post('/check')->assertNotFound();
    checkSwitch(true);
    foreach (['en' => 'Is this file the original?', 'ar' => 'هل هذا الملف هو الأصل؟', 'ur' => 'کیا یہ فائل اصل ہے؟'] as $lang => $title) {
        $page = $this->get('/check?lang='.$lang)->assertOk()->assertSee($title)->assertSee('lang="'.$lang.'" dir="'.($lang === 'en' ? 'ltr' : 'rtl').'"', false);
        expect($page->headers->get('Cache-Control'))->toContain('no-store')->and($page->headers->get('X-Robots-Tag'))->toBe('noindex, nofollow')
            ->and($page->headers->get('Referrer-Policy'))->toBe('no-referrer')->and($page->headers->getCookies())->toBe([]);
    }
    $this->get('/check', ['Accept-Language' => 'ur-PK,ur;q=0.9'])->assertSee('lang="ur"', false);
    config(['madad.open' => false]);
    $this->get('/check')->assertNotFound();
});

it('is open for checking as soon as anybody has the pages, and shut when nobody has', function () {
    $isOn = fn (?array $rule): bool => CheckSwitch::isForAnybody($rule === null ? null
        : (new InterfaceFlag)->forceFill(['flag' => PageSwitch::FLAG, 'everyone' => false, 'availability' => 'off', 'percent' => 0, 'user_ids' => [], 'workspace_ids' => [], ...$rule]));

    expect($isOn(null))->toBeFalse()->and($isOn([]))->toBeFalse()
        ->and($isOn(['everyone' => true, 'availability' => 'everyone']))->toBeTrue()->and($isOn(['percent' => 5]))->toBeTrue()
        ->and($isOn(['user_ids' => [1]]))->toBeTrue()->and($isOn(['workspace_ids' => [1]]))->toBeTrue();
});

it('has its words in three languages, with the same places, and never says whether something is binding', function () {
    $all = require resource_path('views/papers/words.php');
    $places = fn (string $text): array => Str::matchAll('/:[a-z]+/', $text)->sort()->values()->all();
    foreach (['ar', 'ur'] as $lang) {
        expect(array_keys($all[$lang]))->toBe(array_keys($all['en']));
        foreach ($all['en'] as $key => $text) {
            expect($places($all[$lang][$key]))->toBe($places($text), "{$lang} {$key}");
        }
    }
    expect(implode(' ', array_merge(...array_map(array_values(...), array_values($all)))))->not->toMatch('/\b(AI|binding|hereby|party|reject|legal|valid)\b|ملزم|قانوني|پابند|قانونی|[٠-٩۰-۹!]/u');
});

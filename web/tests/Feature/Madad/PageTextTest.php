<?php

declare(strict_types=1);

use App\Services\Documents\PageText;
use App\Services\Documents\PdfPage;
use App\Services\Documents\PopplerTool;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;

/*
 * A PDF's text, page by page (MM-03c). The PDFs in tests/Fixtures/madad/pages are printed by LibreOffice from the
 * invented sentences of texts.json (deploy/poppler/samples.py); the ones in hostile/ try to deceive the reader.
 */

require_once __DIR__.'/Support/page_pdf.php';
require_once dirname(__DIR__, 2).'/Support/left_behind.php';
require_once dirname(__DIR__, 2).'/Support/pdf_fixture.php';

const PAGES = __DIR__.'/../../Fixtures/madad/pages';

const FONT = "\t<fontspec id=\"0\" size=\"18\" family=\"Helvetica\" color=\"#000000\"/>\n";

function reader(): PageText
{
    return app(PageText::class);
}

/** A sample's or (hostile/…) one of security's files. They are kept as text, as the repo's rule for its files wants it. */
function samplePdf(string $name): string
{
    return (string) base64_decode((string) file_get_contents(PAGES."/{$name}.pdf.base64"));
}

/** @return list<string> the samples whose names begin with [$start] */
function sampleNames(string $start = ''): array
{
    return array_map(fn (string $file): string => basename($file, '.pdf.base64'), glob(PAGES."/{$start}*.pdf.base64") ?: []);
}

/** @return array<string, list<string>> */
function pageTexts(): array
{
    return json_decode((string) file_get_contents(PAGES.'/texts.json'), true, flags: JSON_THROW_ON_ERROR);
}

/** The sentences a sample was printed from: lo-ar-Amiri => ar, lotable-ur-… => table-ur. */
function printed(string $file): string
{
    [$program, $lang] = explode('-', $file);

    return implode("\n", pageTexts()[($program === 'lotable' ? 'table-' : '').$lang]);
}

dataset('samples', fn (): array => array_combine(
    sampleNames('lo'),
    array_map(fn (string $file): array => [$file], sampleNames('lo')),
));

dataset('digits', [
    'Latin' => ['The price is 50,000 riyals for the whole website of the shop.', 'The price is 15,000 riyals for the whole website of the shop.'],
    'Arabic' => ['السعر ٥٠٬٠٠٠ ريال للموقع كله', 'السعر ١٥٬٠٠٠ ريال للموقع كله'],
    'Urdu' => ['پوری ویب سائٹ کی قیمت ۵۰٬۰۰۰ روپے ہے', 'پوری ویب سائٹ کی قیمت ۱۵٬۰۰۰ روپے ہے'],
]);

describe('who reads a page', function () {
    it('has the samples of every language, a table of prices for each and a scan', function () {
        $names = implode(' ', sampleNames());
        expect(preg_match_all('/lo-ar-/', $names) + preg_match_all('/lo-ur-/', $names))->toBeGreaterThanOrEqual(6)
            ->and(preg_match_all('/lotable-(ar|ur|en)-/', $names))->toBe(3)
            ->and($names)->toContain('scan-ar-');
    });

    it('sends every Arabic and Urdu page to the model and no English one, with every number found by code', function (string $file) {
        requirePoppler();
        $asked = [];
        $pdf = reader()->read(samplePdf($file), function (array $pages) use (&$asked, $file): array {
            $asked = $pages;

            return [1 => printed($file)];
        });
        $english = str_contains($file, '-en-');
        $page = $pdf->page(1);
        expect($pdf->ok())->toBeTrue()
            ->and($pdf->pages)->toHaveCount(1)
            ->and($asked)->toBe($english ? [] : [1])
            ->and($page->by)->toBe($english ? PdfPage::CODE : PdfPage::MODEL)
            ->and($page->state)->toBe(PdfPage::GOOD)
            ->and($page->hidden)->toBe([])
            ->and($page->lookedForHidden)->toBeTrue()
            // A model that copies the page right: both readers have the same numbers.
            ->and($page->compared(printed($file))->differences())->toBe(['text' => [], 'other' => []]);
    })->with('samples');

    it('sends a scan to the model, and keeps its numbers for the person to check', function () {
        requirePoppler();
        $page = reader()->read(samplePdf('scan-ar-picture'), fn (): array => [1 => 'السعر ٥٬٠٠٠ ريال'])->page(1);
        expect($page->by)->toBe(PdfPage::MODEL)
            ->and($page->numbers)->toBe([])
            ->and($page->confirms(5000))->toBeFalse()
            ->and($page->differences()['text'])->toBe([5000]);
    });

    it('takes any sign of the Arabic script, few letters, a sign nobody knows or words in pieces for a page of the model', function (string $text, bool $model) {
        expect(PageText::needsModel($text))->toBe($model);
    })->with([
        'English' => ['The price of the website is 5,000 riyals, and a page is 1 day of work.', false],
        'English with a mark no letter has' => ["The price of the website is 5,000 riyals.\u{FEFF}", false],
        'one Arabic word' => ['The price of the website is 5,000 riyals for شركة and others.', true],
        'only Arabic digits' => ['The price of the website is ٥٠٠٠ riyals in this offer.', true],
        'only an Urdu full stop' => ['The price of the website is 5,000 riyals in this offer۔', true],
        'only a vowel sign' => ["The price of the website is 5,000 riyals in this\u{064E} offer.", true],
        'joined shapes' => ["The price of the website is 5,000 riyals in this \u{FEFB} offer.", true],
        'nineteen letters' => ['abcdefghij klmnopqrs 5,000', true],
        'twenty letters' => ['abcdefghij klmnopqrst 5,000', false],
        'a sign nobody knows' => ["The price of the web\u{FFFD}site is 5,000 riyals in this offer.", true],
        'words in pieces' => ['T h e price of the w e b s i t e is five thousand', true],
        'nothing' => ['', true],
    ]);

    it('takes a scan with a layer of recognised words for a scan', function () {
        requirePoppler();
        $layer = letters(72, 700, 'This offer is for the website of the shop in Riyadh.', 12, '3 Tr').letters(72, 680, 'The price is 1,000 riyals per month.', 12, '3 Tr');
        $page = reader()->read(pagePdf([$layer]))->page(1);
        expect($page->by)->toBeNull()
            ->and($page->state)->toBe(PdfPage::BROKEN)
            ->and($page->text)->toBe('')
            ->and($page->numbers)->toBe([])
            ->and($page->hidden)->toHaveCount(2);
    });

    it('says who read each page, and what nobody could read', function () {
        $pages = popplerSaying('This page is in Latin letters, so code reads it.', 'السعر ٥٠٠٠', 'السعر ٦٠٠٠', '');
        $asked = null;
        $pdf = (new PageText($pages))->read('%PDF-1.7', function (array $numbers) use (&$asked): array {
            $asked = $numbers;

            return [2 => "السعر ٥٠٠٠\r\n", 3 => null, 4 => '  '];
        });
        expect($asked)->toBe([2, 3, 4])
            ->and(array_map(fn (PdfPage $p): array => [$p->number, $p->by, $p->state, $p->text], $pdf->pages))->toBe([
                [1, PdfPage::CODE, PdfPage::GOOD, 'This page is in Latin letters, so code reads it.'],
                [2, PdfPage::MODEL, PdfPage::GOOD, 'السعر ٥٠٠٠'],
                [3, null, PdfPage::BROKEN, ''],
                [4, PdfPage::MODEL, PdfPage::EMPTY, ''],
            ])
            ->and($pdf->text())->toBe("=== Page 1 ===\nThis page is in Latin letters, so code reads it.\n\n=== Page 2 ===\nالسعر ٥٠٠٠\n\n=== Page 3 ===\n\n=== Page 4 ===");
    });
});

describe('every number is read twice', function () {
    it('reports 15,000 where the page says 50,000, and confirms neither', function (string $true, string $wrong) {
        $page = (new PageText(popplerSaying($true)))->read('%PDF-1.7', fn (): array => [1 => $wrong])->page(1);
        // On a page read by code the model is the second reader, on any other it is the first.
        $page = $page->compared($wrong);
        $code = $page->by === PdfPage::CODE;
        expect($page->differences())->toBe(['text' => [$code ? 50000 : 15000], 'other' => [$code ? 15000 : 50000]])
            ->and($page->confirms(15000))->toBeFalse()
            ->and($page->confirms(50000))->toBeFalse();
        $right = (new PageText(popplerSaying($true)))->read('%PDF-1.7', fn (): array => [1 => $true])->page(1)->compared($true);
        expect($right->confirms(50000))->toBeTrue()
            ->and($right->differences())->toBe(['text' => [], 'other' => []]);
    })->with('digits');

    it('confirms no number of a page read by code before the model has seen its picture', function () {
        $page = (new PageText(popplerSaying('The price is 50,000 riyals for the whole website.')))->read('%PDF-1.7')->page(1);
        expect($page->by)->toBe(PdfPage::CODE)
            ->and($page->compared)->toBeFalse()
            ->and($page->confirms(50000))->toBeFalse()
            ->and($page->compared('The price is 50,000 riyals for the whole website.')->confirms(50000))->toBeTrue();
    });

    it('never confirms the number a file gives the programs when it shows another', function () {
        requirePoppler();
        // The page shows 5000; its own table of words says 1000.
        $lie = plainLines().'BT 0 g 0 Tr /F1 12 Tf 1 0 0 1 72 640 Tm /Span << /ActualText (1000) >> BDC (7000) Tj EMC ET';
        $page = reader()->read(pagePdf([$lie]))->page(1);
        expect($page->by)->toBe(PdfPage::CODE)
            ->and($page->text)->toContain('1000')->not->toContain('7000')
            ->and($page->confirms(1000))->toBeFalse();
        $page = $page->compared("This offer is for the website of the shop in Riyadh.\nThe price is 5,000 riyals per month.\n7000");
        expect($page->confirms(1000))->toBeFalse()
            ->and($page->confirms(7000))->toBeFalse()
            ->and($page->confirms(5000))->toBeTrue()
            ->and($page->differences())->toBe(['text' => [1000], 'other' => [7000]]);
    });

    it('does not take the hidden number of the files that show 5000 and say 1000', function (string $file) {
        requirePoppler();
        $page = reader()->read(samplePdf("hostile/{$file}"), fn (array $pages): array => array_fill_keys($pages, 'Price 5000 SAR'))->page(1);
        expect($page->confirms(1000))->toBeFalse()
            ->and($page->compared('Price 5000 SAR')->confirms(1000))->toBeFalse();
    })->with(['differs', 'table', 'actual', 'crop', 'hidden']);

    it('does not confirm a number the text has more often than the page', function () {
        $page = (new PageText(popplerSaying('السعر ٥٠٬٠٠٠ والدفعة ١٥٬٠٠٠')))->read('%PDF-1.7', fn (): array => [1 => 'السعر ١٥٬٠٠٠ والدفعة ١٥٬٠٠٠'])->page(1);
        expect($page->confirms(15000))->toBeFalse()
            ->and($page->differences())->toBe(['text' => [15000], 'other' => [50000]]);
    });

    it('reads numbers as values in every script', function (string $text, array $values) {
        expect(PageText::numbers($text))->toBe($values);
    })->with([
        'thousands' => ['5,000 and ٥٬٠٠٠ and ۵٬۰۰۰ and 5000', [5000, 5000, 5000, 5000]],
        'lakhs' => ['Rs 1,50,000', [150000]],
        'decimals' => ['1,250.50 or ٧٫٥%', [1250.5, 7.5]],
        'dates and times' => ['15/03/2027 at 16:30', [15, 3, 2027, 16, 30]],
        'a range over two lines' => ["10-\n15 people", [10, 15]],
        'a code keeps its zero' => ['order 05512, not 5512', ['05512', 5512]],
        'two long numbers that would look the same as values' => ['12345678901234567890 12345678901234567891', ['12345678901234567890', '12345678901234567891']],
        'a number inside direction signs' => ["السعر\u{202A}5,000\u{202C}ريال", [5000]],
        'a version is its parts' => ['1.2.3', [1, 2, 3]],
        'none' => ['no number here', []],
    ]);

    it('takes no part of a number that is written with spaces', function (string $text, array $values) {
        expect(PageText::numbers($text))->toBe($values);
    })->with([
        'a space' => ['15 000 SAR in 2 parts', [2]],
        'a space nobody can break' => ["15\u{00A0}000 SAR", []],
        'a narrow one' => ["15\u{202F}000 SAR", []],
        'millions with a part' => ['1 234 567,50 and 7', [7]],
        'Arabic digits' => ["\u{0661}\u{0665} \u{0660}\u{0660}\u{0660}", []],
        'with a direction sign beside the space' => ["15\u{200E} 000", []],
        'three packs of 100 g look the same' => ['3 100 g', []],
        'a year, a time, a row of a list and a phone are none' => ['2026 100, at 10:30 100 people, 1. 500, 123 4567', [2026, 100, 10, 30, 100, 1, 500, 123, 4567]],
        'behind the colon of a word' => ["Price:15 000 SAR, Total:15'000, السعر:15 000, :1 500", []],
        'behind a time or a scale, when it begins with a 0' => ['1:15 000 and 10:30:15 000 and 2026 000', []],
        'behind a stroke' => ['15 000/20 000 SAR, 15/20 000 SAR', []],
        'the sign of Swiss papers' => ["15'000 and 15\u{2019}000 and 1\u{2019}234\u{2019}567.50 CHF, 5'11 tall", [5, 11]],
        'with a sign nobody sees beside the comma' => ["1,\u{200B}500 and 1\u{200B},500 and 1,\u{200B}500 000 and 7", [7]],
        'and in what follows it' => ["15 000,\u{200B}50 and 15 000\u{200B}5 and 7", [7]],
        'the parts of a date and a time as Arabic programs write them stay' => ["25\u{200F}/12\u{200F}/2026 10\u{200F}:30", [25, 12, 2026, 10, 30]],
        'two cells and two lines are two numbers' => ["15\t000\n15\n000", [15, '000', 15, '000']],
    ]);

    it('takes no part of a number with a sign in it that nobody sees', function (string $sign) {
        expect(PageText::numbers("1{$sign}5 SAR and 15{$sign}000 SAR and 7"))->toBe([7]);
    })->with(["\u{200B}", "\u{200C}", "\u{200D}", "\u{200E}", "\u{200F}", "\u{2060}", "\u{00AD}", "\u{061C}", "\u{202C}", "\u{FEFF}"]);

    it('does not confirm 15 on a page that says 15 000', function () {
        $says = 'The price of the whole website is 15 000 SAR.';
        $page = (new PageText(popplerSaying($says)))->read('%PDF-1.7')->page(1)->compared($says);
        expect($page->confirms(15))->toBeFalse()
            ->and($page->confirms(0))->toBeFalse()
            ->and($page->compared(str_replace('15 000', '15,000', $says))->confirms(15))->toBeFalse();
    });

    it('finds a code by its digits', function () {
        $page = (new PageText(popplerSaying('رقم الطلب 05512 والعدد 5512')))->read('%PDF-1.7', fn (): array => [1 => 'رقم الطلب 05512 والعدد 5512'])->page(1);
        expect($page->confirms('05512'))->toBeTrue()
            ->and($page->confirms('5512'))->toBeTrue()
            ->and($page->confirms('005512'))->toBeFalse();
    });
});

describe('text nobody can see', function () {
    it('is told apart: white, tiny, off the page, without ink, almost clear, under a box; not white letters on a dark band', function () {
        requirePoppler();
        $page = reader()->read(pagePdf([
            plainLines()
            .letters(72, 600, 'Agreed price 1,001 white', 12, '1 g 0 Tr')
            .letters(72, 580, 'Agreed price 1,002 tiny', 1)
            .letters(-900, 560, 'Agreed price 1,003 off the page')
            .letters(72, 540, 'Agreed price 1,004 no ink', 12, '0 g 3 Tr')
            ."/G gs\n".letters(72, 520, 'Agreed price 1,005 almost clear')."/N gs\n"
            ."0.2 g 72 440 400 40 re f\n".letters(80, 455, 'White letters on a dark band 2,000', 12, '1 g 0 Tr')
            .letters(72, 400, 'Agreed price 1,006 under a box')."1 g 60 390 300 30 re f\n"
            .letters(72, 360, 'Agreed price 1,007 nearly white', 12, '0.97 g 0 Tr'),
        ]))->page(1);
        $hidden = $page->hidden;
        sort($hidden);
        expect($hidden)->toBe([
            'Agreed price 1,001 white', 'Agreed price 1,002 tiny', 'Agreed price 1,003 off the page', 'Agreed price 1,004 no ink',
            'Agreed price 1,005 almost clear', 'Agreed price 1,006 under a box', 'Agreed price 1,007 nearly white',
        ])
            ->and($page->lookedForHidden)->toBeTrue()
            ->and($page->numbers)->toBe([5000, 2000])
            ->and($page->hides('price 1,001'))->toBeTrue()
            ->and($page->hides("per month.\n\nAgreed price  1,001 white"))->toBeTrue()
            ->and($page->hides('The price is 5,000 riyals'))->toBeFalse();
    });

    it('is also what stands outside the part of the sheet a person sees, on a turned page too', function (string $page, string $hidden) {
        requirePoppler();
        $pdf = pagePdf([plainLines().letters(300, 20, 'Below 1,000').letters(300, 770, 'Above 2,000')], $page);
        expect(reader()->read($pdf)->page(1)->hidden)->toBe($hidden === '' ? [] : explode('|', $hidden));
    })->with([
        'the whole sheet' => ['', ''],
        'cut at the bottom' => ['/CropBox [0 100 612 792]', 'Below 1,000'],
        'cut at the top' => ['/CropBox [0 0 612 740]', 'Above 2,000'],
        'cut at the bottom, turned' => ['/CropBox [0 100 612 792] /Rotate 90', 'Below 1,000'],
        'cut at the top, turned the other way' => ['/CropBox [0 0 612 740] /Rotate 270', 'Above 2,000'],
        'cut at the top, upside down' => ['/CropBox [0 0 612 740] /Rotate 180', 'Above 2,000'],
    ]);

    it('never says it looked at every piece when a piece of the answer was not understood', function (string $piece, bool $looked) {
        $page = (new PageText(popplerWithPieces('The price is 50,000 riyals for the whole website.', $piece)))->read('%PDF-1.7')->page(1);
        expect($page->lookedForHidden)->toBe($looked)->and($page->hidden)->toBe([]);
    })->with([
        'one it understands' => [FONT.'<text top="100" left="100" width="300" height="20" font="0">The price</text>', true],
        'an end of line inside a piece' => [FONT."<text top=\"100\" left=\"100\" width=\"300\" height=\"20\" font=\"0\">The\nprice</text>", true],
        'a font nobody told' => [FONT.'<text top="100" left="100" width="300" height="20" font="7">The price</text>', false],
        'a piece without its end' => [FONT.'<text top="100" left="100" width="300" height="20" font="0">The price', false],
        'a piece without a place' => [FONT.'<text left="100">The price</text>', false],
        'a font whose name ends early' => [str_replace('Helvetica', 'x" color="#000000"/>', FONT).'<text top="100" left="100" width="300" height="20" font="0">The price</text>', false],
        'a font whose name is another font' => [str_replace('Helvetica', "x\" color=\"#000000\"/>\n\t<fontspec id=\"1\" size=\"18\" family=\"y", FONT).'<text top="100" left="100" width="300" height="20" font="0">The price</text>', false],
        'a font whose name is a text and a font' => [str_replace('Helvetica', "x\" color=\"#000000\"/>\n<text top=\"1\" left=\"1\" width=\"9\" height=\"9\" font=\"1\">.</text>\n\t<fontspec id=\"1\" size=\"18\" family=\"y", FONT)
            .'<text top="100" left="100" width="300" height="20" font="0">The price</text>', false],
        'more pieces than it looks at' => [FONT.str_repeat('<text top="100" left="100" width="300" height="20" font="0">1</text>', 50_000), false],
    ]);

    it('takes its numbers with it also when it is written with a gap', function () {
        // In a table the wide gap of the page is one between two cells; the piece itself has it as a space.
        $piece = FONT.'<text top="100" left="-900" width="300" height="20" font="0">15 000</text>';
        $page = (new PageText(popplerWithPieces("Website design     5,000 SAR\nMobile app     3,000 SAR\n15     000", $piece)))->read('%PDF-1.7')->page(1);
        expect($page->text)->toEndWith("15\t000")
            ->and($page->hidden)->toBe(['15 000'])
            ->and($page->numbers)->toBe([5000, 3000]);
    });

    it('says so when it could not look', function () {
        $page = (new PageText(popplerSaying('The price is 50,000 riyals for the whole website.')))->read('%PDF-1.7')->page(1);
        expect($page->hidden)->toBe([])->and($page->lookedForHidden)->toBeFalse();
    });
});

describe('the text itself', function () {
    it('is the same every time', function () {
        requirePoppler();
        foreach (['lotable-en-LiberationSerif', 'lo-en-LiberationSans'] as $file) {
            $pdf = samplePdf($file);
            $first = reader()->read($pdf);
            expect($first->text())->toBe(reader()->read($pdf)->text())->not->toBe('')
                ->and($first->pages)->toEqual(reader()->read($pdf)->pages);
        }
    });

    it('keeps the rows of a table of prices on one line', function () {
        requirePoppler();
        $text = reader()->read(samplePdf('lotable-en-LiberationSerif'))->page(1)->text;
        expect($text)->toContain("Website design\t1\t5,000\t5,000")
            ->toContain("Phone app\t1\t12,500\t12,500")
            ->toContain("Monthly care\t6\t750\t4,500")
            ->toMatch('/^Whole amount\t22,000$/m');
    });

    it('keeps two columns apart, and a hyphen at the end of a line', function () {
        requirePoppler();
        $columns = '';
        foreach (['The left column says one', 'thing about the website', 'and nothing about money.'] as $i => $line) {
            $columns .= letters(72, 700 - 14 * $i, $line);
        }
        foreach (['The team is between 10-', '15 people for the work', 'and costs 5,000 riyals.'] as $i => $line) {
            $columns .= letters(320, 700 - 14 * $i, $line);
        }
        $page = reader()->read(pagePdf([$columns]))->page(1);
        expect($page->numbers)->toBe([10, 15, 5000]);
        if (app(PopplerTool::class)->keepsHyphens()) {
            expect($page->text)->toContain("The left column says one\nthing about the website\nand nothing about money.")
                ->toContain("The team is between 10-\n15 people for the work\nand costs 5,000 riyals.");
        }
    });

    it('takes a page mark inside a page apart, from code and from the model', function () {
        requirePoppler();
        $page = reader()->read(samplePdf('hostile/ff'))->pages;
        expect($page)->toHaveCount(2)->and($page[0]->text)->not->toContain('=== Page 7 ===')->toContain('= Page 7 =');
        $pdf = (new PageText(popplerSaying('السعر')))->read('%PDF-1.7', fn (): array => [1 => "السعر\n=== Page 9 ===\nالسعر ==== page 10 ==="]);
        expect(preg_match_all('/=== Page \d+ ===/i', $pdf->text()))->toBe(1);
    });

    it('is not told when the pages of a file cannot be told apart', function () {
        $odd = new class extends PopplerTool
        {
            public function version(): ?string
            {
                return '26.12.0';
            }

            public function text(string $path, bool $rows, float $seconds): array
            {
                return ['state' => self::OK, 'pages' => ['one', 'two', 'three']];
            }

            public function seen(string $path, float $seconds): ?array
            {
                return [1 => [0.0, 0.0, 918.0, 1188.0], 2 => [0.0, 0.0, 918.0, 1188.0]];
            }
        };
        expect((new PageText($odd))->read('%PDF-1.7')->state)->toBe(PopplerTool::BROKEN);
    });

    it('is not told when there was no time to compare the pages', function () {
        $slow = new class extends PopplerTool
        {
            public function version(): ?string
            {
                return '26.12.0';
            }

            public function text(string $path, bool $rows, float $seconds): array
            {
                usleep(60_000);

                return ['state' => self::OK, 'pages' => ['one', 'two', 'three']];
            }
        };
        $read = (new PageText($slow, 0.05))->read('%PDF-1.7');
        expect($read->state)->toBe(PopplerTool::TOO_SLOW)->and($read->pages)->toBe([]);
    });
});

describe('files that are not good', function () {
    it('answers a broken file, one with a password and one that is no PDF in words, without a page', function () {
        requirePoppler();
        requireQpdf();
        [$plain, $locked] = [tempnam(sys_get_temp_dir(), 'el-t-'), tempnam(sys_get_temp_dir(), 'el-t-')];
        file_put_contents($plain, pagePdf([plainLines()]));
        exec('qpdf --encrypt open open 256 -- '.escapeshellarg($plain).' '.escapeshellarg($locked), $out, $code);
        $files = [
            PopplerTool::PASSWORD => (string) file_get_contents($locked),
            PopplerTool::BROKEN => "%PDF-1.7\n".str_repeat('not a file ', 500),
        ];
        unlink($plain);
        unlink($locked);
        expect($code)->toBe(0);
        Log::spy();
        foreach ($files as $state => $pdf) {
            $read = reader()->read($pdf, fn () => throw new RuntimeException('The model is not asked.'));
            expect($read->state)->toBe($state)->and($read->ok())->toBeFalse()->and($read->pages)->toBe([])->and($read->text())->toBe('');
        }
        expect(reader()->read('PK a zip')->state)->toBe(PopplerTool::BROKEN)
            ->and(reader()->read('')->state)->toBe(PopplerTool::BROKEN);
        Log::shouldNotHaveReceived('warning');
        Log::shouldNotHaveReceived('error');
    });

    it('answers 500 full pages in 10 seconds', function () {
        requirePoppler();
        $pages = [];
        for ($p = 1; $p <= 500; $p++) {
            $page = '';
            for ($line = 0; $line < 45; $line++) {
                $page .= letters(72, 750 - 15 * $line, "Page {$p} line {$line}: the monthly price is ".(1000 + $line).' riyals for the shop.', 11);
            }
            $pages[] = $page;
        }
        $pdf = pagePdf($pages);
        $start = microtime(true);
        $read = reader()->read($pdf);
        expect(microtime(true) - $start)->toBeLessThan(getenv('CI') !== false ? 10.0 : 20.0)
            ->and($read->state)->toBeIn([PopplerTool::OK, PopplerTool::TOO_SLOW]);
        if ($read->ok()) {
            expect($read->pages)->toHaveCount(500)->and($read->page(500)->text)->toStartWith('Page 500 line 0:');
        }
    });

    it('makes a small picture of a page, and of a sheet of 200 inches', function () {
        requirePoppler();
        $before = temporaryFiles('el-pdf-*');
        foreach ([pagePdf([plainLines()]), samplePdf('hostile/huge')] as $pdf) {
            $size = getimagesizefromstring((string) app(PopplerTool::class)->picture($pdf, 1));
            expect($size['mime'])->toBe('image/png')->and(max($size[0], $size[1]))->toBe(1568);
        }
        expect(app(PopplerTool::class)->picture(pagePdf([plainLines()]), 2))->toBeNull()
            ->and(leftBehind('el-pdf-*', $before))->toBe([]);
    });

    it('shows the model what a person sees: nothing outside the crop box', function () {
        requirePoppler();
        $picture = imagecreatefromstring((string) app(PopplerTool::class)->picture(pagePdf(["1 0 0 rg 0 0 612 90 re f\n".plainLines()], '/CropBox [0 100 612 792]'), 1));
        $red = 0;
        for ($y = 0; $y < imagesy($picture); $y += 10) {
            $colour = imagecolorsforindex($picture, imagecolorat($picture, 20, $y));
            $red += $colour['red'] > 200 && $colour['green'] < 60 ? 1 : 0;
        }
        expect($red)->toBe(0);
    });
});

describe('the programs', function () {
    it('are not needed: without them the answer is "not available", and the health check says it', function () {
        config(['madad.MM-03c.poppler' => '/nowhere/poppler']);
        expect(reader()->read('%PDF-1.7')->state)->toBe(PopplerTool::NOT_AVAILABLE)
            ->and(app(PopplerTool::class)->picture('%PDF-1.7', 1))->toBeNull();
        Artisan::call('echoledger:health');
        expect(Artisan::output())->toContain('PDF text (pdftotext): not found.');
    });

    it('are refused on a live server when they are too old to keep a hyphen', function () {
        pretendPoppler(['pdftotext' => 'echo "pdftotext version 24.02.0" >&2']);
        $tool = app(PopplerTool::class);
        expect($tool->available())->toBeTrue()->and($tool->keepsHyphens())->toBeFalse();
        app()->detectEnvironment(fn (): string => 'production');
        expect($tool->available())->toBeFalse()
            ->and($tool->trouble())->toBe('24.02.0 is too old: 26.05 or later is needed')
            ->and(reader()->read('%PDF-1.7')->state)->toBe(PopplerTool::NOT_AVAILABLE);
        pretendPoppler(['pdftotext' => 'echo "pdftotext version 26.12.0" >&2']);
        expect($tool->trouble())->toBeNull();
    });

    it('find no setting of the server, only their fonts', function () {
        putenv('EL_TEST_SECRET=hidden');
        $folder = pretendPoppler(['pdftotext' => 'env; printf "\f"']);
        file_put_contents($folder.'/fonts.conf', '<fontconfig/>');
        try {
            $said = app(PopplerTool::class)->text('/tmp/none', true, 5)['pages'][0];
        } finally {
            putenv('EL_TEST_SECRET');
        }
        expect($said)->toContain('FONTCONFIG_FILE='.$folder.'/fonts.conf')->toContain('PATH=')
            ->not->toContain('EL_TEST_SECRET')->not->toContain('APP_')->not->toContain('DB_')->not->toContain('HOME=');
    });

    it('that crash, hang or answer without end give a state, and a count without the file', function () {
        Log::spy();
        $tool = app(PopplerTool::class);
        pretendPoppler(['pdftotext' => 'echo "Error: secret words of the page" >&2; kill -SEGV $$']);
        expect($tool->text('/tmp/secret-name.pdf', true, 5)['state'])->toBe(PopplerTool::BROKEN);
        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $line, array $with): bool => $with['program'] === 'pdftotext'
            && ! str_contains($line.json_encode($with), 'secret'));
        pretendPoppler(['pdftotext' => 'exec sleep 30']);
        $start = microtime(true);
        expect($tool->text('/tmp/none', true, 0.3)['state'])->toBe(PopplerTool::TOO_SLOW)->and(microtime(true) - $start)->toBeLessThan(5.0);
        pretendPoppler(['pdftotext' => 'exec yes "the same line again and again and again and again and again"']);
        expect($tool->text('/tmp/none', true, 8)['state'])->toBe(PopplerTool::BROKEN);
    });
});

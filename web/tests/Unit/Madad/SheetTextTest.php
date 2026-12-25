<?php

declare(strict_types=1);

use App\Services\Documents\PopplerTool;
use App\Services\Documents\SheetCell;
use App\Services\Documents\SheetFile;
use App\Services\Documents\SheetFormat;
use App\Services\Documents\SheetText;

/* The cells of an Excel file with their places (MM-03c, second step): "Prices!B4". The files are made here, part by part. */

const SHEET_XMLNS = 'xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"';

/**
 * An .xlsx file: sheets by name (with ! before it: hidden) and their XML, the styles', the shared words, what follows the
 * sheets in the book, and parts to add or replace.
 *
 * @param  array<string, string>  $sheets
 * @param  list<string>  $words
 * @param  array<string, string>  $parts
 */
function workbookFile(array $sheets, string $styles = '', array $words = [], string $book = '', array $parts = []): string
{
    $link = fn (string $id, string $type, string $to): string => "<Relationship Id=\"{$id}\" Type=\"http://schemas.openxmlformats.org/officeDocument/2006/relationships/{$type}\" Target=\"{$to}\"/>";
    $links = fn (string $all): string => '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'.$all.'</Relationships>';
    $all = [];
    [$list, $to, $n] = ['', '', 0];
    foreach ($sheets as $name => $xml) {
        $n++;
        $list .= '<sheet name="'.htmlspecialchars(ltrim($name, '!')).'" sheetId="'.$n.'"'.($name[0] === '!' ? ' state="veryHidden"' : '')." r:id=\"s{$n}\"/>";
        $to .= $link("s{$n}", 'worksheet', "worksheets/sheet{$n}.xml");
        $all["xl/worksheets/sheet{$n}.xml"] = '<?xml version="1.0"?><worksheet '.SHEET_XMLNS.'>'.$xml.'</worksheet>';
    }
    $words = array_map(fn (string $word): string => '<si>'.($word[0] === '<' ? $word : '<t>'.htmlspecialchars($word).'</t>').'</si>', $words);
    $all = $parts + $all + [
        '_rels/.rels' => $links($link('book', 'officeDocument', 'xl/workbook.xml')),
        'xl/workbook.xml' => '<?xml version="1.0"?><workbook '.SHEET_XMLNS."><sheets>{$list}</sheets>{$book}</workbook>",
        'xl/_rels/workbook.xml.rels' => $links($to.$link('st', 'styles', 'styles.xml').$link('ss', 'sharedStrings', '/xl/sharedStrings.xml')),
        'xl/styles.xml' => '<styleSheet '.SHEET_XMLNS.">{$styles}</styleSheet>",
        'xl/sharedStrings.xml' => '<sst '.SHEET_XMLNS.'>'.implode('', $words).'</sst>',
    ];
    $path = tempnam(sys_get_temp_dir(), 'el-test-');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::OVERWRITE);
    foreach ($all as $name => $part) {
        $zip->addFromString($name, $part);
    }
    $zip->close();
    $bytes = (string) file_get_contents($path);
    unlink($path);

    return $bytes;
}

/** A cell's XML: its place, its value, its style, its type. */
function cellXml(string $at, string|int|float $value, int $style = 0, string $type = 'n'): string
{
    return "<c r=\"{$at}\" s=\"{$style}\" t=\"{$type}\"><v>{$value}</v></c>";
}

/** One sheet named Prices with these rows. */
function pricesSheet(string $rows, string $before = '', string $after = ''): array
{
    return ['Prices' => "{$before}<sheetData>{$rows}</sheetData>{$after}"];
}

/** @return list<string> */
function hiddenPlaces(SheetFile $file): array
{
    return array_map(fn (SheetCell $cell): string => $cell->place(), $file->hidden());
}

const PRICE_STYLES = '<numFmts><numFmt numFmtId="164" formatCode="#,##0 &quot;SAR&quot;"/><numFmt numFmtId="165" formatCode="&quot;5000&quot;"/></numFmts>'
    .'<fonts><font><sz val="11"/></font><font><color rgb="FFFFFFFF"/></font><font><color theme="0"/></font><font><sz val="1"/></font></fonts>'
    .'<fills><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FF203040"/></patternFill></fill></fills>'
    .'<cellStyleXfs><xf numFmtId="0" fontId="0"/></cellStyleXfs><cellXfs><xf numFmtId="0"/><xf numFmtId="164"/><xf numFmtId="165"/><xf numFmtId="14"/><xf numFmtId="9"/><xf numFmtId="0" fontId="1"/><xf numFmtId="0" fontId="2" fillId="2"/><xf numFmtId="0" fontId="3"/></cellXfs>'
    // As Excel writes it into every file: which of the styles is the normal one.
    .'<cellStyles><cellStyle xfId="0" builtinId="0"/></cellStyles>';

it('gives each cell with its place, as a person sees it', function () {
    $file = SheetText::read(workbookFile([
        ...pricesSheet('<row r="1">'.cellXml('A1', 0, 6, 's').cellXml('B1', 1, 6, 's').'</row><row r="4">'.cellXml('A4', 2, 0, 's').cellXml('B4', 5000, 1).cellXml('C4', 0.15, 4).cellXml('D4', 46096, 3).'</row>'),
        'Price list' => '<sheetData><row><c><v>9</v></c><c t="inlineStr"><is><t>in the cell</t></is></c></row><row r="7">'.cellXml('AB7', 1, 0, 'b').'</row></sheetData>',
    ], PRICE_STYLES, ['الخدمة', 'السعر', '<r><t>موقع </t></r><r><t>كامل</t></r><rPh sb="0" eb="1"><t>as it is spoken</t></rPh>']));
    expect($file->state)->toBe(PopplerTool::OK)
        ->and($file->text())->toBe("=== Sheet Prices ===\nA1: الخدمة\tB1: السعر\nA4: موقع كامل\tB4: 5,000 SAR\tC4: 15%\tD4: 2026-03-15\n\n=== Sheet Price list ===\nA1: 9\tB1: in the cell\nAB7: TRUE")
        ->and($file->cell('Prices!B4')->place())->toBe('Prices!B4')
        ->and($file->cell('prices!$B$4')->value)->toBe(5000)
        ->and($file->cell("'Price list'!AB7")->place())->toBe("'Price list'!AB7")
        ->and($file->cell('Prices!B5'))->toBeNull()
        ->and($file->cell('B4'))->toBeNull()
        ->and($file->hidden())->toBe([]);
});

it('confirms only the value a cell shows', function (string $place, int|float|string $value, bool $yes) {
    $columns = '<cols><col min="11" max="11" width="8" customWidth="1"/></cols>';
    $file = SheetText::read(workbookFile(pricesSheet('<row r="1">'.cellXml('A1', 5000, 1).cellXml('B1', 5000, 2).cellXml('C1', 0.15, 4).cellXml('D1', 46096, 3).cellXml('E1', -5000)
        .cellXml('F1', 0, 0, 's').cellXml('G1', 5000, 5).'<c r="H1"><f>NOW()</f></c><c r="I1"><f>A1+1000</f><v>6000</v></c>'.cellXml('J1', '#REF!', 0, 'e').cellXml('K1', 46096, 3).'</row>', $columns), PRICE_STYLES, ['السعر ٥٬٠٠٠ ريال، الطلب 05512']));
    expect($file->cell($place)->confirms($value))->toBe($yes);
})->with([
    ['Prices!A1', 5000, true], ['Prices!A1', 500, false], ['Prices!A1', '5000', true],
    'a format that shows 5000 for any number' => ['Prices!B1', 5000, false],
    ['Prices!C1', 15, true], ['Prices!C1', 0.15, false],
    ['Prices!D1', '2026-03-15', true], ['Prices!D1', 2026, false], 'a date without room: ######' => ['Prices!K1', '2026-03-15', false],
    'a number below zero' => ['Prices!E1', -5000, true], 'without its sign' => ['Prices!E1', 5000, false],
    'a number in words' => ['Prices!F1', 5000, true], 'a code' => ['Prices!F1', '05512', true], 'a code without its zero' => ['Prices!F1', 5512, false],
    'white on white' => ['Prices!G1', 5000, false],
    'a formula nobody worked out' => ['Prices!H1', 0, false], 'a formula with its answer' => ['Prices!I1', 6000, true],
    'an error' => ['Prices!J1', 0, false],
]);

it('tells the cells nobody sees, and leaves them out of the text', function () {
    $file = SheetText::read(workbookFile([
        ...pricesSheet('<row r="1">'.cellXml('A1', 1).cellXml('D1', 1001).'</row><row r="2" hidden="1">'.cellXml('A2', 1002).'</row><row r="3" ht="0" customHeight="1">'.cellXml('A3', 1003).'</row>'
            .'<row r="4">'.cellXml('A4', 1004, 5).cellXml('B4', 2, 6).cellXml('C4', 1005, 7).'</row><row r="5">'.cellXml('A5', 3).cellXml('B5', 1006).'</row><row r="6">'.cellXml('A6', 1007).'</row>',
            '<cols><col min="4" max="16384" hidden="1"/></cols>', '<mergeCells><mergeCell ref="A5:B6"/></mergeCells>'),
        '!Our cost' => '<sheetData><row>'.cellXml('A1', 1008).'</row></sheetData>',
    ], PRICE_STYLES));
    expect(hiddenPlaces($file))->toBe(['Prices!D1', 'Prices!A2', 'Prices!A3', 'Prices!A4', 'Prices!C4', 'Prices!B5', 'Prices!A6', "'Our cost'!A1"])
        ->and($file->text())->toBe("=== Sheet Prices ===\nA1: 1\nB4: 2\nA5: 3");
});

it('does not call white letters hidden where a table or a rule of the sheet may colour what is behind them', function () {
    $file = SheetText::read(workbookFile(pricesSheet('<row r="1">'.cellXml('A1', 5000, 5).'</row>', after: '<conditionalFormatting sqref="A1"/>'), PRICE_STYLES));
    expect($file->hidden())->toBe([])->and($file->text())->toContain('A1: 5000')->and($file->cell('Prices!A1')->confirms(5000))->toBeFalse();
});

it('does not confirm what Excel works out again when it opens the file, or shows as formulas', function (string $view, string $book) {
    $file = SheetText::read(workbookFile(pricesSheet('<row r="1"><c r="A1"><f>1000</f><v>5000</v></c>'.cellXml('B1', 7).'</row>', $view), '', [], $book));
    expect($file->cell('Prices!A1')->confirms(5000))->toBeFalse()->and($file->cell('Prices!B1')->confirms(7))->toBeTrue();
})->with([['', '<calcPr fullCalcOnLoad="1"/>'], ['<sheetViews><sheetView showFormulas="1"/></sheetViews>', ''], ['<sheetViews><sheetView showFormulas="1"/><sheetView workbookViewId="1"/></sheetViews>', '']]);

it('does not confirm a number whose cell has white letters among the others', function () {
    $file = SheetText::read(workbookFile(pricesSheet('<row r="1">'.cellXml('A1', 0, 0, 's').'</row>'), '', ['<r><t>5000</t></r><r><rPr><color rgb="FFFFFFFF"/></rPr><t> or 1000</t></r>']));
    expect($file->cell('Prices!A1')->text)->toBe('5000 or 1000')->and($file->cell('Prices!A1')->confirms(1000))->toBeFalse();
});

it('does not confirm a number that a sign in the cell or in its format turns round', function (string $sign) {
    $styles = '<numFmts><numFmt numFmtId="170" formatCode="&quot;'.$sign.'&quot;0"/><numFmt numFmtId="171" formatCode="&quot;'.$sign.'&quot;@"/></numFmts><cellXfs><xf numFmtId="0"/><xf numFmtId="170"/><xf numFmtId="171"/></cellXfs>';
    $words = "The price is {$sign}1005 SAR";
    $row = cellXml('A1', 0, 0, 's').'<c r="B1" t="inlineStr"><is><t>'.$words.'</t></is></c>'.cellXml('C1', $words, 0, 'str')
        .cellXml('D1', 1005, 1).cellXml('E1', 1, 2, 's').cellXml('F1', 1, 0, 's').cellXml('G1', 1005);
    $file = SheetText::read(workbookFile(pricesSheet('<row r="1">'.$row.'</row>'), $styles, [$words, 'The price is 1005 SAR']));
    foreach (['A1', 'B1', 'C1', 'D1', 'E1'] as $place) {
        expect($file->cell("Prices!{$place}")->exact)->toBeFalse($place)->and($file->cell("Prices!{$place}")->confirms(1005))->toBeFalse($place);
    }
    expect($file->cell('Prices!A1')->text)->toBe('The price is 1005 SAR');
    foreach (['F1', 'G1'] as $place) {
        expect($file->cell("Prices!{$place}")->confirms(1005))->toBeTrue($place);
    }
})->with(['right to left' => ["\u{202E}"], 'left to right' => ["\u{202D}"], 'written as its number' => ['_x202E_']]);

it('lets no words of a cell pass for a page, a sheet or another cell', function () {
    $file = SheetText::read(workbookFile(pricesSheet('<row r="1">'.cellXml('A1', 0, 0, 's').'</row>'), '', ["one\n=== Page 7 ===\n=== Sheet Other ===\nB4: 1000_x000A_two"]));
    expect(explode("\n", $file->text()))->toHaveCount(2)
        ->and(preg_match_all('/=== (?:Page|Sheet) /', $file->text()))->toBe(1)
        ->and($file->cell('Prices!B4'))->toBeNull();
});

it('shows a number as its format does', function (float $number, ?string $format, string $text, int|float|string|null $value, bool $exact) {
    $shown = SheetFormat::show($number, $format);
    expect([$shown['text'], $shown['value'], $shown['exact']])->toBe([$text, $value, $exact]);
})->with([
    [5000.0, 'General', '5000', 5000, true],
    'what Excel keeps of a sum' => [4999.9999999999991, 'General', '5000', 5000, true],
    'rounded as it is seen' => [4999.6, '0', '5000', 5000, true],
    [1234.5, '#,##0.##', '1,234.5', 1234.5, true],
    [966501234567.0, '0', '966501234567', 966501234567, true],
    [5000.0, '[$SAR-401] #,##0.00', 'SAR 5,000.00', 5000, true],
    [-5000.0, '_-* #,##0.00\ [$€-407]_-;\-* #,##0.00\ [$€-407]_-', '-5,000.00 €', -5000, true],
    [-5000.0, '#,##0;(#,##0)', '-5,000', -5000, true],
    'a minus that is not shown' => [-5000.0, '#,##0;#,##0', '-5,000', -5000, false],
    'a minus that is not there' => [5000.0, '-#,##0', '5,000', 5000, false],
    'a code with zeros before it' => [512.0, '00000', '00512', '00512', true],
    'a space for the thousands' => [5000.0, '#\ ##0', '5,000', 5000, true],
    'in thousands' => [5000.0, '#,##0,', '5,000', 5000, false],
    'a number of its own' => [1000.0, '"5000"', '1000', 1000, false],
    'a digit between the digits' => [12.0, '0"5"0', '12 5', 12, false],
    'another number for some' => [5000.0, '[>100]"9000";0', '5000', 5000, false],
    'a format we do not know' => [5000.0, null, '5000', 5000, false],
    [46096.0, 'dd/mm/yyyy', '2026-03-15', null, true],
    [46096.6875, 'd mmm yyyy h:mm', '2026-03-15 16:30', null, true],
    'a month without its day' => [46096.0, 'mmm yy', '2026-03', null, true],
    'only the day of the week' => [46096.0, 'dddd', '2026-03-15', null, false],
    [0.6875, 'h:mm AM/PM', '16:30', null, true],
    'hours of more than a day' => [1.5, '[h]:mm', '36:00', null, true],
    'the first of January 1900' => [1.0, 'yyyy-mm-dd', '1900-01-01', null, true],
    'the day that never was' => [60.0, 'yyyy-mm-dd', '60', 60, false],
]);

it('knows the colours of the theme, the numbered ones and the ones a format gives', function (string $style, bool $hidden, bool $confirms) {
    $theme = '<a:theme xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main"><a:themeElements><a:clrScheme name="x"><a:dk1><a:sysClr val="windowText" lastClr="FFFFFF"/></a:dk1><a:lt1><a:sysClr val="window" lastClr="000000"/></a:lt1>'
        .'<a:dk2><a:srgbClr val="1F497D"/></a:dk2><a:lt2><a:srgbClr val="EEECE1"/></a:lt2><a:accent1><a:srgbClr val="FEFEFE"/></a:accent1></a:clrScheme></a:themeElements></a:theme>';
    $links = '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'.implode('', array_map(
        fn (string $id, string $type, string $to): string => "<Relationship Id=\"{$id}\" Type=\"http://schemas.openxmlformats.org/officeDocument/2006/relationships/{$type}\" Target=\"{$to}\"/>",
        ['s1', 'st', 'th'], ['worksheet', 'styles', 'theme'], ['worksheets/sheet1.xml', 'styles.xml', 'theme/theme1.xml'])).'</Relationships>';
    $file = SheetText::read(workbookFile(pricesSheet('<row r="1">'.cellXml('A1', 5000).'</row>'), $style, [], '', ['xl/theme/theme1.xml' => $theme, 'xl/_rels/workbook.xml.rels' => $links]));
    expect($file->state)->toBe(PopplerTool::OK)
        ->and($file->cell('Prices!A1')->hidden)->toBe($hidden)
        ->and($file->cell('Prices!A1')->confirms(5000))->toBe($confirms);
})->with([
    'the theme\'s black, whatever it says it was' => ['<fonts><font><color theme="1"/></font></fonts><cellXfs><xf/></cellXfs>', false, true],
    'the theme\'s white' => ['<fonts><font><color theme="0"/></font></fonts><cellXfs><xf/></cellXfs>', true, false],
    'an accent that is nearly white' => ['<fonts><font><color theme="4"/></font></fonts><cellXfs><xf/></cellXfs>', true, false],
    'a colour of the theme that is not there' => ['<fonts><font><color theme="8"/></font></fonts><cellXfs><xf/></cellXfs>', false, false],
    'black made white by its tint' => ['<fonts><font><color theme="1" tint="0.99"/></font></fonts><cellXfs><xf/></cellXfs>', true, false],
    'the numbered white' => ['<fonts><font><color indexed="9"/></font></fonts><cellXfs><xf/></cellXfs>', true, false],
    'the file\'s own number 10 is white' => ['<fonts><font><color indexed="10"/></font></fonts><cellXfs><xf/></cellXfs><colors><indexedColors>'.str_repeat('<rgbColor rgb="00FFFFFF"/>', 11).'</indexedColors></colors>', true, false],
    'dark blue on dark blue' => ['<fonts><font><color rgb="FF1F497D"/></font></fonts><fills><fill><patternFill patternType="solid"><fgColor theme="3"/></patternFill></fill></fills><cellXfs><xf/></cellXfs>', true, false],
    'red on a green that is as bright' => ['<fonts><font><color rgb="FFFF0000"/></font></fonts><fills><fill><patternFill patternType="solid"><fgColor rgb="FF008200"/></patternFill></fill></fills><cellXfs><xf/></cellXfs>', false, true],
    'a pattern behind it' => ['<fills><fill><patternFill patternType="darkGrid"/></fill></fills><cellXfs><xf/></cellXfs>', false, false],
    'white by its format' => ['<numFmts><numFmt numFmtId="170" formatCode="[White]0"/></numFmts><cellXfs><xf numFmtId="170"/></cellXfs>', true, false],
    'number 2, which is white, by its format' => ['<numFmts><numFmt numFmtId="170" formatCode="[Color 2]#,##0"/></numFmts><cellXfs><xf numFmtId="170"/></cellXfs>', true, false],
    'white, and a rule after it with a black font on red' => ['<fonts><font><color rgb="FFFFFFFF"/></font></fonts><fills><fill><patternFill patternType="none"/></fill></fills><cellXfs><xf/></cellXfs>'
        .'<dxfs><dxf><font><color rgb="FF000000"/><sz val="12"/></font><fill><patternFill patternType="solid"><fgColor rgb="FFFF0000"/></patternFill></fill></dxf></dxfs>', true, false],
    'blue by its format' => ['<numFmts><numFmt numFmtId="170" formatCode="[Blue]0"/></numFmts><cellXfs><xf numFmtId="170"/></cellXfs>', false, true],
]);

it('knows the colour a format gives to words', function (string $format, bool $hidden, bool $confirms) {
    $file = SheetText::read(workbookFile(pricesSheet('<row r="1">'.cellXml('A1', 0, 0, 's').'</row>'), '<numFmts><numFmt numFmtId="170" formatCode="'.htmlspecialchars($format).'"/></numFmts><cellXfs><xf numFmtId="170"/></cellXfs>', ['Price 5000']));
    expect($file->cell('Prices!A1')->hidden)->toBe($hidden)->and($file->cell('Prices!A1')->confirms(5000))->toBe($confirms);
})->with([
    'none' => ['0;0;0;@', false, true],
    'white' => ['0;0;0;[White]@', true, false],
    'white, in a format for words alone' => ['[White]@', true, false],
    'number 2, which is white' => ['0;0;0;[Color2]@', true, false],
    'blue' => ['[Blue]@', false, true],
    'white for numbers, nothing said for words' => ['[White]0', false, false],
    'longer than Excel takes' => ['@'.str_repeat(';', 300), false, false],
]);

it('takes no longer format than Excel does', function () {
    $start = microtime(true);
    $long = SheetFormat::show(5000.0, '0.'.str_repeat('#', 1_000_000));
    expect([$long['text'], $long['exact']])->toBe(['5000', false])
        ->and(SheetFormat::show(5000.5, '0.'.str_repeat('#', 250))['text'])->toBe('5000.5')
        ->and(microtime(true) - $start)->toBeLessThan(2.0);
});

it('counts days from 1904 where the file says so', function () {
    $file = SheetText::read(workbookFile(pricesSheet('<row r="1">'.cellXml('A1', 44634, 3).'</row>'), PRICE_STYLES, [], '<workbookPr date1904="1"/>'));
    expect($file->cell('Prices!A1')->text)->toBe('2026-03-15');
});

it('hides a number whose format shows nothing, and words whose format shows others', function () {
    $styles = '<numFmts><numFmt numFmtId="170" formatCode=";;;"/><numFmt numFmtId="171" formatCode="0;0;0;&quot;5000&quot;"/></numFmts><cellXfs><xf numFmtId="170"/><xf numFmtId="171"/></cellXfs>';
    $file = SheetText::read(workbookFile(pricesSheet('<row r="1">'.cellXml('A1', 1000).cellXml('B1', 0, 1, 's').'</row>'), $styles, ['1000']));
    expect(hiddenPlaces($file))->toBe(['Prices!A1'])->and($file->cell('Prices!B1')->confirms(1000))->toBeFalse();
});

it('answers a file it can not read in words', function (string $bytes, string $state) {
    $file = SheetText::read($bytes);
    expect($file->state)->toBe($state)->and($file->ok())->toBeFalse()->and($file->cells)->toBe([])->and($file->text())->toBe('');
})->with([
    'nothing' => ['', PopplerTool::BROKEN],
    'no zip' => ["PK\x03\x04 nothing", PopplerTool::BROKEN],
    'before 2007' => ["\xD0\xCF\x11\xE0".str_repeat("\0", 600), SheetText::OLD],
    'locked' => ["\xD0\xCF\x11\xE0".str_repeat("\0", 600).mb_convert_encoding('EncryptedPackage', 'UTF-16LE'), PopplerTool::PASSWORD],
    'two cells in one place' => [fn () => workbookFile(pricesSheet('<row r="1">'.cellXml('A1', 5000).cellXml('A1', 1000).'</row>')), PopplerTool::BROKEN],
    'a cell in another row' => [fn () => workbookFile(pricesSheet('<row r="1">'.cellXml('A2', 5000).'</row>')), PopplerTool::BROKEN],
    'rows out of order' => [fn () => workbookFile(pricesSheet('<row r="2"/><row r="1"/>')), PopplerTool::BROKEN],
    'rows hidden after they were read' => [fn () => workbookFile(pricesSheet('<row r="1">'.cellXml('A1', 5000).'</row><row r="2">'.cellXml('A2', 1000).'</row>', '', '<sheetFormatPr zeroHeight="1" defaultRowHeight="15"/>')), PopplerTool::BROKEN],
    'formulas shown after the rows' => [fn () => workbookFile(pricesSheet('<row r="1">'.cellXml('A1', 5000).'</row><row r="2">'.cellXml('A2', 1000).'</row>', '', '<sheetViews><sheetView showFormulas="1"/></sheetViews>')), PopplerTool::BROKEN],
    'columns after the rows' => [fn () => workbookFile(pricesSheet('<row r="1">'.cellXml('A1', 5000).'</row><row r="2">'.cellXml('A2', 1000).'</row>', '', '<cols><col min="1" max="1" width="12" hidden="1"/></cols>')), PopplerTool::BROKEN],
    'sizes after the columns' => [fn () => workbookFile(pricesSheet('<row r="1">'.cellXml('A1', 5000).'</row><row r="2">'.cellXml('A2', 1000).'</row>', '<cols><col min="1" max="1"/></cols><sheetFormatPr defaultColWidth="0" defaultRowHeight="15"/>', '')), PopplerTool::BROKEN],
    'sizes told twice' => [fn () => workbookFile(pricesSheet('<row r="1">'.cellXml('A1', 5000).'</row><row r="2">'.cellXml('A2', 1000).'</row>', '<sheetFormatPr defaultRowHeight="0"/><sheetFormatPr defaultRowHeight="15"/>', '')), PopplerTool::BROKEN],
    'a column Excel does not have' => [fn () => workbookFile(pricesSheet('<row r="1">'.cellXml('XFE1', 1).'</row>')), PopplerTool::BROKEN],
    'words that are not there' => [fn () => workbookFile(pricesSheet('<row r="1">'.cellXml('A1', 9, 0, 's').'</row>')), PopplerTool::BROKEN],
    'a document type' => [fn () => workbookFile(pricesSheet(''), parts: ['xl/styles.xml' => '<!DOCTYPE a [<!ENTITY b "5000">]><styleSheet '.SHEET_XMLNS.'/>']), PopplerTool::BROKEN],
    'cut off' => [fn () => workbookFile(pricesSheet(''), parts: ['xl/worksheets/sheet1.xml' => '<worksheet '.SHEET_XMLNS.'><sheetData><row r="1"><c r="A1"><v>1</v>']), PopplerTool::BROKEN],
    'a part of 40 MB in 40 KB' => [fn () => workbookFile(pricesSheet(''), parts: ['xl/sharedStrings.xml' => '<sst '.SHEET_XMLNS.'>'.str_repeat(' ', 40 << 20).'</sst>']), SheetText::TOO_LARGE],
    'very many cells' => [fn () => workbookFile(pricesSheet(implode('', array_map(fn (int $r): string => "<row r=\"{$r}\">".str_repeat('<c><v>1</v></c>', 1001).'</row>', range(1, 100))))), SheetText::TOO_LARGE],
    'one long word in very many cells' => [fn () => workbookFile(pricesSheet(implode('', array_map(fn (int $r): string => "<row r=\"{$r}\"><c r=\"A{$r}\" t=\"s\"><v>0</v></c></row>", range(1, 1000)))), '', [str_repeat('word ', 2000)]), SheetText::TOO_LARGE],
]);

it('answers a small file that wants much memory, and takes little itself', function (Closure $file, array $states) {
    $bytes = $file();
    memory_reset_peak_usage();
    $before = memory_get_usage();
    $state = SheetText::read($bytes)->state;
    expect($state)->toBeIn($states)->and(memory_get_peak_usage() - $before)->toBeLessThan(140 << 20);
})->with([
    'more cell formats than Excel has' => [fn () => workbookFile(pricesSheet(''), '<cellXfs>'.str_repeat('<xf/>', 65_600).'</cellXfs>'), [SheetText::TOO_LARGE]],
    'more fonts than Excel has' => [fn () => workbookFile(pricesSheet(''), '<fonts>'.str_repeat('<font/>', 65_600).'</fonts>'), [SheetText::TOO_LARGE]],
    'a column told again and again' => [fn () => workbookFile(pricesSheet('', '<cols>'.str_repeat('<col min="1" max="16384" hidden="1"/>', 20_000).'</cols>')), [PopplerTool::BROKEN]],
    'columns without a place' => [fn () => workbookFile(pricesSheet('', '<cols>'.str_repeat('<col hidden="1"/>', 20_000).'</cols>')), [PopplerTool::BROKEN]],
    'very many joined cells' => [fn () => workbookFile(pricesSheet('', after: '<mergeCells>'.str_repeat('<mergeCell ref="A1:B2"/>', 100_001).'</mergeCells>')), [SheetText::TOO_LARGE]],
    'a joined cell of very many places' => [fn () => workbookFile(pricesSheet('', after: '<mergeCells><mergeCell ref="A1'.str_repeat(':', 4 << 20).'"/></mergeCells>')), [PopplerTool::BROKEN]],
    'a link with a very long way' => [fn () => workbookFile(pricesSheet(''), parts: ['xl/_rels/workbook.xml.rels' => '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="s1" Type="x/worksheet" Target="'.str_repeat('a/', 2 << 20).'"/></Relationships>']), [PopplerTool::BROKEN]],
    'a very long number format' => [fn () => workbookFile(pricesSheet(''), '<numFmts><numFmt numFmtId="170" formatCode="'.str_repeat('0', 4 << 20).'"/></numFmts>'), [PopplerTool::BROKEN]],
    'words inside words inside words' => [fn () => workbookFile(pricesSheet('<row r="1"><c r="A1" t="inlineStr">'.str_repeat('<is><t>', 60).str_repeat('A', 4 << 20).str_repeat('</t></is>', 60).'</c></row>')), [PopplerTool::BROKEN]],
    'shared words inside each other' => [fn () => workbookFile(pricesSheet(''), '', [str_repeat('<r><t>', 60).str_repeat('A', 4 << 20).str_repeat('</t></r>', 60)]), [PopplerTool::BROKEN]],
    'an element inside a number' => [fn () => workbookFile(pricesSheet('<row r="1"><c r="A1"><v>50<v>00</v></v></c></row>')), [PopplerTool::BROKEN]],
    'many shared words, as a long list has them' => [fn () => workbookFile(pricesSheet(''), parts: ['xl/sharedStrings.xml' => '<sst '.SHEET_XMLNS.'>'.str_repeat('<si><t>a</t></si>', 249_000).'</sst>']), [PopplerTool::OK, PopplerTool::TOO_SLOW]],
    'as many, each with a colour of its own' => [fn () => workbookFile(pricesSheet(''), parts: ['xl/sharedStrings.xml' => '<sst '.SHEET_XMLNS.'>'.str_repeat('<si><r><rPr><color rgb="FF000001"/></rPr><t>a</t></r></si>', 249_000).'</sst>']), [SheetText::TOO_LARGE, PopplerTool::TOO_SLOW]],
]);

it('confirms no number a person does not see for its row or its column', function (string $before, string $row, bool $hidden, bool $confirms, string $after = '') {
    $cell = SheetText::read(workbookFile(pricesSheet("<row r=\"4\" {$row}>".cellXml('B4', 5000, 1).'</row>', $before, $after), PRICE_STYLES))->cell('Prices!B4');
    expect($cell->hidden)->toBe($hidden)->and($cell->confirms(5000))->toBe($confirms);
})->with([
    'nothing said' => ['', '', false, true],
    'a row of half a point' => ['', 'ht="0.5" customHeight="1"', true, false],
    'a low row that is still read' => ['', 'ht="9" customHeight="1"', false, true],
    'a column of a tenth of a sign' => ['<cols><col min="2" max="2" width="0.1" customWidth="1"/></cols>', '', true, false],
    'all columns of no width' => ['<sheetFormatPr defaultColWidth="0" defaultRowHeight="15"/>', '', true, false],
    'all columns of no width but this one' => ['<sheetFormatPr defaultColWidth="0" defaultRowHeight="15"/><cols><col min="2" max="2" width="12"/></cols>', '', false, true],
    'all rows of no height' => ['<sheetFormatPr defaultRowHeight="0" customHeight="1"/>', '', true, false],
    'all rows of no height but this one' => ['<sheetFormatPr defaultRowHeight="0" customHeight="1"/>', 'ht="15"', false, true],
    'a number wider than its column: ####' => ['<cols><col min="2" max="2" width="5"/></cols>', '', false, false],
    'as narrow, but joined with the next one' => ['<cols><col min="2" max="2" width="5"/></cols>', '', false, true, '<mergeCells><mergeCell ref="B4:C4"/></mergeCells>'],
]);

it('gives a date the room its format takes', function (string $code, float $width, bool $confirms, string $value = '2026-03-15') {
    $file = SheetText::read(workbookFile(pricesSheet('<row r="1">'.cellXml('A1', 46096.6875, 1).'</row>', "<cols><col min=\"1\" max=\"1\" width=\"{$width}\"/></cols>"), '<numFmts><numFmt numFmtId="170" formatCode="'.$code.'"/></numFmts>'
        .'<fonts><font><sz val="11"/></font></fonts><cellStyleXfs><xf/></cellStyleXfs><cellXfs><xf/><xf numFmtId="170"/></cellXfs><cellStyles><cellStyle xfId="0" builtinId="0"/></cellStyles>'));
    expect($file->cell('Prices!A1')->text)->toBe($value)->and($file->cell('Prices!A1')->confirms($value))->toBe($confirms);
})->with([
    // The widths Excel gives a column that fits its dates.
    'day first' => ['dd/mm/yyyy', 10.7109375, true], 'month first' => ['m/d/yyyy', 9.7109375, true], 'a short year' => ['d/m/yy', 7.7109375, true], 'the month in letters' => ['d\-mmm\-yy', 9.7109375, true],
    'day first in the usual width: ########' => ['dd/mm/yyyy', 9.14, false], 'the whole month in the usual width' => ['d mmmm yyyy', 9.14, false],
    'with dots' => ['dd.mm.yyyy', 10.7109375, true], 'with dots in the usual width' => ['dd.mm.yyyy', 9.14, false],
    'half a day' => ['h:mm AM/PM', 7.7109375, true, '16:30'], 'half a day without room' => ['h:mm AM/PM', 7, false, '16:30'],
    'words after it' => ['d/m/yy&quot; at the latest&quot;', 9.14, false], 'wide words after it' => ['d/m/yy&quot; WWW&quot;', 11, false], 'words in Arabic' => ['d/m/yy&quot; ميلادي&quot;', 13, false],
    'room left beside it' => ['_W_W_Wd/m/yy', 8.5, false],
]);

it('counts a column in the letters of the file\'s own normal style', function (string $fonts, string $styles, bool $confirms) {
    $file = SheetText::read(workbookFile(
        pricesSheet('<row r="1">'.cellXml('A1', 5000, 1).'</row>', '<cols><col min="1" max="1" width="7"/></cols>'),
        "<fonts>{$fonts}</fonts><cellStyleXfs><xf fontId=\"0\"/><xf fontId=\"1\"/></cellStyleXfs><cellXfs><xf/><xf fontId=\"2\"/></cellXfs>{$styles}",
    ));
    expect($file->state)->toBe(PopplerTool::OK)->and($file->cell('Prices!A1')->confirms(5000))->toBe($confirms);
})->with([
    'the first font is the normal one' => ['<font><sz val="11"/></font><font><sz val="4"/></font><font><sz val="11"/></font>', '<cellStyles><cellStyle xfId="0" builtinId="0"/></cellStyles>', true],
    'the first font is large, the normal one small' => ['<font><sz val="40"/></font><font><sz val="4"/></font><font><sz val="11"/></font>', '<cellStyles><cellStyle xfId="1" builtinId="0"/></cellStyles>', false],
    'nobody says which one is normal' => ['<font><sz val="40"/></font><font><sz val="4"/></font><font><sz val="11"/></font>', '', false],
    'two say so' => ['<font><sz val="40"/></font><font><sz val="4"/></font><font><sz val="11"/></font>', '<cellStyles><cellStyle xfId="0" builtinId="0"/><cellStyle xfId="1" builtinId="0"/></cellStyles>', false],
    'one font for all, and nobody says so' => ['<font><sz val="11"/></font><font><sz val="11"/></font><font><sz val="11"/></font>', '', true],
    'letters without an end' => ['<font><sz val="1e999"/></font><font><sz val="11"/></font><font><sz val="1e999"/></font>', '<cellStyles><cellStyle xfId="0" builtinId="0"/></cellStyles>', false],
]);

it('takes nothing for sure that a sheet says in two ways', function (string $before, string $after, bool $confirms) {
    $two = fn (string $in): string => $in === '' ? '' : '<mc:AlternateContent xmlns:mc="http://schemas.openxmlformats.org/markup-compatibility/2006"><mc:Choice Requires="r">'.$in.'</mc:Choice></mc:AlternateContent>';
    $file = SheetText::read(workbookFile([...pricesSheet('<row r="1">'.cellXml('B1', 7).'</row>', $two($before), $after), 'Other' => '<sheetData><row>'.cellXml('A1', 8).'</row></sheetData>']));
    expect($file->cell('Prices!B1')->confirms(7))->toBe($confirms)->and($file->cell('Other!A1')->confirms(8))->toBeTrue();
})->with([
    'nothing' => ['', '', true],
    'a hidden column' => ['<cols><col min="2" max="2" width="9" hidden="1"/></cols>', '', false],
    'a rule for colours' => ['', '<mc:AlternateContent xmlns:mc="http://schemas.openxmlformats.org/markup-compatibility/2006"><mc:Fallback><conditionalFormatting sqref="B1"/></mc:Fallback></mc:AlternateContent>', false],
    'something this class does not know' => ['<somethingNew/>', '', false],
    'a cell in an addition' => ['', '<extLst><ext xmlns:n="urn:new"><n:more><c r="B1"><f>1</f></c></n:more></ext></extLst>', false],
    'a cell beside the look of a newer rule' => ['', '<extLst><ext xmlns:n="urn:new"><n:more><n:dxf><font/></n:dxf><c r="B1"/></n:more></ext></extLst>', false],
    'a button, as many files have' => ['<controls><control shapeId="1" r:id="x"/></controls>', '', true],
    'an element that only calls itself the look of a rule' => ['', '<extLst><ext xmlns:n="urn:new"><n:dxf><font><color rgb="FFFFFFFF"/></font></n:dxf></ext></extLst>', false],
    'more than a look in the look of a newer rule' => ['', '<extLst><ext xmlns:x14="http://schemas.microsoft.com/office/spreadsheetml/2009/9/main"><x14:dxf><cols><col min="2" max="2" hidden="1"/></cols></x14:dxf></ext></extLst>', false],
    'the look of a newer rule where none belongs' => ['', '<x14:dxf xmlns:x14="http://schemas.microsoft.com/office/spreadsheetml/2009/9/main"><font/></x14:dxf>', false],
    'an unknown element that counts by what stands in it' => ['', '<extLst xmlns:mc="http://schemas.openxmlformats.org/markup-compatibility/2006" xmlns:n="urn:new" mc:Ignorable="n" mc:ProcessContent="n:*"><ext/></extLst>', false],
    'the same, said inside an addition' => ['', '<extLst><ext xmlns:n="urn:new"><n:more><n:in xmlns:mc="http://schemas.openxmlformats.org/markup-compatibility/2006" mc:ProcessContent="n:*"/></n:more></ext></extLst>', false],
    'newer looks as the styles of a book have them' => ['', '<extLst><ext xmlns:x14="http://schemas.microsoft.com/office/spreadsheetml/2009/9/main"><x14:dxfs count="1"><dxf><fill><patternFill><fgColor rgb="FFFF0000"/></patternFill></fill></dxf></x14:dxfs></ext></extLst>', true],
    'a newer rule with its own font' => ['', '<extLst><ext xmlns:x14="http://schemas.microsoft.com/office/spreadsheetml/2009/9/main"><x14:cfRule><x14:dxf><font><color rgb="FFFFFFFF"/></font></x14:dxf></x14:cfRule></ext></extLst>', true],
]);

it('does not choose between two parts of one kind', function (string $more) {
    $link = fn (string $id, string $type, string $to): string => "<Relationship Id=\"{$id}\" Type=\"http://schemas.openxmlformats.org/officeDocument/2006/relationships/{$type}\" Target=\"{$to}\"/>";
    $links = '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'.$link('s1', 'worksheet', 'worksheets/sheet1.xml').$link('st', 'styles', 'styles.xml').$link('ss', 'sharedStrings', 'sharedStrings.xml');
    $read = fn (string $all): string => SheetText::read(workbookFile(pricesSheet('<row r="1">'.cellXml('A1', 5000).'</row>'), PRICE_STYLES, parts: ['xl/_rels/workbook.xml.rels' => $all.'</Relationships>']))->state;
    expect($read($links))->toBe(PopplerTool::OK)->and($read($links.preg_replace_callback('/^(\S+) (\S+) (\S+)$/', fn (array $m): string => $link($m[1], $m[2], $m[3]), $more)))->toBe(PopplerTool::BROKEN);
})->with(['styles' => 's9 styles styles.xml', 'words' => 's9 sharedStrings sharedStrings.xml', 'two themes' => 'st theme styles.xml', 'one name for two links' => 's1 worksheet worksheets/sheet1.xml']);

it('takes the last cell of the widest row without making the row', function () {
    $before = memory_get_peak_usage();
    $file = SheetText::read(workbookFile(pricesSheet('<row r="1048576" spans="1:999999999">'.cellXml('XFD1048576', 1).'</row>')));
    expect($file->text())->toBe("=== Sheet Prices ===\nXFD1048576: 1")->and(memory_get_peak_usage() - $before)->toBeLessThan(4 << 20);
});

it('skips what is no part of the sheet, and leaves no file behind', function () {
    $before = glob(sys_get_temp_dir().'/el-xlsx-*') ?: [];
    $file = SheetText::read(workbookFile(pricesSheet('<row r="1"><x:c xmlns:x="urn:other" r="A1"><x:v>1000</x:v></x:c>'.cellXml('B1', 5000).'</row>')));
    expect($file->text())->toBe("=== Sheet Prices ===\nB1: 5000")->and(array_diff(glob(sys_get_temp_dir().'/el-xlsx-*') ?: [], $before))->toBe([]);
});

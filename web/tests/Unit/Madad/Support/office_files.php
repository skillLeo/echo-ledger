<?php

declare(strict_types=1);

/* Word and Excel files for the tests, written part by part. */

const WORD_SPACE = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
const WORD_LINKS = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
const SHEET_XMLNS = 'xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"';

/**
 * A Word file with this body; [$parts] are its other parts (styles, theme, numbering, header …) by the kind of their link.
 *
 * @param  array<string, string>  $parts
 * @param  array<string, string>  $more  parts by their full name, over the usual ones
 */
function wordFile(string $body, array $parts = [], array $more = []): string
{
    $spaces = 'xmlns:w="'.WORD_SPACE.'" xmlns:mc="http://schemas.openxmlformats.org/markup-compatibility/2006" xmlns:wp="http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing"'
        .' xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:v="urn:schemas-microsoft-com:vml" xmlns:w10="urn:schemas-microsoft-com:office:word"'
        .' xmlns:w14="http://schemas.microsoft.com/office/word/2010/wordml" xmlns:w15="http://schemas.microsoft.com/office/word/2012/wordml" xmlns:x="urn:nobody"';
    $links = static fn (array $of): string => '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'.implode('', array_map(
        static fn (string $kind, string $target): string => '<Relationship Id="'.$kind.'" Type="'.WORD_LINKS.'/'.$kind.'" Target="'.$target.'"/>', array_keys($of), $of)).'</Relationships>';
    $files = ['_rels/.rels' => $links(['officeDocument' => 'word/document.xml']), 'word/document.xml' => "<w:document {$spaces}>".(str_contains($body, '<w:body') ? $body : "<w:body>{$body}</w:body>").'</w:document>',
        'word/_rels/document.xml.rels' => $links(array_combine(array_keys($parts), array_map(static fn (string $kind): string => $kind.'.xml', array_keys($parts))))];
    $roots = ['styles' => 'w:styles', 'settings' => 'w:settings', 'fontTable' => 'w:fonts', 'theme' => 'a:theme', 'numbering' => 'w:numbering', 'header' => 'w:hdr', 'footer' => 'w:ftr'];
    foreach ($parts as $kind => $part) {
        $files["word/{$kind}.xml"] = "<{$roots[$kind]} {$spaces}>{$part}</{$roots[$kind]}>";
    }
    $path = (string) tempnam(sys_get_temp_dir(), 'word-test-');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::OVERWRITE);
    foreach ([...$files, ...$more] as $name => $part) {
        $zip->addFromString($name, $part);
    }
    $zip->close();
    $bytes = (string) file_get_contents($path);
    unlink($path);

    return $bytes;
}

/** A run of letters with this look. */
function wordRun(string $text, string $look = ''): string
{
    return '<w:r>'.($look === '' ? '' : "<w:rPr>{$look}</w:rPr>").'<w:t xml:space="preserve">'.$text.'</w:t></w:r>';
}

function wordParagraph(string $runs, string $look = ''): string
{
    return '<w:p>'.($look === '' ? '' : "<w:pPr>{$look}</w:pPr>").$runs.'</w:p>';
}

/** A table: rows of cells, each cell with what stands before its words (`tcPr`) when it is a list of two. */
function wordTable(array $rows, string $look = ''): string
{
    $cell = static fn (string|array $cell): string => '<w:tc>'.(is_array($cell) ? "<w:tcPr>{$cell[1]}</w:tcPr>".$cell[0] : wordParagraph(wordRun($cell))).'</w:tc>';

    return "<w:tbl><w:tblPr>{$look}</w:tblPr>".implode('', array_map(static fn (array $row): string => '<w:tr>'.implode('', array_map($cell, $row)).'</w:tr>', $rows)).'</w:tbl>';
}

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

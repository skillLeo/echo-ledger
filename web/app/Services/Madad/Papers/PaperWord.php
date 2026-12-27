<?php

declare(strict_types=1);

namespace App\Services\Madad\Papers;

use App\Services\TranscriptExporter;

/**
 * A page after a call as a Word file: the text of the PDF (PaperText) in the same order, open to work with. It says that a yes is
 * only possible on the page, and it is no proof: it does not name the page that checks a file.
 */
final class PaperWord
{
    private const GREY = '55555E';

    private const GREEN = '0C6B63';

    private const LANGUAGES = ['ar' => 'ar-SA', 'ur' => 'ur-PK'];

    public static function make(PaperText $paper): string
    {
        // The columns stand as in the PDF.
        $right = array_values(array_filter($paper->languages, PaperText::isRightToLeft(...)));
        $columns = [...array_values(array_diff($paper->languages, $right)), ...array_reverse($right)];
        $rows = self::row($columns, static fn (string $lang): string => self::p($paper->wordNote[$lang], $lang, 20, colour: '8A4B08'))
            .self::row($columns, static fn (string $lang): string => self::p($paper->kind[$lang], $lang, 20, isBold: true, colour: self::GREEN)
                .($paper->title[$lang] === '' ? '' : self::p($paper->title[$lang], $lang, 36, isBold: true))
                .(isset($paper->between[$lang]) ? self::p($paper->between[$lang], $lang, 20) : '').self::p($paper->call[$lang], $lang, 20, colour: self::GREY));
        foreach ($paper->groups as $group) {
            $rows .= self::row($columns, static fn (string $lang): string => self::p($group['title'][$lang], $lang, 22, isBold: true, colour: self::GREEN), isHead: true);
            foreach ($group['lines'] as $line) {
                $rows .= self::row($columns, static fn (string $lang): string => self::line($line[$lang], $group['group'] === 'price_dates', $lang), isLine: true);
            }
        }
        $first = $paper->languages[0];
        $last = self::p($paper->proofTitle[$first], $first, 22, isBold: true, colour: self::GREEN);
        // How to check the file is for the PDF only.
        foreach ($paper->isAgreed ? array_slice($paper->proof, 0, -1) : $paper->proof as [$name, $says]) {
            $last .= self::p($name === '' ? $says : $name.': '.$says, $first, 20);
        }

        return TranscriptExporter::wordFile(self::table($rows, count($columns)).self::p('', $first, 12).$last.self::p($paper->foot, $first, 18, colour: self::GREY));
    }

    /** @param  array{who: string, about: string, says: string, small: list<string>}  $row */
    private static function line(array $row, bool $isBig, string $lang): string
    {
        $about = implode(' · ', array_filter([$row['who'], $row['about']]));
        $text = $isBig ? ($about === '' ? '' : self::p($about, $lang, 19, colour: self::GREY)).self::p($row['says'], $lang, 26, isBold: true)
            : self::paragraph(($row['who'] === '' ? '' : self::runs($row['who'], $lang, 22, true).self::runs(' · ', $lang, 22)).self::runs($row['says'], $lang, 22), $lang);

        return $text.implode('', array_map(static fn (string $small): string => self::p($small, $lang, 19, colour: self::GREY), $row['small']));
    }

    /**
     * @param  non-empty-list<string>  $columns
     * @param  callable(string): string  $cell
     */
    private static function row(array $columns, callable $cell, bool $isLine = false, bool $isHead = false): string
    {
        $width = intdiv(9638, count($columns));
        $edge = $isLine ? '<w:tcBorders><w:top w:val="single" w:sz="4" w:space="0" w:color="DAD8D2"/></w:tcBorders>' : '';
        $cells = array_map(static fn (string $lang): string => "<w:tc><w:tcPr><w:tcW w:w=\"{$width}\" w:type=\"dxa\"/>{$edge}</w:tcPr>".$cell($lang).'</w:tc>', $columns);

        // One line is never cut in two, and the name of a group stays with its first line.
        return '<w:tr><w:trPr><w:cantSplit/></w:trPr>'.($isHead ? str_replace('<w:pPr>', '<w:pPr><w:keepNext/>', implode('', $cells)) : implode('', $cells)).'</w:tr>';
    }

    private static function table(string $rows, int $columns): string
    {
        return '<w:tbl><w:tblPr><w:tblW w:w="9638" w:type="dxa"/><w:tblLayout w:type="fixed"/><w:tblCellMar><w:top w:w="60" w:type="dxa"/><w:left w:w="0" w:type="dxa"/><w:bottom w:w="40" w:type="dxa"/><w:right w:w="200" w:type="dxa"/></w:tblCellMar></w:tblPr>'
            .'<w:tblGrid>'.str_repeat('<w:gridCol w:w="'.intdiv(9638, $columns).'"/>', $columns).'</w:tblGrid>'.$rows.'</w:tbl>';
    }

    private static function p(string $text, string $lang, int $size, bool $isBold = false, string $colour = ''): string
    {
        return self::paragraph(self::runs($text, $lang, $size, $isBold, $colour), $lang);
    }

    private static function paragraph(string $runs, string $lang): string
    {
        return '<w:p><w:pPr>'.(PaperText::isRightToLeft($lang) ? '<w:bidi/>' : '').'<w:spacing w:after="40"/></w:pPr>'.$runs.'</w:p>';
    }

    /**
     * [$text] in runs of one direction. What stands apart in a line from right to left ("50%", "3:00 PM", a name in Latin letters)
     * is a run of its own, because Word does not know the signs that say so on a page.
     */
    private static function runs(string $text, string $lang, int $size, bool $isBold = false, string $colour = ''): string
    {
        $isRight = PaperText::isRightToLeft($lang);
        $runs = '';
        foreach (preg_split('/(\x{2068}[^\x{2068}\x{2069}]*\x{2069})/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
            $isApart = str_starts_with($part, "\u{2068}");
            $plain = (string) preg_replace('/[\x{2066}-\x{2069}]/u', '', $part);
            $isTurned = $isRight && ! ($isApart && preg_match('/\p{Arabic}/u', $plain) !== 1);
            // The face stands in each run: the previews of Apple do not read the one of the whole file, and take a hand that is hard to read.
            $props = '<w:rFonts w:ascii="Arial" w:hAnsi="Arial" w:cs="Arial"/>'.($isBold ? '<w:b/><w:bCs/>' : '').($colour === '' ? '' : '<w:color w:val="'.$colour.'"/>').'<w:sz w:val="'.$size.'"/><w:szCs w:val="'.($size + ($isRight ? 2 : 0)).'"/>'
                .($isTurned ? '<w:rtl/>' : '').($isRight ? '<w:lang w:bidi="'.self::LANGUAGES[$lang].'"/>' : '');
            $runs .= '<w:r><w:rPr>'.$props.'</w:rPr><w:t xml:space="preserve">'.htmlspecialchars($plain, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'</w:t></w:r>';
        }

        return $runs;
    }
}

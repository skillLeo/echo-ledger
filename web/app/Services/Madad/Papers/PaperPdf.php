<?php

declare(strict_types=1);

namespace App\Services\Madad\Papers;

use App\Support\Brand;
use Mpdf\Config\ConfigVariables;
use Mpdf\Config\FontVariables;
use Mpdf\HTMLParserMode;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;
use Mpdf\Utils\PdfDate;

/**
 * The PDF of a page after a call (pictures 60 and 67 of the design): every language of the page beside the other, and the proof at
 * the foot of the last sheet. mPDF writes it, as it does the PDF for AI (AiExportPdf); it joins Arabic and Urdu letters itself.
 *
 * The same text gives the same bytes: nothing in the file is random, and its date is that of the last press. So a file that is made
 * again after a restored backup is still the one that people have. It has no certificate of our own making: Adobe would warn of it.
 */
final class PaperPdf
{
    /**
     * Where a paper's mark stands: the first of the two numbers that a PDF has as its identity. A program that changes a PDF and saves
     * it keeps the first one, which says what file it was, and gives it another second one.
     */
    public const MARK = '\\/ID\\s*\\[\\s*<([0-9A-Fa-f]{32})>';

    /** Arabic and Urdu; it has Latin letters without accents too. The Latin face has the rest. */
    private const ARABIC = 'plexarabic';

    private const LATIN = 'inter';

    /** Letters that the two faces do not have, and mPDF's own face for them. */
    private const FACES = [
        self::ARABIC => '\p{Arabic}',
        'freeserif' => '\p{Devanagari}\p{Bengali}\p{Gujarati}\p{Gurmukhi}\p{Malayalam}\p{Tamil}\p{Hebrew}',
        'pothana2000' => '\p{Telugu}', 'lohitkannada' => '\p{Kannada}', 'kaputaunicode' => '\p{Sinhala}', 'garuda' => '\p{Thai}',
        'sun-exta' => '\p{Han}\p{Hiragana}\p{Katakana}', 'unbatang' => '\p{Hangul}',
    ];

    /** Two names for "how many sheets": mPDF puts the number wherever they stand, so they are nothing that a line could say. */
    private const SHEETS = "\u{E000}sheets\u{E001}";

    private const SHEETS_OF_GROUP = "\u{E000}group\u{E001}";

    /** @param  string|null  $mark  32 signs that name this paper, for one that is kept and can be checked */
    public static function make(PaperText $paper, ?string $mark = null): string
    {
        [$file, $sheets, $isProofAlone] = self::write($paper, $mark, isTight: false);
        if (! $isProofAlone) {
            return $file;
        }
        // Only the proof has no room on the sheet before: closer lines may give it some.
        [$tight, $fewer] = self::write($paper, $mark, isTight: true);

        return $fewer < $sheets ? $tight : $file;
    }

    /** @return array{0: string, 1: int, 2: bool} the PDF, how many sheets it has, and whether the last one has only the proof */
    private static function write(PaperText $paper, ?string $mark, bool $isTight): array
    {
        $folders = (new ConfigVariables)->getDefaults()['fontDir'];
        $fonts = (new FontVariables)->getDefaults()['fontdata'];
        $pdf = new Mpdf([
            'mode' => 'utf-8', 'format' => 'A4', 'tempDir' => storage_path('framework/cache/mpdf'),
            'margin_left' => 15.9, 'margin_right' => 15.9, 'margin_top' => 25, 'margin_bottom' => 19, 'margin_header' => 12, 'margin_footer' => 9,
            'fontDir' => [...$folders, resource_path('fonts/papers')],
            'fontdata' => [...$fonts,
                self::LATIN => ['R' => 'Inter-Regular.ttf', 'B' => 'Inter-SemiBold.ttf'],
                self::ARABIC => ['R' => 'IBMPlexSansArabic-Regular.ttf', 'B' => 'IBMPlexSansArabic-SemiBold.ttf', 'useOTL' => 0xFF, 'useKashida' => 75],
            ],
            'default_font' => self::LATIN,
            // A letter that a face does not have comes from the next one: nothing that stands on the page may be missing here.
            'useSubstitutions' => true,
            'backupSubsFont' => [self::LATIN, 'dejavusans', 'freeserif', 'sun-exta'],
        ]);
        $pdf->AliasNbPages(self::SHEETS);
        $pdf->AliasNbPageGroups(self::SHEETS_OF_GROUP);
        $first = $paper->languages[0];
        $pdf->SetTitle($paper->title[$first] !== '' ? $paper->title[$first] : $paper->kind[$first]);
        $pdf->SetCreator(Brand::name());
        $with = ['paper' => $paper, 'columns' => self::columns($paper->languages), 'first' => $first, 'text' => self::text(...), 'sheets' => self::SHEETS, 'isTight' => $isTight];
        $pdf->WriteHTML(self::part('style', $with), HTMLParserMode::HEADER_CSS);
        $pdf->SetHTMLHeader(self::part('head', $with));
        $pdf->SetHTMLFooter(self::part('foot', $with));
        $pdf->WriteHTML(self::part('body', $with), HTMLParserMode::HTML_BODY);
        $isProofAlone = self::proof($pdf, self::part('proof', $with), isPage: $paper->hands !== []);
        $sheets = $pdf->page;

        return [self::settled($pdf->Output('', Destination::STRING_RETURN), $paper->at, $mark), $sheets, $isProofAlone];
    }

    /**
     * The proof stands at the foot of the last sheet, and never in two parts. True when it needed a sheet of its own.
     *
     * @param  bool  $isPage  with signatures it is a page to look at: on a sheet of its own it begins at the top
     */
    private static function proof(Mpdf $pdf, string $html, bool $isPage): bool
    {
        $height = $pdf->_getHtmlHeight($html);
        $foot = $pdf->h - $pdf->bMargin - $height;
        $isAlone = $pdf->y + 3 > $foot;
        if ($isAlone) {
            $pdf->AddPage();
        }
        $pdf->y = $isAlone && $isPage ? $pdf->tMargin : $foot;
        $pdf->WriteHTML($html, HTMLParserMode::HTML_BODY);

        return $isAlone;
    }

    /**
     * What is read from left to right stands on the left. Of two languages from right to left the first one is on the right.
     *
     * @param  non-empty-list<string>  $languages
     * @return non-empty-list<string>
     */
    private static function columns(array $languages): array
    {
        $right = array_filter($languages, PaperText::isRightToLeft(...));

        return [...array_values(array_diff($languages, $right)), ...array_reverse($right)];
    }

    /** @param  array<string, mixed>  $with */
    private static function part(string $name, array $with): string
    {
        return view('papers.pdf.'.$name, $with)->render();
    }

    /**
     * [$text] escaped, for a line in [$lang]. What somebody typed is no code for mPDF, such as {PAGENO} or an entity that it would
     * read a second time: an unseen sign stands in it. A name in other letters gets a face that has them and joins them.
     */
    private static function text(string $text, string $lang): string
    {
        $text = (string) preg_replace('/\{(?=PAGENO\}|DATE\s|iteration |colsum)|&(?=#?[A-Za-z0-9]+;)/', "$0\u{2060}", self::brackets($text, $lang));
        foreach (self::FACES as $face => $scripts) {
            if ($face === self::ARABIC && PaperText::isRightToLeft($lang)) {
                continue; // the line has it already
            }
            // A dot or a digit is of every script and stays in the face of its line.
            $letters = "(?:(?![\\p{P}\\p{S}\\p{N}])[{$scripts}][\\p{M}\\x{200C}\\x{200D}\\x{0640}]*)+";
            $text = (string) preg_replace("/{$letters}(?: +{$letters})*/u", "\u{E002}{$face}\u{E003}$0\u{E004}", $text);
        }

        return (string) preg_replace(['/\x{E002}([a-z0-9-]+)\x{E003}/u', '/\x{E004}/u'], ['<span style="font-family: $1">', '</span>'], e($text));
    }

    /**
     * [$text] with both brackets of a pair on the side where a browser puts them: "Harbor (UK)" in an Arabic line. That is rule N0
     * of Unicode's order of letters (UAX 9), which mPDF does not know; a mark on each side of a bracket says it instead.
     */
    private static function brackets(string $text, string $lang): string
    {
        $own = PaperText::isRightToLeft($lang) ? "\u{200F}" : "\u{200E}";
        $sides = static fn (string $part): array => preg_match_all('/\p{L}/u', $part, $letters) > 0
            ? array_map(static fn (string $letter): string => preg_match('/[\p{Arabic}\p{Hebrew}]/u', $letter) === 1 ? "\u{200F}" : "\u{200E}", $letters[0]) : [];

        return (string) preg_replace_callback('/([(\[{])([^()\[\]{}]*)([)\]}])/u', static function (array $found) use ($text, $own, $sides): string {
            [[$pair, $at], [$open], [$inside], [$close]] = $found;
            $letters = $sides($inside);
            if ($letters === [] && preg_match('/\d/', $inside) !== 1) {
                return $pair;
            }
            $side = in_array($own, $letters, true) ? $own : (array_last($sides(substr($text, 0, $at))) ?? $own);

            return $side.$open.$side.$inside.$side.$close.$side;
        }, $text, flags: PREG_OFFSET_CAPTURE);
    }

    /** mPDF writes the time of now and a number made from it. Here they are the time of the last press and the mark; no byte moves. */
    private static function settled(string $pdf, int $at, ?string $mark): string
    {
        $date = PdfDate::format($at);
        $pdf = (string) preg_replace_callback('~/(CreationDate|ModDate) \(D:([^)]*)\)~', static fn (array $found): string => strlen($found[2]) === strlen($date) ? "/{$found[1]} (D:{$date})" : $found[0], $pdf);
        $trailer = (int) strrpos($pdf, '/ID [<');
        $id = md5(substr($pdf, 0, $trailer));

        return substr($pdf, 0, $trailer).preg_replace('~/ID \[<[0-9a-f]{32}> <[0-9a-f]{32}>\]~', '/ID [<'.($mark ?? $id)."> <{$id}>]", substr($pdf, $trailer));
    }
}

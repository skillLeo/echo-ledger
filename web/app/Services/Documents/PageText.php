<?php

declare(strict_types=1);

namespace App\Services\Documents;

use App\Services\Madad\KeyFacts\Reader;
use App\Services\Madad\KeyFacts\Text;

/**
 * A PDF's text, page by page. pdftotext gets the numbers of a page right in every script, but not the words of Arabic
 * and Urdu (measured on 25 Dec 2026: 72% and 47% of them, "not" often as "the"), so the kind of page decides who reads
 * it: a page in Latin letters is read by code, and its text is the truth; any other is written down by the model, once,
 * from the page. This class calls no model: the caller gives the reading function, pays for it and stores the text. Every
 * number on a page the model read is checked against the ones pdftotext found (PdfPage::confirms), and pieces of text
 * nobody can see on a page are told apart, so that a white "agreed price" in a file is never taken for a fact.
 *
 * A file can show one number and give the programs another (a font that calls its "5" a "1"). So a number is confirmed
 * only by two readers, also on a page read by code: PdfPage::compared() takes what the model saw on its picture. The model
 * gets the picture (PopplerTool::picture), never the PDF or its text: then it sees what a person sees.
 */
final class PageText
{
    /** Fewer letters than this is a scan, a picture or a page without words: the model looks at it. */
    private const FEW_LETTERS = 20;

    /** More than one in this many words with one letter: the words fell into pieces, or the letters are not the page's. */
    private const ONE_LETTER_SHARE = 5;

    /** The Arabic script: letters, vowel signs, digits, marks and joined shapes (not U+FEFF, which is no letter). */
    private const ARABIC = '/[\x{0600}-\x{06FF}\x{0750}-\x{077F}\x{0870}-\x{08FF}\x{FB50}-\x{FDFF}\x{FE70}-\x{FEFC}]/u';

    /** Signs nobody sees: soft hyphen, joiners, direction signs, spaces without a width. */
    private const UNSEEN = '[\x{00AD}\x{034F}\x{061C}\x{180E}\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2069}\x{FE00}-\x{FE0F}\x{FEFF}]';

    /** What stands between the threes of a number instead of a comma: a space of any width, or the sign of Swiss papers. */
    private const GAP = '[ \x{00A0}\x{2000}-\x{200A}\x{202F}\x{205F}\x{3000}\'´`\x{02BC}\x{2018}\x{2019}\x{2032}]';

    /**
     * Digits a person may read as one number and a program as several: in threes with a gap ("15 000", "15'000"; "3 100 g"
     * looks the same), or with a sign that nobody sees between them or beside their comma. The parts of a date with such a
     * sign beside the stroke, as Arabic programs write it, stay parts. After four digits (a year) or a
     * time a gap is one only before a 0, which begins no number of its own: "10:30 100 people", but the scale "1:15 000".
     */
    private const DOUBTFUL = '/(?<!\p{Nd})(?<!\p{Nd}[.,:\/٬٫،])\p{Nd}++(?:[.,:\/٬٫،]\p{Nd}++)*+(?:(?:'
        .self::UNSEEN.'++[.,٬٫،]?+'.self::UNSEEN.'*+'
        .'|[.,٬٫،]'.self::UNSEEN.'++'
        .'|(?:(?<!\p{Nd}{4}|\p{Nd}:\p{Nd}|\p{Nd}:\p{Nd}{2}|\p{Nd}:\p{Nd}{3})|(?='.self::UNSEEN.'*+'.self::GAP.self::UNSEEN.'*+[0٠۰]))'.self::UNSEEN.'*+'.self::GAP.self::UNSEEN.'*+(?=\p{Nd}{3}(?!\p{Nd}))'
        .')\p{Nd}++(?:[.,:\/٬٫،]\p{Nd}++)*+)++/u';

    /** Seconds for all runs on one file together: with what is left to do here, a file is answered in 10. */
    private const SECONDS = 8;

    /** The long side of the pictures that pieces are looked for in, in pixels, and how many are made in one run. */
    private const EDGE = 500;

    private const PICTURES = 30;

    /** The most pieces of text this class looks at in one file: a page of a book has 60, a full table 700. */
    private const PIECES = 50_000;

    /** Smaller letters (in points), or fainter ones (share of full ink), are not for a person to read. */
    private const TINY = 3.0;

    private const FAINT = 0.15;

    /** A difference in brightness (of 255) that an eye sees, and the share of a piece's place that must have it. */
    private const CONTRAST = 20;

    private const BACKGROUND = 0.25;

    public function __construct(private readonly PopplerTool $poppler, private readonly float $seconds = self::SECONDS) {}

    /**
     * The pages of [$pdf]. [$model] gets the numbers of the pages that are not for code and answers their texts by number
     * (one call, so it can read several pages at once): '' for a page without words, null or nothing for one it could not
     * read. Without it those pages are `broken`. What it throws goes to the caller.
     *
     * @param  null|callable(list<int>): array<int, string|null>  $model
     */
    public function read(string $pdf, ?callable $model = null): PdfText
    {
        if (! str_starts_with(ltrim(substr($pdf, 0, 1024)), '%PDF-')) {
            return new PdfText(PopplerTool::BROKEN);
        }
        if (! $this->poppler->available()) {
            return new PdfText(PopplerTool::NOT_AVAILABLE);
        }
        $found = $this->poppler->withFile($pdf, fn (string $path): array => $this->file($path));
        if ($found === null || $found['state'] !== PopplerTool::OK) {
            return new PdfText($found['state'] ?? PopplerTool::BROKEN);
        }

        $forModel = [];
        foreach ($found['pages'] as $number => $page) {
            if (self::needsModel($page['text'], $page['hidden'])) {
                $forModel[] = $number;
            }
        }
        $texts = $model !== null && $forModel !== [] ? $model($forModel) : [];

        $pages = [];
        foreach ($found['pages'] as $number => $page) {
            // Every number of a hidden piece goes, the doubtful ones too: nothing it says may stay. All at once: a page can
            // have thousands of hidden pieces, and as many numbers.
            $numbers = PdfPage::without(self::numbers($page['text']), array_merge(...array_map(self::digits(...), $page['hidden'])));
            $pages[] = in_array($number, $forModel, true) ? self::fromPicture($number, $texts[$number] ?? null, $numbers, $page['hidden'], $page['looked'])
                : new PdfPage($number, $page['text'], PdfPage::CODE, PdfPage::GOOD, $numbers, false, $page['hidden'], $page['looked']);
        }

        return new PdfText(PopplerTool::OK, $pages);
    }

    /**
     * A page whose words the model wrote down from its picture: '' for one without words, null for one it could not read. For
     * a photo there is nothing else: no digits of a file say the same, so each number of it waits for the person.
     *
     * @param  list<int|float|string>  $numbers  those that stand in the file, for a page of a PDF
     * @param  list<string>  $hidden
     */
    public static function fromPicture(int $number, ?string $read, array $numbers = [], array $hidden = [], bool $lookedForHidden = false): PdfPage
    {
        $text = $read === null ? '' : self::clean($read);
        $state = $read === null ? PdfPage::BROKEN : ($text === '' ? PdfPage::EMPTY : PdfPage::GOOD);

        return new PdfPage($number, $text, $read === null ? null : PdfPage::MODEL, $state, $numbers, $read !== null, $hidden, $lookedForHidden);
    }

    /**
     * The pages of [$pdf] with words or a picture on them, by number, each with how many signs it holds: counted by code,
     * so known before a model is asked about any. A page nobody had time to look at is one of them.
     *
     * @return array{state: string, pages: array<int, int>}
     */
    public function filled(string $pdf): array
    {
        if (! str_starts_with(ltrim(substr($pdf, 0, 1024)), '%PDF-')) {
            return ['state' => PopplerTool::BROKEN, 'pages' => []];
        }
        if (! $this->poppler->available()) {
            return ['state' => PopplerTool::NOT_AVAILABLE, 'pages' => []];
        }

        return $this->poppler->withFile($pdf, function (string $path): array {
            $end = microtime(true) + $this->seconds;
            $left = fn (): float => $end - microtime(true);
            $rows = $this->poppler->text($path, true, $left());
            if ($rows['state'] !== PopplerTool::OK) {
                return ['state' => $rows['state'], 'pages' => []];
            }
            $sheets = $left() > 0 ? $this->poppler->seen($path, $left()) : null;
            if ($sheets === null || count($sheets) !== count($rows['pages'])) {
                return ['state' => $sheets === null && $left() <= 0 ? PopplerTool::TOO_SLOW : PopplerTool::BROKEN, 'pages' => []];
            }
            $pages = [];
            foreach ($rows['pages'] as $i => $text) {
                $pages[$i + 1] = mb_strlen((string) preg_replace('/\s+/u', '', $text));
            }
            $wordless = array_keys($pages, 0, true);
            while ($wordless !== [] && $left() > 0) {
                // Pages that follow each other are drawn in one run.
                $run = [array_shift($wordless)];
                while ($wordless !== [] && $wordless[0] === end($run) + 1 && count($run) < self::PICTURES) {
                    $run[] = array_shift($wordless);
                }
                $greys = $this->poppler->greys($path, $run[0], end($run), self::EDGE, $left());
                $at = 0;
                foreach ($run as $page) {
                    $picture = $greys === null ? null : self::picture($greys, $at);
                    if ($picture !== null && strlen(count_chars(substr($greys, $picture['at'], $picture['width'] * $picture['height']), 3)) === 1) {
                        // One grey all over: nothing is drawn there.
                        unset($pages[$page]);
                    }
                }
            }

            return ['state' => PopplerTool::OK, 'pages' => $pages];
        }) ?? ['state' => PopplerTool::BROKEN, 'pages' => []];
    }

    /**
     * Whether the model has to read a page, from the text pdftotext gave for it and the pieces of it nobody can see (a
     * scan with a layer of recognised words is still a scan).
     *
     * @param  list<string>  $hidden
     */
    public static function needsModel(string $text, array $hidden = []): bool
    {
        if (preg_match(self::ARABIC, $text) === 1 || str_contains($text, "\u{FFFD}")) {
            return true;
        }
        $letters = (int) preg_match_all('/\p{L}/u', $text) - (int) preg_match_all('/\p{L}/u', implode(' ', $hidden));
        if ($letters < self::FEW_LETTERS) {
            return true;
        }
        $words = (int) preg_match_all('/\p{L}[\p{L}\p{M}]*/u', $text);
        $single = (int) preg_match_all('/(?<![\p{L}\p{M}])\p{L}\p{M}*(?![\p{L}\p{M}])/u', $text);

        return $single * self::ONE_LETTER_SHARE > $words;
    }

    /**
     * The numbers written in digits (Latin, Arabic or Urdu), as values, in their order and as often as they stand there;
     * a date or a time as its parts. A code (05512) and a number of more than 15 digits stay their digits: as values two
     * different ones could look the same. What may be one number or several (DOUBTFUL) is left out: "15 000" must confirm
     * neither 15 nor 15000, so a person looks at it.
     *
     * @return list<int|float|string>
     */
    public static function numbers(string $text): array
    {
        return self::digits((string) preg_replace(self::DOUBTFUL, ' ', $text));
    }

    /** @return list<int|float|string> */
    private static function digits(string $text): array
    {
        preg_match_all('/\p{Nd}+(?:[.,:\/٬٫،]\p{Nd}+)*/u', self::spaced($text), $found);
        $out = [];
        foreach ($found[0] as $raw) {
            $parts = preg_split('/[:\/]/', Text::fold($raw)) ?: [];
            foreach ($parts as $part) {
                if (count($parts) === 1 && ctype_digit($part)) {
                    $out[] = self::value($part);

                    continue;
                }
                $value = strlen($part) > 20 ? null : Reader::readDigits($part);
                foreach ($value !== null ? [$value[0]] : (preg_split('/\D+/', $part, -1, PREG_SPLIT_NO_EMPTY) ?: []) as $piece) {
                    $out[] = is_string($piece) && strlen($piece) > 15 ? $piece : Text::tidy($piece);
                }
            }
        }

        return $out;
    }

    /** A number from its digits; a code that begins with 0, or one too long for a value, as the digits. */
    public static function value(string $digits): int|float|string
    {
        return strlen($digits) > 15 || (strlen($digits) > 1 && $digits[0] === '0') ? $digits : Text::tidy($digits);
    }

    /**
     * Everything the programs tell about a file, in [SECONDS] together.
     *
     * @return array{state: string, pages: array<int, array{text: string, hidden: list<string>, looked: bool}>}
     */
    private function file(string $path): array
    {
        $end = microtime(true) + $this->seconds;
        $left = fn (): float => $end - microtime(true);

        $rows = $this->poppler->text($path, true, $left());
        if ($rows['state'] !== PopplerTool::OK) {
            return ['state' => $rows['state'], 'pages' => []];
        }
        $flow = $this->poppler->keepsHyphens() && $left() > 0 ? $this->poppler->text($path, false, $left()) : null;
        $seen = $left() > 0 ? $this->poppler->seen($path, $left()) : null;
        // A file can hold a sign that looks like the end of a page: then its pages can't be told apart. Not compared, a
        // proof could open the wrong page.
        if ($seen === null || count($seen) !== count($rows['pages'])) {
            return ['state' => $seen === null && $left() <= 0 ? PopplerTool::TOO_SLOW : PopplerTool::BROKEN, 'pages' => []];
        }
        $xml = $left() > 0 ? $this->poppler->pieces($path, true, $left()) : null;
        $inked = $xml !== null && $left() > 0 ? $this->poppler->pieces($path, false, $left()) : null;
        $same = $flow !== null && count($flow['pages']) === count($rows['pages']);
        $texts = [];
        foreach ($rows['pages'] as $i => $text) {
            $texts[$i + 1] = self::clean($same && ! self::hasRows($text) ? $flow['pages'][$i] : self::cells($text));
        }
        $hidden = $inked === null ? [] : $this->hidden($path, self::pieces($xml, $left), self::pieces($inked, $left), $seen, $left);

        $pages = [];
        foreach ($texts as $number => $text) {
            $pages[$number] = ['text' => $text, 'hidden' => $hidden[$number]['pieces'] ?? [], 'looked' => $hidden[$number]['looked'] ?? false];
        }

        return ['state' => PopplerTool::OK, 'pages' => $pages];
    }

    /** Whether a page (as pdftotext lays it out) has a table with amounts: two lines or more with a cell of words and one of a number. */
    private static function hasRows(string $text): bool
    {
        $rows = 0;
        foreach (explode("\n", $text) as $line) {
            $cells = preg_split('/\s{2,}/u', trim($line)) ?: [];
            $amounts = preg_grep('/^(?:[\p{Sc}\p{L}]{1,4}\.?\s?)?\p{Nd}[\p{Nd}.,٬٫\/-]*(?:\s?[\p{Sc}\p{L}%٪]{1,4}\.?)?$/u', $cells) ?: [];
            $words = preg_grep('/\p{L}{3}/u', array_diff_key($cells, $amounts)) ?: [];
            if ($amounts !== [] && $words !== [] && ++$rows === 2) {
                return true;
            }
        }

        return false;
    }

    /** A page as it is laid out, its columns with a tab between them (as a Word file's text has them). */
    private static function cells(string $text): string
    {
        return (string) preg_replace(['/^[ \t]+/m', '/(?<=\S)[ \t]{2,}(?=\S)/u'], ['', "\t"], $text);
    }

    /** A page's text as it is kept: no control signs, no spaces at the ends of lines, no page mark but our own. */
    private static function clean(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", mb_scrub($text, 'UTF-8'));
        $text = (string) preg_replace('/[\x00-\x08\x0B-\x1F\x7F]/', '', self::spaced($text));
        // The mark of a page inside a page would move every passage after it to another page.
        $text = (string) preg_replace('/={2,}(\s*Page\s+\d+\s*)={2,}/iu', '=$1=', $text);

        return trim((string) preg_replace(['/[^\S\n\t]+/u', '/[ \t]+$/m', '/\n{3,}/'], [' ', '', "\n\n"], $text));
    }

    /**
     * Direction signs as spaces, never dropped: pdftotext puts the space beside a number inside them, and without it the
     * number sticks to the next word.
     */
    private static function spaced(string $text): string
    {
        return (string) preg_replace('/[\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{FEFF}]/u', ' ', $text);
    }

    /**
     * pdftohtml's pieces by page, each with its place in the page (in its pixels), its size in points, brightness (0 to
     * 255) and ink (0 to 1). `sure` is false when something in the answer was not understood: then nobody may say that
     * every piece of the page was looked at.
     *
     * pdftohtml writes a font's name into its answer as the file has it, so a name can hold a quote and pretend to be
     * another font or a text. So an answer counts only when every part of it is one we know, in the order pdftohtml
     * writes them: fonts before the texts of a page, numbered one after another, each used by a text. It ends when the time
     * is over or after [PIECES], and then it is not sure of any page.
     *
     * @param  callable(): float  $left
     * @return array<int, array{width: int, height: int, sure: bool, pieces: list<array{text: string, left: int, top: int, width: int, height: int, size: float, light: float, ink: float}>}>
     */
    private static function pieces(string $xml, callable $left): array
    {
        $xml = mb_scrub($xml, 'UTF-8');
        $pages = $fonts = $used = [];
        $number = $count = $at = 0;
        $sure = true;
        $texts = false;
        // Whole elements, not lines: a sign in a page's text can be an end of line. One after the other, not all at once:
        // together they take many times the memory of the answer.
        $known = '/<page ([^>]*)>|\t<fontspec ([^>]*)>\n|<text ([^>]*)>(.*?)<\/text>/s';
        $between = '/\G(?:<\?xml[^>]*\?>|<!DOCTYPE[^>]*>|<\/?pdf2xml[^>]*>|<\/page>|<outline>.*?<\/outline>|\s+)*+/s';
        while (preg_match($known, $xml, $m, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL, $at) === 1) {
            [$from, $page, $font, $piece, $words] = [$m[0][1], $m[1][0], $m[2][0], $m[3][0], $m[4][0]];
            if (++$count > self::PIECES || ($count % 500 === 0 && $left() <= 0)) {
                $sure = false;
                break;
            }
            // (The space before a font is part of its element.)
            $sure = $sure && preg_match($between, $xml, $gap, 0, $at) === 1 && $at + strlen($gap[0]) >= $from;
            $at = $from + strlen((string) $m[0][0]);
            if ($page !== null) {
                if (preg_match('/^number="(\d+)"[^>]* height="(\d+)" width="(\d+)"$/', $page, $m) !== 1 || (int) $m[1] !== $number + 1) {
                    return [];
                }
                $number++;
                $texts = false;
                $pages[$number] = ['width' => (int) $m[3], 'height' => (int) $m[2], 'sure' => true, 'pieces' => []];
            } elseif ($font !== null) {
                $told = preg_match('/^id="(\d+)" size="(-?\d+)" family="[^"<>]*" color="#([0-9a-f]{2})([0-9a-f]{2})([0-9a-f]{2})"(?: opacity="([\d.]+)")?\/$/', $font, $m) === 1;
                if (! $told || $texts || (int) $m[1] !== count($fonts)) {
                    $sure = false;

                    continue;
                }
                $fonts[] = [
                    'size' => (int) $m[2] / PopplerTool::PIXELS_PER_POINT,
                    'light' => 0.299 * hexdec($m[3]) + 0.587 * hexdec($m[4]) + 0.114 * hexdec($m[5]),
                    'ink' => (float) ($m[6] ?? 1),
                ];
            } elseif ($number > 0) {
                $texts = true;
                $placed = preg_match('/^top="(-?\d+)" left="(-?\d+)" width="(-?\d+)" height="(-?\d+)" font="(\d+)"$/', (string) $piece, $m) === 1 && isset($fonts[(int) $m[5]]);
                $used[(int) ($m[5] ?? -1)] = true;
                $text = self::clean(html_entity_decode(strip_tags((string) $words), ENT_QUOTES | ENT_XML1, 'UTF-8'));
                if (! $placed) {
                    $sure = false;
                } elseif (preg_match('/[\p{L}\p{N}]/u', $text) === 1) {
                    $pages[$number]['pieces'][] = ['text' => $text, 'left' => (int) $m[2], 'top' => (int) $m[1], 'width' => (int) $m[3], 'height' => (int) $m[4]] + $fonts[(int) $m[5]];
                }
            }
        }
        $sure = $sure && preg_match($between, $xml, $gap, 0, $at) === 1 && $at + strlen($gap[0]) === strlen($xml);
        if (! $sure || array_diff_key($fonts, $used) !== []) {
            $pages = array_map(fn (array $page): array => ['sure' => false] + $page, $pages);
        }

        return $pages;
    }

    /**
     * The pieces nobody can see: drawn with no ink, almost none, or tiny; outside the page; or in a place where the page's
     * picture shows nothing, or only the piece's own colour (white on white, text under a white box). White letters on a
     * dark band are seen.
     *
     * @param  array<int, array{width: int, height: int, sure: bool, pieces: list<array{text: string, left: int, top: int, width: int, height: int, size: float, light: float, ink: float}>}>  $pages
     * @param  array<int, array{width: int, height: int, sure: bool, pieces: list<array{text: string, left: int, top: int, width: int, height: int, size: float, light: float, ink: float}>}>  $inked
     * @param  array<int, array{float, float, float, float}>  $seen
     * @param  callable(): float  $left
     * @return array<int, array{pieces: list<string>, looked: bool}>
     */
    private function hidden(string $path, array $pages, array $inked, array $seen, callable $left): array
    {
        $out = [];
        $toLook = [];
        foreach ($pages as $number => $page) {
            if ($left() <= 0) {
                return $out;
            }
            $places = array_count_values(array_map(self::place(...), $inked[$number]['pieces'] ?? []));
            [$first, $top, $last, $bottom] = $seen[$number] ?? [0, 0, $page['width'], $page['height']];
            $hidden = [];
            foreach ($page['pieces'] as $i => $piece) {
                $place = self::place($piece);
                $drawn = ($places[$place] ?? 0) > 0;
                if ($drawn) {
                    $places[$place]--;
                }
                $outside = $first >= $piece['left'] + max(0, $piece['width']) || $top >= $piece['top'] + $piece['height']
                    || $piece['left'] >= $last || $piece['top'] >= $bottom;
                if (! $drawn || $outside || min($piece['size'], $piece['height'] / PopplerTool::PIXELS_PER_POINT) < self::TINY || $piece['ink'] < self::FAINT) {
                    $hidden[] = $piece['text'];
                } else {
                    $toLook[$number][$i] = $piece;
                }
            }
            $out[$number] = ['pieces' => $hidden, 'looked' => $page['sure'] && ($inked[$number]['sure'] ?? false) && ! isset($toLook[$number])];
        }
        foreach (array_chunk(array_keys($toLook), self::PICTURES) as $numbers) {
            [$from, $to] = [min($numbers), max($numbers)];
            // Pages without words in between (a long scan) would cost the time for nothing.
            foreach ($to - $from < 2 * self::PICTURES ? [[$from, $to]] : array_map(fn (int $n): array => [$n, $n], $numbers) as [$first, $last]) {
                $greys = $left() > 0 ? $this->poppler->greys($path, $first, $last, self::EDGE, $left()) : null;
                if ($greys === null) {
                    return $out;
                }
                $at = 0;
                for ($number = $first; $number <= $last && ($picture = self::picture($greys, $at)) !== null; $number++) {
                    if (! isset($toLook[$number])) {
                        continue;
                    }
                    foreach ($toLook[$number] as $piece) {
                        // Before each one: a piece as large as its page takes a while, and a page can have very many.
                        if ($left() <= 0) {
                            return $out;
                        }
                        if (! self::shows($greys, $picture, $piece, $pages[$number]['width'])) {
                            $out[$number]['pieces'][] = $piece['text'];
                        }
                    }
                    $out[$number]['looked'] = $pages[$number]['sure'] && ($inked[$number]['sure'] ?? false);
                }
            }
        }

        return $out;
    }

    /** @param array{text: string, left: int, top: int, width: int, height: int, size: float, light: float, ink: float} $piece */
    private static function place(array $piece): string
    {
        return $piece['left'].'|'.$piece['top'].'|'.$piece['text'];
    }

    /**
     * The next PGM picture (P5, one byte a pixel) in [$greys] after [$at], which moves behind it.
     *
     * @return array{width: int, height: int, at: int}|null
     */
    private static function picture(string $greys, int &$at): ?array
    {
        if (preg_match('/\GP5\s+(\d+)\s+(\d+)\s+255\s/', $greys, $m, 0, $at) !== 1) {
            return null;
        }
        $picture = ['width' => (int) $m[1], 'height' => (int) $m[2], 'at' => $at + strlen($m[0])];
        $at = $picture['at'] + $picture['width'] * $picture['height'];

        return $at <= strlen($greys) ? $picture : null;
    }

    /**
     * Whether a piece stands out where it is on its page's picture.
     *
     * @param  array{width: int, height: int, at: int}  $picture
     * @param  array{text: string, left: int, top: int, width: int, height: int, size: float, light: float, ink: float}  $piece
     */
    private static function shows(string $greys, array $picture, array $piece, int $pageWidth): bool
    {
        $scale = $picture['width'] / max(1, $pageWidth);
        $x = max(0, (int) floor($piece['left'] * $scale));
        $width = min($picture['width'] - $x, (int) ceil($piece['width'] * $scale));
        $top = max(0, (int) floor($piece['top'] * $scale));
        $bottom = min($picture['height'], (int) ceil(($piece['top'] + $piece['height']) * $scale));
        if ($width < 1 || $bottom <= $top) {
            // Written up or down the page: pdftohtml gives no width. Its colour has to tell.
            return $piece['light'] < 255 - self::CONTRAST;
        }
        $shades = [];
        for ($y = $top; $y < $bottom; $y++) {
            foreach (count_chars(substr($greys, $picture['at'] + $y * $picture['width'] + $x, $width), 1) as $shade => $times) {
                $shades[$shade] = ($shades[$shade] ?? 0) + $times;
            }
        }
        $other = 0;
        foreach ($shades as $shade => $times) {
            $other += abs($shade - $piece['light']) >= self::CONTRAST ? $times : 0;
        }

        return max(array_keys($shades)) - min(array_keys($shades)) >= self::CONTRAST && $other >= self::BACKGROUND * array_sum($shades);
    }
}

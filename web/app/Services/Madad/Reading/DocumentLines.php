<?php

declare(strict_types=1);

namespace App\Services\Madad\Reading;

use App\Services\Documents\PageText;
use App\Services\Documents\PdfPage;
use App\Services\Documents\PdfText;
use App\Services\Documents\SheetCell;
use App\Services\Documents\SheetFile;
use App\Services\Documents\WordFile;
use App\Services\Documents\WordLine;
use App\Services\Madad\Facts\Belongs;
use App\Services\Madad\Facts\Days;
use App\Services\Madad\Facts\Line;
use App\Services\Madad\Facts\Span;
use App\Services\Madad\Facts\Words;
use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\KeyFacts;
use App\Services\Madad\KeyFacts\Text;
use Closure;

/**
 * A paper as the gates read it: numbered lines, each with the place it can be found at again (docs/MADAD_API.md). Their
 * words are the paper's own. A row of a table says which column each of its values stands in, for without that "750" says
 * nothing. A number or a day counts here only when it is sure: seen by two readers on a page, shown by its cell in a sheet,
 * or written in a text that has no other look than its letters. All others wait for the person.
 *
 * Working out a line's sure numbers takes milliseconds, and a paper has thousands of lines: with `$asked`, only the lines
 * at these places get theirs (none for the model that reads them, then the ones it pointed at for the gates).
 */
final class DocumentLines
{
    /** Seconds for looking through all lines of a file for words nobody can see. */
    private const SECONDS = 8.0;

    /** What a fact that waits keeps of the numbers only the other reader has: so many, and none with more signs. */
    private const OTHERS = 20;

    private const OTHER_LENGTH = 30;

    /** Signs that write what comes after them from right to left, or from left to right: 5001 looks like 1005. */
    private const TURNS = '/[\x{202D}\x{202E}]/u';

    /**
     * Heads of columns and first cells of rows are said again with each cell, so a small file with one very long one could
     * become a very large text. All that is said again in one file has at most so many letters, or the file is not read.
     */
    private const SAID_AGAIN = 1_000_000;

    /** The longest place a fact can keep (its column `line_ref`). */
    private const MAX_REF = 64;

    /** A year in the head of a column; and how long such a head is in a text without tabs, or a word beside a number in a row. */
    private const YEAR = '(?:19|20)\p{Nd}{2}';

    private const HEAD_LENGTH = 40;

    private const WORDS_OF_ROW = 6;

    /** A line this long, and nearly as long as the longest one of its page, was broken by the edge of the paper. */
    private const WRAPPED = 45;

    private const WRAPPED_SHARE = 0.75;

    /** Lines are put together up to this many bytes, more than a page full of words: then a new one begins. */
    private const JOINED = 8_000;

    /**
     * "[12/03/2027, 09:41] Ahmed: " and "12/03/27, 9:41 am - Ahmed: ", as phones write a chat they share. The name and the
     * date say where a line stands; they are no words of it.
     */
    private const CHAT = '~^[\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{FEFF}]*(?:\[(?<when>DATE[^\]\n]{0,24})\]|(?<at>DATE[^\n]{0,24}?)\s+[-–]\s)[ \t]*(?:(?<who>[^:\n]{1,60}):(?=\s|$)[ \t]*)?~u';

    private const CHAT_DATE = '\p{Nd}{1,4}[./-]\p{Nd}{1,2}[./-]\p{Nd}{1,4}[,،]?\s+\p{Nd}{1,2}[:.]\p{Nd}{2}';

    /**
     * P2:L14 is line 14 of page 2, as the file's text is kept.
     *
     * @param  array<int, string>  $seen  by page: what the second reader wrote down from its picture (PageNumbers::check())
     * @param  list<string>|null  $asked
     * @return list<Line>
     */
    public static function ofPdf(PdfText $pdf, array $seen = [], ?array $asked = null, float $seconds = self::SECONDS): array
    {
        $end = microtime(true) + $seconds;
        $lines = [];
        $again = 0;
        foreach ($pdf->pages as $page) {
            if ($page->state !== PdfPage::GOOD) {
                continue;
            }
            $rows = self::rows($page->text, true, $again, joins: $page->by !== PdfPage::MODEL);
            $isSure = self::isSureOnPage($page, array_column($rows, 'text'), $seen[$page->number] ?? null);
            $other = array_slice(array_values(array_filter($page->compared ? $page->differences()['other'] : [],
                static fn (int|float|string $number): bool => strlen((string) $number) <= self::OTHER_LENGTH)), 0, self::OTHERS);
            foreach ($rows as $row) {
                // A line there was no time for counts as one with hidden words.
                $isHidden = $page->hidden !== [] && (microtime(true) >= $end || $page->hides($row['raw']));
                $lines[] = self::numbered("P{$page->number}:L{$row['at']}", $row['text'], $page->number, ! $row['cut'] && ! $isHidden, $row['loose'] ? static fn (): bool => false : $isSure, $asked, $other, $row['cells']);
            }
        }

        return $lines;
    }

    /**
     * The places of the lines whose words somebody has to look at, on the pages that the model read: those its two readings do
     * not have the same (TwoReadings), and the rows of a table whose head is one of them, or may be the head of another table.
     *
     * @param  array<int, list<string|null>|null>  $again  by page: what was read the second time, a text for each part of it
     * @return list<string>
     */
    public static function inDoubt(PdfText $pdf, array $again): array
    {
        $places = [];
        $letters = 0;
        foreach ($pdf->pages as $page) {
            if ($page->state !== PdfPage::GOOD || $page->by !== PdfPage::MODEL) {
                continue;
            }
            $readings = new TwoReadings(self::plain($page->text), $again[$page->number] ?? null);
            foreach (self::rows($page->text, true, $letters, joins: false) as $row) {
                if ($row['loose'] || $readings->differ($row['at'], $row['head']) || ($row['head'] !== null && $readings->differ($row['head']))) {
                    $places[] = "P{$page->number}:L{$row['at']}";
                }
            }
        }

        return $places;
    }

    /**
     * A Word file: L14 is its line 14, a paragraph or a row of a table. Its reader (WordText) has left out what nobody can
     * see, and says of which lines the page may show something else.
     *
     * @param  list<string>|null  $asked
     * @return list<Line>
     */
    public static function ofWord(WordFile $file, ?array $asked = null): array
    {
        $lines = $paragraphs = $heads = $under = [];
        $again = 0;
        foreach ($file->lines as $n => $line) {
            if ($line->table === null) {
                $paragraphs[$n] = $line;

                continue;
            }
            // The paragraphs since the last table: tabs can make a table of them too, but never one with the table before.
            array_push($lines, ...self::ofParagraphs($paragraphs, $asked, $again));
            $paragraphs = [];
            $isFirst = ! isset($heads[$line->table]);
            $heads[$line->table] ??= $line;
            $head = $heads[$line->table];
            $isAsWide = count($head->cells) === count($line->cells);
            if (! $isFirst && ! isset($under[$line->table])) {
                $under[$line->table] = self::isHead($head->cells) && (! $isAsWide || UnderHeads::fit($head->cells, $line->cells)) ? new UnderHeads($head->cells) : false;
            }
            $holds = $isFirst ? false : $under[$line->table];
            $named = $holds !== false && $isAsWide;
            $isLoose = $named && $holds->isLoose($line->cells);
            // The title of another table in one wide cell, or a row of it with other columns.
            $holds === false || $isAsWide || $holds->break();
            self::sayAgain($again, $named ? $head->cells : []);
            $text = self::cells(array_map(static fn (int $i): array => [$named ? $head->cells[$i] : null, $line->cells[$i]], array_keys($line->cells)));
            if (preg_match('/[\p{L}\p{N}]/u', $text) === 1) {
                $isSure = $line->sure && ! $isLoose && (! $named || $head->sure);
                $lines[] = self::numbered('L'.($n + 1), $text, null, true, static fn (): bool => $isSure, $asked, cells: $named ? $line->cells : null);
            }
        }

        return [...$lines, ...self::ofParagraphs($paragraphs, $asked, $again)];
    }

    /**
     * @param  array<int, WordLine>  $paragraphs  one after the other, by their place in the file
     * @param  list<string>|null  $asked
     * @return list<Line>
     */
    private static function ofParagraphs(array $paragraphs, ?array $asked, int &$again): array
    {
        if ($paragraphs === []) {
            return [];
        }
        $first = array_key_first($paragraphs);
        $lines = [];
        foreach (self::rows(implode("\n", array_column($paragraphs, 'text')), false, $again) as $row) {
            $at = $first + $row['at'];
            $isSure = ! $row['loose'] && $paragraphs[$at - 1]->sure && ($row['head'] === null || $paragraphs[$first + $row['head'] - 1]->sure);
            $lines[] = self::numbered("L{$at}", $row['text'], null, true, static fn (): bool => $isSure, $asked, cells: $row['cells']);
        }

        return $lines;
    }

    /**
     * A text file or pasted text: L14 is its line 14. Nothing stands between its letters and the person, so it needs no
     * second reader; only signs that turn letters round make a line wait.
     *
     * @param  list<string>|null  $asked
     * @return list<Line>
     */
    public static function ofText(string $text, ?array $asked = null): array
    {
        $again = 0;

        return array_map(static fn (array $row): Line => self::numbered("L{$row['at']}", $row['text'], null, true, static fn (): bool => ! $row['turns'] && ! $row['loose'], $asked, cells: $row['cells']),
            self::rows($text, false, $again));
    }

    /** Who wrote a line of a pasted chat, and when, as the chat has it: "Ahmed, 12/03/2027, 09:41". Null when it is no chat. */
    public static function writtenBy(string $text, string $ref): ?string
    {
        $lines = explode("\n", self::plain($text));
        for ($at = (int) substr($ref, 1) - 1; $at >= 0; $at--) {
            $chat = self::chat($lines[$at] ?? '');
            if ($chat !== null) {
                return implode(', ', array_filter([$chat['who'], $chat['when']]));
            }
        }

        return null;
    }

    /**
     * An Excel file, a line for each cell a person sees: Prices!B4. Before the cell stand the first cell of its row and
     * the head of its column.
     *
     * @param  list<string>|null  $asked
     * @return list<Line>
     */
    public static function ofSheet(SheetFile $file, ?array $asked = null): array
    {
        $sheets = [];
        foreach ($file->cells as $cell) {
            if (! $cell->hidden && trim($cell->text) !== '' && preg_match('/^([A-Z]+)(\d+)$/', $cell->at, $at) === 1) {
                $sheets[$cell->sheet][(int) $at[2]][$at[1]] = $cell;
            }
        }
        $lines = [];
        $number = $again = 0;
        foreach ($sheets as $sheet => $rows) {
            $number++;
            // The name of a sheet is a stranger's word too, and the model sees it.
            $isPlain = ! Words::hasInAnyReading('orders', (string) $sheet);
            ksort($rows);
            $heads = [];
            $last = $under = null;
            foreach ($rows as $row => $cells) {
                // A table begins after an empty row, or under a line of its own.
                $isFirst = $last === null || $row > $last + 1 || count($rows[$last]) === 1;
                $last = $row;
                if ($isFirst) {
                    $texts = self::texts($cells);
                    $heads = self::isHead($texts, $cells) && isset($rows[$row + 1]) && UnderHeads::fit($texts, self::texts($rows[$row + 1])) ? $cells : [];
                    $under = $heads === [] ? null : new UnderHeads($texts);
                }
                $isHead = $isFirst && $heads !== [];
                $isLoose = ! $isHead && $under?->isLoose(self::texts($cells)) === true;
                $first = array_key_first($cells);
                $words = $heads === [] || $isHead ? [] : self::words($cells, $first);
                foreach ($cells as $column => $cell) {
                    $with = $isHead || $column === $first ? [] : [[$heads[$first] ?? null, $cells[$first]], ...array_map(
                        static fn (string $at): array => [$heads[$at] ?? null, $cells[$at]], self::hasNumber($cell->text) ? $words : [])];
                    $parts = [...$with, [$isHead ? null : $heads[$column] ?? null, $cell]];
                    self::sayAgain($again, array_map(static fn (?SheetCell $said): string => $said->text ?? '', [...array_merge(...$with), end($parts)[0]]));
                    // What a cell shows is sure, unless the sheet can show something else there.
                    $shown = array_filter(array_merge(...$parts), static fn (?SheetCell $part): bool => $part !== null && $part->exact && $part->kind !== SheetCell::OTHER);
                    $ref = mb_strlen($cell->place()) <= self::MAX_REF ? $cell->place() : "S{$number}!{$cell->at}";
                    $lines[] = self::numbered($ref, self::cells(array_map(static fn (array $part): array => [$part[0]?->text, $part[1]->text], $parts)), null, $isPlain,
                        static fn (Fact $fact, string $words): bool => ! $isLoose && array_any($shown, static fn (SheetCell $said): bool => str_contains($said->text, $words)), $asked,
                        cells: $isHead || $heads === [] ? null : array_map(static fn (array $part): string => $part[1]->text, $parts));
                }
            }
        }

        return $lines;
    }

    /**
     * @param  array<string, SheetCell>  $cells
     * @return array<string, string>
     */
    private static function texts(array $cells): array
    {
        return array_map(static fn (SheetCell $cell): string => $cell->text, $cells);
    }

    /**
     * The columns whose words say more about a number in the same row: "per copy", "without tax". Another number is another fact,
     * a cell with words alone needs none, and a row with many of them is no price. What a price is for ("per copy") counts only
     * beside it (Belongs), so it comes last, whatever stands between the two in the sheet.
     *
     * @param  array<string, SheetCell>  $cells
     * @return list<string>
     */
    private static function words(array $cells, string $first): array
    {
        $words = [];
        foreach ($cells as $at => $cell) {
            if ($at !== $first && ! self::hasNumber($cell->text) && mb_strlen($cell->text) <= self::HEAD_LENGTH) {
                $words[] = $at;
            }
            if (count($words) > self::WORDS_OF_ROW) {
                return [];
            }
        }
        if (count($words) > 1) {
            usort($words, static fn (string $a, string $b): int => self::saysPer($cells[$a]->text) <=> self::saysPer($cells[$b]->text));
        }

        return $words;
    }

    private static function saysPer(string $text): bool
    {
        static $known = [];
        if (count($known) > 500) {
            $known = [];
        }

        return $known[$text] ??= array_any(['piece', 'month', 'hour', 'day', 'week', 'year'], static fn (string $per): bool => Belongs::places($text, (new Line(ref: '', text: $text))->lang(), $per) !== []);
    }

    private static function hasNumber(string $text): bool
    {
        return preg_match('/\p{Nd}/u', $text) === 1;
    }

    /**
     * The lines of a text with words in them, by their number. A sentence the paper's edge broke is one line again, with the
     * number of its first; a row of a table gets the heads of its columns.
     *
     * @param  bool  $joins  false for a page the model read: it has seen where a sentence ends (PageWords), and lines of one length are no broken one
     * @return list<array{at: int, text: string, raw: string, cut: bool, head: int|null, loose: bool, cells: list<string>|null, turns: bool}> `cut`: a number may go on in
     *                                                                                                                                        the next line; `head`: the line with the heads of its columns; `loose`: another line stood between them
     *                                                                                                                                        and it, so they may be the heads of another table; `turns`: signs in it turn letters round
     */
    private static function rows(string $text, bool $wraps, int &$again, bool $joins = true): array
    {
        $lines = explode("\n", self::plain($text));
        $longest = max([0, ...array_map(static fn (string $line): int => str_contains($line, "\t") ? 0 : mb_strlen(trim($line)), $lines)]);
        $lines = $wraps ? $lines : self::columns($lines);
        $rows = [];
        $heads = $headAt = $under = null;
        $goesOn = $isBroken = false;
        foreach ($lines as $i => $raw) {
            $turns = preg_match(self::TURNS, $raw) === 1;
            $chat = $wraps ? null : self::chat($raw);
            $line = $chat === null ? trim($raw) : $chat['text'];
            if (preg_match('/[\p{L}\p{N}]/u', $line) !== 1) {
                // An empty line, or one drawn under the heads of a table.
                $goesOn = false;

                continue;
            }
            // Only a tab at its edge says that its first or its last cell is empty.
            $cells = self::split($chat === null ? trim($raw, " \n\r\0\x0B") : $line);
            if (count($cells) > 1) {
                // A line without cells stood between: a cell that went on, or the title of another table that is as wide. Nobody can tell, so the
                // heads stay and the numbers under them are for the person to look at, up to the next heads.
                $isFirst = $heads === null || ($isBroken && (count($heads) !== count($cells) || self::isHead($cells)));
                if ($isFirst) {
                    [$heads, $headAt] = [self::heads($cells, $lines, $i), $i];
                    $under = new UnderHeads($heads);
                }
                $named = ! $isFirst && count($heads) === count($cells);
                if (! $isFirst && ($isBroken || ! $named)) {
                    $under?->break();
                }
                $isBroken = false;
                $isLoose = $named && $under?->isLoose($cells) === true;
                self::sayAgain($again, $named ? $heads : []);
                $rows[] = ['at' => $i + 1, 'text' => self::cells(array_map(static fn (int $n): array => [$named ? $heads[$n] : null, $cells[$n]], array_keys($cells))),
                    'raw' => $named ? $line.' '.implode(' ', $heads) : $line, 'cut' => false, 'head' => $named ? $headAt + 1 : null, 'loose' => $isLoose, 'cells' => $named ? $cells : null,
                    'turns' => $turns || $named && preg_match(self::TURNS, $lines[$headAt]) === 1];
                $goesOn = false;

                continue;
            }
            $isBroken = true;
            $before = array_key_last($rows);
            if ($goesOn && $before !== null && self::isNumberCut(trim($lines[$i - 1]), $line, self::isFull($lines[$i - 1], $longest))) {
                // "5," and "000" on the next line: neither says a number anybody may use.
                $rows[$before]['cut'] = true;
                $rows[] = ['at' => $i + 1, 'text' => $line, 'raw' => $line, 'cut' => true, 'head' => null, 'loose' => false, 'cells' => null, 'turns' => $turns];
            } elseif ($joins && $goesOn && $before !== null && strlen($rows[$before]['raw']) < self::JOINED && self::isWrapped($lines[$i - 1], $line, $longest)) {
                $rows[$before] = [...$rows[$before], 'text' => $rows[$before]['text'].' '.$line, 'raw' => $rows[$before]['raw'].' '.$line, 'turns' => $rows[$before]['turns'] || $turns];
            } else {
                $rows[] = ['at' => $i + 1, 'text' => $line, 'raw' => $line, 'cut' => false, 'head' => null, 'loose' => false, 'cells' => null, 'turns' => $turns];
            }
            $goesOn = $wraps;
        }

        return $rows;
    }

    /**
     * Whether a fact of this page is there for two readers: its digits, and for one that is more than digits ("5 million",
     * "15 January", "Monday") the fact itself, as often as the text has it.
     *
     * @param  list<string>  $rows
     * @return Closure(Fact, string, string): bool
     */
    private static function isSureOnPage(PdfPage $page, array $rows, ?string $seen): Closure
    {
        // Read by code from a file nobody could look through for hidden words: what it says is for the person to check.
        if ($page->by === PdfPage::CODE && ! $page->lookedForHidden) {
            return static fn (): bool => false;
        }
        $count = static function (array $texts, ?string $lang): array {
            $facts = array_merge(...array_map(static fn (string $text): array => KeyFacts::read($text, $lang ?? (new Line('', $text))->lang()), $texts));

            return array_count_values(array_map(static fn (Fact $fact): string => Text::key($fact->value), $facts));
        };
        $written = null;
        $shown = [];

        return static function (Fact $fact, string $words, string $lang) use ($page, $rows, $seen, $count, &$written, &$shown): bool {
            $digits = PageText::numbers($words);
            if (array_filter($digits, static fn (int|float|string $number): bool => ! $page->confirms($number)) !== []) {
                return false;
            }
            // The model read the words from the picture itself, so only their digits need the other reader.
            if ($page->by === PdfPage::MODEL || in_array(Text::key($fact->value), array_map(Text::key(...), $digits), true)) {
                return $digits !== [];
            }
            if ($seen === null) {
                return false;
            }
            $key = Text::key($fact->value);
            $written ??= $count($rows, null);
            $shown[$lang] ??= $count(explode("\n", $seen), $lang);

            return ($shown[$lang][$key] ?? 0) >= max(1, $written[$key] ?? 0);
        };
    }

    /**
     * @param  Closure(Fact, string, string): bool  $isSure  whether the paper surely shows this fact, which stands there in
     *                                                       these words and this language
     * @param  list<string>|null  $asked
     * @param  list<int|float|string>  $other  the numbers that only the page's other reader has
     * @param  list<string>|null  $cells  of a row under heads
     */
    private static function numbered(string $ref, string $text, ?int $page, bool $clear, Closure $isSure, ?array $asked, array $other = [], ?array $cells = null): Line
    {
        $plain = new Line(ref: $ref, text: $text, page: $page, clear: $clear, written: true);
        if ($plain->isTooLong()) {
            return new Line(ref: $ref, text: $text, page: $page, clear: false, written: true);
        }
        if ($asked !== null && ! in_array($ref, $asked, true)) {
            return $plain;
        }
        $sure = [];
        foreach ($plain->facts() as $fact) {
            if ($fact->value !== null && $isSure($fact, trim(mb_substr($text, $fact->start, $fact->end - $fact->start)), $plain->lang())) {
                $sure[] = $fact->value;
            }
        }

        return new Line(ref: $ref, text: $text, page: $page, clear: $clear, written: true, numbers: $cells === null ? $sure : self::said($sure, $cells, $plain->lang()), seenOnly: $other);
    }

    /**
     * Those of these numbers that say themselves what they are: "500 SAR", "14 days", "15 January". What a "14" under "Price SAR" is, only
     * its head says, and which head a row belongs to nobody can see for certain: "Delivery time in days | 14" stands under it too. So
     * such a number is for the person to look at, always, and one that stands in the row in both ways is too.
     *
     * @param  list<int|float|string>  $sure
     * @param  list<string>  $cells
     * @return list<int|float|string>
     */
    private static function said(array $sure, array $cells, string $lang): array
    {
        $said = $bare = [];
        foreach (array_filter($cells, self::hasNumber(...)) as $cell) {
            foreach (KeyFacts::read($cell, $lang) as $fact) {
                $fact->kind === 'number' ? $bare[Text::key($fact->value)] = true : $said[Text::key($fact->value)] = true;
            }
        }

        return array_values(array_filter($sure, static fn (int|float|string $value): bool => ! self::hasNumber((string) $value) || isset($said[Text::key($value)]) && ! isset($bare[Text::key($value)])));
    }

    /**
     * "Item: Monthly care | Price: 750".
     *
     * @param  list<array{0: string|null, 1: string}>  $cells  each with the head of its column
     */
    private static function cells(array $cells): string
    {
        $said = [];
        $days = array_map(static fn (array $of): bool => self::isDayOfPaper((string) $of[0]), $cells);
        $thing = ! in_array(true, $days, true) ? null : array_find($cells, static fn (array $of, int $n): bool => ! $days[$n] && trim((string) $of[0]) !== ''
            && ! self::hasNumber($of[1]) && preg_match('/\p{L}/u', $of[1]) === 1 && mb_strlen(trim($of[1])) <= self::HEAD_LENGTH);
        foreach ($cells as $n => [$head, $cell]) {
            if (trim($cell) !== '') {
                $named = rtrim(self::withYear(trim((string) $head)), ':');
                $said[] = ($named === '' ? '' : $named.($days[$n] && $thing !== null ? ' ('.trim($thing[1]).')' : '').': ').trim($cell);
            }
        }

        return implode(' | ', $said);
    }

    /**
     * "Date: 15 January" on a page is the day of the paper itself, and the gates take none (Days::isOfPaper). As the head of a column it is
     * the day of what stands in the row, so the row says of what: "Work: Painting | Date (Painting): 15 January".
     */
    private static function isDayOfPaper(string $head): bool
    {
        static $known = [];
        $head = rtrim(trim($head), ':');
        if ($head === '' || mb_strlen($head) > self::HEAD_LENGTH || self::hasNumber($head)) {
            return false;
        }
        if (count($known) > 500) {
            $known = [];
        }

        return $known[$head] ??= Days::isOfPaper(new Span(new Line(ref: '', text: "{$head}: 1", written: true), mb_strlen($head) + 2, mb_strlen($head) + 3));
    }

    /**
     * Counts what is said once more, before it is.
     *
     * @param  array<array-key, string>  $words
     *
     * @throws NotRead
     */
    private static function sayAgain(int &$letters, array $words): void
    {
        $letters += array_sum(array_map(strlen(...), $words));
        if ($letters > self::SAID_AGAIN) {
            throw new NotRead('large');
        }
    }

    /** @return list<string> the cells of a row: a tab stands between them, or the | of a table in a text file */
    private static function split(string $line): array
    {
        if (preg_match('/^\|(.+)\|$/u', $line, $row) === 1) {
            return array_map(trim(...), preg_split('/(?<!\\\\)\|/u', $row[1]) ?: []);
        }

        return array_map(trim(...), explode("\t", $line));
    }

    /**
     * The heads of the table that begins with these cells; none when it has no row of heads.
     *
     * @param  list<string>  $cells
     * @param  list<string>  $lines
     * @return list<string>
     */
    private static function heads(array $cells, array $lines, int $at): array
    {
        if (! self::isHead($cells)) {
            return [];
        }
        // The next row, over empty ones and the line under the heads of a text file's table.
        for ($i = $at + 1; $i < count($lines) && preg_match('/^[\s|:-]*$/u', $lines[$i]) === 1; $i++);

        $next = self::split(trim($lines[$i] ?? '', " \n\r\0\x0B"));

        return count($next) === count($cells) && UnderHeads::fit($cells, $next) ? $cells : [];
    }

    /** "Price 2027" as "Price (2027)": the year is no number of the cell under it. */
    private static function withYear(string $head): string
    {
        return (string) preg_replace('/(?<![\p{Nd}(\/.-])'.self::YEAR.'(?![\p{Nd})\/.-])/u', '($0)', $head);
    }

    /**
     * The lines of a text whose columns are made with spaces, semicolons or commas, with tabs in their place; every other line as it
     * is. A table is only what begins with a row of heads and has as many cells in the next one, and no sentence.
     *
     * @param  list<string>  $lines
     * @return list<string>
     */
    private static function columns(array $lines): array
    {
        $cut = [
            [2, static fn (string $line): array => preg_split('/ {2,}/', trim($line)) ?: []],
            [2, static fn (string $line): array => str_getcsv(trim($line), ';', '"', '')],
            [3, static fn (string $line): array => str_getcsv(trim($line), ',', '"', '')],
        ];
        // Up to here a way to cut has seen the lines already, and they were no table: a long text without a number is gone through once.
        $seen = array_fill_keys(array_keys($cut), 0);
        for ($at = 0; $at < count($lines); $at++) {
            foreach (preg_match('/[\t|]/', $lines[$at]) === 1 ? [] : $cut as $way => [$least, $split]) {
                $heads = $at < $seen[$way] ? [] : $split($lines[$at]);
                if (count($heads) < $least || ! self::isHead($heads) || array_any($heads, static fn (?string $head): bool => mb_strlen((string) $head) > self::HEAD_LENGTH || preg_match('/[.!?؟۔]\s*$/u', (string) $head) === 1)) {
                    continue;
                }
                $table = [];
                for ($next = $at + 1; $next < count($lines) && self::isRow($cells = $split($lines[$next]), count($heads)); $next++) {
                    $table[] = $cells;
                }
                $seen[$way] = $next;
                if (array_any($table, static fn (array $cells): bool => preg_grep('/\p{Nd}/u', $cells) !== [])) {
                    foreach ([$heads, ...$table] as $n => $cells) {
                        $lines[$at + $n] = implode("\t", array_map(static fn (?string $cell): string => trim(str_replace("\t", ' ', (string) $cell)), $cells));
                    }
                    $at = $next - 1;

                    break;
                }
            }
        }

        return $lines;
    }

    /**
     * As many cells as the heads, and none that is a piece of a number: "Door,5,000" has two cells, and nobody can see that.
     *
     * @param  array<array-key, string|null>  $cells
     */
    private static function isRow(array $cells, int $many): bool
    {
        foreach ($cells as $n => $cell) {
            if (preg_match('/^\s*\p{Nd}{3}(?!\p{Nd})/u', (string) $cell) === 1 && preg_match('/(?<!\p{Nd})\p{Nd}{1,3}\s*$/u', (string) ($cells[$n - 1] ?? '')) === 1) {
                return false;
            }
        }

        return count($cells) === $many;
    }

    /**
     * Two words or more, and no number but a year behind its word: "Price 2027". "1950 SAR" is a price, and "1950 pieces" a number of them.
     *
     * @param  array<array-key, string>  $cells
     * @param  array<array-key, SheetCell>  $kinds
     */
    private static function isHead(array $cells, array $kinds = []): bool
    {
        return count(array_filter($cells, static fn (string $cell): bool => trim($cell) !== '')) > 1
            && array_all($cells, static fn (string $cell): bool => ! self::hasNumber($cell) || (preg_match('/^\P{Nd}*\p{L}\P{Nd}*(?<!\p{Nd})'.self::YEAR.'\P{Nd}*$/u', $cell) === 1
                && array_all((new Line(ref: '', text: $cell, written: true))->facts(), static fn (Fact $fact): bool => $fact->kind === 'number')))
            && array_filter($cells, static fn (string $cell): bool => trim($cell) !== '' && preg_match('/\p{L}/u', $cell) !== 1) === []
            && array_filter($kinds, static fn (SheetCell $cell): bool => $cell->kind !== SheetCell::TEXT) === [];
    }

    /** The paper's edge broke the sentence before [$line], not its writer. */
    private static function isWrapped(string $before, string $line, int $longest): bool
    {
        $before = trim($before);

        return self::isFull($before, $longest)
            && preg_match('/[.!?:;؟۔…]["\'’”»)\]]*$/u', $before) !== 1
            && preg_match('/^(?:[-–•*▪◦●·]|\(?[\p{Nd}a-z]{1,3}[.)]\s)/iu', $line) !== 1;
    }

    /** As long as a line of its page gets. */
    private static function isFull(string $line, int $longest): bool
    {
        return mb_strlen(trim($line)) >= max(self::WRAPPED, self::WRAPPED_SHARE * $longest);
    }

    /** "5," and "000", "4,000 -" and "5,000"; "12" and "500" only where the paper ends, else they are two cells of a table. */
    private static function isNumberCut(string $before, string $line, bool $isFull): bool
    {
        return preg_match($isFull ? '/\p{Nd}[.,٬٫،]?$/u' : '/\p{Nd}[.,٬٫،]$/u', $before) === 1 && preg_match('/^\p{Nd}{3}(?!\p{Nd})/u', $line) === 1
            || preg_match('/\p{Nd}\s*[-–\/]$/u', $before) === 1 && preg_match('/^\p{Nd}/u', $line) === 1;
    }

    /** @return array{who: string|null, when: string, text: string}|null */
    private static function chat(string $line): ?array
    {
        if (preg_match(str_replace('DATE', self::CHAT_DATE, self::CHAT), $line, $m, PREG_UNMATCHED_AS_NULL) !== 1) {
            return null;
        }

        return ['who' => $m['who'] === null ? null : trim($m['who']), 'when' => trim((string) ($m['when'] ?? $m['at'])), 'text' => trim(substr($line, strlen((string) $m[0])))];
    }

    private static function plain(string $text): string
    {
        return str_replace(["\r\n", "\r"], "\n", mb_scrub($text, 'UTF-8'));
    }
}

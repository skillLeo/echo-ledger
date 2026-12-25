<?php

declare(strict_types=1);

namespace App\Services\Madad\Reading;

use App\Services\Documents\PageText;
use App\Services\Documents\PdfPage;
use App\Services\Documents\PdfText;
use App\Services\Documents\SheetCell;
use App\Services\Documents\SheetFile;
use App\Services\Madad\Facts\Line;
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
    /** The longest place a fact can keep (its column `line_ref`). */
    private const MAX_REF = 64;

    /** A line this long, and nearly as long as the longest one of its page, was broken by the edge of the paper. */
    private const WRAPPED = 45;

    private const WRAPPED_SHARE = 0.75;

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
    public static function ofPdf(PdfText $pdf, array $seen = [], ?array $asked = null): array
    {
        $lines = [];
        foreach ($pdf->pages as $page) {
            if ($page->state !== PdfPage::GOOD) {
                continue;
            }
            $rows = self::rows($page->text, true);
            $isSure = self::isSureOnPage($page, array_column($rows, 'text'), $seen[$page->number] ?? null);
            $other = $page->compared ? $page->differences()['other'] : [];
            foreach ($rows as $row) {
                $lines[] = self::line("P{$page->number}:L{$row['at']}", $row['text'], $page->number, ! $row['cut'] && ! $page->hides($row['raw']), $isSure, $asked, $other);
            }
        }

        return $lines;
    }

    /**
     * A Word file's text, a text file or pasted text: L14 is its line 14 (a paragraph of a Word file). Nothing stands
     * between its letters and the person, so it needs no second reader.
     *
     * @param  list<string>|null  $asked
     * @return list<Line>
     */
    public static function ofText(string $text, ?array $asked = null): array
    {
        return array_map(static fn (array $row): Line => self::line("L{$row['at']}", $row['text'], null, true, static fn (): bool => true, $asked),
            self::rows($text, false));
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
        $number = 0;
        foreach ($sheets as $sheet => $rows) {
            $number++;
            // The name of a sheet is a stranger's word too, and the model sees it.
            $isPlain = ! Words::hasInAnyReading('orders', (string) $sheet);
            ksort($rows);
            $heads = [];
            $last = null;
            foreach ($rows as $row => $cells) {
                // A table begins after an empty row, or under a line of its own.
                $isFirst = $last === null || $row > $last + 1 || count($rows[$last]) === 1;
                $last = $row;
                if ($isFirst) {
                    $heads = self::isHead(array_map(static fn (SheetCell $cell): string => $cell->text, $cells), $cells) && isset($rows[$row + 1]) ? $cells : [];
                }
                $isHead = $isFirst && $heads !== [];
                $first = array_key_first($cells);
                foreach ($cells as $column => $cell) {
                    $with = $isHead || $column === $first ? [] : [[$heads[$first] ?? null, $cells[$first]]];
                    $parts = [...$with, [$isHead ? null : $heads[$column] ?? null, $cell]];
                    // What a cell shows is sure, unless the sheet can show something else there.
                    $shown = array_filter(array_merge(...$parts), static fn (?SheetCell $part): bool => $part !== null && $part->exact && $part->kind !== SheetCell::OTHER);
                    $ref = mb_strlen($cell->place()) <= self::MAX_REF ? $cell->place() : "S{$number}!{$cell->at}";
                    $lines[] = self::line($ref, self::cells(array_map(static fn (array $part): array => [$part[0]?->text, $part[1]->text], $parts)), null, $isPlain,
                        static fn (Fact $fact, string $words): bool => array_filter($shown, static fn (SheetCell $part): bool => str_contains($part->text, $words)) !== [], $asked);
                }
            }
        }

        return $lines;
    }

    /**
     * The lines of a text with words in them, by their number. A sentence the paper's edge broke is one line again, with the
     * number of its first; a row of a table gets the heads of its columns.
     *
     * @return list<array{at: int, text: string, raw: string, cut: bool}> `cut`: a number may go on in the next line
     */
    private static function rows(string $text, bool $wraps): array
    {
        $lines = explode("\n", self::plain($text));
        $longest = max([0, ...array_map(static fn (string $line): int => str_contains($line, "\t") ? 0 : mb_strlen(trim($line)), $lines)]);
        $rows = [];
        $heads = null;
        $goesOn = false;
        foreach ($lines as $i => $raw) {
            $chat = $wraps ? null : self::chat($raw);
            $line = $chat === null ? trim($raw) : $chat['text'];
            if (preg_match('/[\p{L}\p{N}]/u', $line) !== 1) {
                // An empty line, or one drawn under the heads of a table.
                $goesOn = false;

                continue;
            }
            $cells = self::split($line);
            if (count($cells) > 1) {
                $isFirst = $heads === null;
                $heads = $isFirst ? self::heads($cells, $lines, $i) : $heads;
                $named = ! $isFirst && count($heads) === count($cells);
                $rows[] = ['at' => $i + 1, 'text' => self::cells(array_map(static fn (int $n): array => [$named ? $heads[$n] : null, $cells[$n]], array_keys($cells))),
                    'raw' => $named ? $line.' '.implode(' ', $heads) : $line, 'cut' => false];
                $goesOn = false;

                continue;
            }
            $heads = null;
            $before = array_key_last($rows);
            if ($goesOn && $before !== null && self::isNumberCut($rows[$before]['raw'], $line, self::isFull($lines[$i - 1], $longest))) {
                // "5," and "000" on the next line: neither says a number anybody may use.
                $rows[$before]['cut'] = true;
                $rows[] = ['at' => $i + 1, 'text' => $line, 'raw' => $line, 'cut' => true];
            } elseif ($goesOn && $before !== null && self::isWrapped($lines[$i - 1], $line, $longest)) {
                $rows[$before] = [...$rows[$before], 'text' => $rows[$before]['text'].' '.$line, 'raw' => $rows[$before]['raw'].' '.$line];
            } else {
                $rows[] = ['at' => $i + 1, 'text' => $line, 'raw' => $line, 'cut' => false];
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
     */
    private static function line(string $ref, string $text, ?int $page, bool $clear, Closure $isSure, ?array $asked, array $other = []): Line
    {
        $plain = new Line(ref: $ref, text: $text, page: $page, clear: $clear, written: true);
        if ($asked !== null && ! in_array($ref, $asked, true)) {
            return $plain;
        }
        $sure = [];
        foreach ($plain->facts() as $fact) {
            if ($fact->value !== null && $isSure($fact, trim(mb_substr($text, $fact->start, $fact->end - $fact->start)), $plain->lang())) {
                $sure[] = $fact->value;
            }
        }

        return new Line(ref: $ref, text: $text, page: $page, clear: $clear, written: true, numbers: $sure, seenOnly: $other);
    }

    /**
     * "Item: Monthly care | Price: 750".
     *
     * @param  list<array{0: string|null, 1: string}>  $cells  each with the head of its column
     */
    private static function cells(array $cells): string
    {
        $said = [];
        foreach ($cells as [$head, $cell]) {
            if (trim($cell) !== '') {
                $said[] = ($head === null || trim($head) === '' ? '' : rtrim(trim($head), ':').': ').trim($cell);
            }
        }

        return implode(' | ', $said);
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

        return count(self::split(trim($lines[$i] ?? ''))) === count($cells) ? $cells : [];
    }

    /**
     * Two words or more, and no number.
     *
     * @param  array<array-key, string>  $cells
     * @param  array<array-key, SheetCell>  $kinds
     */
    private static function isHead(array $cells, array $kinds = []): bool
    {
        return count(array_filter($cells, static fn (string $cell): bool => trim($cell) !== '')) > 1
            && preg_grep('/\p{Nd}/u', $cells) === []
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

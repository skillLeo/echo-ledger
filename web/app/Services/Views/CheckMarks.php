<?php

declare(strict_types=1);

namespace App\Services\Views;

use App\Services\TranscriptExporter;

/**
 * "Check amount" (Madad, Gulf plan GT-02): a translated line whose number, amount, percent, date or time still differs
 * from what was said carries a mark with the original's words beside it, wherever the line is read outside the apps: the
 * console, the share page, every export, the meeting pack and Copy for AI. The mark says "check", never "wrong": the
 * translation may be right. TranscriptViews::state() has what to check; this class is the one place that puts it in words.
 * Pure: nothing here reads or writes, and nothing of a line may reach a log.
 *
 * @phpstan-type Check array{kind: string, heard: string|null, shown: string|null, at: array{0: int, 1: int}|null}
 */
final class CheckMarks
{
    /** The words of the mark by kind; every other kind (amount, percent, duration) is AMOUNT. */
    public const LABELS = ['number' => 'Check number', 'code' => 'Check number', 'date' => 'Check date', 'month' => 'Check date', 'time' => 'Check time'];

    public const AMOUNT = 'Check amount';

    /** Unicode's first-strong and closing isolates: the original's words keep their own direction inside the line. */
    private const FSI = "\u{2068}";

    private const PDI = "\u{2069}";

    /**
     * The mark's own letters, also behind a line set in an Urdu or Arabic face, and the original's by language. In Urdu the
     * face a page sends, then the computer's own: an exported file sends none.
     */
    public const FACE = 'system-ui,-apple-system,"Segoe UI",Roboto,"Noto Sans","EL Nastaliq","Noto Nastaliq Urdu",sans-serif';

    private const FACES = ['ur' => '"EL Nastaliq","Noto Nastaliq Urdu","Noto Naskh Arabic",serif', 'ar' => '"Noto Naskh Arabic","Geeza Pro","Segoe UI",Tahoma,serif'];

    /** Two private-use characters that stand at a place in a line while it is rewritten (placed). */
    private const OPEN = "\u{E000}";

    private const SHUT = "\u{E001}";

    /** The mark's words, in English like the files and the shared page around the lines; the console translates them. */
    public static function label(string $kind): string
    {
        return self::LABELS[$kind] ?? self::AMOUNT;
    }

    /**
     * What to check in [$view], by line index, from TranscriptViews::state(); empty when the view is not made or every
     * line of it agrees.
     *
     * @param  array<string, mixed>  $state
     * @return array<int, list<Check>>
     */
    public static function of(array $state, string $view): array
    {
        $lines = ((array) ($state['check'] ?? []))[$view] ?? null;
        $out = [];
        foreach ((array) $lines as $i => $checks) {
            $checks = array_values(array_filter((array) $checks, fn (mixed $c): bool => is_array($c) && is_string($c['kind'] ?? null)));
            if ($checks !== []) {
                $out[(int) $i] = array_map(fn (array $c): array => [
                    'kind' => (string) $c['kind'],
                    'heard' => self::words($c['heard'] ?? null),
                    'shown' => self::words($c['shown'] ?? null),
                    'at' => is_array($c['at'] ?? null) && count($c['at']) === 2 ? [(int) $c['at'][0], (int) $c['at'][1]] : null,
                ], $checks);
            }
        }

        return $out;
    }

    /**
     * Words of a line as people read them: on one line, without the pieces of an unsure mark ("[?fifteen] thousand" is
     * read as "fifteen] thousand" when the amount starts inside it). Null for none.
     */
    private static function words(mixed $words): ?string
    {
        if (! is_string($words)) {
            return null;
        }
        $words = trim((string) preg_replace(['/\|[^\]]*\]|\[\?|[\[\]]/u', '/\s+/u'], ['', ' '], $words));

        return $words === '' ? null : $words;
    }

    /**
     * [$checks] for a line once it is rewritten by [$write] (its unsure marks in the console's style, trimmed): `at`
     * counts in the new text. A place that cannot be found again is null: the mark stays, only the underline goes.
     *
     * @param  list<Check>  $checks
     * @param  callable(string): string  $write
     * @return list<Check>
     */
    public static function placed(array $checks, string $line, callable $write): array
    {
        $text = $write($line);

        return array_map(function (array $check) use ($line, $write, $text): array {
            if ($check['at'] === null) {
                return $check;
            }
            [$start, $end] = $check['at'];
            $units = self::units($line);
            $check['at'] = null;
            if ($start < 0 || $end <= $start || $end * 2 > strlen($units)) {
                return $check;
            }
            $marked = $write(self::text8(substr($units, 0, $start * 2)).self::OPEN.self::text8(substr($units, $start * 2, ($end - $start) * 2)).self::SHUT.self::text8(substr($units, $end * 2)));
            $open = strpos($marked, self::OPEN);
            $shut = strpos($marked, self::SHUT);
            if ($open !== false && $shut !== false && $open < $shut && str_replace([self::OPEN, self::SHUT], '', $marked) === $text) {
                $from = intdiv(strlen(self::units(substr($marked, 0, $open))), 2);
                $check['at'] = [$from, $from + intdiv(strlen(self::units(substr($marked, $open + strlen(self::OPEN), $shut - $open - strlen(self::OPEN)))), 2)];
            }

            return $check;
        }, $checks);
    }

    /**
     * What the mark of a line says, each thing once: its words and the original's words, null when the translation added
     * a number. "Check amount" alone is left out beside a "Check amount" that has words.
     *
     * @param  list<Check>  $checks
     * @return list<array{label: string, heard: string|null}>
     */
    public static function notes(array $checks): array
    {
        $notes = [];
        foreach ($checks as $check) {
            $label = self::label($check['kind']);
            $notes[$label."\n".$check['heard']] = ['label' => $label, 'heard' => $check['heard']];
        }
        $named = array_column(array_filter($notes, fn (array $n): bool => $n['heard'] !== null), 'label');

        return array_values(array_filter($notes, fn (array $n): bool => $n['heard'] !== null || ! in_array($n['label'], $named, true)));
    }

    /**
     * The mark as plain text behind a line: " [Check amount: پندرہ ہزار روپے]", or '' with nothing to check. In square
     * brackets like every other word a transcript carries that nobody said. [$isolated] keeps the direction of the
     * original's words for a person's eyes; text for a machine goes without those invisible characters. [$say] puts the
     * mark's words in the reader's language, for a page of the console.
     *
     * @param  list<Check>  $checks
     * @param  (callable(string): string)|null  $say
     */
    public static function text(array $checks, bool $isolated = true, ?callable $say = null): string
    {
        if ($checks === []) {
            return '';
        }

        return ' ['.implode('; ', array_map(fn (array $n): string => ($say === null ? $n['label'] : $say($n['label'])).($n['heard'] === null ? ''
            : ': '.($isolated ? self::FSI.$n['heard'].self::PDI : $n['heard'])), self::notes($checks))).']';
    }

    /**
     * A line of TranscriptExporter::lines() as plain text, with its mark.
     *
     * @param  array{text: string, check?: list<Check>}  $line
     * @param  (callable(string): string)|null  $say
     */
    public static function line(array $line, bool $isolated = true, ?callable $say = null): string
    {
        return $line['text'].self::text($line['check'] ?? [], $isolated, $say);
    }

    /**
     * [$head], the start of [$text] that fits somewhere, without a last line whose mark did not fit: nobody reads a number
     * and misses that it is to be checked. A first line is kept: there is nothing before it to end with.
     */
    public static function cut(string $head, string $text): string
    {
        $from = mb_strrpos($head, "\n");
        if ($from === false) {
            return $head;
        }
        $shown = substr($head, strlen(mb_substr($head, 0, $from + 1)));
        $line = explode("\n", substr($text, strlen($head) - strlen($shown)), 2)[0];
        $labels = implode('|', array_unique([self::AMOUNT, ...array_values(self::LABELS)]));
        preg_match_all('/ \[(?:'.$labels.')\b[^\]]*\]/u', $line, $marks, PREG_OFFSET_CAPTURE);
        foreach ($marks[0] as [$mark, $at]) {
            if ($at + strlen($mark) > strlen($shown)) {
                return rtrim(mb_substr($head, 0, $from));
            }
        }

        return $head;
    }

    /**
     * The same line as HTML: the words in doubt underlined where they stand, and the mark behind the line, its original
     * words in their own direction and in [$language]'s letters. The page styles `.el-doubt` and `.el-check-mark` (CSS). A
     * line with nothing to check is its text, escaped, and nothing else.
     *
     * @param  array{text: string, check?: list<Check>}  $line
     */
    public static function html(array $line, ?string $language = null): string
    {
        $checks = $line['check'] ?? [];
        if ($checks === []) {
            return e($line['text']);
        }
        $html = '';
        foreach (self::pieces($line['text'], $checks) as [$text, $doubt]) {
            $html .= $doubt ? '<span class="el-doubt">'.e($text).'</span>' : e($text);
        }
        $lang = $language !== null ? ' lang="'.e($language).'"' : '';
        $notes = array_map(fn (array $n): string => e($n['label']).($n['heard'] !== null ? ': <bdi dir="auto"'.$lang.'>'.e($n['heard']).'</bdi>' : ''), self::notes($checks));

        return $html.' <bdi class="el-check-mark">['.implode('; ', $notes).']</bdi>';
    }

    /** The styles of html(), for a page that has a line to check: one size everywhere, and a mark that does not fit goes to the next line whole. */
    public static function css(string $colour): string
    {
        return '.el-doubt{text-decoration:underline;text-decoration-color:'.$colour.';text-decoration-thickness:2px;text-underline-offset:4px}'
            .'.el-check-mark{display:inline-block;color:'.$colour.';font-family:'.self::FACE.';font-size:13.5px;font-weight:600}'.self::faces('.el-check-mark bdi');
    }

    /** The original's words under [$selector] in the letters of their language: Urdu in Nastaliq, Arabic in Naskh. */
    public static function faces(string $selector): string
    {
        return implode('', array_map(fn (string $language, string $face): string => $selector.':lang('.$language.'){font-family:'.$face.'}', array_keys(self::FACES), self::FACES));
    }

    /**
     * [$text] cut at the places of [$checks]: each piece and whether it is in doubt.
     *
     * @param  list<Check>  $checks
     * @return list<array{0: string, 1: bool}>
     */
    private static function pieces(string $text, array $checks): array
    {
        $places = array_values(array_filter(array_column($checks, 'at')));
        sort($places);
        $units = self::units($text);
        $out = [];
        $at = 0;
        foreach ($places as [$start, $end]) {
            $start = max($start, $at);
            $end = min($end, intdiv(strlen($units), 2));
            if ($end <= $start) {
                continue;
            }
            $out[] = [self::text8(substr($units, $at * 2, ($start - $at) * 2)), false];
            $out[] = [self::text8(substr($units, $start * 2, ($end - $start) * 2)), true];
            $at = $end;
        }
        $out[] = [self::text8(substr($units, $at * 2)), false];

        return array_values(array_filter($out, fn (array $piece): bool => $piece[0] !== ''));
    }

    /**
     * Whether some line's mark has original words in the Arabic script: a page that carries its own letters needs them.
     *
     * @param  list<array{text: string, check?: list<Check>}>  $lines
     */
    public static function heardRtl(array $lines): bool
    {
        foreach ($lines as $line) {
            foreach ($line['check'] ?? [] as $check) {
                if ($check['heard'] !== null && TranscriptExporter::isRtl($check['heard'])) {
                    return true;
                }
            }
        }

        return false;
    }

    /** Places are counted in UTF-16 units, as the apps count: two bytes each here. */
    private static function units(string $text): string
    {
        return mb_convert_encoding($text, 'UTF-16LE', 'UTF-8');
    }

    private static function text8(string $units): string
    {
        return mb_convert_encoding($units, 'UTF-8', 'UTF-16LE');
    }
}

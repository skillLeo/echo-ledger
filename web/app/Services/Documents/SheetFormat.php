<?php

declare(strict_types=1);

namespace App\Services\Documents;

use App\Services\Madad\KeyFacts\Text;
use DateTimeImmutable;
use DateTimeZone;

/**
 * What an Excel cell shows for the number in it, by its number format. A format decides more than the decimals: it can
 * add the currency, turn 0.15 into 15% and 46096 into a day, and it can lie: `"5000"` shows 5000 whatever the number is.
 * What this class does not know for sure it calls not exact.
 */
final class SheetFormat
{
    /** The formats Excel knows by number and does not write into the file (the ones that differ by country are left out; 14 and 22
     *  are the country's own short date, of which this is the shortest). */
    private const BUILT_IN = [
        0 => 'General', 1 => '0', 2 => '0.00', 3 => '#,##0', 4 => '#,##0.00', 9 => '0%', 10 => '0.00%', 11 => '0.00E+00', 12 => '# ?/?', 13 => '# ??/??',
        14 => 'm/d/yyyy', 15 => 'd-mmm-yy', 16 => 'd-mmm', 17 => 'mmm-yy', 18 => 'h:mm AM/PM', 19 => 'h:mm:ss AM/PM', 20 => 'h:mm', 21 => 'h:mm:ss',
        22 => 'm/d/yyyy h:mm', 37 => '#,##0;(#,##0)', 38 => '#,##0;[Red](#,##0)', 39 => '#,##0.00;(#,##0.00)', 40 => '#,##0.00;[Red](#,##0.00)',
        41 => '#,##0;(#,##0);"-"', 42 => '#,##0;(#,##0);"-"', 43 => '#,##0.00;(#,##0.00);"-"', 44 => '#,##0.00;(#,##0.00);"-"',
        45 => 'mm:ss', 46 => '[h]:mm:ss', 47 => 'mm:ss.0', 48 => '##0.0E+0', 49 => '@',
    ];

    /** A format's pieces: words in quotes, a sign after \, room (_x, *x), currency or language, anything in brackets, a letter group, one sign. */
    private const PIECES = '/"(?<words>[^"]*)"|\\\\(?<sign>.)|[_*].|\[\$(?<money>[^\]-]*)(?:-[^\]]*)?\]|\[(?<note>[^\]]*)\]|(?<general>General)|(?<half>AM\/PM|A\/P)|(?<exp>E[+-])|(?<time>y+|m+|d+|h+|s+)|(?<place>[0#?]+|[.,])|(?<other>.)/siu';

    /** The longest format Excel takes, and the most decimals it shows. */
    private const LONGEST = 255;

    private const DECIMALS = 30;

    /** The code of a format the file does not describe itself, or null for one we do not know. */
    public static function builtIn(int $id): ?string
    {
        return self::BUILT_IN[$id] ?? null;
    }

    /**
     * How a cell of this format shows words: whether as they are, and the colour the format gives them.
     *
     * @return array{exact: bool, colour: string|null}
     */
    public static function forWords(?string $code): array
    {
        if ($code === null || $code === 'General') {
            return ['exact' => true, 'colour' => null];
        }
        if (strlen($code) > self::LONGEST) {
            return ['exact' => false, 'colour' => null];
        }
        $sections = self::sections($code);
        $own = $sections[3] ?? array_values(preg_grep('/@/', $sections) ?: [])[0] ?? null;
        $colour = fn (string $section): ?string => preg_match_all('/\[([^\]]*)\]/', $section, $notes) > 0
            ? array_values(array_filter(array_map(self::colour(...), $notes[1])))[0] ?? null : null;

        // Without a part for words, whether a colour of the others counts for them is not sure.
        return $own === null ? ['exact' => $colour($code) === null, 'colour' => null]
            : ['exact' => str_contains($own, '@') && preg_match('/\p{Nd}/u', (string) preg_replace('/\[[^\]]*\]/', '', $own)) !== 1, 'colour' => $colour($own)];
    }

    /** The colour a note in brackets gives (white, color12), null for another note. */
    private static function colour(string $note): ?string
    {
        $note = strtolower($note);

        return preg_match('/^(?:black|white|red|green|blue|yellow|magenta|cyan|colou?r *\d+)$/', $note) === 1 ? str_replace([' ', 'colour'], ['', 'color'], $note) : null;
    }

    /**
     * @param  string|null  $code  null for a format we do not know
     * @return array{kind: string, text: string, value: int|float|string|null, exact: bool, hidden: bool, colour: string|null, signs?: float} `colour`: the
     *                                                                                                                                        one the format gives the number instead of its cell's (white, color12); `signs`: how many signs a day or a time takes there
     */
    public static function show(float $number, ?string $code, bool $since1904 = false): array
    {
        if ($code === 'General') {
            return ['colour' => null] + self::plain($number);
        }
        $code = $code !== null && strlen($code) > self::LONGEST ? null : $code;
        $sections = self::sections($code ?? 'General');
        $which = match (true) {
            $number < 0 && count($sections) > 1 => 1,
            $number == 0 && count($sections) > 2 => 2,
            default => 0,
        };
        preg_match_all(self::PIECES, $sections[$which], $pieces, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
        $exact = $code !== null;
        $places = $before = $after = $broken = '';
        $percent = 0;
        $times = [];
        $plain = false;
        $colour = null;
        // How many signs the format shows beside a day and a time: PM is about three, `_x` leaves the room of one.
        $beside = 0.0;
        foreach ($pieces as $piece) {
            $words = $piece['words'] ?? $piece['sign'] ?? $piece['money'] ?? $piece['other'];
            $beside += $piece['half'] !== null ? 3 : self::signs($words ?? $piece['place'] ?? ($piece[0][0] === '_' ? '0' : ''));
            if ($piece['general'] !== null || $words === '@') {
                $plain = true;
            } elseif ($piece['place'] !== null) {
                // Words between the digits of a number (0"5"00) make another number; a space is the mark for thousands.
                $exact = $exact && trim($broken) === '';
                $places .= ($broken !== '' && trim($broken) === '' ? ',' : '').$piece['place'];
                $broken = '';
            } elseif ($piece['time'] !== null) {
                $times[] = strtolower($piece['time']);
            } elseif ($piece['exp'] !== null) {
                $plain = true;
            } elseif ($piece['note'] !== null) {
                $note = strtolower($piece['note']);
                if (preg_match('/^(?:h+|m+|s+)$/', $note) === 1) {
                    $times[] = '['.$note[0];
                }
                $colour = self::colour($note) ?? $colour;
                // [>100] picks the section by the number: not followed here.
                $exact = $exact && preg_match('/^[<>=]/', $note) !== 1;
            } elseif ($words === '%') {
                $percent++;
            } elseif ($words !== null) {
                $exact = $exact && preg_match('/\p{Nd}/u', $words) !== 1;
                if ($places === '' && ! $plain) {
                    $before .= $words;
                } else {
                    $after .= $words;
                    $broken .= $words;
                }
            }
        }
        if ($times !== [] && ! $plain) {
            return ['colour' => $colour] + self::date($number, $times, $exact, $since1904, $beside, array_filter(array_column($pieces, 'half')) !== []);
        }
        // Nothing for a digit: the cell is empty to the eye, or shows only the format's words.
        if ($places === '' && ! $plain) {
            return ['exact' => false, 'hidden' => trim($before) === '', 'colour' => $colour] + self::plain($number);
        }

        $minus = str_contains($before.$after, '-') || str_contains($before, '(');
        $exact = $exact && ($number < 0 ? $which === 0 || $minus || $colour === 'red' : ! $minus);
        $number *= 100 ** $percent;
        // A comma after the last digit shows thousands as ones; a fraction (1/2) is not worked out.
        $exact = $exact && preg_match('/[0#?],+(?:\.|$)/', $places) !== 1;
        $shown = $plain || str_contains($after, '/') ? self::plain($number) : self::rounded($number, $places);
        $words = fn (string $part): string => trim((string) preg_replace('/[()\-+\/\s]+/u', ' ', $part));
        $shown['text'] = trim($words($before).' '.$shown['text'].str_repeat('%', $percent).' '.$words($after));

        return ['exact' => $exact, 'colour' => $colour] + $shown;
    }

    /** @return non-empty-list<string> positive; negative; zero; words */
    private static function sections(string $code): array
    {
        preg_match_all('/(?:"[^"]*"|\\\\.|\[[^\]]*\]|[^;])*+(?:;|$)/su', $code, $found);
        $sections = array_map(fn (string $part): string => rtrim($part, ';'), $found[0]);
        // The last match is the empty one at the end, unless the code ends with an open section.
        if (count($sections) > 1 && ! str_ends_with($code, ';')) {
            array_pop($sections);
        }

        return $sections === [] ? [''] : $sections;
    }

    /** @return array{kind: string, text: string, value: int|float|string|null, exact: bool, hidden: bool} */
    private static function plain(float $number): array
    {
        // 15 digits are what Excel keeps: 4999.9999999999991 is 5000 there.
        $whole = $number == 0 ? 1 : (int) floor(log10(abs($number))) + 1;
        $text = number_format($number, max(0, min(10, 15 - $whole)), '.', '');
        $text = str_contains($text, '.') ? rtrim(rtrim($text, '0'), '.') : $text;

        return ['kind' => SheetCell::NUMBER, 'text' => $text === '-0' ? '0' : $text, 'value' => Text::tidy($text), 'exact' => true, 'hidden' => false];
    }

    /** @return array{kind: string, text: string, value: int|float|string|null, exact: bool, hidden: bool} */
    private static function rounded(float $number, string $places): array
    {
        [$whole, $part] = explode('.', $places, 2) + [1 => ''];
        $most = min(self::DECIMALS, strlen((string) preg_replace('/[^0#?]/', '', $part)));
        $text = number_format(round(abs($number), $most), $most, '.', preg_match('/[0#?],+[0#?]/', $whole) === 1 ? ',' : '');
        for ($i = $most; $i > substr_count($part, '0') && str_ends_with($text, '0'); $i--) {
            $text = substr($text, 0, -1);
        }
        $text = rtrim($text, '.');
        // 00000 shows 512 as 00512: a code.
        $zeros = str_contains($whole, ',') ? 0 : substr_count($whole, '0') - strlen(explode('.', $text)[0]);
        $code = $zeros > 0 && $number >= 0;
        $text = ($number < 0 ? '-' : '').($code ? str_repeat('0', $zeros) : '').$text;

        return ['kind' => SheetCell::NUMBER, 'text' => $text, 'value' => $code && $most === 0 ? $text : Text::tidy(str_replace(',', '', $text)), 'exact' => true, 'hidden' => false];
    }

    /** About how many digits wide words are, rather too many: what stands between numbers is narrow, capitals and other scripts are wide. */
    private static function signs(string $words): float
    {
        return mb_strlen($words) - 0.5 * preg_match_all('/[.,:;\/\-\' ]/', $words) + preg_match_all('/[^\x20-\x60a-z]|[A-Zmw]/u', $words);
    }

    /**
     * A day and a time from a number of days, with what the format shows of them.
     *
     * @param  list<string>  $times  the format's letter groups in their order
     * @param  float  $signs  how many signs what stands beside them takes
     * @param  bool  $half  4:30 PM, not 16:30
     * @return array{kind: string, text: string, value: int|float|string|null, exact: bool, hidden: bool, signs?: float}
     */
    private static function date(float $number, array $times, bool $exact, bool $since1904, float $signs, bool $half): array
    {
        $day = $month = $year = $week = $clock = $seconds = false;
        $shape = '';
        $whole = null;
        foreach ($times as $i => $group) {
            $minutes = strlen($group) < 3 && (str_starts_with($times[$i - 1] ?? '', 'h') || ($times[$i - 1] ?? '') === '[h' || str_starts_with($times[$i + 1] ?? '', 's'));
            match (true) {
                $group[0] === '[' => $whole = $group[1],
                $group[0] === 'y' => $year = true,
                $group[0] === 'd' => strlen($group) < 3 ? $day = true : $week = true,
                $group[0] === 'm' && ! $minutes => $month = true,
                default => $clock = true,
            };
            $seconds = $seconds || $group[0] === 's' || $group === '[s';
            // The same in PHP's letters: 3 or 03, Mar or March.
            $long = min(4, strlen($group)) - 1;
            $shape .= $minutes && $group[0] === 'm' ? 'i' : (['y' => 'yyYY', 'm' => 'nmMF', 'd' => 'jdDl', 'h' => $half ? 'ghhh' : 'GHHH', 's' => 'ssss'][$group[0]][$long] ?? '');
        }
        $all = (int) round($number * 86_400);
        $days = intdiv($all, 86_400) + ($since1904 ? 1462 : 0);
        // Excel has a 29 February 1900 that never was (day 60); every day before it is one off.
        if ($all < 0 || $days > 2_958_465 || $days === 60 && ! $since1904 && ($day || $month || $year)) {
            return ['exact' => false] + self::plain($number);
        }
        if ($whole !== null) {
            $text = match ($whole) {
                'h' => sprintf('%d:%02d', intdiv($all, 3600), intdiv($all, 60) % 60).($seconds ? sprintf(':%02d', $all % 60) : ''),
                'm' => sprintf('%d:%02d', intdiv($all, 60), $all % 60),
                default => (string) $all,
            };

            return ['kind' => SheetCell::DATE, 'text' => $text, 'value' => null, 'exact' => $exact, 'hidden' => false];
        }
        $at = (new DateTimeImmutable('1899-12-30', new DateTimeZone('UTC')))->modify('+'.($days + ($days < 60 && ! $since1904 ? 1 : 0)).' days');
        $date = match (true) {
            $day || $week => $at->format('Y-m-d'),
            $month => $at->format('Y-m'),
            $year => $at->format('Y'),
            default => '',
        };
        $time = $clock ? sprintf('%02d:%02d', intdiv($all, 3600) % 24, intdiv($all, 60) % 60).($seconds ? sprintf(':%02d', $all % 60) : '') : '';

        $signs += strlen($at->setTime(0, 0, $all % 86_400)->format($shape));

        return ['kind' => SheetCell::DATE, 'text' => trim($date.' '.$time), 'value' => null, 'exact' => $exact && ($day || ! $week), 'hidden' => false, 'signs' => $signs];
    }
}

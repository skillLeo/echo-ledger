<?php

namespace App\Services\Madad;

use App\Services\Madad\KeyFacts\Fact;

/**
 * What a line names when it speaks of a day, for SaidDay: the reader's facts plus the words beside them that change the day
 * ("next", "before", "the end of"), from the table said_days.json. Only words that stand together count: any other word
 * ends the group, so "before the meeting, on Friday" is Friday. The same rules as in services/madad-days/src/said.rs.
 *
 * @phpstan-type Item array{tag: string, after: bool, fact: ?Fact, gap: int, of: string}
 * @phpstan-type Group array{items: list<Item>, beside: list<string>, front: string, back: string}
 */
final class SaidWords
{
    /** One meaning. `n`: a number and a unit; `anchored`: something else than a bare length is named. */
    public const NOTHING = ['weekday' => null, 'date' => null, 'day' => null, 'month' => null, 'event' => null, 'unit' => null, 'mod' => null,
        'part' => null, 'last_day' => false, 'n' => null, 'rel' => null, 'anchored' => false];

    private const LINKS = ['before', 'by', 'after', 'within', 'in', 'mein', 'from', 'later', 'ago', 'day_after', 'day_before'];

    private const MODS = ['this', 'next', 'coming', 'next2', 'past'];

    /** Words that end a group; what they say about it: `front` and `back` in read() and meaning(). */
    private const EDGES = ['other', 'or', 'not', 'then', 'daytime'];

    private const CAN_BE_LAST = ['weekday', 'date', 'month', 'duration', 'week', 'year', 'weekend', 'ramadan', 'eid', 'eid_al_fitr', 'eid_al_adha'];

    private const LONGEST = 6;

    /** @var array<string, array<string, array{0: list<string>, 1: bool}>> the words of a language: their tags, and whether they stand after what they belong to */
    private static array $words = [];

    /**
     * Each group of words that names a day. Null: it does, and it stays unclear. An empty list: no day is named.
     *
     * @param  list<Fact>  $facts
     * @param  string|null  $which  what "kal" means here: `tomorrow` or `yesterday` (KeyFacts::whichDay)
     * @return list<array<string, mixed>|null>
     */
    public static function read(string $text, string $lang, array $facts, ?string $which = null): array
    {
        $behind = (self::table()['relation_stands'][$lang] ?? '') === 'after';
        $out = [];
        foreach (self::groups(self::items($text, $lang, $facts)) as $group) {
            $m = self::meaning($group, $which, $lang);
            if ($m === false) {
                continue;
            }
            // "Friday or Saturday", "not before Friday", "not on Friday".
            $not = $group[$behind ? 'back' : 'front'] === 'not' || (in_array('not', $group['beside'], true) && $m !== null && $m['rel'] !== null);
            if (in_array('or', $group['beside'], true) || $not || ($m !== null && self::over($m, $which))) {
                $m = null;
            }
            $out[] = $m;
        }

        return $out;
    }

    /**
     * One kept fact (contract 4.3).
     *
     * @return array<string, mixed>|null
     */
    public static function fact(string $kind, mixed $value, ?string $unit, ?string $which = null): ?array
    {
        $m = ['anchored' => true] + self::NOTHING;
        switch ($kind) {
            case 'weekday':
                $at = array_search($value, SaidDay::WEEKDAYS, true);

                return $at === false ? null : ['weekday' => $at] + $m;
            case 'day':
                if ($value === 'next week' || $value === 'next month') {
                    return ['unit' => substr($value, 5), 'mod' => 'next'] + $m;
                }

                return in_array($value, ['today', 'tomorrow', 'yesterday', 'day after tomorrow', 'kal'], true) ? ['day' => $value === 'kal' ? $which ?? $value : $value] + $m : null;
            case 'month':
                return is_numeric($value) && $value >= 1 && $value <= 12 ? ['month' => [(int) $value, self::year($unit)]] + $m : null;
            case 'event':
                return in_array($value, ['eid', 'ramadan', 'national day'], true) ? ['event' => str_replace(' ', '_', $value), 'rel' => $unit === 'after' || $unit === 'before' ? $unit : null] + $m : null;
            case 'date':
                // {"day": 15, "month": 1, "year": 2027} in the contract; "15", "15-1", "15-ramadan" and the year as unit in the reader.
                $parts = is_array($value) ? [$value['day'] ?? null, $value['month'] ?? null] : explode('-', (string) $value) + [1 => null];
                $month = $parts[1] === 'ramadan' || $parts[1] === null ? $parts[1] : (int) $parts[1];
                $day = is_numeric($parts[0]) ? (int) $parts[0] : 0;
                $known = $day >= 1 && $day <= 31 && ($month === null || $month === 'ramadan' || ($month >= 1 && $month <= 12));

                return $known ? ['date' => [$day, $month, self::year(is_array($value) ? $value['year'] ?? null : $unit)]] + $m : null;
        }

        return null;
    }

    /**
     * Whether a line of the past ("Monday ko bhej diya tha") leaves this day open: not "kal", "last Monday" or "two days ago".
     *
     * @param  array<string, mixed>  $m
     */
    private static function over(array $m, ?string $which): bool
    {
        return $which === 'yesterday' && $m['day'] === null && $m['mod'] !== 'past' && ($m['anchored'] || $m['rel'] !== 'before');
    }

    /** @return array<string, mixed> */
    private static function table(): array
    {
        return SaidDay::table();
    }

    private static function year(mixed $year): ?int
    {
        return is_numeric($year) ? (int) $year : null;
    }

    /**
     * The line as facts and tags, in order.
     *
     * @param  list<Fact>  $facts
     * @return list<Item>
     */
    private static function items(string $text, string $lang, array $facts): array
    {
        preg_match_all('/[\p{L}\p{M}\p{N}]+(?:[\'’][\p{L}\p{M}]+)*/u', $text, $found, PREG_OFFSET_CAPTURE);
        $tokens = [];
        $byte = $char = 0;
        foreach ($found[0] as [$raw, $at]) {
            $between = substr($text, $byte, $at - $byte);
            $start = $char + mb_strlen($between, 'UTF-8');
            $char = $start + mb_strlen($raw, 'UTF-8');
            $byte = $at + strlen($raw);
            $gap = preg_match('/[.?!;:؟۔؛…()\n]/u', $between) === 1 ? 2 : (preg_match('/[,،–—]/u', $between) === 1 ? 1 : 0);
            $tokens[] = [self::fold($raw), $start, $char, $gap];
        }
        // Feasts are read with the words of the table, which knows which Eid; what belongs to a price stays out.
        $cover = [];
        foreach ($facts as $fact) {
            if ($fact->kind === 'event' || $fact->kind === 'per') {
                continue;
            }
            foreach ($tokens as $i => [, $start, $end]) {
                if ($start < $fact->end && $end > $fact->start) {
                    $cover[$i] ??= $fact;
                }
            }
        }
        $words = self::words($lang);
        $items = [];
        for ($i = 0, $n = count($tokens); $i < $n;) {
            $phrase = self::phrase($tokens, $cover, $i, $words, $lang);
            $fact = $cover[$i] ?? null;
            $gap = $tokens[$i][3];
            if ($phrase !== null) {
                foreach ($phrase[0] as [$tag, $after]) {
                    $items[] = ['tag' => $tag, 'after' => $after, 'fact' => null, 'gap' => $gap, 'of' => $tokens[$i][0]];
                    $gap = 0;
                }
                $i += $phrase[1];

                continue;
            }
            $next = $i + 1;
            while ($fact !== null && ($cover[$next] ?? null) === $fact) {
                $next++;
            }
            if ($fact !== null && $fact->kind === 'day' && in_array($fact->value, ['next week', 'next month'], true)) {
                $items[] = ['tag' => 'next', 'after' => false, 'fact' => null, 'gap' => $gap, 'of' => ''];
                $items[] = ['tag' => substr($fact->value, 5), 'after' => false, 'fact' => null, 'gap' => 0, 'of' => ''];
            } else {
                // The reader of key facts takes "كل جمعة" as one weekday.
                $many = match ($fact?->kind) {
                    'weekday' => ($words[$tokens[$i][0]][0] ?? null) === ['every'],
                    'date' => self::isRange($text, $lang, $tokens, $cover, $i, $next),
                    default => false,
                };
                if ($many) {
                    $items[] = ['tag' => 'every', 'after' => false, 'fact' => null, 'gap' => $gap, 'of' => $tokens[$i][0]];
                    $gap = 0;
                }
                $tag = match (true) {
                    // "15 people" beside a day is no second day.
                    $fact?->kind === 'number' && self::counted($lang, $tokens, $next) => 'other',
                    in_array($fact?->kind, ['weekday', 'date', 'day', 'month', 'duration', 'not', 'number'], true) => $fact->kind,
                    $fact?->kind === 'prayer', $fact?->kind === 'time' => 'daytime',
                    default => 'other',
                };
                $items[] = ['tag' => $tag, 'after' => false, 'fact' => $fact, 'gap' => $gap, 'of' => implode(' ', array_column(array_slice($tokens, $i, $next - $i), 0))];
            }
            $i = $next;
        }
        // "Early Monday" is that Monday, "early next week" a part of the week; "30 minutes on Friday" says how long it takes.
        $near = static function (int $i, int $step, array $over) use (&$items): string {
            do {
                $i += $step;
            } while (in_array($items[$i]['tag'] ?? '', $over, true));

            return $items[$i]['tag'] ?? '';
        };
        $isName = static fn (string $tag): bool => in_array($tag, ['weekday', 'date', 'day', 'today'], true);
        foreach (array_keys($items) as $i) {
            if ($items[$i]['tag'] === 'early') {
                $next = $near($i, 1, ['skip', 'in', 'of', 'this', 'next', 'coming']);
                $period = in_array($next, ['week', 'month', 'year', 'weekend', 'ramadan'], true);
                $items[$i]['tag'] = $isName($next) || (! $period && $isName($near($i, -1, ['skip']))) ? 'daytime' : 'start';
            } elseif ($items[$i]['tag'] === 'duration' && in_array($items[$i]['fact']?->unit, ['minute', 'hour'], true)) {
                [$before, $after] = [$near($i, -1, ['skip', 'ko']), $near($i, 1, ['skip', 'ko'])];
                if (($isName($before) && ! in_array($after, self::LINKS, true)) || ($isName($after) && ! in_array($before, self::LINKS, true))) {
                    $items[$i] = ['tag' => 'daytime', 'fact' => null] + $items[$i];
                }
            }
        }
        // "Last Friday" is one, "ten past five on Monday" is not, and "past the 15th" is no day at all.
        foreach ($lang === 'ar' ? [] : $items as $i => $item) {
            $next = $items[$i + 1]['tag'] ?? '';
            if ($item['tag'] === 'past' && ! in_array($next, self::CAN_BE_LAST, true)) {
                $items[$i]['tag'] = $next === 'skip' && in_array($items[$i + 2]['tag'] ?? '', ['weekday', 'date'], true) ? 'since' : 'other';
            }
        }

        return $items;
    }

    /** Is this word one of that kind in the table's "ranges"? */
    private static function joins(string $lang, string $kind, string $word): bool
    {
        $table = self::table()['ranges'][$kind];
        $all = [...$table[$lang] ?? [], ...(in_array($lang, self::table()['also_english'], true) ? $table['en'] : [])];

        return in_array($word, array_map(self::fold(...), $all), true);
    }

    /**
     * Does a word that is counted stand here: "people", "boxes"?
     *
     * @param  list<array{0: string, 1: int, 2: int, 3: int}>  $tokens
     */
    private static function counted(string $lang, array $tokens, int $i): bool
    {
        return isset($tokens[$i]) && $tokens[$i][3] === 0 && self::joins($lang, 'counted', $tokens[$i][0]);
    }

    /**
     * "11 to 15 January", "January 11-15", "January 11, 15 and 20": the date of the tokens [$from] to before [$to] is one end of more days.
     *
     * @param  list<array{0: string, 1: int, 2: int, 3: int}>  $tokens
     * @param  array<int, Fact|null>  $cover
     */
    private static function isRange(string $text, string $lang, array $tokens, array $cover, int $from, int $to): bool
    {
        $day = static function (int $i) use ($cover): ?int {
            $fact = $cover[$i] ?? null;

            return $fact?->kind === 'number' && is_numeric($fact->value) && in_array((float) $fact->value, range(1.0, 31.0), true) ? (int) $fact->value : null;
        };
        $joins = static fn (string $word): bool => self::joins($lang, 'to', $word) || self::joins($lang, 'and', $word);
        $between = static fn (int $i, string $signs): bool => isset($tokens[$i], $tokens[$i + 1])
            && preg_match("/^\\s*[{$signs}]\\s*$/u", mb_substr($text, $tokens[$i][2], $tokens[$i + 1][1] - $tokens[$i][2], 'UTF-8')) === 1;
        $sign = static fn (int $i): bool => $between($i, '-–—&');
        $comma = static fn (int $i): bool => $between($i, ',،');
        $word = static fn (int $i): bool => ! isset($cover[$i]) && isset($tokens[$i]) && $joins($tokens[$i][0]);
        // Arabic writes the word on to the number: "من 11 ل15 يناير".
        $glued = static fn (int $i): bool => preg_match('/^(\p{L}+)\p{N}/u', $tokens[$i][0] ?? '', $m) === 1 && $joins($m[1]);

        // "11, 15 January" is two days; the 11 of "Room 11, 15 January" is none.
        $list = $comma($from - 1) && ($from === 1 || $tokens[$from - 1][3] > 0);
        if (($glued($from) || $sign($from - 1) || $list) && $day($from - 1) !== null) {
            return true;
        }
        if ($word($from - 1) && $day($from - 2) !== null) {
            return true;
        }
        $at = $to + ($word($to) ? 1 : 0);
        $joined = $at > $to || $sign($to - 1) || $comma($to - 1) || $glued($to);
        $last = $joined && ! self::counted($lang, $tokens, $at + 1) ? $day($at) : null;

        // "On 11 January to 3 people" and "on January 11 and 15 people come" are one day.
        return $last !== null && $last > (self::fact('date', $cover[$from]?->value, null)['date'][0] ?? 31);
    }

    /**
     * The longest phrase of the table that starts here. One word never wins over a fact, two or more do ("اسی ہفتے" is
     * this week, not 80 of them), and none may cut a fact in two.
     *
     * @param  list<array{0: string, 1: int, 2: int, 3: int}>  $tokens
     * @param  array<int, Fact|null>  $cover
     * @param  array<string, array{0: list<string>, 1: bool}>  $words
     * @return array{0: list<array{0: string, 1: bool}>, 1: int}|null tags, and how many words they took
     */
    private static function phrase(array $tokens, array $cover, int $i, array $words, string $lang): ?array
    {
        $starts = [[$tokens[$i][0], []]];
        if ($lang === 'ar') {
            // و، ب، ل and هال stand inside the word: "لآخر الشهر", "هالأسبوع".
            for ($depth = 0; $depth < 2; $depth++) {
                foreach ($starts as [$word, $tags]) {
                    foreach (self::table()['arabic_prefixes'] as [$prefix, $tag, $puts]) {
                        if (str_starts_with($word, $prefix) && strlen($word) > strlen($prefix) + 2) {
                            $starts[] = [$puts.substr($word, strlen($prefix)), $tag === '' ? $tags : [...$tags, [$tag, false]]];
                        }
                    }
                }
            }
        }
        for ($length = min(self::LONGEST, count($tokens) - $i); $length >= 1; $length--) {
            $rest = '';
            for ($j = $i; $j < $i + $length; $j++) {
                $fact = $cover[$j] ?? null;
                $cut = $fact !== null && (($cover[$i - 1] ?? null) === $fact || ($cover[$i + $length] ?? null) === $fact);
                if ($cut || ($fact !== null && $length === 1) || ($j > $i && $tokens[$j][3] > 0)) {
                    continue 2;
                }
                $rest .= $j > $i ? ' '.$tokens[$j][0] : '';
            }
            foreach ($starts as [$word, $tags]) {
                if (isset($words[$word.$rest])) {
                    [$own, $after] = $words[$word.$rest];

                    return [[...$tags, ...array_map(static fn (string $t): array => [$t, $after], $own)], $length];
                }
            }
        }

        return null;
    }

    /** @return array<string, array{0: list<string>, 1: bool}> */
    private static function words(string $lang): array
    {
        if (isset(self::$words[$lang])) {
            return self::$words[$lang];
        }
        $table = self::table();
        $out = [];
        // People mix: "next week tak". The language's own words win.
        foreach (in_array($lang, $table['also_english'], true) ? [$lang, 'en'] : [$lang] as $of) {
            foreach ($table['words'][$of] ?? [] as $tag => $phrases) {
                foreach ($phrases as $phrase) {
                    $out[self::fold($phrase)] ??= [explode('+', $tag), $table['relation_stands'][$of] === 'after'];
                }
            }
        }

        return self::$words[$lang] = $out;
    }

    /** Small letters, one form for each letter, no vowel marks. */
    private static function fold(string $word): string
    {
        $word = preg_replace('/[\x{0640}\x{064B}-\x{065F}\x{0670}\x{06D6}-\x{06ED}]/u', '', mb_strtolower($word, 'UTF-8')) ?? '';

        return strtr($word, self::table()['letters']);
    }

    /**
     * Words that stand together, and what touches them: `beside` also over a comma, `front` and `back` only directly.
     *
     * @param  list<Item>  $items
     * @return list<Group>
     */
    private static function groups(array $items): array
    {
        $groups = [];
        $now = [];
        $front = '';
        foreach ([...$items, ['tag' => 'other', 'after' => false, 'fact' => null, 'gap' => 2, 'of' => '']] as $item) {
            $edge = in_array($item['tag'], self::EDGES, true) ? $item['tag'] : '';
            if ($now !== [] && ($edge !== '' || $item['gap'] > 0)) {
                $beside = array_values(array_filter([$front, $item['gap'] === 2 ? '' : $edge]));
                $groups[] = [['items' => $now, 'beside' => $beside, 'front' => $front, 'back' => $item['gap'] === 0 ? $edge : ''], $item['gap'] === 1 && $edge === ''];
                [$now, $front] = [[], ''];
            }
            if ($edge !== '') {
                $front = $edge;

                continue;
            }
            if ($now === []) {
                $front = $item['gap'] > 0 ? '' : $front;
            }
            $now[] = $item;
        }
        // "Friday, the 15th" and "tomorrow, Friday" name one day in two ways.
        $names = static fn (array $group): array => array_values(array_diff(array_column($group['items'], 'tag'), ['skip', 'of']));
        $out = [];
        $joins = false;
        foreach ($groups as [$group, $comma]) {
            $last = array_key_last($out);
            if ($joins) {
                $here = $names($group);
                $there = $names($out[$last]);
                if (count($here) === 1 && in_array($here[0], ['weekday', 'date', 'day'], true) && ! in_array($here[0], $there, true) && array_intersect($there, ['weekday', 'date', 'day']) !== []) {
                    $out[$last] = ['items' => [...$out[$last]['items'], ...$group['items']], 'beside' => [...$out[$last]['beside'], ...$group['beside']],
                        'front' => $out[$last]['front'], 'back' => $group['back']];
                    $joins = $comma;

                    continue;
                }
            }
            $out[] = $group;
            $joins = $comma;
        }

        return $out;
    }

    /**
     * "The Friday after next", "agle se agle hafte": one word for both. After "is se agle" nobody knows from where.
     *
     * @param  list<Item>  $items
     * @return list<Item>
     */
    private static function afterNext(array $items): array
    {
        $tag = static fn (int $i): string => $items[$i]['tag'] ?? '';
        foreach ($items as $i => $item) {
            $ends = array_diff(array_column(array_slice($items, $i + 2), 'tag'), ['skip']) === [];
            $next = in_array($tag($i + 1), ['next', 'coming'], true);
            if ($item['tag'] === 'after' && ! $item['after'] && $next && $ends) {
                array_splice($items, $i, 2, [['tag' => 'next2'] + $item]);

                return $items;
            }
            if (in_array($item['tag'], ['this', 'next', 'coming'], true) && $tag($i + 1) === 'from' && $tag($i + 2) === 'next') {
                array_splice($items, $i, 3, [['tag' => $item['tag'] === 'this' ? 'after_it' : 'next2'] + $item]);

                return $items;
            }
        }

        return $items;
    }

    /**
     * What a group names. False: no day. Null: a day, and nobody can say which.
     *
     * @param  Group  $group
     * @return array<string, mixed>|false|null
     */
    private static function meaning(array $group, ?string $which, string $lang): array|false|null
    {
        $items = self::afterNext($group['items']);
        $m = self::NOTHING;
        $mods = $links = $named = [];
        $one = null;
        $unclear = false;
        $length = null;
        foreach ($items as $i => $item) {
            $tag = $item['tag'];
            $fact = $item['fact'];
            switch (true) {
                case in_array($tag, ['weekday', 'date', 'day', 'month'], true) && $fact !== null:
                    $read = self::fact($fact->kind, $fact->value, $fact->unit, $which);
                    $unclear = $unclear || $read === null || $m[$tag] !== null || $fact->also !== [] || ($fact->twoMeanings !== [] && $fact->value !== 'kal');
                    $m[$tag] = $read[$tag] ?? null;
                    $named[] = $tag;
                    break;
                case $tag === 'number':
                    // "January 2027".
                    $year = (int) $fact?->value;
                    if ($m['month'] === null || $year < 2000 || $year > 2100 || ($items[$i - 1]['tag'] ?? '') !== 'month') {
                        $unclear = $unclear || $named !== [];
                    } else {
                        $m['month'][1] = $year;
                    }
                    break;
                case $tag === 'duration':
                    $unclear = $unclear || $length !== null;
                    $length = $fact;
                    break;
                case in_array($tag, ['week', 'month', 'year', 'weekend'], true):
                    $unclear = $unclear || $m['unit'] !== null || ($items[$i + 1]['tag'] ?? '') === 'ko';
                    $m['unit'] = $tag;
                    break;
                case str_starts_with($tag, 'one_'):
                    $unclear = $unclear || $one !== null;
                    $one = substr($tag, 4);
                    break;
                case $tag === 'today':
                    $unclear = $unclear || ! in_array($m['day'], [null, 'today'], true);
                    $m['day'] = 'today';
                    $named[] = 'day';
                    break;
                case str_starts_with($tag, 'eid') || $tag === 'ramadan' || $tag === 'national_day':
                    $unclear = $unclear || $m['event'] !== null;
                    $m['event'] = $tag;
                    $named[] = 'event';
                    break;
                case in_array($tag, ['start', 'middle', 'end'], true):
                    $unclear = $unclear || $m['part'] !== null;
                    $m['part'] = $tag;
                    break;
                case $tag === 'last_day':
                    $m['last_day'] = true;
                    break;
                case in_array($tag, self::MODS, true):
                    $mods[$tag] = true;
                    break;
                case in_array($tag, ['every', 'working', 'since', 'after_it'], true):
                    $unclear = true;
                    break;
                case in_array($tag, self::LINKS, true):
                    $links[] = [$tag, $item['after'], $i];
                    break;
            }
        }

        if ($m['event'] === 'ramadan' && $m['date'] !== null && $m['date'][1] === null) {
            $m['date'][1] = 'ramadan';
            $m['event'] = null;
            $named = array_diff($named, ['event']);
        }

        // Which day: the words this, next, coming, last.
        $m['mod'] = count($mods) < 2 ? array_key_first($mods) : (array_diff(array_keys($mods), ['this', 'next', 'coming']) === [] ? 'coming' : null);
        $unclear = $unclear || (count($mods) > 1 && $m['mod'] === null);
        $withMonth = $m['month'] !== null || $m['event'] === 'ramadan' || ($m['date'][1] ?? null) === 'ramadan';
        if ($one !== null && ! $withMonth) {
            if ($m['mod'] !== null && $m['unit'] === null) {
                $m['unit'] = $one;
            } else {
                $m['n'] = [1, $one];
            }
        }
        if ($length !== null) {
            $whole = is_numeric($length->value) && (float) $length->value === floor((float) $length->value) && $length->value >= 1 && $length->value <= 400;
            $unclear = $unclear || $m['n'] !== null || ! $whole || ! in_array($length->unit, ['day', 'week', 'month', 'year'], true)
                || ($length->soft && $length->unit === 'day') || self::hasWorking($length->text, $items);
            $m['n'] = [(int) $length->value, (string) $length->unit];
        }

        // "Week" alone is no day; "next week" and "the end of the month" are.
        $period = $m['unit'] !== null && ($m['mod'] !== null || $m['part'] !== null || $m['last_day'] || $m['unit'] === 'weekend');
        if ($period && $named === []) {
            $named[] = 'unit';
        }
        $m['anchored'] = $named !== [];

        // A link belongs to what follows it, in Urdu to what stands before it.
        $has = static fn (int $from, int $to): bool => array_filter(array_slice($items, $from, max(0, $to - $from)), static fn (array $x): bool => ! in_array($x['tag'], ['skip', 'of', 'ko', ...self::LINKS, ...self::MODS], true)) !== [];
        $rels = [];
        $words = array_filter($items, static fn (array $x): bool => $x['tag'] !== 'skip');
        foreach ($links as [$tag, $after, $i]) {
            if (! $after && ($tag === 'before' || $tag === 'after')) {
                // "Friday after the meeting", "Friday after next week": counted from there, not from here. "Friday after lunch" is Friday.
                $unclear = $unclear || ($i === array_key_last($words) ? $group['back'] !== 'daytime'
                    : array_intersect(array_column(array_slice($items, 0, $i), 'tag'), ['weekday', 'date', 'day', 'month']) !== []);
            }
            $belongs = $after || in_array($tag, ['later', 'ago'], true) ? $has(0, $i) : $has($i + 1, count($items));
            if ($belongs) {
                $rels[$tag] = true;
            } elseif ($after && ($tag === 'before' || $tag === 'after')) {
                // "پہلے جمعے" is the first Friday, not a day before it.
                $unclear = $unclear || $m['anchored'];
            }
        }
        // "عید سے دو دن پہلے", "aaj se do din baad": the "from" belongs to the count. "Within two weeks from now" is within.
        $counts = isset($rels['before']) || ($m['n'] !== null && array_intersect_key($rels, ['after' => 0, 'within' => 0, 'mein' => 0]) !== []);
        $strong = array_keys(array_diff_key($rels, ['by' => 0, 'in' => 0, 'mein' => 0], $counts ? ['from' => 0] : [], isset($rels['within']) || isset($rels['after']) ? ['later' => 0] : []));
        $unclear = $unclear || count($strong) > 1;
        $rel = $strong[0] ?? null;
        // "Within two weeks from today" is within two weeks.
        if ($m['n'] !== null && $m['day'] === 'today' && array_unique($named) === ['day'] && ($rel === 'within' || ($rel === null && isset($rels['mein'])))) {
            [$m['day'], $m['anchored']] = [null, false];
        }

        // "Within 14 days of the invoice", "invoice ke do din baad": counted from something else than today.
        $starts = static fn (?array $link, string $edge, bool $after): bool => $link !== null && $link['after'] === $after
            && in_array($link['tag'], ['of', 'from', 'before', 'after'], true) && in_array($edge, ['other', 'then'], true);
        $elsewhere = $starts($words[array_key_last($words)] ?? null, $group['back'], false) || $starts($words[array_key_first($words)] ?? null, $group['front'], true) || $group['front'] === 'then' || $group['back'] === 'then';

        if (! $m['anchored']) {
            $unclear = $unclear || $elsewhere;
            // A bare length is no day: "two weeks" can be how long it takes.
            $m['rel'] = match (true) {
                $m['n'] === null => null,
                $rel === 'within', $rel === null && $m['mod'] !== null && $m['mod'] !== 'past' => 'within',
                $rel === 'after', $rel === 'later', $rel === null && isset($rels['in']) => 'after',
                $rel === 'before', $rel === 'ago' => 'before',
                $rel === null && isset($rels['mein']) => 'mein',
                default => null,
            };

            return $m['rel'] === null ? false : ($unclear ? null : $m);
        }
        $m['rel'] = $rel;
        // "من الأحد" is since or from Sunday.
        $words = array_values($words);
        foreach ($lang === 'ar' && $m['n'] === null ? $words : [] as $i => $word) {
            $unclear = $unclear || ($word['tag'] === 'of' && in_array($words[$i + 1]['tag'] ?? '', ['weekday', 'date', 'day'], true));
        }

        return $unclear || ! self::fits($m, array_values(array_unique($named)), $period) ? null : $m;
    }

    /**
     * Which names of a day may stand together.
     *
     * @param  array<string, mixed>  $m
     * @param  list<string>  $named
     */
    private static function fits(array $m, array $named, bool $period): bool
    {
        sort($named);
        $unit = $m['unit'];
        $together = match ($named) {
            ['unit'] => true,
            ['weekday'] => $unit === null || ($unit === 'week' && $m['mod'] !== null),
            ['day'], ['day', 'weekday'], ['date', 'day'] => $unit === null,
            ['date'], ['date', 'weekday'] => $unit === null || ($unit === 'month' && $m['date'][1] === null) || ($unit === 'year' && is_int($m['date'][1]) && $period),
            ['month'] => $unit === null || ($unit === 'month' && ! $period) || $unit === 'year' && $period,
            ['event'] => $unit === null || ($unit === 'month' && $m['event'] === 'ramadan' && ! $period),
            default => false,
        };
        // The start, middle or end of a day, of a date or of a feast is nothing we can count.
        $whole = $m['part'] === null && ! $m['last_day'] || $m['day'] !== null || in_array($named, [['unit'], ['month']], true);
        $counted = $m['n'] === null || in_array($m['rel'], ['before', 'after', 'from'], true);

        return $together && $whole && $counted;
    }

    /** @param  list<Item>  $items */
    private static function hasWorking(string $text, array $items): bool
    {
        $words = self::words('en') + self::words('ar');
        foreach (preg_split('/\s+/u', $text) ?: [] as $word) {
            if (($words[self::fold($word)][0][0] ?? '') === 'working') {
                return true;
            }
        }

        return false;
    }
}

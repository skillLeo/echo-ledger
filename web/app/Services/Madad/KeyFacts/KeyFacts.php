<?php

namespace App\Services\Madad\KeyFacts;

/**
 * The key facts reader after the call (Madad MA-11, Gulf plan GT-02): prices, percents, numbers, how long, times,
 * dates, weekdays, prayer times, codes and every "not", in Arabic (standard and Gulf), Urdu, Roman Urdu and English.
 *
 * The same rules as the reader in the relay and the desktop: all words live in the shared tables
 * (resources/madad/data, a byte-identical copy of services/madad-core/data) and every reader passes key_facts.json.
 * It only reads; it never changes a word that was heard. Pure.
 *
 *     KeyFacts::read('الميزانية خمستعش ألف ريال', 'ar')                 → [amount 15000 riyal]
 *     KeyFacts::compare('the price is 15,000', 'قیمت پچاس ہزار ہے', 'en', 'ur') → [number 15000 / 50000]
 */
final class KeyFacts
{
    private const COUNT = ['amount', 'percent', 'number', 'duration', 'time', 'date', 'code'];

    private const GROUPS = [self::COUNT, ['month', 'weekday', 'day', 'prayer', 'event'], ['per'], ['not']];

    private const CAN_MEET = ['amount', 'number', 'duration', 'time', 'date', 'code'];

    /** @return list<Fact> */
    public static function read(string $text, ?string $lang = null): array
    {
        return (new Reader($text, $lang ?? self::guessLang($text)))->facts();
    }

    /** Only for tests and old files. In a call, the speech engine tells the language of each word. */
    public static function guessLang(string $text): string
    {
        if (preg_match('/[ٹڈڑںےھہگچپژ]|ہے|ہیں/u', $text)) {
            return 'ur';
        }
        if (preg_match('/[\x{0600}-\x{06ff}]/u', $text)) {
            return 'ar';
        }
        $roman = ['hai', 'hain', 'nahi', 'nahin', 'ka', 'ki', 'ke', 'ko', 'se', 'mein', 'aur', 'kya', 'karo', 'karna', 'hoga', 'kal', 'aaj', 'theek', 'acha',
            'bhi', 'tak', 'hazar', 'rupay', 'wala', 'yeh', 'mujhe', 'hum', 'aap', 'baje', 'ga', 'gi', 'ge', 'ji', 'haan'];
        preg_match_all('/[a-z]+/', mb_strtolower($text, 'UTF-8'), $m);

        return array_intersect($roman, $m[0]) !== [] ? 'ur-Latn' : 'en';
    }

    /**
     * Whether a line in Latin letters is English and not Roman Urdu, told from its English translation: an English line
     * keeps its words there, all but the numbers written another way ("fifteen thousand" → "15,000"). One word that is
     * neither there nor an English number ("saat", "teen") makes it Roman Urdu, so a number is never read past.
     */
    public static function isEnglish(string $line, string $translation): bool
    {
        $there = [];
        foreach (Text::tokens($translation, 'en') as $t) {
            $there[$t->word] = true;
        }
        $units = Book::data()['units'];
        foreach ([...$units['percent'], ...array_merge(...array_values($units['currency']))] as $word) { // "fifteen percent" → "15%"
            $there[Text::fold((string) $word, 'en')] = true;
        }
        $en = Book::for('en')->words;
        foreach (Text::tokens($line, 'en') as $t) {
            if (! isset($there[$t->word]) && ! isset($en->value[$t->word]) && ! isset($en->hundred[$t->word]) && ! isset($en->scale[$t->word])
                && ! Text::startsWithDigit($t->word)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Every number in a short answer, also digit by digit: "fifty, five-zero" -> {50}, "one five" -> {15}.
     *
     * @return list<int|float>
     */
    public static function saidNumbers(string $text, ?string $lang = null): array
    {
        $r = new Reader($text, $lang ?? self::guessLang($text));
        $out = [];
        foreach ($r->facts() as $f) {
            if (is_int($f->value) || is_float($f->value)) {
                $out[Text::key($f->value)] = $f->value;
            }
        }
        $run = '';
        $count = count($r->toks);
        for ($i = 0; $i <= $count; $i++) {
            $k = $i < $count ? $r->look($i) : null;
            if ($k !== null && $k[0] === 'value' && is_int($k[1]) && $k[1] <= 9 && ! $k[2]) {
                $run .= (string) $k[1];

                continue;
            }
            if (strlen($run) >= 2) {
                foreach (str_split($run) as $c) {
                    unset($out[Text::key((int) $c)]);
                }
                $out[Text::key((int) $run)] = (int) $run;
            }
            $run = '';
        }

        return array_values($out);
    }

    /** "yes", "no" or "not yet" for a short reply. Inshallah and "let me see" are "not yet", never "yes". */
    public static function answer(string $text, ?string $lang = null): ?string
    {
        $lang ??= self::guessLang($text);
        $toks = Text::tokens($text, $lang);
        $book = Book::for($lang);
        $found = [];
        $i = 0;
        while ($i < count($toks)) {
            $hit = $book->at('answer', $toks, $i);
            if ($hit !== null) {
                $found[] = $hit[0];
                $i += $hit[1];
            } else {
                $i++;
            }
        }
        $but = [];
        foreach (['but', 'if', 'only if', 'بس', 'لكن', 'لو', 'إذا', 'لیکن', 'مگر', 'اگر', 'lekin', 'magar', 'agar', 'par'] as $w) {
            $but[Text::fold($w, $lang)] = true;
        }
        if (in_array('yes', $found, true)) {
            foreach ($toks as $t) {
                if (isset($but[$t->word])) {
                    return 'not yet'; // "yes, but ..." is not a clear yes
                }
            }
        }
        foreach (['not yet', 'no', 'yes'] as $best) {
            if (in_array($best, $found, true)) {
                return $best;
            }
        }

        return null;
    }

    /** Urdu "kal" is yesterday or tomorrow. The verb tells which one. Null = ask, do not guess. */
    public static function whichDay(string $text, ?string $lang = null): ?string
    {
        $lang ??= self::guessLang($text);
        $w = [];
        foreach (Text::tokens($text, $lang) as $t) {
            $w[$t->word] = true;
        }
        $fold = static fn (array $words): array => array_map(static fn (string $x): string => Text::fold($x, $lang), $words);
        $future = array_merge($fold(['گا', 'گی', 'گے', 'ga', 'gi', 'ge', 'gay', 'gy', 'رہا', 'رہے', 'رہی']), ['ga', 'gi', 'ge', 'gay', 'hoga', 'hogi', 'karenge', 'karunga', 'ayega', 'dunga']);
        $past = array_merge($fold(['تھا', 'تھی', 'تھے', 'گیا', 'گئی', 'دیا', 'آیا']), ['tha', 'thi', 'thay', 'gaya', 'gayi', 'diya', 'aya', 'kiya']);
        $hasFuture = array_filter($future, static fn (string $x): bool => isset($w[$x])) !== [];
        $hasPast = array_filter($past, static fn (string $x): bool => isset($w[$x])) !== [];
        if ($hasFuture === $hasPast) {
            return null;
        }

        return $hasFuture ? 'tomorrow' : 'yesterday';
    }

    /** True when the engine wrote in the wrong letters (Urdu in Hindi letters is the common one). Ask another engine. */
    public static function wrongScript(string $text, string $lang): bool
    {
        preg_match_all('/\p{L}/u', $text, $m);
        $letters = $m[0];
        if ($letters === []) {
            return false;
        }
        $hindi = 0;
        $arabic = 0;
        foreach ($letters as $c) {
            $cp = mb_ord($c, 'UTF-8');
            $hindi += (int) ($cp >= 0x0900 && $cp <= 0x097F);
            $arabic += (int) (($cp >= 0x0600 && $cp <= 0x06FF) || ($cp >= 0xFB50 && $cp <= 0xFEFF));
        }
        if ($hindi) {
            return true;
        }
        if ($lang === 'ar' && preg_match_all('/[ٹڈڑںےہ]/u', $text) >= 2) {
            return true;
        }

        return $lang === 'ar' && $arabic === 0;
    }

    /** The same fact in two readings. */
    public static function same(Fact $a, Fact $b): bool
    {
        if ($a->kind === 'day' && $b->kind === 'day') {
            return Text::same($a->value, $b->value) || in_array((string) $b->value, $a->twoMeanings, true) || in_array((string) $a->value, $b->twoMeanings, true);
        }
        if ($a->kind !== $b->kind && ! (in_array($a->kind, self::CAN_MEET, true) && in_array($b->kind, self::CAN_MEET, true))) {
            return false;
        }
        if ($a->kind === 'code' || $b->kind === 'code') {
            return Text::str($a->value) === Text::str($b->value);
        }
        $units = $a->unit === $b->unit || $a->unit === null || $b->unit === null;
        if ($a->kind === 'date' && $b->kind === 'date') { // "the 15th" and "15 January" can be the same day
            $x = explode('-', (string) $a->value);
            $y = explode('-', (string) $b->value);
            for ($n = 0; $n < min(count($x), count($y)); $n++) {
                if ($x[$n] !== $y[$n]) {
                    return false;
                }
            }

            return $units;
        }
        if ($a->kind === 'time' && $b->kind === 'time') {
            return Text::same(Text::mod($a->value, 720), Text::mod($b->value, 720)) && $units;
        }
        $readings = static function (Fact $f): array {
            $out = [(in_array($f->kind, ['time', 'date'], true) ? $f->kind : 'number').'|'.Text::key($f->value) => true];
            foreach ($f->also as [$kind, $value]) {
                $out[$kind.'|'.Text::key($value)] = true;
            }

            return $out;
        };
        if (array_intersect_key($readings($a), $readings($b)) === []) {
            return false;
        }

        return $units || self::sameMoney($a->unit, $b->unit);
    }

    private static function sameMoney(?string $a, ?string $b): bool
    {
        static $pairs = null;
        if ($pairs === null) {
            $pairs = [];
            foreach (Book::data()['units']['same_currency'] as $pair) {
                $p = array_map('strval', $pair);
                sort($p);
                $pairs[implode("\0", $p)] = true;
            }
        }
        $p = [(string) $a, (string) $b];
        sort($p);

        return isset($pairs[implode("\0", $p)]);
    }

    /**
     * Lines up the facts of two readings of the same sound. Everything that does not match is a doubt.
     *
     * @param  list<Fact>  $A
     * @param  list<Fact>  $B
     * @return list<Doubt>
     */
    public static function compareFacts(array $A, array $B, bool $otherLanguage = false): array
    {
        $out = [];
        foreach (self::GROUPS as $group) {
            $a = array_values(array_filter($A, static fn (Fact $f): bool => in_array($f->kind, $group, true)));
            $b = array_values(array_filter($B, static fn (Fact $f): bool => in_array($f->kind, $group, true)));
            if ($group === ['not']) {
                if ($otherLanguage && ($a !== []) === ($b !== [])) {
                    continue;
                }
                if (count($a) !== count($b)) {
                    $first = count($a) > count($b);
                    $out[] = new Doubt('not', $first ? $a[count($a) - 1] : null, $first ? null : $b[count($b) - 1], $first ? 'only first' : 'only second');
                }

                continue;
            }
            // longest common row of equal facts
            $na = count($a);
            $nb = count($b);
            $L = array_fill(0, $na + 1, array_fill(0, $nb + 1, 0));
            $eq = [];
            for ($i = $na - 1; $i >= 0; $i--) {
                for ($j = $nb - 1; $j >= 0; $j--) {
                    $eq[$i][$j] = self::same($a[$i], $b[$j]);
                    $L[$i][$j] = $eq[$i][$j] ? $L[$i + 1][$j + 1] + 1 : max($L[$i + 1][$j], $L[$i][$j + 1]);
                }
            }
            $leftA = [];
            $leftB = [];
            $i = $j = 0;
            while ($i < $na || $j < $nb) {
                if ($i < $na && $j < $nb && $eq[$i][$j] && $L[$i][$j] === $L[$i + 1][$j + 1] + 1) {
                    array_push($out, ...self::unmatched($leftA, $leftB));
                    $leftA = [];
                    $leftB = [];
                    $i++;
                    $j++;
                } elseif ($j >= $nb || ($i < $na && $L[$i + 1][$j] >= $L[$i][$j + 1])) {
                    $leftA[] = $a[$i++];
                } else {
                    $leftB[] = $b[$j++];
                }
            }
            array_push($out, ...self::unmatched($leftA, $leftB));
        }

        return $out;
    }

    /**
     * The facts left between two equal ones, paired in order: one on each side differs, one alone is only first or
     * only second (a soft fact alone is no doubt).
     *
     * @param  list<Fact>  $leftA
     * @param  list<Fact>  $leftB
     * @return list<Doubt>
     */
    private static function unmatched(array $leftA, array $leftB): array
    {
        $out = [];
        for ($n = 0; $n < max(count($leftA), count($leftB)); $n++) {
            $x = $leftA[$n] ?? null;
            $y = $leftB[$n] ?? null;
            if ($x !== null && $y !== null) {
                $out[] = new Doubt($x->kind, $x, $y, 'differs');
            } elseif ($x !== null && ! $x->soft) {
                $out[] = new Doubt($x->kind, $x, null, 'only first');
            } elseif ($y !== null && ! $y->soft) {
                $out[] = new Doubt($y->kind, null, $y, 'only second');
            }
        }

        return $out;
    }

    /**
     * Two readings of the same sound (ear 1 and ear 2), or a line and its translation (give [$secondLang]).
     *
     * @return list<Doubt>
     */
    public static function compare(string $first, string $second, ?string $lang = null, ?string $secondLang = null): array
    {
        $other = $secondLang !== null && $secondLang !== $lang;

        return self::compareFacts($other ? self::readForTranslation($first, $lang) : self::read($first, $lang), self::read($second, $secondLang ?? $lang), $other);
    }

    /** @return list<Fact> */
    private static function readForTranslation(string $line, ?string $lang): array
    {
        $facts = self::read($line, $lang);
        foreach ($facts as $f) { // کل is already decided by the verb when it can be
            if ($f->kind === 'day' && $f->twoMeanings !== [] && $f->value === 'kal' && ($d = self::whichDay($line, $lang)) !== null) {
                [$f->value, $f->twoMeanings] = [$d, []];
            }
        }

        return $facts;
    }

    /**
     * A line and its translation: every key fact of the one is in the other, wherever it stands. Urdu puts the days
     * before the price where English puts them behind it, so only facts of the same kind and unit keep their order
     * ("500 now and 300 later" is not "300 now and 500 later"). A plain hour is the full hour: "الساعة ثلاثة" is "at
     * three", "at 3" and "3:00", not "half past three".
     *
     * @return list<Doubt>
     */
    public static function translated(string $line, string $translation, string $from, string $to): array
    {
        $A = self::readForTranslation($line, $from);
        $B = self::read($translation, $to);
        $hours = [self::plainHours($line, $from, $A), self::plainHours($translation, $to, $B)];
        $out = [];
        foreach (self::GROUPS as $group) {
            $a = array_values(array_filter($A, static fn (Fact $f): bool => in_array($f->kind, $group, true)));
            $b = array_values(array_filter($B, static fn (Fact $f): bool => in_array($f->kind, $group, true)));
            array_push($out, ...($group === ['not'] ? self::compareFacts($a, $b, true) : self::anywhere($a, $b, $hours)));
        }

        return $out;
    }

    /**
     * The numbers that can be an hour, by what stands beside them: "at 3", "from three", "3 or 4", "is 3 okay?", "تین سے",
     * or nothing more. "3 chairs" are none. By where they start.
     *
     * @param  list<Fact>  $facts
     * @return array<int, true>
     */
    private static function plainHours(string $text, string $lang, array $facts): array
    {
        $beside = Book::data()['units']['clock_plain'];
        $words = ['before' => [], 'after' => []];
        foreach (array_keys($words) as $side) {
            foreach ($beside[$side] as $word) {
                $words[$side][Text::fold($word, $lang)] = true;
            }
        }
        $tokens = Text::tokens($text, $lang);
        $out = [];
        foreach ($facts as $f) {
            if ($f->kind !== 'number' || $f->unit !== null || ! is_numeric($f->value) || $f->value < 1 || $f->value > 12) {
                continue;
            }
            $before = $after = null;
            foreach ($tokens as $t) {
                if ($t->end <= $f->start) {
                    $before = $t->word;
                } elseif ($t->start >= $f->end) {
                    $after = preg_match('/[.,;:!?،؛؟۔]/u', mb_substr($text, $f->end, $t->start - $f->end, 'UTF-8')) === 1 ? null : $t->word;
                    break;
                }
            }
            if ($after === null || isset($words['after'][$after]) || isset($words['before'][$before ?? ''])) {
                $out[$f->start] = true;
            }
        }

        return $out;
    }

    /**
     * The facts of one group in a line and its translation, matched wherever they stand.
     *
     * @param  list<Fact>  $a
     * @param  list<Fact>  $b
     * @param  array{0: array<int, true>, 1: array<int, true>}  $hours
     * @return list<Doubt>
     */
    private static function anywhere(array $a, array $b, array $hours): array
    {
        $alike = static fn (Fact $x, Fact $y): bool => $x->kind === $y->kind && ($x->unit === $y->unit || self::sameMoney($x->unit, $y->unit));
        /** @var array<int, int> $pairs place in $a → place in $b */
        $pairs = [];
        // Two of the same kind and unit never swap their places.
        $swaps = static function (int $i, int $j) use (&$pairs, $a, $b, $alike): bool {
            foreach ($pairs as $k => $l) {
                if (($i < $k) !== ($j < $l) && ($alike($a[$i], $a[$k]) || $alike($b[$j], $b[$l]))) {
                    return true;
                }
            }

            return false;
        };
        $match = static function (callable $fits) use (&$pairs, $a, $b, $swaps): void {
            foreach ($a as $i => $x) {
                foreach ($b as $j => $y) {
                    if (! isset($pairs[$i]) && ! in_array($j, $pairs, true) && ! $swaps($i, $j) && $fits($x, $y)) {
                        $pairs[$i] = $j;
                    }
                }
            }
        };
        $hour = static fn (Fact $time, Fact $number, array $plain): bool => $time->kind === 'time' && isset($plain[$number->start])
            && $number->kind === 'number' && Text::same(Text::mod($time->value, 720), Text::mod($number->value * 60, 720));

        // The hours first, so that "at three" is not taken for the three chairs.
        foreach (self::classes($a, $b, $alike) as [$x, $y]) {
            if ($a[$x[0]]->kind === 'time') {
                $pairs += self::inOrder($a, $b, $x, $y);
            }
        }
        $match(static fn (Fact $x, Fact $y): bool => $hour($x, $y, $hours[1]) || $hour($y, $x, $hours[0]));
        foreach (self::classes($a, $b, $alike) as [$x, $y]) {
            $free = [array_values(array_filter($x, static fn (int $i): bool => ! isset($pairs[$i]))), array_values(array_filter($y, static fn (int $j): bool => ! in_array($j, $pairs, true)))];
            if ($a[$x[0]]->kind !== 'time') {
                $pairs += self::inOrder($a, $b, ...$free);
            }
        }
        // "the 15th" for "15 January"; "15,000" for "15,000 rupees", but only when the one text has a plain number more and
        // the other an amount more: "12 people for 3 days" is not "3 people for 12 days".
        $more = array_count_values(array_column($a, 'kind'));
        foreach ($b as $fact) {
            $more[$fact->kind] = ($more[$fact->kind] ?? 0) - 1;
        }
        foreach ($pairs as $i => $j) { // an hour has already taken its number
            if ($a[$i]->kind !== $b[$j]->kind) {
                $more[$a[$i]->kind]--;
                $more[$b[$j]->kind]++;
            }
        }
        $match(static function (Fact $x, Fact $y) use (&$more): bool {
            if (! self::same($x, $y) || ($x->kind !== $y->kind && ($more[$x->kind] < 1 || $more[$y->kind] > -1))) {
                return false;
            }
            if ($x->kind !== $y->kind) {
                $more[$x->kind]--;
                $more[$y->kind]++;
            }

            return true;
        });

        return self::left($a, $b, $pairs, $alike);
    }

    /**
     * Places of the facts of the same kind and unit in both texts, a list for every kind and unit that is in both.
     *
     * @param  list<Fact>  $a
     * @param  list<Fact>  $b
     * @param  callable(Fact, Fact): bool  $alike
     * @return list<array{0: non-empty-list<int>, 1: list<int>}>
     */
    private static function classes(array $a, array $b, callable $alike): array
    {
        $out = [];
        $seen = [];
        foreach ($a as $i => $x) {
            if (! isset($seen[$i])) {
                $mine = array_values(array_filter(array_keys($a), static fn (int $k): bool => $k >= $i && ! isset($seen[$k]) && $alike($x, $a[$k])));
                $seen += array_fill_keys($mine, true);
                $out[] = [[$i, ...array_slice($mine, 1)], array_values(array_filter(array_keys($b), static fn (int $k): bool => $alike($x, $b[$k])))];
            }
        }

        return $out;
    }

    /**
     * The longest row of equal facts of two lists of places.
     *
     * @param  list<Fact>  $a
     * @param  list<Fact>  $b
     * @param  list<int>  $x
     * @param  list<int>  $y
     * @return array<int, int>
     */
    private static function inOrder(array $a, array $b, array $x, array $y): array
    {
        $L = array_fill(0, count($x) + 1, array_fill(0, count($y) + 1, 0));
        for ($i = count($x) - 1; $i >= 0; $i--) {
            for ($j = count($y) - 1; $j >= 0; $j--) {
                $L[$i][$j] = self::same($a[$x[$i]], $b[$y[$j]]) ? $L[$i + 1][$j + 1] + 1 : max($L[$i + 1][$j], $L[$i][$j + 1]);
            }
        }
        $out = [];
        for ($i = $j = 0; $i < count($x) && $j < count($y);) {
            if (self::same($a[$x[$i]], $b[$y[$j]]) && $L[$i][$j] === $L[$i + 1][$j + 1] + 1) {
                $out[$x[$i++]] = $y[$j++];
            } elseif ($L[$i + 1][$j] >= $L[$i][$j + 1]) {
                $i++;
            } else {
                $j++;
            }
        }

        return $out;
    }

    /**
     * The facts without a partner: shown beside the one that most likely took their place (the same kind and unit between
     * the same two neighbours, then the same kind, then a plain number), else alone. A soft fact alone is no doubt.
     *
     * @param  list<Fact>  $a
     * @param  list<Fact>  $b
     * @param  array<int, int>  $pairs
     * @param  callable(Fact, Fact): bool  $alike
     * @return list<Doubt>
     */
    private static function left(array $a, array $b, array $pairs, callable $alike): array
    {
        $x = array_diff_key($a, $pairs);
        $y = array_diff_key($b, array_flip($pairs));
        $out = [];
        // How many matched ones of its kind and unit stand before it.
        $part = static fn (array $facts, array $matched, int $at): int => count(array_filter($matched, static fn (int $k): bool => $k < $at && $alike($facts[$k], $facts[$at])));
        foreach ([
            static fn (int $i, int $j): bool => $alike($a[$i], $b[$j]) && $part($a, array_keys($pairs), $i) === $part($b, array_values($pairs), $j),
            static fn (int $i, int $j): bool => $a[$i]->kind === $b[$j]->kind && ! $alike($a[$i], $b[$j]),
            static fn (int $i, int $j): bool => $a[$i]->kind !== $b[$j]->kind && (! in_array($a[$i]->kind, self::COUNT, true) || in_array('number', [$a[$i]->kind, $b[$j]->kind], true)),
        ] as $took) {
            foreach ($x as $i => $fact) {
                foreach ($y as $j => $other) {
                    if ($took($i, $j)) {
                        $out[$i] = new Doubt($fact->kind, $fact, $other, 'differs');
                        unset($x[$i], $y[$j]);
                        break;
                    }
                }
            }
        }
        foreach ($x as $i => $fact) {
            if (! $fact->soft) {
                $out[$i] = new Doubt($fact->kind, $fact, null, 'only first');
            }
        }
        ksort($out);
        foreach ($y as $fact) {
            if (! $fact->soft) {
                $out[] = new Doubt($fact->kind, null, $fact, 'only second');
            }
        }

        return array_values($out);
    }

    /** Seven and nine, fifteen and fifty: ask the second engine even when the first one is sure. */
    public static function soundsLikeAnother(Fact $fact, string $lang): bool
    {
        if (! is_int($fact->value) && ! is_float($fact->value)) {
            return false;
        }
        $v = $fact->value;
        $parts = [$v];
        foreach ([1000, 100000, 1000000, 10000000] as $s) {
            if ($v >= $s) {
                $parts[] = $v / $s;
                $parts[] = Text::mod($v, $s);
            }
        }
        foreach (Book::data()['confusable'][$lang] ?? [] as $pair) {
            foreach ($parts as $p) {
                if ($p && Text::in($p, $pair)) {
                    return true;
                }
            }
        }

        return false;
    }
}

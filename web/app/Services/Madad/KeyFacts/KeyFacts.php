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
        $A = self::read($first, $lang);
        $B = self::read($second, $secondLang ?? $lang);
        $other = $secondLang !== null && $secondLang !== $lang;
        if ($other) {
            foreach ($A as $f) { // کل is already decided by the verb when it can be
                if ($f->kind === 'day' && $f->twoMeanings !== [] && $f->value === 'kal' && ($d = self::whichDay($first, $lang)) !== null) {
                    [$f->value, $f->twoMeanings] = [$d, []];
                }
            }
        }

        return self::compareFacts($A, $B, $other);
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

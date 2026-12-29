<?php

namespace App\Services\Madad\KeyFacts;

/**
 * The key facts reader after the call: prices, percents, numbers, how long, times, dates, weekdays, prayer times, codes
 * and every "not", in Arabic (standard and Gulf), Urdu, Roman Urdu and English.
 *
 * The same rules as the reader in the relay and the desktop (services/madad-core, the reference): all words live in the
 * shared tables (resources/madad/data, a byte-identical copy of services/madad-core/data) and every reader passes
 * key_facts.json. It only reads; it never changes a word that was heard. Pure.
 *
 *     KeyFacts::read('الميزانية خمستعش ألف ريال', 'ar')                 → [amount 15000 riyal]
 *     KeyFacts::compare('the price is 15,000', 'قیمت پچاس ہزار ہے', 'en', 'ur') → [number 15000 / 50000]
 */
final class KeyFacts
{
    public const COUNT = ['amount', 'percent', 'number', 'duration', 'time', 'date', 'code'];

    /** Only facts of one group are compared with each other. */
    public const GROUPS = [self::COUNT, ['month', 'weekday', 'day', 'prayer', 'event'], ['per']];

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
     * "yes", "no" or "not yet" for a reply. Inshallah and "let me see" are "not yet", never "yes", and so is a yes with a
     * "but", an "if" or a "not" behind it. "Five thousand is fine" is a yes; a question never answers. An answer that nobody
     * can know, "ok نہیں" or a "why not", is "not yet" as well (ShortAnswers): it never counts as a yes.
     *
     * @param  string|null  $before  the line it answers: behind a question that asks for a yes, "why not" is one
     */
    public static function answer(string $text, ?string $lang = null, ?string $before = null): ?string
    {
        $reader = new Reader($text, $lang ?? self::guessLang($text));
        $book = Book::for($reader->lang);
        $toks = $reader->toks;
        $found = [];
        $first = null;
        $explained = [];
        // "we'll see", "we'll see and let you know"; not "we'll see the plan tomorrow", and not ہم مل کر دیکھتے ہیں
        $answers = static function (int $i, int $n) use ($reader, $book, $toks): bool {
            if ($book->at('answer_alone', $toks, $i) === null) {
                return true;
            }
            [$from, $to] = [$i, $i + $n];
            while ($from > 0 && ! $reader->beginsPart($from)) {
                $from--;
            }
            while ($to < count($toks) && ! $reader->beginsPart($to)) {
                $to++;
            }
            $next = $toks[$i + $n]->word ?? '';
            $and = isset($book->words->and[$next]) || ($reader->lang === 'ar' && array_any(Text::arabicPrefixes($next), static fn (array $form): bool => $form[0] === 'و'));

            return $i - $from <= 2 && ($to - $i - $n <= 1 || $and);
        };
        [$facts, $weak] = $reader->factsAndWeak();
        // "yes, but", ولكن; never a word inside an hour or a number (خمسة إلا ربع)
        $isBut = static fn (int $i): bool => ($book->at('but', $toks, $i) !== null || ($reader->lang === 'ar' && preg_match('/^[وف](.+)$/us', $toks[$i]->word, $m) === 1 && $book->has('buts', $m[1])))
            && ! array_any($facts, static fn (Fact $f): bool => $f->kind !== 'not' && $f->start <= $toks[$i]->start && $f->end >= $toks[$i]->end);
        // إي, زين, خلاص: a part of the line for itself, or right in front of a "but"; طيب شو السعر asks
        $asked = preg_match('/[?؟]'.Text::SPACE.'*$/u', $text) === 1 || array_any($toks, static fn (Token $t): bool => $book->has('answer_short_question', $t->word));
        $isShort = static function (int $i, int $n) use ($reader, $book, $toks, $isBut, $asked): bool {
            [$from, $to] = [$i, $i + $n];
            while ($from > 0 && ! $reader->beginsPart($from)) {
                $from--;
            }
            while (! $reader->endsPart($to) && ! $isBut($to) && ! $book->has('but_next', $toks[$to]->word)) {
                $to++;
            }

            return ! $asked && array_all(range($from, $to - 1), static fn (int $k): bool => ($k >= $i && $k < $i + $n) || $book->has('answer_short_with', $toks[$k]->word) || $book->at('answer', $toks, $k) !== null);
        };
        // "Yeah, no", طبعًا لا, "no problem at all": a yes word and a no word that are one answer
        $last = $toks === [] ? 0 : $toks[count($toks) - 1]->end;
        $one = ShortAnswers::read($toks, mb_substr($text, $last, null, 'UTF-8'), $reader->lang);
        $one = ($one[0] ?? null) === ShortAnswers::GOES_ON ? null : $one;
        $said = match ($one[0] ?? null) {
            ShortAnswers::WHY_NOT => $before !== null && ShortAnswers::asksForYes($before) ? 'yes' : 'ask',
            default => $one[0] ?? null,
        };
        for ($i = 0; $i < count($toks);) {
            if ($one !== null && $i >= $one[1] && $i <= $one[2]) {
                $first ??= $said;
                $found[$said] = true;
                $explained += array_fill($one[1], $one[2] - $one[1] + 1, true);
                $i = $one[2] + 1;

                continue;
            }
            $hit = self::together($book, 'answer', $toks, $i, $reader->lang);
            $hit = $hit !== null && $answers($i, $hit[1]) ? $hit : null;
            $short = $hit === null ? self::together($book, 'answer_short', $toks, $i, $reader->lang) : null;
            if ($short !== null && $isShort($i, $short[1])) {
                $hit = ['yes', $short[1]];
            }
            if ($hit !== null) {
                $first ??= $hit[0];
                $found[$hit[0]] = true;
                $explained += array_fill($i, $hit[1], true);
            }
            $i += $hit[1] ?? 1;
        }
        $accepts = static fn (int $n): bool => $book->has('accepts', $toks[$n]->word ?? '');
        $asks = $book->has('asks', $toks[0]->word ?? '') && ! isset($explained[0]) && ! $accepts(1) && ! isset($explained[1]);
        if ($asks || preg_match('/[?؟]'.Text::SPACE.'*$/u', $text)) {
            return null;
        }
        if (isset($found['ask'])) {
            return 'not yet';
        }
        // پر is "on" too: only right behind the yes or where a part of the line begins
        $but = array_any($toks, static fn (Token $t, int $k): bool => $isBut($k) || ($book->has('but_next', $t->word) && ($reader->beginsPart($k) || isset($explained[$k - 1]))));
        if (isset($found['not yet']) || isset($found['no'])) {
            // جی ہاں پر آج نہیں: the no belongs to the "but" behind the yes
            return isset($found['not yet']) || ($but && $first === 'yes') ? 'not yet' : 'no';
        }
        $value = array_any($facts, static fn (Fact $f): bool => in_array($f->kind, ['amount', 'percent', 'number', 'duration', 'time', 'date'], true))
            || array_any($weak, static fn (Fact $f): bool => (Text::number($f->value) ?? 0) >= 100);
        $places = array_keys($toks);
        if (! isset($found['yes']) && ! (array_any($places, $accepts) && ($value || array_all($places, $accepts)))) {
            return null;
        }
        if ($but) {
            return 'not yet';
        }
        $nots = array_column(array_filter($facts, static fn (Fact $f): bool => $f->kind === 'not'), 'start');
        $not = array_any($toks, static fn (Token $t, int $i): bool => ! isset($explained[$i]) && in_array($t->start, $nots, true));

        return $not ? (isset($found['yes']) ? 'not yet' : 'no') : 'yes';
    }

    /**
     * The answer of this list at token [$i], but no "no problem" whose words a comma or a full stop keeps apart: "No. Problem is the price."
     *
     * @param  list<Token>  $toks
     * @return array{0: mixed, 1: int}|null
     */
    private static function together(Book $book, string $list, array $toks, int $i, string $lang): ?array
    {
        for ($end = count($toks); ($hit = $book->at($list, array_slice($toks, 0, $end), $i)) !== null; $end = $i + $hit[1] - 1) {
            if (in_array($hit[0], ['no', 'not yet'], true) || ! ShortAnswers::isApart(array_slice($toks, $i, $hit[1]), $lang)) {
                return $hit;
            }
        }

        return null;
    }

    /**
     * Urdu "kal" is yesterday or tomorrow. The verb tells which one, first the verb of its own part of the line. Null =
     * ask, do not guess. A line without a "kal" gives its tense: پیر کو بات ہوئی تھی was a Monday that is over.
     */
    public static function whichDay(string $text, ?string $lang = null): ?string
    {
        $lang = Book::language($lang ?? self::guessLang($text));
        $toks = Text::tokens($text, $lang);
        $verbs = Lists::all()->kal;
        $k = array_find_key($toks, static fn (Token $t, int $n): bool => (Book::for($lang)->at('day', $toks, $n)[0] ?? '') === 'kal');
        if ($k === null) {
            $says = static fn (string $kind): bool => array_any($toks, static fn (Token $t): bool => isset($verbs[$kind][Text::fold($t->word, 'ur')]));

            return $says('future') === $says('past') ? null : ($says('future') ? 'tomorrow' : 'yesterday');
        }
        $next = $toks[$k + 1] ?? null;
        if ($next !== null && trim($next->gap) === '' && isset($verbs['unclear_after'][Text::fold($next->word, 'ur')])) {
            return null; // کل کی میٹنگ, کل سے
        }
        $mark = static fn (Token $t): bool => preg_match('/[,،.!?؟;؛۔]/u', $t->gap) === 1;
        $from = $k;
        while ($from > 0 && ! $mark($toks[$from])) {
            $from--;
        }
        $to = $k + 1;
        while ($to < count($toks) && ! $mark($toks[$to])) {
            $to++;
        }
        $decide = static function (array $toks) use ($verbs): ?string {
            $has = static fn (string $kind): bool => array_any($toks, static fn (Token $t): bool => isset($verbs[$kind][Text::fold($t->word, 'ur')]));

            return match (true) {
                $has('future') => $has('past') ? null : 'tomorrow',
                $has('past'), $has('done') => 'yesterday',
                $has('plan') => 'tomorrow',
                default => null,
            };
        };

        return $decide(array_slice($toks, $from, $to - $from)) ?? $decide($toks);
    }

    /** True when the engine wrote in the wrong letters (Urdu in Hindi letters is the common one). Ask another engine. */
    public static function wrongScript(string $text, string $lang): bool
    {
        $lang = Book::language($lang);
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

    /** Whether two facts of two readings say the same. */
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
            $both = min(count($x), count($y));

            return $units && array_slice($x, 0, $both) === array_slice($y, 0, $both);
        }
        if ($a->kind === 'time' && $b->kind === 'time') {
            return $units && Text::same(Text::mod($a->value, 720), Text::mod($b->value, 720));
        }
        // the seventh floor (a day, as "the 7th" is) and الدور السابع
        if (($a->kind === 'date' && $b->weak && $b->kind === 'number') || ($b->kind === 'date' && $a->weak && $a->kind === 'number')) {
            return Text::str($a->value) === Text::str($b->value);
        }
        if ($a->kind === 'duration' && $b->kind === 'duration' && $a->unit !== $b->unit) { // 90 minutes and an hour and a half, two weeks and 14 days
            $lengths = Lists::all()->lengths;
            [$x, $y, $v, $w] = [$lengths[$a->unit ?? ''] ?? null, $lengths[$b->unit ?? ''] ?? null, Text::number($a->value), Text::number($b->value)];
            if ($x !== null && $y !== null && $v !== null && $w !== null) {
                return $x[0] === $y[0] && abs($v * $x[1] - $w * $y[1]) < 0.01;
            }
        }
        $readings = static function (Fact $f): array {
            $out = [(in_array($f->kind, ['time', 'date'], true) ? $f->kind : 'number').'|'.Text::key($f->value) => true];
            foreach ($f->also as [$kind, $value]) {
                $out[$kind.'|'.Text::key($value)] = true;
            }

            return $out;
        };

        return ($units || Lists::all()->sameMoney($a->unit, $b->unit)) && array_intersect_key($readings($a), $readings($b)) !== [];
    }

    /**
     * Whether only one of two dates that say the same has the year: "21 August 2026" and "21 August". For a translation and a deal they are
     * one day. Of two engines that heard the same sound only one has heard that year.
     */
    public static function isYearInOne(Fact $a, Fact $b): bool
    {
        return $a->kind === 'date' && $b->kind === 'date' && ($a->unit === null) !== ($b->unit === null) && self::same($a, $b);
    }

    /** The same for the month, as in the call (is_month_in_one of madad-core): "21 August" and "the 21st". */
    public static function isMonthInOne(Fact $a, Fact $b): bool
    {
        return $a->kind === 'date' && $b->kind === 'date' && str_contains((string) $a->value, '-') !== str_contains((string) $b->value, '-') && self::same($a, $b);
    }

    /**
     * Two readings of the same sound (ear 1 and ear 2), or a line and its translation (give [$secondLang]). Everything that
     * does not say the same is a doubt; with [$odd] also what both have, written as nobody says it ("6-6,000 dollars"), and a year that
     * only one of them has.
     *
     * @return list<Doubt>
     */
    public static function compare(string $first, string $second, ?string $lang = null, ?string $secondLang = null, bool $odd = false): array
    {
        $lang = Book::language($lang ?? self::guessLang($first));
        $to = Book::language($secondLang ?? $lang);
        if ($to !== '' && $to !== $lang) {
            return self::translated($first, $second, $lang, $to, $odd);
        }
        $ears = new TwoEars((new Reader($first, $lang))->line(), (new Reader($second, $lang))->line(), Book::for($lang));

        return [...$ears->doubts, ...($odd ? $ears->odd : [])];
    }

    /**
     * What of the first reading is not sure once a second engine was asked: every doubt between the two, and a day whose month only one of
     * them has, or whose year only the first one has. A year that only the second one heard is kept nowhere, so it takes nothing away.
     * Of a text that is too long to compare every fact is a doubt already, and its days are not lined up either.
     *
     * @return list<Doubt>
     */
    public static function notHeardTwice(string $first, string $second, string $lang): array
    {
        $lang = Book::language($lang);
        [$one, $two] = [(new Reader($first, $lang))->line(), (new Reader($second, $lang))->line()];
        $doubts = (new TwoEars($one, $two, Book::for($lang)))->doubts;
        if ($one->isTooLong() || $two->isTooLong()) {
            return $doubts;
        }
        [$a, $b] = [$one->of(['date']), $two->of(['date'])];
        $parts = [];
        foreach ((new Pairs($a, $b, static fn (): bool => false))->same as [$i, $j]) { // the days that are the same, in their order
            if (self::isMonthInOne($a[$i], $b[$j]) || ($a[$i]->unit !== null && self::isYearInOne($a[$i], $b[$j]))) {
                $parts[] = new Doubt('date', $a[$i], $b[$j], 'differs');
            }
        }

        return [...$doubts, ...$parts];
    }

    /**
     * A line and its translation: every key fact of the one is in the other, wherever it stands.
     *
     * @return list<Doubt>
     */
    public static function translated(string $line, string $translation, string $from, string $to, bool $odd = false): array
    {
        $both = new Translation($line, $translation, $from, $to);

        return [...$both->doubts, ...($odd ? $both->odd : [])];
    }
}

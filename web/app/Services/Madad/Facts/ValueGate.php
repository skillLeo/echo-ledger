<?php

declare(strict_types=1);

namespace App\Services\Madad\Facts;

use App\Services\Madad\KeyFacts\Book;
use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\KeyFacts;
use App\Services\Madad\KeyFacts\Text;
use Illuminate\Support\Carbon;

/**
 * Gate 2: the number reader finds exactly one value of the right kind inside the quote, and the words around it do not
 * take it back: no range, no "not", no "last year", no open question. The whole line is read, not only the quote:
 * "five thousand" cut out of "five thousand five hundred" is another price.
 *
 * What fails is thrown away. Nothing is repaired, rounded or guessed.
 */
final class ValueGate
{
    /** What the reader may find for each kind of fact. The first group with something in it counts. */
    private const WANTED = [
        'price' => [['amount'], ['percent'], ['number']],
        'payment' => [['amount'], ['percent'], ['duration'], ['number']],
        'date' => [['date'], ['day'], ['weekday'], ['month'], ['duration'], ['time']],
        'quantity' => [['number'], ['duration'], ['percent']],
    ];

    private const NUMBERS = ['amount', 'number', 'percent', 'duration', 'date', 'time', 'code'];

    private const MONEY = ['price', 'payment'];

    private const DAYS = ['date', 'day', 'weekday', 'month', 'time'];

    /**
     * Words that take a value back: [list of words.json, where it stands, what it does, for which kinds of fact, for which
     * kinds of value]. Where: in the sentence, in the part between two commas, or right at the value with at most so many
     * words before and after it. A phrase of the list `harmless` counts for nothing ("if you please", "I was thinking").
     *
     * @var list<array{string, string|array{int|null, int|null}, Refusal, list<string>|null, list<string>|null}>
     */
    private const AGAINST = [
        ['condition', 'sentence', Refusal::Condition, null, null],
        ['elsewhere', 'sentence', Refusal::Use, null, null],
        ['past', 'clause', Refusal::Use, null, null],
        ['rejected', 'clause', Refusal::Not, null, null],
        ['part', 'clause', Refusal::Use, ['price'], null],
        ['id_before', [0, null], Refusal::Bare, null, ['number']],
        ['limit_before', [1, null], Refusal::Range, ['price', 'payment', 'quantity'], null],
        ['limit_after', [null, 0], Refusal::Range, ['price', 'payment', 'quantity'], null],
        ['change', [1, 1], Refusal::Use, self::MONEY, null],
        ['fraction', [1, null], Refusal::Use, null, null],
        ['instead_before', [1, null], Refusal::Use, null, null],
        ['instead_after', [null, 0], Refusal::Use, null, null],
        ['day_before', [1, null], Refusal::Range, null, self::DAYS],
        ['day_after', [null, 0], Refusal::Range, null, self::DAYS],
        ['next', [1, 1], Refusal::Doubt, null, self::DAYS],
        ['ago_before', [0, null], Refusal::Use, null, ['duration']],
        ['ago_after', [null, 0], Refusal::Use, null, ['duration']],
    ];

    /** Money with three places after the point: "2.500" is two and a half there. */
    private const THREE_PLACES = ['KWD', 'BHD', 'OMR', 'JOD', 'TND'];

    /**
     * @param  list<string>  $topicWords  what the source calls the topic: "included" says something only about what it names
     * @param  bool  $answered  the other side's yes is there, so the offer may be a question
     * @param  Carbon|null  $on  the day it was said, to compare a weekday with its date
     * @return Value|Refusal|null null: the kind has no value of its own (a person, a place, a condition)
     */
    public static function find(Span $quote, string $kind, array $topicWords = [], bool $answered = false, ?Carbon $on = null): Value|Refusal|null
    {
        if ($quote->isAsked() && ! $answered) {
            return Refusal::Question;
        }
        if ($kind === 'scope') {
            return self::scope($quote, $topicWords);
        }
        if (! isset(self::WANTED[$kind])) {
            return $kind === 'promise' ? self::due($quote, $on) : null;
        }
        $fact = self::only($quote, self::WANTED[$kind], $on);

        return $fact instanceof Refusal ? $fact : self::around($quote, $fact, $kind);
    }

    /**
     * The one fact of the wanted kind that stands whole inside the quote.
     *
     * @param  list<list<string>>  $groups
     */
    private static function only(Span $quote, array $groups, ?Carbon $on): Fact|Refusal
    {
        $inside = [];
        foreach ($quote->line->facts() as $fact) {
            if ($quote->holds($fact->start, $fact->end)) {
                $inside[$fact->kind][] = $fact;
            } elseif ($quote->touches($fact->start, $fact->end) && in_array($fact->kind, [...self::NUMBERS, 'month', 'weekday'], true)) {
                return Refusal::Cut;
            }
        }
        foreach ($groups as $kinds) {
            $found = array_merge(...array_map(static fn (string $kind): array => $inside[$kind] ?? [], $kinds));
            if ($found === []) {
                continue;
            }
            foreach ($found as $other) {
                if (! KeyFacts::same($found[0], $other)) {
                    return Refusal::Many;
                }
            }
            if ($kinds === ['date'] && isset($inside['weekday']) && ! self::isThatDay($found[0], $inside['weekday'], $on)) {
                return Refusal::Doubt;
            }

            return self::sure($found[0], $quote->line);
        }

        return Refusal::NoValue;
    }

    /** The fact itself when its words have one meaning only, or when code can tell which one is meant. */
    private static function sure(Fact $fact, Line $line): Fact|Refusal
    {
        if ($fact->maybe) {
            return Refusal::Range;
        }
        if ($fact->twoMeanings !== []) {
            // Urdu "kal": the verb tells yesterday from tomorrow.
            $day = KeyFacts::whichDay($line->text, $line->lang());

            return $day === null ? Refusal::Doubt : new Fact($fact->kind, $day, $fact->unit, $fact->text, $fact->start, $fact->end);
        }
        if ($fact->also === []) {
            return $fact;
        }
        if (count($fact->also) === 1 && in_array($fact->unit, self::THREE_PLACES, true) && preg_match('/(?<!\p{Nd})\p{Nd}{1,3}[.٫]\p{Nd}{3}(?!\p{Nd})/u', $fact->text) === 1) {
            return new Fact($fact->kind, $fact->also[0][1], $fact->unit, $fact->text, $fact->start, $fact->end, soft: $fact->soft);
        }

        return Refusal::Doubt;
    }

    /** What stands around the fact: does it hold, and for what? */
    private static function around(Span $quote, Fact $fact, string $kind): Value|Refusal
    {
        $line = $quote->line;
        $lang = $line->lang();
        $here = new Span($line, $fact->start, $fact->end);
        if (self::isRange($line, $fact)) {
            return Refusal::Range;
        }
        if (self::isDenied($here)) {
            return Refusal::Not;
        }
        if (self::isTakenBack($line, $fact)) {
            return Refusal::Use;
        }
        foreach (self::AGAINST as [$list, $where, $why, $kinds, $values]) {
            if (($kinds === null || in_array($kind, $kinds, true)) && ($values === null || in_array($fact->kind, $values, true)) && self::stands($list, $here, $where)) {
                return $why;
            }
        }
        if ($line->second !== null && ! self::isHeardTwice($line->second, $fact, $lang)) {
            return Refusal::Unclear;
        }
        $money = in_array($kind, self::MONEY, true);
        if ($money && $fact->kind === 'number' && self::isBare($here, $fact)) {
            return Refusal::Bare;
        }
        $per = in_array($fact->kind, ['amount', 'number', 'percent'], true) ? self::per($here, $fact) : null;
        $tax = $money && $fact->kind !== 'percent' ? self::tax($here->sentence(PHP_INT_MAX)) : null;
        if ($per instanceof Refusal || $tax instanceof Refusal) {
            return Refusal::Doubt;
        }
        $time = in_array($kind, ['date', 'promise'], true) && $fact->kind !== 'time' ? self::time($quote) : null;

        return new Value(
            kind: $fact->kind, value: $fact->value ?? '', fact: $fact, per: $per,
            soft: $fact->soft || self::stands('roughly', $here, [1, 0]), tax: $tax, time: $time, check: self::isNotOnPage($line, $fact),
        );
    }

    // ---- Words that take a value back ------------------------------------------------------------------------------

    /** "4 to 5 thousand", "چار پانچ ہزار", "14 أو 15 يناير", "between four and five": neither of the two is it. */
    private static function isRange(Line $line, Fact $fact): bool
    {
        $isDay = in_array($fact->kind, self::DAYS, true);
        $family = $isDay ? self::DAYS : ['amount', 'number', 'percent', 'duration'];
        $all = array_values(array_filter($line->facts(), static fn (Fact $f): bool => in_array($f->kind, $family, true)));
        foreach ($all as $n => $one) {
            $next = $all[$n + 1] ?? null;
            if ($next !== null && in_array($fact->start, [$one->start, $next->start], true) && self::isLinked($line, $one, $next, sideBySide: ! $isDay)) {
                return true;
            }
        }

        return false;
    }

    private static function isLinked(Line $line, Fact $one, Fact $next, bool $sideBySide): bool
    {
        $lang = $line->lang();
        $fold = static fn (array $list): array => array_map(static fn (string $word): string => Text::fold($word, $lang), $list);
        $between = mb_substr($line->text, $one->end, $next->start - $one->end, 'UTF-8');
        $words = array_values(array_diff(array_map(static fn ($token): string => $token->word, Text::tokens($between, $lang)), ['the', 'a', 'an']));
        $link = Book::data()['range_link'];
        if ($words === []) {
            // "chaar paanch hazaar", "4-5". A comma or a full stop parts them, and "Thursday 14 January" is one day.
            return $sideBySide && preg_match('/^[\s\-–—~]*$/u', $between) === 1;
        }
        if (count($words) !== 1) {
            return false;
        }
        $before = Text::tokens(mb_substr($line->text, 0, $one->start, 'UTF-8'), $lang);

        return in_array($words[0], $fold($link['words']), true)
            || ($before !== [] && in_array(end($before)->word, $fold($link['between']), true) && in_array($words[0], $fold(['and', 'و', 'اور', 'aur']), true));
    }

    /**
     * A "not" in the same part of the sentence. It says nothing about the value when it belongs to "included" ("5,000 and
     * the app is not included") or to a yes ("no problem"), and an English "no" takes back what stands before it, never what
     * follows. The Arabic "لا" can do both ("لا أدفع"), so it counts.
     */
    private static function isDenied(Span $here): bool
    {
        $line = $here->line;
        $lang = $line->lang();
        $clause = $here->clause();
        $free = [...Words::spans('not_included', $line->text, $lang), ...Answers::yes($line->text, $lang)];
        foreach ($line->facts() as $not) {
            if ($not->kind !== 'not' || ! $clause->holds($not->start, $not->end)) {
                continue;
            }
            foreach ($free as [$from, $to]) {
                if ($not->start < $to && $not->end > $from) {
                    continue 2;
                }
            }
            if ($not->start < $here->from && Text::fold($not->text, $lang) === 'no') {
                continue;
            }

            return true;
        }

        return false;
    }

    /** A second engine heard other words in this line: the value counts only when it stands there too. */
    private static function isHeardTwice(string $second, Fact $fact, string $lang): bool
    {
        return array_filter(KeyFacts::read($second, $lang), static fn (Fact $other): bool => KeyFacts::same($fact, $other)) !== [];
    }

    /** "Four thousand, sorry, five thousand": the first one is gone. */
    private static function isTakenBack(Line $line, Fact $fact): bool
    {
        foreach ($line->facts() as $next) {
            if ($next->start < $fact->end || ! in_array($next->kind, self::NUMBERS, true)) {
                continue;
            }
            $between = mb_substr($line->text, $fact->end, $next->start - $fact->end, 'UTF-8');

            return count(Text::tokens($between, $line->lang())) <= 4 && Words::has('take_back', $between, $line->lang());
        }

        return false;
    }

    /**
     * A number without its money that may be something else: small, a year, a part of a phone number, or how many of
     * something ("5,000 customers"): only words of our list may follow a price. In Arabic what is counted never has "the"
     * on it, so "خمسة آلاف والاستضافة" is a price too.
     */
    private static function isBare(Span $here, Fact $fact): bool
    {
        $value = $fact->value;
        if (! is_int($value) && ! is_float($value)) {
            return true;
        }
        $line = $here->line;
        $lang = $line->lang();
        $isYear = $value >= 1990 && $value <= 2099 && $value != 2000;
        $sentence = $here->sentence(PHP_INT_MAX);
        $phone = array_filter($line->facts(), static fn (Fact $f): bool => $f->kind === 'code' && $sentence->touches($f->start, $f->end)) !== [];
        if ($value < 100 || $isYear || $phone) {
            return true;
        }
        $after = mb_substr($line->text, $here->to, $here->clause()->to - $here->to, 'UTF-8');
        $next = Text::tokens($after, $lang)[0] ?? null;

        return $next !== null && ($lang !== 'ar' || preg_match('/^[وف]?(?:ال|لل|بال)/u', $next->word) !== 1)
            && ! array_filter(Words::spans('after_price', $after, $lang), static fn (array $span): bool => $span[0] === $next->start);
    }

    // ---- Words that belong to a value -------------------------------------------------------------------------------

    /**
     * "Per month", "per piece". It belongs to the number right before it, whatever else is named; else to the only number in
     * the same part of the sentence.
     */
    private static function per(Span $here, Fact $fact): string|Refusal|null
    {
        $line = $here->line;
        $lang = $line->lang();
        $clause = $here->clause();
        $inside = array_filter($line->facts(), static fn (Fact $f): bool => $clause->holds($f->start, $f->end));
        $found = array_map(static fn (Fact $f): array => [$f->start, $f->end, (string) $f->value], array_values(array_filter($inside, static fn (Fact $f): bool => $f->kind === 'per')));
        foreach (Words::spans('piece', $line->text, $lang) as [$from, $to]) {
            if ($clause->holds($from, $to) && array_filter($found, static fn (array $f): bool => $from < $f[1] && $to > $f[0]) === []) {
                // "Each month" is no piece.
                $next = Text::tokens(mb_substr($line->text, $to, $clause->to - $to, 'UTF-8'), $lang);
                $found[] = [$from, $to, $next === [] ? 'piece' : (Book::for($lang)->at('duration', $next, 0)[0] ?? 'piece')];
            }
        }
        $numbers = array_filter($inside, static fn (Fact $f): bool => in_array($f->kind, ['amount', 'number', 'percent'], true));
        $mine = $open = [];
        foreach ($found as [$from, , $what]) {
            $owner = array_filter($numbers, static fn (Fact $f): bool => $f->end <= $from && Text::tokens(mb_substr($line->text, $f->end, $from - $f->end, 'UTF-8'), $lang) === []);
            if ($owner === []) {
                $open[] = $what;
            } elseif (current($owner)->start === $fact->start) {
                $mine[] = $what;
            }
        }
        $all = [...$mine, ...$open];

        return $all === [] ? null : (count($all) === 1 && ($mine !== [] || count($numbers) === 1) ? $all[0] : Refusal::Doubt);
    }

    /** "Plus VAT", "with VAT". A tax word that does not say which one leaves the price open. */
    private static function tax(Span $sentence): string|Refusal|null
    {
        $text = $sentence->text();
        $lang = $sentence->line->lang();
        $tax = Words::spans('tax', $text, $lang);
        if ($tax === []) {
            return null;
        }
        [$from, $to] = [$tax[0][0], end($tax)[1]];
        $near = mb_substr($text, max(0, $from - 24), $to - max(0, $from - 24) + 16, 'UTF-8');
        $without = Words::has('tax_without', $near, $lang) || preg_match('/\+\s*(?:\p{Nd}+\s*[%٪]\s*)?\p{L}/u', $near) === 1;
        $with = ! $without && Words::has('tax_with', $near, $lang);

        return $without ? 'plus' : ($with ? 'included' : Refusal::Doubt);
    }

    /** The one time said together with the day. */
    private static function time(Span $quote): int|float|string|null
    {
        $times = array_values(array_filter($quote->line->facts(), static fn (Fact $f): bool => $f->kind === 'time' && $quote->holds($f->start, $f->end)));

        return count($times) === 1 && $times[0]->also === [] && $times[0]->unit !== null ? $times[0]->value : null;
    }

    /**
     * "Thursday 14 January": the two must be the same day.
     *
     * @param  list<Fact>  $weekdays
     */
    private static function isThatDay(Fact $date, array $weekdays, ?Carbon $on): bool
    {
        if (count($weekdays) > 1) {
            return false;
        }
        [$day, $month] = array_map('intval', [...explode('-', (string) $date->value), '0']);
        $year = (int) ($date->unit ?? 0);
        if ($month === 0 || ($year === 0 && $on === null)) {
            return true;
        }
        $years = $year > 0 ? [$year] : [$on->year, $on->year + 1];
        foreach ($years as $y) {
            if (! checkdate($month, $day, $y)) {
                continue;
            }
            $that = Carbon::create($y, $month, $day);
            if ($that !== null && ($year > 0 || $that->greaterThanOrEqualTo($on->copy()->startOfDay()))) {
                return strtolower($that->englishDayOfWeek) === (string) $weekdays[0]->value;
            }
        }

        return false;
    }

    /**
     * A page can show one number and give another one to the program that reads its text. So a number of a page counts only
     * when a second reader saw the same one; without it only the person can say which one is right.
     */
    private static function isNotOnPage(Line $line, Fact $fact): bool
    {
        if (! $line->written || (! is_int($fact->value) && ! is_float($fact->value))) {
            return false;
        }

        return array_filter($line->numbers ?? [], static fn (int|float $number): bool => abs($number - $fact->value) < 0.005) === [];
    }

    // ---- Facts without a number of their own ----------------------------------------------------------------------

    /**
     * "Not included", "separate price", "included", "cancelled": said by words from our list, in a sentence that names it.
     *
     * @param  list<string>  $topicWords
     */
    private static function scope(Span $quote, array $topicWords): Value|Refusal
    {
        $lang = $quote->line->lang();
        $sentence = $quote->sentence(PHP_INT_MAX)->text();
        foreach (['condition' => Refusal::Condition, 'elsewhere' => Refusal::Use, 'past' => Refusal::Use] as $list => $why) {
            if (self::stands($list, $quote, 'sentence')) {
                return $why;
            }
        }
        if (Words::places($topicWords, $sentence, $lang) === []) {
            return Refusal::NoValue;
        }
        $text = $quote->text();
        $says = array_values(array_filter(['cancel', 'not_included', 'own_price', 'included'], static fn (string $list): bool => Words::has($list, $text, $lang)));
        // "Not included" holds the word "included" too.
        $says = in_array('not_included', $says, true) ? array_values(array_diff($says, ['included'])) : $says;
        if (count($says) !== 1) {
            return $says === [] ? Refusal::NoValue : Refusal::Doubt;
        }
        $second = $quote->line->second;
        if ($second !== null && ! Words::has($says[0], $second, $lang)) {
            return Refusal::Unclear;
        }

        return new Value('scope', $says[0] === 'cancel' ? 'cancelled' : $says[0]);
    }

    /** The day of a promise, when exactly one is said. A promise without a day is one too. */
    private static function due(Span $quote, ?Carbon $on): ?Value
    {
        $fact = self::only($quote, self::WANTED['date'], $on);
        $value = $fact instanceof Refusal ? $fact : self::around($quote, $fact, 'promise');

        return $value instanceof Refusal ? null : $value;
    }

    /**
     * A phrase of [$list] stands there: in the sentence, in the part between two commas, or at the value with at most so
     * many words between them ([before, after]; null: not looked for on that side).
     *
     * @param  string|array{0: int|null, 1: int|null}  $where
     */
    private static function stands(string $list, Span $here, string|array $where): bool
    {
        $line = $here->line;
        $lang = $line->lang();
        $area = $where === 'clause' ? $here->clause() : $here->sentence(PHP_INT_MAX);
        $free = Words::spans('harmless', $line->text, $lang);
        $words = static fn (int $from, int $to): int => count(Text::tokens(mb_substr($line->text, $from, $to - $from, 'UTF-8'), $lang));
        foreach (Words::spans($list, $line->text, $lang) as [$from, $to]) {
            if (! $area->holds($from, $to) || array_filter($free, static fn (array $span): bool => $from >= $span[0] && $to <= $span[1]) !== []) {
                continue;
            }
            if (is_string($where)) {
                return true;
            }
            [$before, $after] = $where;
            if (($before !== null && $to <= $here->from && $words($to, $here->from) <= $before) || ($after !== null && $from >= $here->to && $words($here->to, $from) <= $after)) {
                return true;
            }
        }

        return false;
    }
}

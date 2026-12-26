<?php

declare(strict_types=1);

namespace App\Services\Madad\Facts;

use App\Services\Madad\KeyFacts\Book;
use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\KeyFacts;
use App\Services\Madad\KeyFacts\Text;

/**
 * What belongs to a price without being a part of the number: "per month", "per piece", "plus VAT". People say it in the
 * same sentence or right behind it: "Hosting is 300 riyals. Every month."
 */
final class Belongs
{
    /** Words that say how often, for the reader's own words see KeyFacts ("per month", "ماہانہ"). */
    private const OFTEN = ['per_month' => 'month', 'per_year' => 'year', 'per_week' => 'week', 'per_day' => 'day', 'per_hour' => 'hour'];

    /** The same with "the", as the number reader writes them. */
    private const WITH_THE = ['الساعه' => 'hour', 'الاسبوع' => 'week', 'الشهر' => 'month', 'السنه' => 'year'];

    /** The lists of these words. */
    public const HOW_OFTEN = ['per_month', 'per_year', 'per_week', 'per_day', 'per_hour'];

    /** A sentence with nothing in it but this says it about the price before it. */
    private const SMALL = ['filler', 'links', 'with_yes', 'yes_weak', 'fee', 'ends_offer', 'tax', 'tax_with', 'tax_without', 'tax_none'];

    /** So many lines behind a price can still say what belongs to it. */
    private const LINES = 3;

    /**
     * It belongs to the number right before it, whatever else is named; else to the only number in the same part of the
     * sentence.
     */
    public static function per(Span $here, Fact $fact): string|Refusal|null
    {
        $line = $here->line;
        $clause = $here->clause();
        $numbers = array_filter($line->facts(), static fn (Fact $f): bool => $clause->holds($f->start, $f->end) && ($f->start === $fact->start || in_array($f->kind, ['amount', 'number', 'percent'], true)));
        $mine = $open = [];
        foreach (self::pers($clause) as [$from, , $what]) {
            $owner = array_filter($numbers, static fn (Fact $f): bool => $f->end <= $from && Nearby::words($line, $f->end, $from) === 0);
            if ($owner === []) {
                $open[] = $what;
            } elseif (current($owner)->start === $fact->start) {
                $mine[] = $what;
            }
        }
        $all = [...$mine, ...$open];
        if ($all === [] || in_array(null, $all, true)) {
            return $all === [] ? self::perBehind($here, $fact) ?? self::perInFront($clause) : Refusal::Doubt;
        }

        // "200 a month each", "200 a month for each van": there is room for one word, and the month is the one nobody can guess. The
        // sentence beside it says that it is for each one.
        $often = array_values(array_unique(array_diff($all, ['piece'])));
        $all = count($often) === 1 && ! in_array('piece', $mine, true) ? $often : $all;

        return count(array_unique($all)) === 1 && ($mine !== [] || count($numbers) === 1) ? $all[0] : Refusal::Doubt;
    }

    /**
     * «بتسعين ريال الساعة»: right behind the money and at the end of its part this is for each hour. With more behind it, it is when:
     * «بتسعين ريال الساعة خمسة». «اليوم» and «الليلة» are today and tonight as well, so they say nothing.
     */
    private static function perBehind(Span $here, Fact $fact): ?string
    {
        $behind = Text::tokens(mb_substr($here->line->text, $here->to, max(0, $here->sentence(PHP_INT_MAX)->to - $here->to), 'UTF-8'), $here->line->lang());

        return $here->line->lang() === 'ar' && $fact->kind === 'amount' && count($behind) === 1 ? self::WITH_THE[$behind[0]->word] ?? null : null;
    }

    /**
     * "The cleaning, the whole year, 8,000 riyals": the part right in front of the value says how often, and nothing else. "Only
     * the support is monthly, 350": or it ends with it, and the part of the value has nothing but the value. In "we meet monthly,
     * the website is 5,000" that part has a thing of its own.
     */
    private static function perInFront(Span $clause): ?string
    {
        $line = $clause->line;
        $lang = $line->lang();
        $from = $clause->sentence(PHP_INT_MAX)->from;
        $last = array_find(array_reverse(Sentences::parts($line->text)), static fn (array $part): bool => $part[1] <= $clause->from);
        $part = $last === null || $last[0] < $from ? null : new Span($line, $last[0], $last[1]);
        $pers = $part === null ? [] : self::pers($part);
        // "The hosting is not paid monthly, 4,200". The "no" that begins the part answers somebody: «نہیں ہوسٹنگ ماہانہ ہے».
        $start = $part === null ? 0 : Nearby::firstWord($part);
        $answers = Words::spans('take_back', $line->text, $lang);
        if ($part !== null && array_any(Nearby::nots($part), static fn (array $not): bool => $not[0] !== $start || ! Nearby::isInside($not[0], $not[1], $answers))) {
            return null;
        }
        // "Payment is monthly, the total is 12,000": the total is no price for each month.
        if (count(array_unique(array_column($pers, 2))) !== 1 || ! is_string($pers[0][2]) || Words::has('in_total', $clause->text(), $lang)) {
            return null;
        }
        // "350 is the price" says more than the value. Urdu ends with its "is".
        $isAlone = static fn (Span $area, array $free): bool => Nearby::isOnly(['filler', 'links', ...($lang === 'ur' ? ['is_words'] : [])], $area->text(), $lang, array_map(static fn (array $one): array => [$one[0] - $area->from, $one[1] - $area->from], $free));
        $values = array_values(array_map(static fn (Fact $fact): array => [$fact->start, $fact->end], array_filter($line->facts(), static fn (Fact $fact): bool => $clause->holds($fact->start, $fact->end) && in_array($fact->kind, ['amount', 'number'], true))));
        $isOfValue = array_all($line->facts(), static fn (Fact $fact): bool => ! $part->holds($fact->start, $fact->end) || ! in_array($fact->kind, ['amount', 'number', 'percent'], true))
            && $isAlone(new Span($line, end($pers)[1], $part->to), [])
            && $isAlone($clause, $values);

        return $isOfValue || self::isAdded($part->text(), $lang) ? $pers[0][2] : null;
    }

    /**
     * Every "per" of a part of a line. "Each" and "every" and "لكل" with a thing behind them say: for each one of it. With
     * a number behind them ("every three months") nobody can tell in one word: null.
     *
     * @return list<array{0: int, 1: int, 2: string|null}>
     */
    private static function pers(Span $area): array
    {
        $line = $area->line;
        $lang = $line->lang();
        $found = [];
        foreach ($line->facts() as $fact) {
            if ($fact->kind === 'per' && $area->holds($fact->start, $fact->end)) {
                $found[] = [$fact->start, $fact->end, (string) $fact->value];
            }
        }
        $times = array_map(static fn (Fact $fact): array => [$fact->start, $fact->end], array_filter($line->facts(), static fn (Fact $fact): bool => in_array($fact->kind, ['duration', 'day', 'month', 'date'], true)));
        foreach (self::OFTEN as $list => $per) {
            foreach (Nearby::free($list, $line) as [$from, $to]) {
                $found[] = [$from, $to, Nearby::isInside($from, $to, $times) && ! self::isHowOften($line, $from) ? '' : $per];
            }
        }
        array_push($found, ...self::ofOne($area));
        foreach (['piece' => true, 'piece_of' => false] as $list => $isWhole) {
            foreach (Nearby::free($list, $line) as [$from, $to]) {
                $found[] = [$from, $to, $isWhole && ! Nearby::isOnly(['piece_of'], mb_substr($line->text, $from, $to - $from, 'UTF-8'), $lang) ? 'piece' : self::each($area, $to)];
            }
        }
        // "Each one 500 grams", "ہر ایک پانچ سو گرام": the number behind it is for one of them, no "every two weeks".
        foreach (Nearby::free('each_one', $line) as [$from, $to]) {
            $number = array_find($line->facts(), static fn (Fact $fact): bool => $fact->start >= $to && in_array($fact->kind, ['number', 'amount'], true) && Nearby::words($line, $to, $fact->start) === 0);
            if ($number !== null) {
                array_unshift($found, [$from, $to, 'piece']);
            }
        }
        // "لليوم الواحد" is a day, "لليوم للواحد" a day for each one.
        $single = Words::spans('single', $line->text, $lang);
        $known = [];
        // Longer ones first come from the reader: in "har mahine nahi" the "har" alone is denied with them.
        $denied = array_filter($found, static fn (array $per): bool => self::isDenied($line, $per[0], $per[1]));
        foreach ($found as $per) {
            if (in_array([$per[0], $per[1]], $single, true) && array_any($found, static fn (array $other): bool => $other[1] <= $per[0] && Nearby::words($line, $other[1], $per[0]) === 0)) {
                continue;
            }
            if ($per[2] !== '' && $area->holds($per[0], $per[1]) && ! Nearby::isInside($per[0], $per[1], $denied, touching: true) && ! Nearby::isInside($per[0], $per[1], $known, touching: true)) {
                $known[] = $per;
            }
        }

        return $known;
    }

    /** "Not monthly", «مو شهرية», "monthly nahi": in Urdu the "not" stands behind it, and one in front answers somebody. */
    private static function isDenied(Line $line, int $from, int $to): bool
    {
        $isUrdu = in_array($line->lang(), ['ur', 'ur-Latn'], true);

        return array_any(Nearby::nots(new Span($line, $from, $to)), static fn (array $not): bool => $isUrdu
            ? $not[0] >= $to && Nearby::words($line, $to, $not[0]) === 0
            : $not[1] <= $from && Nearby::words($line, $not[1], $from) === 0);
    }

    /**
     * Where [$text] says that it is paid as often as [$per]: "a night", "a head", "per month".
     *
     * @return list<array{0: int, 1: int}> in characters
     */
    public static function places(string $text, string $lang, string $per): array
    {
        $pers = self::pers(new Span(new Line(ref: '', text: $text, language: $lang), 0, mb_strlen($text, 'UTF-8')));

        return array_values(array_map(static fn (array $one): array => [$one[0], $one[1]], array_filter($pers, static fn (array $one): bool => $one[2] === $per)));
    }

    /** "Three visits a year": behind a number and what it counts, "a year" says how often. */
    private static function isHowOften(Line $line, int $from): bool
    {
        $word = Nearby::wordBefore(new Span($line, 0, $from), $from);

        return $word !== null && array_any($line->facts(), static fn (Fact $fact): bool => $fact->kind === 'number' && $fact->end <= $word[0] && Nearby::words($line, $fact->end, $word[0]) === 0);
    }

    /**
     * "For one counter 85,000", "ایک کاؤنٹر کے لیے پچاسی ہزار": the price is for one of them, or for one month. And behind a sum the
     * bare name of what is weighed or counted says it: "ڈھائی سو روپے کلو".
     *
     * @return list<array{0: int, 1: int, 2: string|null}>
     */
    private static function ofOne(Span $area): array
    {
        $line = $area->line;
        $lang = $line->lang();
        $found = [];
        $behind = Words::spans('for_it', $line->text, $lang);
        foreach (Words::spans('for_one', $line->text, $lang) as [$from, $to]) {
            $thing = Nearby::wordAfter($area, $to);
            $end = $thing === null || $behind === [] ? $thing : array_find($behind, static fn (array $span): bool => $span[0] >= $thing[1] && Nearby::words($line, $thing[1], $span[0]) === 0);
            if ($end !== null && ($behind !== [] || $lang === 'en')) {
                $found[] = [$from, $end[1], self::each($area, $to)];
            }
        }
        foreach (Nearby::free('units', $line) as [$from, $to]) {
            if (array_any($line->facts(), static fn (Fact $fact): bool => $fact->kind === 'amount' && $fact->end <= $from && Nearby::words($line, $fact->end, $from) === 0)) {
                $found[] = [$from, $to, 'piece'];
            }
        }

        return $found;
    }

    /** What stands behind "every": a month, a number of months (null), any other thing ("piece"), or nothing we count (""). */
    private static function each(Span $area, int $at): ?string
    {
        $line = $area->line;
        $lang = $line->lang();
        $rest = mb_substr($line->text, $at, max(0, $area->to - $at), 'UTF-8');
        $next = Text::tokens($rest, $lang);
        if ($next === []) {
            return 'piece';
        }
        $isNumber = array_filter($line->facts(), static fn (Fact $fact): bool => $fact->start === $at + $next[0]->start && in_array($fact->kind, ['number', 'amount', 'duration', 'percent'], true) && $fact->value !== 1) !== [];
        if ($isNumber || Text::startsWithDigit($next[0]->word) || Words::startsWith('part_of_year', $rest, $lang)) {
            return null;
        }
        // "كل الموقع" is the whole website.
        if ($lang === 'ar' && str_starts_with($next[0]->word, 'ال')) {
            return '';
        }

        return Book::for($lang)->at('duration', $next, 0)[0] ?? 'piece';
    }

    /** "Plus VAT", "with VAT", "no VAT" (null). A tax word that does not say which one leaves the price open. */
    public static function tax(Span $sentence): string|Refusal|null
    {
        $text = $sentence->text();
        $lang = $sentence->line->lang();
        $tax = Words::spans('tax', $text, $lang);
        if ($tax === [] || Words::has('tax_none', $text, $lang)) {
            return null;
        }
        [$from, $to] = [$tax[0][0], end($tax)[1]];
        $near = mb_substr($text, max(0, $from - 24), $to - max(0, $from - 24) + 16, 'UTF-8');
        $without = Words::has('tax_without', $near, $lang) || preg_match('/\+\s*(?:\p{Nd}+\s*[%٪]\s*)?\p{L}/u', $near) === 1;
        $with = ! $without && Words::has('tax_with', $near, $lang);

        return $without ? 'plus' : ($with ? 'included' : Refusal::Doubt);
    }

    /** The sentence behind the price in the same line, when it says nothing but what belongs to it. */
    public static function nextSentence(Span $sentence): ?Span
    {
        $line = $sentence->line;
        $rest = mb_substr($line->text, $sentence->to, null, 'UTF-8');
        $from = $sentence->to + mb_strlen($rest, 'UTF-8') - mb_strlen(ltrim($rest), 'UTF-8');
        if (trim($rest) === '') {
            return null;
        }
        $next = (new Span($line, $from, $from))->sentence(PHP_INT_MAX);

        return self::isAdded($next->text(), $line->lang()) ? $next : null;
    }

    /** The words say how often or which tax, and nothing else: "Per month.", "That is plus VAT." */
    public static function isAdded(string $text, string $lang): bool
    {
        $line = new Span(new Line(ref: '', text: $text, language: $lang), 0, mb_strlen($text, 'UTF-8'));
        $pers = self::pers($line);
        if ($pers === [] && ! Words::has('tax', $text, $lang)) {
            return false;
        }
        $free = array_map(static fn (array $per): array => [$per[0], $per[1]], $pers);
        foreach (KeyFacts::read($text, $lang) as $fact) {
            if (in_array($fact->kind, ['duration', 'not', 'per'], true)) {
                $free[] = [$fact->start, $fact->end];
            } elseif ($fact->kind === 'amount') {
                return false;
            }
        }
        // "For every piece", "every month upfront"; but «كل شهر نتقابل», "every month support" tells what happens then.
        $happens = [...Words::spans('each_time', $text, $lang), ...Words::spans('own_thing', $text, $lang)];
        $behind = array_filter(array_map(static fn (array $per): ?array => Nearby::wordAfter($line, $per[1]), $pers), static fn (?array $word): bool => $word === null || ! Nearby::isInside($word[0], $word[1], $happens));
        array_push($free, ...array_filter($behind));

        return Nearby::isOnly([...self::SMALL, ...self::HOW_OFTEN], $text, $lang, $free);
    }

    /**
     * The value with what the same side says about it in the next lines, before anybody talks about something else.
     *
     * @param  list<Line>  $lines
     */
    public static function withNextLines(Value $value, Line $said, array $lines): Value|Refusal
    {
        if ($said->side === null || $said->written || ! in_array($value->fact?->kind, ['amount', 'number'], true)) {
            return $value;
        }
        $at = (int) array_search($said, $lines, true);
        for ($i = $at + 1; $i <= $at + self::LINES && isset($lines[$i]); $i++) {
            $line = $lines[$i];
            if ($line->side === $said->side && self::isAdded($line->text, $line->lang())) {
                $value = self::with($value, new Span($line, 0, mb_strlen($line->text, 'UTF-8')));
                if ($value instanceof Refusal) {
                    return $value;
                }
            } elseif (! Nearby::isOnly(['filler', 'tags', 'thanks'], $line->text, $line->lang(), Answers::yes($line->text, $line->lang()))) {
                break;
            }
        }

        return $value;
    }

    /** What a short sentence behind the price adds to it. */
    public static function with(Value $value, Span $words): Value|Refusal
    {
        $pers = array_values(array_unique(array_column(self::pers($words), 2)));
        $tax = self::tax($words);
        if (count($pers) > 1 || $pers === [null] || $tax instanceof Refusal || ($pers !== [] && $value->per !== null && $value->per !== $pers[0])) {
            return Refusal::Doubt;
        }

        return new Value($value->kind, $value->value, $value->fact, $value->per ?? $pers[0] ?? null, $value->soft, $value->tax ?? $tax, $value->time, $value->check);
    }
}

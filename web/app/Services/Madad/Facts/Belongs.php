<?php

declare(strict_types=1);

namespace App\Services\Madad\Facts;

use App\Services\Madad\KeyFacts\Book;
use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\KeyFacts;
use App\Services\Madad\KeyFacts\Reader;
use App\Services\Madad\KeyFacts\Text;

/**
 * What belongs to a price without being a part of the number: "per month", "per piece", "plus VAT". People say it in the
 * same sentence or right behind it: "Hosting is 300 riyals. Every month."
 */
final class Belongs
{
    /** Right behind a week or a month: the first, the fifth, the last one. */
    private const RANK = '/^\s+ال(?:[أا]ول[ىي]?|ثاني|ثالث|رابع|خامس|سادس|سابع|ثامن|تاسع|عاشر|[أا]خير)ة?(?!\p{L})/u';

    /** A weekday behind a word, with and without its ال. */
    private const WEEKDAY = '/^\s+(?:ال)?(?:[أا]حد|[إا]ثنين|ثلاثاء?|[أا]ربعاء?|خميس|جمع[ةه]|سبت)(?!\p{L})/u';

    /** Words that say how often, for the reader's own words see KeyFacts ("per month", "ماہانہ"). */
    private const OFTEN = ['per_month' => 'month', 'per_year' => 'year', 'per_week' => 'week', 'per_day' => 'day', 'per_hour' => 'hour'];

    /** The same with "the", as the number reader writes them. */
    private const WITH_THE = ['الساعه' => 'hour', 'الاسبوع' => 'week', 'الشهر' => 'month', 'السنه' => 'year'];

    /** "The night" and "the day", or tonight and today. */
    private const NIGHT = ['الليله', 'اليوم'];

    /** The lists of these words. */
    public const HOW_OFTEN = ['per_month', 'per_year', 'per_week', 'per_day', 'per_hour'];

    /** A sentence with nothing in it but this says it about the price before it. */
    private const SMALL = ['filler', 'links', 'with_yes', 'yes_weak', 'fee', 'ends_offer', 'tax', 'tax_with', 'tax_without', 'tax_none'];

    /** So many lines behind a price can still say what belongs to it. */
    private const LINES = 3;

    /**
     * It belongs to the number right before it, whatever else is named; else to the only number in the same part of the
     * sentence. "Seventy riyals, every month" says nothing sure of the seventy: the price stays without it, and the page after a call asks.
     *
     * @param  list<Line>  $before  what was said before this line
     */
    public static function per(Span $here, Fact $fact, string $kind = 'price', array $before = []): string|Refusal|null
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
        if (self::isOneDayOfTwoPrices($here, $fact, in_array('day', $all, true))) {
            return Refusal::Doubt;
        }
        if ($all === [] || in_array(null, $all, true)) {
            $per = $all === [] ? ($kind === 'price' ? self::perBehind($here, $fact, $before) : null) ?? self::perInFront($clause) : Refusal::Doubt;

            // "Each day, 50 dollars, 500 in all": the day in front of the part is as open as the one within it.
            return $per === 'day' && self::isOneDayOfTwoPrices($here, $fact, true) ? Refusal::Doubt : $per;
        }

        return count(array_unique($all)) === 1 && ($mine !== [] || count($numbers) === 1) ? $all[0] : Refusal::Doubt;
    }

    /**
     * Two prices in the sentence and only one "a day", «المجموع 500 ريال وكل يوم 50 ريال»: whose it is nobody can tell. So neither the price that it
     * belongs to ([$isADay]) nor the one right behind it is sure. Both may have lost their coin: «المجموع 500 وكل يوم 50». Only a number that
     * counts something is no price: «ندفع 500 ريال كل يوم، 25 عامل».
     */
    private static function isOneDayOfTwoPrices(Span $here, Fact $fact, bool $isADay): bool
    {
        $line = $here->line;
        $sentence = $here->sentence(PHP_INT_MAX);
        $days = array_values(array_filter(self::pers($sentence), static fn (array $per): bool => $per[2] === 'day'));
        if (count($days) !== 1) {
            return false;
        }
        if (! $isADay && ($fact->start < $days[0][1] || Nearby::words($line, $days[0][1], $fact->start) > 0)) {
            return false;
        }
        $reader = new Reader($line->text, $line->lang());

        return array_any($line->facts(), static fn (Fact $f): bool => $f->start !== $fact->start && $sentence->holds($f->start, $f->end)
            && ($f->kind === 'amount' || ($f->kind === 'number' && ! $reader->counts($f))));
    }

    /**
     * «بتسعين ريال الساعة»: right behind the money and at the end of its part this is for each hour. With more behind it, it is when:
     * «بتسعين ريال الساعة خمسة». «اليوم» and «الليلة» are today and tonight as well, so they say it only when nights or days are
     * counted: «ليلتين بتسعين الليلة», or "how much is the night?" right before it. Then it is asked: it can be tonight all the same.
     * Only behind a price: an instalment of a thousand «الشهر» may be the one of this month.
     *
     * @param  list<Line>  $before
     */
    private static function perBehind(Span $here, Fact $fact, array $before): string|Refusal|null
    {
        if ($here->line->lang() !== 'ar') {
            return null;
        }
        $behind = Text::tokens(mb_substr($here->line->text, $here->to, max(0, $here->sentence(PHP_INT_MAX)->to - $here->to), 'UTF-8'), $here->line->lang());

        if (count($behind) === 2 && $behind[0]->word === 'ال' && $behind[1]->latin && $fact->kind === 'amount') {
            return self::isEach($behind[1]->word) ? Refusal::Doubt : null;
        }
        if (count($behind) !== 1) {
            return null;
        }
        if (in_array($behind[0]->word, self::NIGHT, true)) {
            $last = end($before);
            $asked = $last !== false && $last->side !== $here->line->side && Words::has('how_much', $last->text, 'ar') ? array_column(Text::tokens($last->text, 'ar'), 'word') : [];

            // «بكم الليلة؟» asks for the night. «بكم الطماطم اليوم؟» asks what they cost today.
            return ($behind[0]->word === self::NIGHT[0] && self::isHowMuch($asked, $behind[0]->word)) || Words::has('nights', mb_substr($here->line->text, $here->clause()->from, $here->from - $here->clause()->from, 'UTF-8'), 'ar') ? Refusal::Doubt : null;
        }

        return $fact->kind === 'amount' ? self::WITH_THE[$behind[0]->word] ?? null : null;
    }

    /** @param  list<string>  $asked  the words of the question */
    private static function isHowMuch(array $asked, string $thing): bool
    {
        return array_any($asked, static fn (string $word, int $n): bool => $word === $thing && Words::has('how_much', $asked[$n - 1] ?? '', 'ar'));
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
     * a number behind them ("every three months") nobody can tell in one word: null. Nor behind a ڈیلے, "daily" or "delay".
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
                $found[] = [$fact->start, $fact->end, $fact->late ? null : (string) $fact->value];
            }
        }
        $times = array_map(static fn (Fact $fact): array => [$fact->start, $fact->end], array_filter($line->facts(), static fn (Fact $fact): bool => in_array($fact->kind, ['duration', 'day', 'month', 'date'], true)));
        foreach (self::OFTEN as $list => $per) {
            foreach (Nearby::free($list, $line) as [$from, $to]) {
                $found[] = [$from, $to, Nearby::isInside($from, $to, $times) && ! self::isHowOften($line, $from) ? '' : $per];
            }
        }
        array_push($found, ...self::ofOne($area), ...self::byName($line));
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
            // «في الأسبوع الخامس» is one week, not each week: what else it says of the price nobody can tell.
            if ($lang === 'ar' && preg_match(self::RANK, mb_substr($line->text, $per[1], null, 'UTF-8')) === 1) {
                $per[2] = null;
            }
            if ($per[2] !== '' && (self::isAsked($line, $per) || ($lang === 'ar' && self::isThatDay($line, $per)))) {
                $per[2] = null;
            }
            if ($per[2] !== '' && $area->holds($per[0], $per[1]) && ! Nearby::isInside($per[0], $per[1], $denied, touching: true) && ! Nearby::isInside($per[0], $per[1], $known, touching: true)) {
                $known[] = $per;
            }
        }

        return $known;
    }

    /**
     * The number reader asks about it: «في اليوم 25» is that day or a price a day, «الواحد والعشرين ألف» is 21,000, or each one and 20,000. What it
     * says of the price nobody can tell.
     *
     * @param  array{0: int, 1: int, 2: string|null}  $per
     */
    private static function isAsked(Line $line, array $per): bool
    {
        [$from, $to, $what] = $per;
        $behind = $what === 'piece' && preg_match('/^(?:\s+الواحد[ةه]?)?\s*و\s*/u', mb_substr($line->text, $to, null, 'UTF-8'), $and) === 1 ? $to + mb_strlen($and[0], 'UTF-8') : null;

        return array_any($line->facts(), static fn (Fact $fact): bool => $fact->odd && (in_array($fact->kind, ['per', 'day'], true)
            ? $fact->start < $to && $fact->end > $from
            : $behind !== null && $fact->start >= $to && $fact->start <= $behind));
    }

    /**
     * «كل يوم جمعة» is every Friday and «كل يوم 25» every 25th, and no price a day.
     *
     * @param  array{0: int, 1: int, 2: string|null}  $per
     */
    private static function isThatDay(Line $line, array $per): bool
    {
        [$from, $to] = $per;
        if (preg_match('/كل\s+يوم$/u', mb_substr($line->text, $from, $to - $from, 'UTF-8')) !== 1) {
            return false;
        }

        return preg_match(self::WEEKDAY, mb_substr($line->text, $to, null, 'UTF-8')) === 1
            || array_any($line->facts(), static fn (Fact $fact): bool => $fact->kind === 'date' && $fact->start >= $from && $fact->end > $to
                && ($fact->start < $to || trim(mb_substr($line->text, $to, $fact->start - $to, 'UTF-8')) === ''));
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
     * "two hundred درهم للـ piece", «الشهر بثمانمية درهم», «ایک page کے دو سو روپے»: the name of a month or a piece beside the price can
     * say "each", or it is this one: «للـ month هذا». So the price is asked. «الـ design بألف» is the price of this design.
     *
     * @return list<array{int, int, null}>
     */
    private static function byName(Line $line): array
    {
        $lang = $line->lang();
        if (! in_array($lang, ['ar', 'ur'], true)) {
            return [];
        }
        $sums = array_filter($line->facts(), static fn (Fact $fact): bool => $fact->kind === 'amount');
        $starts = array_column(Sentences::parts($line->text), 0);
        $tokens = Text::tokens($line->text, $lang);
        $isTouching = static fn (int $from, int $to): bool => $from <= $to && preg_match('/^[\s\x{640}]*$/u', mb_substr($line->text, $from, $to - $from, 'UTF-8')) === 1;
        $found = [];
        foreach ($tokens as $n => $token) {
            $front = $tokens[$n - 1] ?? null;
            $next = $tokens[$n + 1] ?? null;
            $isJoined = $lang === 'ar' && $token->latin && $front !== null && $isTouching($front->end, $token->start);
            $isEach = $token->latin && self::isEach($token->word);
            $isMonth = $token->word === 'الشهر' || ($isJoined && $front->word === 'ال' && self::isEach($token->word, self::HOW_OFTEN));
            if ($isJoined && $front->word === 'لل' && $isEach) {
                $found[] = [$front->start, $token->end, null];
            } elseif ($lang === 'ar' && $isMonth) {
                // It begins what is said: «أول الشهر بثمانمية» is a day to pay.
                $from = $token->latin ? $front->start : $token->start;
                $isFirst = array_any($starts, static fn (int $start): bool => $isTouching($start, $from));
                $sum = array_find($sums, static fn (Fact $sum): bool => (mb_substr($sum->text, 0, 1, 'UTF-8') === 'ب' && $isTouching($token->end, $sum->start))
                    || ($next?->word === 'ب' && $isTouching($token->end, $next->start) && $isTouching($next->end, $sum->start)));
                if ($isFirst && $sum !== null) {
                    $found[] = [$from, $token->end, null];
                }
            } elseif ($lang === 'ur' && $isEach && $front !== null && Words::spans('for_one', $front->text, $lang) !== [] && in_array($next?->text, ['کا', 'کی', 'کے'], true)
                && array_any($sums, static fn (Fact $sum): bool => $isTouching($next->end, $sum->start))) {
                $found[] = [$front->start, $token->end, null];
            }
        }

        return $found;
    }

    /**
     * It is the English name of a time or a piece: the lists know the whole of it with "per" in front.
     *
     * @param  list<string>  $lists
     */
    private static function isEach(string $noun, array $lists = [...self::HOW_OFTEN, 'piece']): bool
    {
        return array_any($lists, static fn (string $list): bool => Words::spans($list, "per {$noun}", 'en') === [[0, mb_strlen("per {$noun}", 'UTF-8')]]);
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
        // "Seventy riyals a lamp", "a gift", "a full day", "a dozen": nobody can tell whether that counts, so it is asked.
        foreach ($lang === 'en' ? $line->facts() : [] as $fact) {
            $rest = mb_substr($line->text, $fact->end, max(0, $area->to - $fact->end), 'UTF-8');
            if (in_array($fact->kind, ['amount', 'number'], true) && $area->holds($fact->start, $fact->end) && preg_match('/^\s+an?\s+(?=\p{L})/ui', $rest, $article) === 1) {
                $noun = $fact->end + mb_strlen($article[0], 'UTF-8');
                $end = Nearby::wordAfter($area, $noun)[1] ?? $noun;
                $next = Nearby::wordAfter($area, $end);
                $timeAt = static fn (?int $at): ?string => $at === null ? null : Book::for($lang)->at('duration', Text::tokens(mb_substr($line->text, $at, max(0, $area->to - $at), 'UTF-8'), $lang), 0)[0] ?? null;
                $known = Words::known($line->text, $lang);
                // "A full day", but not "a very good price".
                $isTime = $timeAt($noun) === null && $next !== null && Nearby::words($line, $end, $next[0]) === 0 && $timeAt($next[0]) !== null;
                $isNumber = array_any($line->facts(), static fn (Fact $one): bool => $one->kind === 'number' && $one->start <= $noun && $one->end > $noun);
                $isWhole = $timeAt($noun) !== null || $isNumber || (! Nearby::isInside($noun, $end, $known) && ($next === null || Nearby::isInside($next[0], $next[1], $known)));
                if ($isTime || ($isWhole && ! array_any([$noun, $next[0] ?? $noun], static fn (int $at): bool => Words::startsWith('no_piece', mb_substr($line->text, $at, null, 'UTF-8'), $lang)))) {
                    $found[] = [$noun - mb_strlen(ltrim($article[0]), 'UTF-8'), $isTime ? $next[1] : $end, null];
                }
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
        // "Every extra hour" is an hour.
        $extra = array_find(Words::spans('one_more', $rest, $lang), static fn (array $span): bool => trim(mb_substr($rest, 0, $span[0], 'UTF-8')) === '');
        if ($extra !== null) {
            return self::each($area, $at + $extra[1]);
        }
        $next = Text::tokens($rest, $lang);
        if ($next === []) {
            return 'piece';
        }
        $isNumber = array_filter($line->facts(), static fn (Fact $fact): bool => $fact->start <= $at + $next[0]->start && $fact->end > $at + $next[0]->start && in_array($fact->kind, ['number', 'amount', 'duration', 'percent'], true) && $fact->value !== 1) !== [];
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
            } elseif ($fact->kind === 'amount' || (in_array($fact->kind, ['number', 'percent'], true) && ! Nearby::isInside($fact->start, $fact->end, $free, touching: true))) {
                // "Monthly seventy" is the next price.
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

        return new Value($value->kind, $value->value, $value->fact, $value->per ?? $pers[0] ?? null, $value->soft, $value->tax ?? $tax, $value->time, $value->check, $value->half);
    }
}

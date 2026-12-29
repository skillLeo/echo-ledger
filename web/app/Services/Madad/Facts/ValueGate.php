<?php

declare(strict_types=1);

namespace App\Services\Madad\Facts;

use App\Services\Madad\KeyFacts\Doubt;
use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\KeyFacts;
use App\Services\Madad\KeyFacts\Reader;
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
        'payment' => [['amount'], ['percent'], ['duration'], ['number'], ['date'], ['weekday'], ['day']],
        'date' => [['date'], ['day'], ['weekday'], ['month'], ['duration'], ['time']],
        'quantity' => [['number'], ['duration'], ['percent']],
    ];

    private const NUMBERS = ['amount', 'number', 'percent', 'duration', 'date', 'time', 'code'];

    private const MONEY = ['price', 'payment'];

    /** "Less", "off", "more" change a sum, not how many instalments there are. */
    private const SUMS = ['amount', 'percent', 'number'];

    private const DAYS = ['date', 'day', 'weekday', 'month', 'time'];

    /**
     * Words that take a value back: [list of words.json, where it stands, what it does, for which kinds of fact, for which
     * kinds of value]. Where: in the sentence, in the part between two commas, in that part before the value with no other
     * number in between, or right at the value with at most so many words before and after it. A phrase of the list
     * `harmless` counts for nothing ("if you please", "I was thinking").
     *
     * @var list<array{string, string|array{int|null, int|null}, Refusal, list<string>|null, list<string>|null}>
     */
    private const AGAINST = [
        ['condition', 'sentence', Refusal::Condition, null, null],
        ['elsewhere', 'sentence', Refusal::Use, null, null],
        ['usual', 'before', Refusal::Use, ['price', 'payment', 'quantity', 'date'], null],
        ['past', 'clause', Refusal::Use, null, null],
        ['no_longer', 'clause', Refusal::Use, null, null],
        ['has_done', 'clause', Refusal::Use, null, null],
        ['he_sells', 'clause', Refusal::Use, self::MONEY, null],
        ['jokes', 'sentence', Refusal::Use, self::MONEY, null],
        ['out_of_hand', 'sentence', Refusal::Doubt, ['date', 'promise'], null],
        ['until_then', 'clause', Refusal::Use, ['price'], null],
        ['later', 'clause', Refusal::Use, self::MONEY, null],
        ['maybe', 'clause', Refusal::Doubt, null, null],
        ['rejected', 'clause', Refusal::Not, null, null],
        ['part', 'clause', Refusal::Use, ['price'], null],
        ['no_price', 'clause', Refusal::Use, self::MONEY, null],
        ['id_before', [0, null], Refusal::Bare, null, ['number']],
        ['few', [0, null], Refusal::Range, null, null],
        ['limit_before', [1, null], Refusal::Range, ['price', 'payment', 'quantity'], null],
        ['limit_after', [null, 0], Refusal::Range, ['price', 'payment', 'quantity'], null],
        ['limit_in_clause', 'clause', Refusal::Range, ['price', 'payment', 'quantity'], null],
        ['change', [1, 1], Refusal::Use, self::MONEY, self::SUMS],
        ['change_in_clause', 'clause', Refusal::Use, self::MONEY, self::SUMS],
        ['tax', 'clause', Refusal::Use, self::MONEY, ['percent']],
        ['counts', 'clause', Refusal::Bare, self::MONEY, ['number']],
        ['fraction', [1, null], Refusal::Use, null, [...self::SUMS, 'duration']],
        ['instead_before', [1, null], Refusal::Use, null, null],
        ['instead_after', [null, 0], Refusal::Use, null, null],
        ['day_before', [1, null], Refusal::Range, null, self::DAYS],
        ['day_after', [null, 0], Refusal::Range, null, self::DAYS],
        ['next', [1, 1], Refusal::Doubt, null, self::DAYS],
        ['except', [1, null], Refusal::Not, null, self::DAYS],
        ['ago_before', [0, null], Refusal::Use, null, ['duration']],
        ['ago_after', [null, 0], Refusal::Use, null, ['duration']],
    ];

    /**
     * Urdu has one word for the day before and the day after: the verb tells which one. "Parson" is one day further. A day
     * that is over is nobody's date.
     */
    private const DAY_BY_VERB = [
        'kal' => ['tomorrow' => 'tomorrow'],
        'parson' => ['tomorrow' => 'day after tomorrow'],
    ];

    /**
     * Words that leave open who or where somebody is: "we used to be in Riyadh". A condition is told with "when" and "if", so
     * only what is said about others is none.
     */
    private const NO_WORDS = [
        ['elsewhere', 'sentence', Refusal::Use, ['person', 'place', 'condition']],
        ['past', 'clause', Refusal::Use, ['person', 'place']],
        ['no_longer', 'clause', Refusal::Use, ['person', 'place']],
        ['maybe', 'clause', Refusal::Doubt, ['person', 'place']],
        ['rejected', 'clause', Refusal::Not, ['place']],
    ];

    /** Words that make a sentence no promise. */
    private const NO_PROMISE = [
        ['condition', 'sentence', Refusal::Condition],
        ['elsewhere', 'sentence', Refusal::Use],
        ['past', 'clause', Refusal::Use],
        ['has_done', 'clause', Refusal::Use],
        ['maybe', 'clause', Refusal::Doubt],
        ['wished', 'clause', Refusal::Doubt],
        ['left_undone', 'clause', Refusal::Not],
        ['out_of_hand', 'sentence', Refusal::Doubt],
        ['rejected', 'clause', Refusal::Not],
    ];

    /** Money with three places after the point: "2.500" is two and a half there. */
    private const THREE_PLACES = ['KWD', 'BHD', 'OMR', 'JOD', 'TND'];

    /**
     * @param  list<string>  $topicWords  what the source calls the topic: "included" says something only about what it names
     * @param  bool  $answered  the other side's yes is there, so the offer may be a question
     * @param  Carbon|null  $on  the day it was said, to compare a weekday with its date
     * @param  Fact|null  $short  the whole price, where the quote says only "twenty-five" for it
     * @param  list<Line>  $before  what was said before this line
     * @param  bool  $agreed  a clear yes is there that is for this day: then it is a day of the deal, whatever it is for, and an "if"
     *                        was only how it was proposed
     * @return Value|Refusal|null null: the kind has no value of its own (a person, a place, a condition)
     */
    public static function find(Span $quote, string $kind, array $topicWords = [], bool $answered = false, ?Carbon $on = null, ?Fact $short = null, array $before = [], bool $agreed = false): Value|Refusal|null
    {
        if (! $answered && (self::isAsked($quote) || (isset(self::WANTED[$kind]) && Nearby::asks($quote)))) {
            return Refusal::Question;
        }
        if ($kind === 'scope') {
            return ScopeGate::find($quote, $topicWords, $answered);
        }
        if (! isset(self::WANTED[$kind])) {
            return $kind === 'promise' ? self::promise($quote, $answered, $on) : self::words($quote, $kind);
        }
        $quote = self::withMore($quote, $kind, $before, $on);
        $fact = $short ?? self::only($quote, self::WANTED[$kind], $on);
        if ($fact instanceof Refusal) {
            return $fact;
        }
        $here = self::withWeekday($quote->line, $fact);
        $agreed = $agreed && $kind === 'date' && in_array($fact->kind, self::DAYS, true) && ! Days::isNone($here);
        $begins = $kind === 'date' && in_array($fact->kind, self::DAYS, true) && (Days::begins($here, $before) || ($agreed && Days::isFrom($here)));
        $value = self::around($quote, self::asInstalments($fact, $kind, $quote->line), $kind, $topicWords, $begins, $before, $agreed);
        $isUsed = match (true) {
            $value instanceof Refusal, $agreed => true,
            $kind === 'date' => $begins || Days::counts($here, $fact, $topicWords) || Days::goesOn($here) || ($fact->kind === 'duration' && Days::lasts($here))
                || array_any(OtherValues::before($quote->line, $fact), static fn (Fact $first): bool => Days::counts(self::withWeekday($quote->line, $first), $first, $topicWords)),
            $kind === 'payment' && in_array($fact->kind, self::DAYS, true) => Days::isPaidOn($here, $before),
            // "It takes half an hour to pay": so long the paying takes, it is no time to pay in.
            $kind === 'payment' && $value->kind === 'duration' && $value->fact?->unit !== 'installment' => ! Days::lasts($here),
            default => true,
        };

        return $isUsed ? $value : Refusal::Use;
    }

    /** "Thursday the seventeenth" is one day: what stands before or behind it stands beside both words. */
    private static function withWeekday(Line $line, Fact $fact): Span
    {
        $from = $fact->start;
        foreach ($fact->kind === 'date' ? $line->facts() : [] as $other) {
            $between = mb_substr($line->text, $other->end, max(0, $fact->start - $other->end), 'UTF-8');
            $isBeside = $other->end <= $fact->start && preg_match('/[.?!؟۔]/u', $between) !== 1 && Nearby::isOnly(['before_rank'], $between, $line->lang());
            $from = $other->kind === 'weekday' && $isBeside ? $other->start : $from;
        }

        return new Span($line, $from, $fact->end);
    }

    /**
     * The quote in a line that knows the numbers and days its reader leaves out, each only for the kind of fact it can be.
     *
     * @param  list<Line>  $before
     */
    public static function withMore(Span $quote, string $kind, array $before, ?Carbon $on): Span
    {
        $line = $quote->line;
        $full = match ($kind) {
            'quantity' => $line->with(MoreNumbers::ofQuantity($line)),
            'payment' => $line->with(MoreDays::of($line, $before, $on, MoreNumbers::ofPayment($line, $before))),
            'date' => $line->with(MoreDays::of($line, $before, $on, MoreNumbers::add($line->facts(), MoreDays::lengths($line)))),
            default => $line,
        };

        return new Span($full, $quote->from, $quote->to);
    }

    /** Whether what is claimed of this kind is a value: a condition or a promise has none. */
    public static function isValue(string $kind): bool
    {
        return isset(self::WANTED[$kind]);
    }

    /**
     * Where the values stand that a claim of this kind with this quote can mean, and where the others of their kind stand in
     * its line. Both are empty for a kind that has no value of its own.
     *
     * @return array{0: list<array{0: int, 1: int}>, 1: list<array{0: int, 1: int}>} in characters
     */
    public static function places(Span $quote, string $kind): array
    {
        $line = isset(self::WANTED[$kind]) ? self::withMore($quote, $kind, [], null)->line : $quote->line;
        foreach (self::WANTED[$kind] ?? [] as $kinds) {
            $found = array_filter($line->facts(), static fn (Fact $fact): bool => in_array($fact->kind, $kinds, true) && $quote->holds($fact->start, $fact->end));
            if ($found === []) {
                continue;
            }
            $isMoney = in_array($kind, self::MONEY, true);
            $isOther = static fn (Fact $fact): bool => ! $quote->holds($fact->start, $fact->end) && match ($fact->kind) {
                // "Ten pages for 5,000": how many there are is no other price.
                'number' => $isMoney ? self::isSum($fact->value) : in_array('number', $kinds, true),
                // "5,000 for the website and the app 3,000 riyals": only one of two prices says its currency.
                'amount' => $isMoney || in_array('amount', $kinds, true),
                default => in_array($fact->kind, $kinds, true),
            };
            $places = static fn (array $facts): array => array_values(array_map(static fn (Fact $fact): array => [$fact->start, $fact->end], $facts));

            return [$places($found), $places(array_filter($line->facts(), $isOther))];
        }

        return [[], []];
    }

    /**
     * The sentence ends with a question mark, and the question is about this. "It is 5,000 riyals, shall I send you the
     * offer?" asks about the offer: the price stands.
     */
    private static function isAsked(Span $quote): bool
    {
        if (! $quote->isAsked()) {
            return false;
        }
        $line = $quote->line;
        $end = $quote->sentence(PHP_INT_MAX)->to;
        $last = (new Span($line, $end - 1, $end - 1))->clause();
        $holds = static fn (Fact $fact): bool => $last->holds($fact->start, $fact->end) && in_array($fact->kind, self::NUMBERS, true);

        return $last->from <= $quote->to || array_filter($line->facts(), $holds) !== []
            || array_filter(Nearby::free('asks_else', $line), static fn (array $span): bool => $last->holds($span[0], $span[1])) === [];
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
            // "3 فبراير" out of "يوم 3 فبراير": only the word "day" is left out.
            $isWhole = in_array($fact->kind, self::DAYS, true) && $quote->touches($fact->start, $fact->end)
                && Nearby::isOnly(['day_word'], mb_substr($quote->line->text, $fact->start, max(0, $quote->from - $fact->start), 'UTF-8'), $quote->line->lang()) && $fact->end <= $quote->to;
            if ($isWhole || $quote->holds($fact->start, $fact->end)) {
                $inside[$fact->kind][] = $fact;
            } elseif ($quote->touches($fact->start, $fact->end) && in_array($fact->kind, [...self::NUMBERS, 'month', 'weekday'], true)) {
                return Refusal::Cut;
            }
        }
        if ($groups === self::WANTED['quantity']) {
            $inside['duration'] = array_filter($inside['duration'] ?? [], static fn (Fact $fact): bool => ! self::isEach($fact, $quote));
        }
        foreach ($groups as $kinds) {
            $found = array_merge(...array_map(static fn (string $kind): array => $inside[$kind] ?? [], $kinds));
            if ($found === []) {
                continue;
            }
            // "A thousand cards for four thousand five hundred": the price is the one with nothing counted behind it.
            $prices = $kinds === ['number'] && $groups === self::WANTED['price'] ? array_values(array_filter($found, static fn (Fact $fact): bool => ! self::isBare(new Span($quote->line, $fact->start, $fact->end), $fact))) : [];
            $found = $prices === [] ? $found : $prices;
            foreach ($found as $other) {
                if (! KeyFacts::same($found[0], $other)) {
                    return Refusal::Many;
                }
            }
            if ($kinds === ['date'] && isset($inside['weekday']) && ! self::isThatDay($found[0], $inside['weekday'], $on)) {
                return Refusal::Doubt;
            }

            return self::isTorn($found[0], $quote->line) ? Refusal::Cut : self::sure($found[0], $quote->line);
        }

        return Refusal::NoValue;
    }

    /** "One video a week", "once a month": the week says how often, and it is not how long. */
    private static function isEach(Fact $fact, Span $quote): bool
    {
        $ones = array_merge(...array_map(static fn (string $list): array => Nearby::free($list, $quote->line), OnlyWords::ONE));

        return $fact->soft && $fact->value === 1 && array_any($ones, static fn (array $one): bool => $quote->holds($one[0], $one[1]) && ! ($one[0] < $fact->end && $one[1] > $fact->start));
    }

    /**
     * "تمن تلاف" is eight thousand, but the reader takes "تمن" for "price" and gives one thousand: "thousands" never begins a
     * number. And people write the "half" of "saadhay chaar hazaar" in more ways than the reader knows: left out, it is 4,000.
     */
    private static function isTorn(Fact $fact, Line $line): bool
    {
        if (! in_array($fact->kind, ['amount', 'number', 'duration'], true)) {
            return false;
        }
        $before = Nearby::wordBefore(new Span($line, 0, mb_strlen($line->text, 'UTF-8')), $fact->start);

        return Words::startsWith('thousands', $fact->text, $line->lang()) || ($before !== null && Words::startsWith('half_before', mb_substr($line->text, $before[0], $before[1] - $before[0], 'UTF-8'), $line->lang()));
    }

    /** "Three lakh five" can be 305,000 or 350,000; "three lakh five thousand" and "three lakh seventy" say one sum. */
    private static function isTwoSums(Fact $fact, string $lang): bool
    {
        if (! in_array($fact->kind, ['amount', 'number'], true) || ! is_int($fact->value) || $fact->value < 100_000 || preg_match('/\p{Nd}/u', $fact->text) === 1) {
            return false;
        }
        $reader = new Reader($fact->text, $lang);
        for ($n = count($reader->toks) - 1; $n > 0 && $reader->number($n) === null; $n--);

        return $n > 0 && $reader->number($n)['value'] < 10;
    }

    /** "Three payments", "تین قسطیں": for a payment the number says in how many parts it is paid. */
    private static function asInstalments(Fact $fact, string $kind, Line $line): Fact
    {
        $isParts = $kind === 'payment' && $fact->kind === 'number' && is_int($fact->value) && Words::startsWith('instalments', mb_substr($line->text, $fact->end, null, 'UTF-8'), $line->lang());

        return $isParts ? new Fact('duration', $fact->value, 'installment', $fact->text, $fact->start, $fact->end) : $fact;
    }

    /** The fact itself when its words have one meaning only, or when code can tell which one is meant. */
    private static function sure(Fact $fact, Line $line): Fact|Refusal
    {
        if ($fact->maybe) {
            return Refusal::Range;
        }
        // Words nobody can read as a number, a number written as nobody says it, or one that was heard and may be another: "this one fifty".
        $isNumber = in_array($fact->kind, ['amount', 'number', 'percent', 'duration'], true);
        if (($isNumber && (! is_numeric($fact->value) || $fact->value <= 0)) || $fact->odd || ($fact->late && ! $line->written)) {
            return Refusal::Cut;
        }
        if ($fact->withOne !== null || self::isTwoSums($fact, $line->lang())) {
            return Refusal::Doubt;
        }
        if ($fact->kind === 'date' && self::isWeekday($fact, $line->lang())) {
            return Refusal::Doubt;
        }
        // "The 100th customer", "on the 45th floor": the reader takes it for a day, and no month has one.
        if ($fact->kind === 'date' && ((int) $fact->value < 1 || (int) $fact->value > 31)) {
            return Refusal::NoValue;
        }
        if ($fact->twoMeanings !== []) {
            $day = $fact->kind === 'day' ? self::DAY_BY_VERB[$fact->value][KeyFacts::whichDay($line->text, $line->lang()) ?? ''] ?? null : null;

            return $day === null ? Refusal::Doubt : new Fact($fact->kind, $day, $fact->unit, $fact->text, $fact->start, $fact->end);
        }
        if ($fact->also === []) {
            return $fact;
        }
        // "At six forty five" for a day, or 645 of something: it is asked, and its words alone say no more.
        if ($fact->kind === 'time' && array_all($fact->also, static fn (array $other): bool => $other[0] === 'number')) {
            return Refusal::Use;
        }
        if (count($fact->also) === 1 && in_array($fact->unit, self::THREE_PLACES, true) && preg_match('/(?<!\p{Nd})\p{Nd}{1,3}[.٫]\p{Nd}{3}(?!\p{Nd})/u', $fact->text) === 1) {
            return new Fact($fact->kind, $fact->also[0][1], $fact->unit, $fact->text, $fact->start, $fact->end, soft: $fact->soft);
        }

        return Refusal::Doubt;
    }

    /** "يوم الاثنين" is Monday, but "the second" has the same word. */
    private static function isWeekday(Fact $date, string $lang): bool
    {
        $words = Text::tokens($date->text, $lang);
        $last = $words === [] ? '' : mb_substr($date->text, end($words)->start, null, 'UTF-8');

        return array_filter(KeyFacts::read($last, $lang), static fn (Fact $fact): bool => $fact->kind === 'weekday') !== [];
    }

    /**
     * What stands around the fact: does it hold, and for what?
     *
     * @param  list<string>  $topicWords
     * @param  bool  $begins  something begins on this day
     * @param  list<Line>  $before  what was said before this line
     */
    private static function around(Span $quote, Fact $fact, string $kind, array $topicWords = [], bool $begins = false, array $before = [], bool $agreed = false): Value|Refusal
    {
        $line = $quote->line;
        $lang = $line->lang();
        $here = new Span($line, $fact->start, $fact->end);
        if (Ranges::holds($line, $fact)) {
            return Refusal::Range;
        }
        if (Nearby::isDenied($here, isCount: $kind === 'quantity')) {
            return Refusal::Not;
        }
        // No price is lost because of a number beside it: the other one only makes a question (Reading\Claims).
        if ($kind === 'price' ? Change::isGoneLater($line, $fact, $topicWords) : OtherValues::isGone($line, $fact)) {
            return Refusal::Use;
        }
        $why = FromAfar::find($here, $fact, $kind, $before);
        if ($why !== null) {
            return $why;
        }
        $free = self::harmlessHere($here, $fact, $topicWords);
        // "آپ نے اوکے کر دیا تو پھر بیس کو تیار": the past tense belongs to the "if".
        $ifs = $agreed ? Nearby::free('condition', $line) : [];
        foreach ($ifs === [] ? [] : ['past', 'has_done'] as $list) {
            $free[$list] = array_values(array_filter(Nearby::free($list, $line), static fn (array $span): bool => $span[1] <= $here->from && array_any($ifs, static fn (array $if): bool => $span[0] < $if[1])));
        }
        foreach (self::AGAINST as [$list, $where, $why, $kinds, $values]) {
            if (self::isFor($kind, $kinds) && self::isFor($fact->kind, $values) && Nearby::stands($list, $here, $where, $free[$list] ?? []) && ! ($list === 'past' && self::isCounted($here))
                && ! ($list === 'condition' && ($agreed || ($kind === 'payment' && self::isDue($here)))) && ! ($begins && in_array($list, ['day_before', 'day_after'], true))
                && ! ($list === 'rejected' && (in_array($fact->kind, self::DAYS, true) || ($kind === 'date' && $fact->kind === 'duration')) && self::isLatest($here))) {
                return $why;
            }
        }
        $money = in_array($kind, self::MONEY, true);
        if (Nearby::isTurnedDown($here) && ! (in_array($fact->kind, self::DAYS, true) && self::isLatest($here)) && ! ($kind === 'price' && Change::isBeside($line, $fact))) {
            return Refusal::Not;
        }
        if ($money && Nearby::isOnlyAtFirst($here)) {
            return Refusal::Condition;
        }
        if ($kind === 'price' && Steps::isFor($here)) {
            return Refusal::Range;
        }
        // "The website is 80% done": a percentage is a part of the price only when something says so.
        if ($money && $fact->kind === 'percent' && $line->isRead($fact) && ! Nearby::stands('share', $here, 'clause') && ! ($kind === 'payment' && (self::isPaid($here) || self::isOtherShare($line, $before)))) {
            return Refusal::Use;
        }
        if ($line->second !== null && ! self::isHeardTwice($line->second, $fact, $lang)) {
            return Refusal::Unclear;
        }
        if ($money && $fact->kind === 'number' && self::isBare($here, $fact, $kind) && ! ($kind === 'payment' && self::isRest($here, $fact, $before))) {
            return Refusal::Bare;
        }
        $per = in_array($fact->kind, ['amount', 'number', 'percent'], true) || ($kind === 'quantity' && $fact->kind === 'duration') ? Belongs::per($here, $fact, $kind, $before) : null;
        $tax = $money && $fact->kind !== 'percent' ? Belongs::tax($here->sentence(PHP_INT_MAX)) : null;
        if ($per instanceof Refusal || $tax instanceof Refusal) {
            return Refusal::Doubt;
        }
        $time = in_array($kind, ['date', 'promise'], true) && $fact->kind !== 'time' ? self::time($quote) : null;
        if ($time !== null && $line->second !== null && ! self::isHeardTwice($line->second, $time, $lang)) {
            return Refusal::Unclear;
        }

        $value = new Value(
            kind: $fact->kind, value: $fact->value ?? '', fact: $fact, per: $per,
            soft: $fact->soft || self::isRoughly($here, $fact, $free['change']) || Nearby::stands('roughly_in_clause', $here, 'clause'), tax: $tax, time: $time?->value, check: self::isNotOnPage($line, $fact->value) || self::isNotOnPage($line, $time?->value), half: $time?->unit,
        );
        $next = $money && $fact->kind !== 'percent' ? Belongs::nextSentence($here->sentence(PHP_INT_MAX)) : null;

        return $next === null ? $value : Belongs::with($value, $next);
    }

    /**
     * "About five thousand", "Sunday or so". In "the ninth, around noon" the word is for the hour, not for the day.
     *
     * @param  list<array{0: int, 1: int}>  $not  places that say something else
     */
    private static function isRoughly(Span $here, Fact $fact, array $not): bool
    {
        if (! in_array($fact->kind, self::DAYS, true)) {
            return Nearby::stands('roughly', $here, [1, 0], $not);
        }
        $clause = $here->clause();

        return Nearby::stands('roughly', $here, [1, null])
            || array_filter(Nearby::free('roughly', $here->line), static fn (array $span): bool => $span[0] >= $here->to && $clause->holds($span[0], $span[1]) && Nearby::words($here->line, $here->to, $span[0]) === 0 && Nearby::wordAfter($clause, $span[1]) === null) !== [];
    }

    // ---- Words that take a value back ------------------------------------------------------------------------------

    /**
     * What takes back no value in this place, by its list: "more than that" in front of a price says what the price is for
     * ("any wire above that is 45 a metre"), an insurance is a price where the insurance is what is sold, "if you want the
     * battery" asks for nothing but the battery, and "I told them 6,000" is an offer, where "I gave them 6,000" is money that
     * is gone.
     *
     * @param  list<string>  $topicWords
     * @return array<string, list<array{0: int, 1: int}>>
     */
    private static function harmlessHere(Span $here, Fact $fact, array $topicWords): array
    {
        [$text, $lang] = [$here->line->text, $here->line->lang()];
        $clause = $here->clause()->text();
        $topics = Words::places($topicWords, $text, $lang);
        $more = array_values(array_filter(Words::spans('than_this', $text, $lang), static fn (array $span): bool => $span[1] <= $here->from));
        // "الصفحة الزيادة" is the name of the thing.
        $change = [...$more, ...array_values(array_filter(Words::spans('change', $text, $lang), static fn (array $span): bool => Nearby::isInside($span[0], $span[1], $topics)))];
        $condition = Conditions::isOption($here, $topicWords) ? Nearby::free('condition', $here->line) : [];
        $heSays = self::heSays($here->line);
        $isTold = Words::has('told', $clause, $lang) || (Words::has('rate_words', $clause, $lang) && Words::has('gave_rate', $clause, $lang));

        return [
            'condition' => $condition,
            'change' => $change,
            'limit_before' => $more,
            // "They ask for fifteen days of credit" says when it is paid.
            'no_price' => [...array_values(array_filter(Words::spans('sold_too', $text, $lang), static fn (array $span): bool => Nearby::isInside($span[0], $span[1], $topics))), ...($fact->kind === 'duration' ? Words::spans('on_credit', $text, $lang) : [])],
            'has_done' => [...($isTold ? Words::spans('i_did', $text, $lang) : []), ...$heSays],
            'usual' => $heSays,
            'elsewhere' => [...$heSays, ...Others::behind($here)],
        ];
    }

    /**
     * "میں نے کہا دس دن" is what I say, though "نے" tells of something done. "He said" and "they are asking for" tell the client's own
     * words in a note to oneself, in a call somebody else's. Behind a day they tell when it was said: "کل میں نے کہا کہ ہو جائے گا".
     *
     * @return list<array{0: int, 1: int}>
     */
    private static function heSays(Line $line): array
    {
        [$text, $lang] = [$line->text, $line->lang()];
        $days = array_filter($line->facts(), static fn (Fact $fact): bool => in_array($fact->kind, self::DAYS, true));
        $isBehindDay = static function (array $span) use ($line, $days): bool {
            $clause = (new Span($line, $span[0], $span[1]))->clause();

            return array_any($days, static fn (Fact $day): bool => $day->start >= $clause->from && $day->end <= $span[0]);
        };

        return array_values(array_filter([...Words::spans('i_said', $text, $lang), ...($line->isNote ? Words::spans('he_says', $text, $lang) : [])], static fn (array $span): bool => ! $isBehindDay($span)));
    }

    /**
     * A row of the table is for these kinds only, or for every one (null).
     *
     * @param  list<string>|null  $kinds
     */
    private static function isFor(string $kind, ?array $kinds): bool
    {
        return $kinds === null || in_array($kind, $kinds, true);
    }

    /**
     * "I added it up yesterday and it comes to 12,400": what is over is the counting, the sum holds now. Both must be said in
     * front of the value, in the same part of the sentence.
     */
    private static function isCounted(Span $here): bool
    {
        $clause = $here->clause();
        $before = mb_substr($here->line->text, $clause->from, $here->from - $clause->from, 'UTF-8');
        $lang = $here->line->lang();

        return Words::has('counted', $before, $lang) && Words::has('comes_to', $before, $lang);
    }

    /**
     * "الأحد بالكثير" is "Sunday at the latest", though the same word says "too much": nothing else there turns the day down. It
     * can be a sentence of its own: "On the 11th. At the latest."
     */
    private static function isLatest(Span $here): bool
    {
        $line = $here->line;
        $latest = Words::spans('at_latest', $line->text, $line->lang());
        $clause = $here->clause();
        $next = array_find(Sentences::parts($line->text), static fn (array $part): bool => $part[0] >= $clause->to);
        $isNext = $next !== null && ($next[1] <= $here->sentence(PHP_INT_MAX)->to || Words::startsWith('at_latest', mb_substr($line->text, $next[0], $next[1] - $next[0], 'UTF-8'), $line->lang()));
        $area = new Span($line, $clause->from, $isNext ? $next[1] : $clause->to);
        $others = array_filter(Nearby::free('rejected', $line), static fn (array $span): bool => $area->holds($span[0], $span[1]) && ! Nearby::isInside($span[0], $span[1], $latest));

        return $others === [] && array_filter($latest, static fn (array $span): bool => $area->holds($span[0], $span[1])) !== [];
    }

    /** "Forty percent when you order", "بمجرد التوقيع", "order dene par": for a part that is paid this is the day it is due, no condition. */
    private static function isDue(Span $here): bool
    {
        $line = $here->line;
        $due = Words::spans('due_when', $line->text, $line->lang());
        $sentence = $here->sentence(PHP_INT_MAX);
        $others = array_filter(Nearby::free('condition', $line), static fn (array $span): bool => $sentence->holds($span[0], $span[1]) && ! Nearby::isInside($span[0], $span[1], $due));

        return $due !== [] && $others === [] && (Nearby::stands('share', $here, 'sentence') || Nearby::stands('pays', $here, 'clause'));
    }

    /**
     * "Half in advance, that is 50 percent, and the rest later": the part says only the value, so the sentence says what for.
     * "40 percent order ke waqt dena hoga" says that it is paid.
     */
    private static function isPaid(Span $here): bool
    {
        $clause = $here->clause();

        return Nearby::stands('pays', $here, 'clause') || self::isDue($here) || (Nearby::stands('share', $here, 'sentence') && Nearby::isOnly(['filler', 'links', 'with_yes'], $clause->text(), $here->line->lang(), [[$here->from - $clause->from, $here->to - $clause->from]]));
    }

    /**
     * "Sixty percent in advance." – "Sixty is a lot. Make it forty percent.": the other side has just said what the part is for.
     *
     * @param  list<Line>  $before
     */
    private static function isOtherShare(Line $line, array $before): bool
    {
        $last = end($before);

        return $last !== false && $last->side !== null && $line->side !== null && $last->side !== $line->side
            && array_any($last->facts(), static fn (Fact $fact): bool => $fact->kind === 'percent' && Nearby::stands('share', new Span($last, $fact->start, $fact->end), 'clause'));
    }

    /**
     * A second engine heard other words in this line: the value counts only when it stands there too. A month counts only when both have
     * heard it, whichever of them has it, and a year that is kept too.
     */
    private static function isHeardTwice(string $second, Fact $fact, string $lang): bool
    {
        return array_any(KeyFacts::read($second, $lang), static fn (Fact $other): bool => KeyFacts::same($fact, $other)
            && ! KeyFacts::isMonthInOne($fact, $other) && ($fact->unit === null || ! KeyFacts::isYearInOne($fact, $other)));
    }

    /**
     * Whether the second engine of this line heard the same at the place of the quote, compared as the two ears of a call are. A fact that is
     * only its words, and a promise, are shown and reckoned with as they stand: every number, day and "not" of the sentence counts. Of a value
     * only what was heard otherwise at its own place does, with its hour, and a "not" and an "a month" of its part of the sentence. A quote
     * that says the same value twice does not tell which of the two is meant, so both count. What only the second engine heard has no place
     * in our line, so it counts wherever it is: "5,000 or 6,000" is no 5,000.
     *
     * @param  Value|null  $value  null: the fact is its words, or a promise
     */
    public static function isSaidTwice(Span $quote, ?Value $value): bool
    {
        $line = $quote->line;
        if ($line->second === null) {
            return true;
        }
        $around = $value === null ? $quote->sentence(PHP_INT_MAX) : $quote->clause();
        $kinds = [...self::alike($value?->fact?->kind), ...($value?->time === null ? [] : ['time']), 'not', 'per'];
        $itself = $value?->fact === null ? [] : [$value->fact, ...array_filter($line->facts(), static fn (Fact $fact): bool => $quote->touches($fact->start, $fact->end) && KeyFacts::same($fact, $value->fact))];
        $isOf = static function (Doubt $doubt) use ($value, $itself, $around, $quote, $kinds): bool {
            $first = $doubt->first;
            if ($first === null) {
                return $value === null || in_array($doubt->kind, $kinds, true);
            }
            $isItself = array_any($itself, static fn (Fact $fact): bool => self::isAt($first, $fact));
            $isAround = match (true) {
                $value === null, in_array($doubt->kind, ['not', 'per'], true) => $around->touches($first->start, $first->end),
                default => $value->time !== null && $doubt->kind === 'time' && $quote->touches($first->start, $first->end),
            };

            return $isItself || $isAround;
        };

        return ! array_any(self::doubts($line), $isOf);
    }

    /** Whether the second engine of this line heard something else at the place of this fact. */
    public static function isInDoubt(Line $line, Fact $fact): bool
    {
        return array_any(self::doubts($line), static fn (Doubt $doubt): bool => $doubt->first !== null && self::isAt($doubt->first, $fact));
    }

    private static function isAt(Fact $one, Fact $other): bool
    {
        return $one->start < $other->end && $one->end > $other->start;
    }

    /** @return list<Doubt> what the second engine of this line did not hear as the first one did */
    private static function doubts(Line $line): array
    {
        return $line->second === null ? [] : $line->once('two ears', static fn (): array => KeyFacts::notHeardTwice($line->text, $line->second, $line->lang()));
    }

    /**
     * The kinds that can be another reading of a value of this kind: a sum without its money is a number, and a day has four kinds.
     *
     * @return list<string>
     */
    private static function alike(?string $kind): array
    {
        return match (true) {
            $kind === null => [],
            in_array($kind, ['amount', 'number'], true) => ['amount', 'number'],
            in_array($kind, self::DAYS, true) && $kind !== 'time' => ['date', 'day', 'weekday', 'month'],
            default => [$kind],
        };
    }

    /**
     * "My brother Khalid decides", and the second engine heard "Walid": a name has no value to compare, so each word for this person or
     * place that stands in the quote has to stand in the other reading too. Another spelling counts as another name.
     *
     * @param  list<string>  $names
     */
    public static function isNamedTwice(Span $quote, array $names): bool
    {
        [$line, $lang] = [$quote->line, $quote->line->lang()];

        return $line->second === null || array_all($names, static fn (string $name): bool => Words::places([$name], $quote->text(), $lang) === [] || Words::places([$name], $line->second, $lang) !== []);
    }

    /**
     * A number without its money that may be something else: small, a year, a part of a phone number, or how many of
     * something ("5,000 customers"): only words of our list may follow a price. In Arabic what is counted never has "the"
     * on it, so "خمسة آلاف والاستضافة" is a price too.
     */
    public static function isBare(Span $here, Fact $fact, string $kind = 'price'): bool
    {
        $value = $fact->value;
        if (! is_int($value) && ! is_float($value)) {
            return true;
        }
        $line = $here->line;
        $lang = $line->lang();
        $sentence = $here->sentence(PHP_INT_MAX);
        $phone = array_filter($line->facts(), static fn (Fact $f): bool => $f->kind === 'code' && $sentence->touches($f->start, $f->end)) !== [];
        if (! self::isSum($value) || $phone) {
            return true;
        }
        $after = mb_substr($line->text, $here->to, $here->clause()->to - $here->to, 'UTF-8');
        $next = Text::tokens($after, $lang)[0] ?? null;

        if ($kind === 'payment' && ($next === null || self::isPaymentWord($line, $here->to, $here->to + $next->start))) {
            return false;
        }

        return $next !== null && ! ($lang === 'ar' && PlainWords::hasArticle($next->word))
            && ! array_filter(Words::spans('after_price', $after, $lang), static fn (array $span): bool => $span[0] === $next->start);
    }

    /**
     * "باقی دو لاکھ بیس سامان اٹھاتے وقت": what is left of a higher sum that was said before, and the part ends with when it is paid. "The
     * other three thousand guests came at dinner time" ends with what they did.
     *
     * @param  list<Line>  $before
     */
    private static function isRest(Span $here, Fact $fact, array $before): bool
    {
        [$line, $lang] = [$here->line, $here->line->lang()];
        $clause = $here->clause();
        $front = mb_substr($line->text, $clause->from, $here->from - $clause->from, 'UTF-8');
        $ends = array_any(Words::spans('paid_when', $line->text, $lang), static fn (array $span): bool => $span[0] >= $here->to && $span[1] <= $clause->to && Text::tokens(mb_substr($line->text, $span[1], $clause->to - $span[1], 'UTF-8'), $lang) === []);
        if (! $ends || ! self::isSum($fact->value) || ! Words::has('the_rest', $front, $lang) || ! Nearby::isOnly(['the_rest', 'filler', 'links', 'before_thing', 'and'], $front, $lang)) {
            return false;
        }

        return array_any([...$before, $line], static fn (Line $said): bool => array_any($said->facts(), static fn (Fact $sum): bool => in_array($sum->kind, ['amount', 'number'], true) && is_numeric($sum->value) && $sum->value > $fact->value));
    }

    /** Not small, and no year. */
    private static function isSum(mixed $value): bool
    {
        return (is_int($value) || is_float($value)) && $value >= 100 && ($value < 1990 || $value > 2099 || $value == 2000);
    }

    /** "Three thousand deposit", "بیس ہزار ابھی", "تیس ہزار یکم کو": when or as what it is paid, no thing that is counted. */
    private static function isPaymentWord(Line $line, int $at, int $next): bool
    {
        // "ثلاثة آلاف يوم أسلمك": the day it is paid on.
        return ($line->lang() === 'ar' && preg_match('/^\s*يوم\s+\p{L}/u', mb_substr($line->text, $at, 12, 'UTF-8')) === 1)
            || array_any(['share', 'pays', 'for_the_moment'], static fn (string $list): bool => MoreNumbers::startsWith($line, $list, $at))
            || array_any($line->facts(), static fn (Fact $fact): bool => $fact->start === $next && in_array($fact->kind, self::DAYS, true));
    }

    // ---- Words that belong to a value -------------------------------------------------------------------------------

    /** The one time said together with the day, when it is known in which half of the day it is. */
    private static function time(Span $quote): ?Fact
    {
        $times = array_values(array_filter($quote->line->facts(), static fn (Fact $f): bool => $f->kind === 'time' && $quote->holds($f->start, $f->end)));

        return count($times) === 1 && $times[0]->also === [] && $times[0]->unit !== null ? $times[0] : null;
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
     * A page can show one number or day and give another one to the program that reads its text. So a value of a page counts
     * only when a second reader saw the same one; without it only the person can say which one is right.
     */
    private static function isNotOnPage(Line $line, int|float|string|null $value): bool
    {
        return $line->written && $value !== null && array_filter($line->numbers ?? [], static fn (int|float|string $seen): bool => is_string($seen) || is_string($value)
            ? Text::key($seen) === Text::key($value) : abs($seen - $value) < 0.005) === [];
    }

    // ---- Facts without a number of their own ----------------------------------------------------------------------

    /**
     * Who, where and on what condition have no value of their own. The words are kept as they stand, so what is asked, denied,
     * over or only supposed is none.
     */
    private static function words(Span $quote, string $kind): ?Refusal
    {
        if (in_array($kind, ['person', 'place'], true)) {
            if (Nearby::asks($quote)) {
                return Refusal::Question;
            }
            if (self::isNotThis($quote)) {
                return Refusal::Not;
            }
        }
        if ($kind === 'condition' && FromAfar::isExperience($quote)) {
            return Refusal::Use;
        }
        foreach (self::NO_WORDS as [$list, $where, $why, $kinds]) {
            // "My brother decides": he is the fact, not somebody it is told about.
            $isWho = $kind === 'person' && $list === 'elsewhere' && array_filter(Others::spans($quote->line), static fn (array $span): bool => $quote->touches($span[0], $span[1])) !== [];
            // "Not at the old shop, at the new one": the old one is turned down in its own part.
            $isThere = $kind === 'place' && $list === 'elsewhere' ? self::turnedDown($quote) : [];
            if (in_array($kind, $kinds, true) && ! $isWho && Nearby::stands($list, $quote, $where, [...self::heSays($quote->line), ...$isThere])) {
                return $why;
            }
        }

        return null;
    }

    /**
     * The parts in front of the quote that begin with a "not", or end with one as in Urdu.
     *
     * @return list<array{0: int, 1: int}>
     */
    private static function turnedDown(Span $quote): array
    {
        $line = $quote->line;

        return array_values(array_filter(Sentences::parts($line->text), static function (array $part) use ($line, $quote): bool {
            $here = new Span($line, $part[0], $part[1]);
            $nots = Nearby::nots($here);

            $begins = $nots !== [] && Nearby::isOnly(['and', 'filler', 'links', 'but'], mb_substr($line->text, $part[0], max(0, $nots[0][0] - $part[0]), 'UTF-8'), $line->lang());
            $ends = $nots !== [] && Text::tokens(mb_substr($line->text, max(array_column($nots, 1)), max(0, $part[1] - max(array_column($nots, 1))), 'UTF-8'), $line->lang()) === [];

            return $part[1] <= $quote->from && ($begins || $ends);
        }));
    }

    /**
     * "Not at the back", "my brother, no, my cousin". "From the back, not the front door" says what it is, and what it is not.
     */
    private static function isNotThis(Span $quote): bool
    {
        $line = $quote->line;
        $part = (new Span($line, $quote->from, $quote->from))->clause();
        if (Nearby::isDenied(new Span($line, $quote->from, min($quote->to, $part->to)))) {
            return true;
        }
        // The part right behind the quote can take it back too: "My brother – no, my cousin."
        do {
            $part = self::nextPart($line, $part->to);
            if ($part !== null && self::isOnlyNo($part)) {
                return true;
            }
        } while ($part !== null && $part->to < $quote->to);

        return false;
    }

    private static function nextPart(Line $line, int $at): ?Span
    {
        $rest = mb_substr($line->text, $at, null, 'UTF-8');
        $word = Text::tokens($rest, $line->lang())[0] ?? null;

        return $word === null ? null : (new Span($line, $at + $word->start, $at + $word->end))->clause();
    }

    /** The part of the sentence is nothing but a "no". */
    private static function isOnlyNo(Span $part): bool
    {
        $nots = array_map(static fn (array $not): array => [$not[0] - $part->from, $not[1] - $part->from], Nearby::nots($part));

        return $nots !== [] && Nearby::isOnly(['filler', 'not_words', 'take_back', 'friends', 'thanks'], $part->text(), $part->line->lang(), $nots);
    }

    /**
     * What somebody will do, and the day of it when exactly one is said; a promise without a day is one too. It is used
     * later without anybody confirming it, so "I can't promise", "maybe" and what was done already are none.
     */
    private static function promise(Span $quote, bool $answered, ?Carbon $on): Value|Refusal|null
    {
        if (! $answered && Nearby::asks($quote)) {
            return Refusal::Question;
        }
        if (Nearby::isDenied($quote) || Nearby::isTurnedDown($quote)) {
            return Refusal::Not;
        }
        if (FromAfar::isMaybe($quote) || self::isHoped($quote)) {
            return Refusal::Doubt;
        }
        $isGuarantee = Conditions::isTrouble($quote);
        foreach (self::NO_PROMISE as [$list, $where, $why]) {
            if (Nearby::stands($list, $quote, $where, self::heSays($quote->line)) && ! ($list === 'condition' && $isGuarantee)) {
                return $why;
            }
        }
        // "I told her I'd send it tomorrow", in a note to oneself: that is what was promised.
        $told = $quote->line->isNote ? Words::spans('i_told', $quote->line->text, $quote->line->lang()) : [];
        if (! $isGuarantee && ! PlainWords::areInFront($quote, $answered, $told)) {
            return Refusal::Doubt;
        }
        $fact = $isGuarantee ? Refusal::NoValue : self::only($quote, self::WANTED['date'], $on);
        $value = $fact instanceof Refusal ? $fact : self::around($quote, $fact, 'promise');

        return $value instanceof Refusal ? null : $value;
    }

    /**
     * "إن شاء الله يوقع", "God willing the owner agrees": what somebody else has yet to decide is hoped for. "We sign on Thursday,
     * God willing" is a promise.
     */
    private static function isHoped(Span $quote): bool
    {
        $lang = $quote->line->lang();
        $clause = $quote->clause()->text();

        return Words::has('god_willing', $quote->sentence(PHP_INT_MAX)->text(), $lang) && Words::has('decides', $clause, $lang) && ! Words::has('we_say', $clause, $lang);
    }
}

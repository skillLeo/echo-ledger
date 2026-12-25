<?php

declare(strict_types=1);

namespace App\Services\Madad\Facts;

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
        ['usual', 'before', Refusal::Use, null, null],
        ['past', 'clause', Refusal::Use, null, null],
        ['has_done', 'clause', Refusal::Use, null, null],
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
        ['fraction', [1, null], Refusal::Use, null, null],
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
        ['rejected', 'clause', Refusal::Not],
    ];

    /** Money with three places after the point: "2.500" is two and a half there. */
    private const THREE_PLACES = ['KWD', 'BHD', 'OMR', 'JOD', 'TND'];

    /**
     * @param  list<string>  $topicWords  what the source calls the topic: "included" says something only about what it names
     * @param  bool  $answered  the other side's yes is there, so the offer may be a question
     * @param  Carbon|null  $on  the day it was said, to compare a weekday with its date
     * @param  Fact|null  $short  the whole price, where the quote says only "twenty-five" for it
     * @return Value|Refusal|null null: the kind has no value of its own (a person, a place, a condition)
     */
    public static function find(Span $quote, string $kind, array $topicWords = [], bool $answered = false, ?Carbon $on = null, ?Fact $short = null): Value|Refusal|null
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
        $fact = $short ?? self::only($quote, self::WANTED[$kind], $on);
        if ($fact instanceof Refusal) {
            return $fact;
        }
        $value = self::around($quote, self::asInstalments($fact, $kind, $quote->line), $kind, $topicWords);

        return $kind !== 'date' || $value instanceof Refusal || Days::counts(new Span($quote->line, $fact->start, $fact->end), $fact, $topicWords) ? $value : Refusal::Use;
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

            return self::isTorn($found[0], $quote->line->lang()) ? Refusal::Cut : self::sure($found[0], $quote->line);
        }

        return Refusal::NoValue;
    }

    /**
     * "تمن تلاف" is eight thousand, but the reader takes "تمن" for "price" and gives one thousand: "thousands" never begins a
     * number.
     */
    private static function isTorn(Fact $fact, string $lang): bool
    {
        return in_array($fact->kind, ['amount', 'number'], true) && Words::startsWith('thousands', $fact->text, $lang);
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
        if ($fact->kind === 'date' && self::isWeekday($fact, $line->lang())) {
            return Refusal::Doubt;
        }
        if ($fact->twoMeanings !== []) {
            $day = $fact->kind === 'day' ? self::DAY_BY_VERB[$fact->value][KeyFacts::whichDay($line->text, $line->lang()) ?? ''] ?? null : null;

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
     */
    private static function around(Span $quote, Fact $fact, string $kind, array $topicWords = []): Value|Refusal
    {
        $line = $quote->line;
        $lang = $line->lang();
        $here = new Span($line, $fact->start, $fact->end);
        if (OtherValues::isRange($line, $fact)) {
            return Refusal::Range;
        }
        if (Nearby::isDenied($here, isCount: $kind === 'quantity')) {
            return Refusal::Not;
        }
        if (OtherValues::isGone($line, $fact)) {
            return Refusal::Use;
        }
        $free = self::harmlessHere($here, $topicWords);
        foreach (self::AGAINST as [$list, $where, $why, $kinds, $values]) {
            if (self::isFor($kind, $kinds) && self::isFor($fact->kind, $values) && Nearby::stands($list, $here, $where, $free[$list] ?? []) && ! ($list === 'past' && self::isCounted($here))
                && ! ($list === 'condition' && $kind === 'payment' && self::isDue($here))) {
                return $why;
            }
        }
        $money = in_array($kind, self::MONEY, true);
        if (Nearby::isTurnedDown($here)) {
            return Refusal::Not;
        }
        if ($money && Nearby::isOnlyAtFirst($here)) {
            return Refusal::Condition;
        }
        // "The website is 80% done": a percentage is a part of the price only when something says so.
        if ($money && $fact->kind === 'percent' && ! Nearby::stands('share', $here, 'clause') && ! ($kind === 'payment' && self::isPaid($here))) {
            return Refusal::Use;
        }
        if ($line->second !== null && ! self::isHeardTwice($line->second, $fact, $lang)) {
            return Refusal::Unclear;
        }
        if ($money && $fact->kind === 'number' && self::isBare($here, $fact)) {
            return Refusal::Bare;
        }
        $per = in_array($fact->kind, ['amount', 'number', 'percent'], true) ? Belongs::per($here, $fact) : null;
        $tax = $money && $fact->kind !== 'percent' ? Belongs::tax($here->sentence(PHP_INT_MAX)) : null;
        if ($per instanceof Refusal || $tax instanceof Refusal) {
            return Refusal::Doubt;
        }
        $time = in_array($kind, ['date', 'promise'], true) && $fact->kind !== 'time' ? self::time($quote) : null;

        $value = new Value(
            kind: $fact->kind, value: $fact->value ?? '', fact: $fact, per: $per,
            soft: $fact->soft || Nearby::stands('roughly', $here, [1, 0], $free['change']) || Nearby::stands('roughly_in_clause', $here, 'clause'), tax: $tax, time: $time, check: self::isNotOnPage($line, $fact),
        );
        $next = $money && $fact->kind !== 'percent' ? Belongs::nextSentence($here->sentence(PHP_INT_MAX)) : null;

        return $next === null ? $value : Belongs::with($value, $next);
    }

    // ---- Words that take a value back ------------------------------------------------------------------------------

    /**
     * What takes back no value in this place, by its list: "more than that" in front of a price says what the price is for
     * ("any wire above that is 45 a metre"), an insurance is a price where the insurance is what is sold, and "I told them
     * 6,000" is an offer, where "I gave them 6,000" is money that is gone.
     *
     * @param  list<string>  $topicWords
     * @return array<string, list<array{0: int, 1: int}>>
     */
    private static function harmlessHere(Span $here, array $topicWords): array
    {
        [$text, $lang] = [$here->line->text, $here->line->lang()];
        $clause = $here->clause()->text();
        $topics = Words::places($topicWords, $text, $lang);
        $more = array_values(array_filter(Words::spans('than_this', $text, $lang), static fn (array $span): bool => $span[1] <= $here->from));
        $isTold = Words::has('told', $clause, $lang) || (Words::has('rate_words', $clause, $lang) && Words::has('gave_rate', $clause, $lang));

        return [
            'change' => $more,
            'limit_before' => $more,
            'no_price' => array_values(array_filter(Words::spans('sold_too', $text, $lang), static fn (array $span): bool => Nearby::isInside($span[0], $span[1], $topics))),
            'has_done' => $isTold ? Words::spans('i_did', $text, $lang) : [],
        ];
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

    /** A second engine heard other words in this line: the value counts only when it stands there too. */
    private static function isHeardTwice(string $second, Fact $fact, string $lang): bool
    {
        return array_filter(KeyFacts::read($second, $lang), static fn (Fact $other): bool => KeyFacts::same($fact, $other)) !== [];
    }

    /**
     * A number without its money that may be something else: small, a year, a part of a phone number, or how many of
     * something ("5,000 customers"): only words of our list may follow a price. In Arabic what is counted never has "the"
     * on it, so "خمسة آلاف والاستضافة" is a price too.
     */
    public static function isBare(Span $here, Fact $fact): bool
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

        return $next !== null && ! ($lang === 'ar' && PlainWords::hasArticle($next->word))
            && ! array_filter(Words::spans('after_price', $after, $lang), static fn (array $span): bool => $span[0] === $next->start);
    }

    // ---- Words that belong to a value -------------------------------------------------------------------------------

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
     * Who, where and on what condition have no value of their own. The words are kept as they stand, so what is asked, denied,
     * over or only supposed is none.
     */
    private static function words(Span $quote, string $kind): ?Refusal
    {
        if (in_array($kind, ['person', 'place'], true)) {
            if (Nearby::asks($quote)) {
                return Refusal::Question;
            }
            if (Nearby::isDenied($quote)) {
                return Refusal::Not;
            }
        }
        foreach (self::NO_WORDS as [$list, $where, $why, $kinds]) {
            // "My brother decides": he is the fact, not somebody it is told about.
            $isWho = $kind === 'person' && $list === 'elsewhere' && array_filter(Others::spans($quote->line), static fn (array $span): bool => $quote->touches($span[0], $span[1])) !== [];
            if (in_array($kind, $kinds, true) && ! $isWho && Nearby::stands($list, $quote, $where)) {
                return $why;
            }
        }

        return null;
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
        foreach (self::NO_PROMISE as [$list, $where, $why]) {
            if (Nearby::stands($list, $quote, $where)) {
                return $why;
            }
        }
        if (! PlainWords::areInFront($quote, $answered)) {
            return Refusal::Doubt;
        }
        $fact = self::only($quote, self::WANTED['date'], $on);
        $value = $fact instanceof Refusal ? $fact : self::around($quote, $fact, 'promise');

        return $value instanceof Refusal ? null : $value;
    }
}

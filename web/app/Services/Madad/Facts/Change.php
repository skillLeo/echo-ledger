<?php

declare(strict_types=1);

namespace App\Services\Madad\Facts;

use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\KeyFacts;
use App\Services\Madad\KeyFacts\Text;

/**
 * Whether a line says itself that a price takes the place of another one for the same thing: "sorry, six thousand", "I can do 1,000
 * instead", "not 1,200 but 1,000". Nothing less changes a price that is there: a model can give the price of a table for the
 * printer to the printer, and no list of words finds every such sentence. So a sentence with one word more than the small ones and
 * the name of the thing changes nothing, and the two prices wait for the person.
 */
final class Change
{
    /**
     * Words that name no thing. Not among them: words for money ("the invoice for the printer"), people ("for my dad", "he said")
     * and times ("today"), because with them it can be another price.
     */
    private const SMALL = ['filler', 'links', 'is_words', 'will_words', 'is_now', 'of_it', 'for_thing', 'for_thing_behind', 'comes_to', 'becomes', 'after_name', 'ends_offer', 'yes_weak', 'yes_strong',
        'thanks', 'but', 'gives_way', 'gives_for', 'make_it', 'haggles', 'instead_before', 'instead_after'];

    /** What can be said between a price and its change without a word about anything else. */
    private const TALK = ['filler', 'yes_weak', 'yes_strong', 'yes_named', 'thanks', 'friends', 'links', 'rejected', 'asks_less', 'not_words', 'haggles', 'looks', 'take_back'];

    private const SUMS = ['amount', 'number'];

    /** "Instead of" stands in the list. At the end of a sentence the same word stands alone. */
    private const OF = ' of';

    /** So many lines before it the price can stand that a line means without naming it. */
    private const WITHIN = 4;

    /**
     * What the price [$value] in line [$at] takes the place of, as the line says it.
     *
     * @param  list<Line>  $lines
     * @param  list<string>  $names  what the thing is called
     * @return true|list<int|float|string>|null true: of the price of the thing, whatever it was; a list: only of this value; null: the line says no such thing
     */
    public static function of(array $lines, int $at, Fact $value, array $names): true|array|null
    {
        [$line, $lang] = [$lines[$at], $lines[$at]->lang()];
        $sentence = (new Span($line, $value->start, $value->end))->sentence(PHP_INT_MAX);
        $before = trim(mb_substr($line->text, 0, $sentence->from, 'UTF-8'), " \t\n\r.,;:!?،۔؟");
        $isSorry = $before !== '' && Nearby::isOnly(['take_back', 'slip', 'filler'], $before, $lang) && (Words::has('take_back', $before, $lang) || Words::has('slip', $before, $lang));
        $old = self::old($line, $sentence, $value);
        $start = Nearby::firstWord($sentence);
        $says = $isSorry || $old !== null || array_any(self::sorries($line), static fn (array $span): bool => $span[0] === $start) || self::endsInstead($line, $sentence) !== null
            || OtherValues::givesWay(mb_substr($line->text, $sentence->from, $value->start - $sentence->from, 'UTF-8'), $lang);
        if (! $says || Sentences::isAsked($line->text, $value->end) || ! self::isSmall($line, $sentence, $names, array_filter([$value, $old]))) {
            return null;
        }
        $places = self::places($names, $sentence);
        if (self::isForAnother($line, $sentence, $places) || array_any($places, static fn (array $place): bool => self::isForIt($line, $sentence, $place))) {
            return null;
        }

        return match (true) {
            $old !== null => [$old->value],
            $places !== [] => true,
            $before === '' || $isSorry || Nearby::isOnly(self::TALK, $before, $lang) => self::rightBefore($lines, $at),
            default => null,
        };
    }

    /**
     * "The printer is 1,200, sorry, the cable for it is 340": behind the "sorry" stands another price that was claimed too, with
     * words that can be about something else. So the first one is not taken back.
     *
     * @param  list<string>  $names
     * @param  bool  $isRightBehind  nothing but the "sorry" or "no" stands between the two: "1,200. No, the cable is 340", not "1,200, no, that is too much, I pay 900"
     */
    public static function isBeside(Line $line, Fact $fact, array $names, bool $isRightBehind = false): bool
    {
        $next = array_find($line->facts(), static fn (Fact $next): bool => $next->start >= $fact->end && in_array($next->kind, self::SUMS, true));
        if ($next === null || ! array_any($line->prices, static fn (Span $price): bool => $price->from >= $fact->end && $price->holds($next->start, $next->end))) {
            return false;
        }
        $clause = (new Span($line, $next->start, $next->end))->clause();
        if ($isRightBehind && ! Nearby::isOnly(['take_back', 'slip', 'not_words', 'filler', 'links', 'is_words'], mb_substr($line->text, $fact->end, max(0, $clause->from - $fact->end), 'UTF-8'), $line->lang())) {
            return false;
        }
        $rest = new Span($line, $fact->end, $clause->to);
        $places = self::places($names, $rest);

        return ! self::isSmall($line, $rest, $names, [$next]) || self::isForAnother($line, $rest, $places) || array_any($places, static fn (array $place): bool => self::isForIt($line, $rest, $place));
    }

    /**
     * The sentence names the thing and says its price, and not one word more: "The printer is 1,200 riyals." Of two prices for one
     * thing in one call this one is surely meant for it.
     *
     * @param  list<string>  $names
     */
    public static function isPlain(string $sentence, ?string $language, array $names, mixed $value): bool
    {
        $line = new Line(ref: '', text: $sentence, language: $language);
        $all = new Span($line, 0, mb_strlen($sentence, 'UTF-8'));
        $places = self::places($names, $all);
        $facts = array_values(array_filter($line->facts(), static fn (Fact $fact): bool => in_array($fact->kind, self::SUMS, true) && $fact->value == $value));

        return $facts !== [] && $places !== [] && ! array_any($places, static fn (array $place): bool => self::isForIt($line, $all, $place)) && self::isSmall($line, $all, $names, $facts);
    }

    /**
     * A line that names neither the thing nor the old price can only mean the last price of its own side, with nothing in between
     * that is about anything else: "5,000 a year?" and "Is that the last price?" ask about that price.
     *
     * @param  list<Line>  $lines
     * @return list<int|float|string>|null
     */
    private static function rightBefore(array $lines, int $at): ?array
    {
        $line = $lines[$at];
        $between = [];
        for ($n = $at - 1; $n >= max(0, $at - self::WITHIN); $n--) {
            $said = $lines[$n];
            $sums = array_values(array_filter($said->facts(), static fn (Fact $fact): bool => in_array($fact->kind, self::SUMS, true)));
            $isOwn = $said->side === $line->side && $said->speaker === $line->speaker;
            if ($isOwn && $sums !== []) {
                $last = $sums[count($sums) - 1];

                return preg_match('/[?؟]/u', mb_substr($said->text, $last->end, null, 'UTF-8')) !== 1 && array_all($between, static fn (Line $talk): bool => self::isAbout($talk, $last)) ? [$last->value] : null;
            }
            $between[] = $said;
        }

        return null;
    }

    /** The line says nothing about anything but the price [$value]. */
    private static function isAbout(Line $line, Fact $value): bool
    {
        [$text, $lang] = [$line->text, $line->lang()];
        $isTime = static fn (Fact $fact): bool => $fact->kind === 'per' || ($fact->kind === 'duration' && Words::has('each', $text, $lang));
        $isIt = static fn (Fact $fact): bool => in_array($fact->kind, self::SUMS, true) && $fact->value == $value->value;
        $known = array_filter($line->facts(), static fn (Fact $fact): bool => $fact->kind === 'not' || $isTime($fact) || $isIt($fact));
        if (Nearby::asksAnything($text, $lang) && ! array_any($known, static fn (Fact $fact): bool => $fact->kind !== 'not') && ! Words::has('asks_less', $text, $lang)) {
            return false;
        }

        return Nearby::isOnly([...self::TALK, 'each'], $text, $lang, array_values(array_map(static fn (Fact $fact): array => [$fact->start, $fact->end], $known)));
    }

    /** The value that the sentence says is no more: "not 1,200 but 1,000", "1,000 instead of 1,200". */
    private static function old(Line $line, Span $sentence, Fact $value): ?Fact
    {
        $lang = $line->lang();

        return array_find($line->facts(), static function (Fact $fact) use ($line, $sentence, $value, $lang): bool {
            if (! in_array($fact->kind, self::SUMS, true) || ! $sentence->holds($fact->start, $fact->end) || $fact->start === $value->start || KeyFacts::same($fact, $value)) {
                return false;
            }

            return array_any(Words::spans('instead_before', $line->text, $lang), static fn (array $span): bool => $span[1] <= $fact->start && Nearby::words($line, $span[1], $fact->start) === 0)
                || array_any(Words::spans('instead_after', $line->text, $lang), static fn (array $span): bool => $span[0] >= $fact->end && Nearby::words($line, $fact->end, $span[0]) === 0)
                || (Nearby::isDenied(new Span($line, $fact->start, $fact->end)) && ! Nearby::isDenied(new Span($line, $value->start, $value->end)));
        });
    }

    /**
     * "I can do 1,000 instead."
     *
     * @return array{0: int, 1: int}|null where the word stands
     */
    private static function endsInstead(Line $line, Span $sentence): ?array
    {
        $end = $sentence->from + mb_strlen(rtrim($sentence->text(), " \t.!،,۔"), 'UTF-8');
        $span = array_find(Words::spans('instead_before', mb_substr($line->text, 0, $end, 'UTF-8').self::OF, $line->lang()), static fn (array $span): bool => $span[0] < $end && $span[1] > $end);

        return $span === null ? null : [$span[0], $end];
    }

    /**
     * Every word of the sentence is a small one, the name of the thing or one of [$values].
     *
     * @param  list<string>  $names
     * @param  list<Fact>  $values
     */
    private static function isSmall(Line $line, Span $sentence, array $names, array $values): bool
    {
        [$text, $lang] = [$line->text, $line->lang()];
        $isValue = static fn (Fact $fact): bool => array_any($values, static fn (Fact $value): bool => $fact->start < $value->end && $fact->end > $value->start);
        // Another number is another thing or another count of it. "A month" is a part of the price, and "not" is a small word.
        if (array_any($line->facts(), static fn (Fact $fact): bool => $sentence->holds($fact->start, $fact->end) && ! in_array($fact->kind, ['not', 'per'], true) && ! $isValue($fact))) {
            return false;
        }
        $free = [...self::places($names, $sentence), ...array_filter([self::endsInstead($line, $sentence)]), ...self::sorries($line), ...self::sorry($line, $sentence), ...self::taxes($line, $sentence, $values),
            ...array_map(static fn (Fact $fact): array => [$fact->start, $fact->end], array_filter($line->facts(), static fn (Fact $fact): bool => in_array($fact->kind, ['not', 'per'], true) || $isValue($fact)))];
        foreach (self::SMALL as $list) {
            array_push($free, ...Words::spans($list, $text, $lang));
        }

        return array_all(Text::tokens($sentence->text(), $lang), static fn (object $token): bool => array_any($free, static fn (array $span): bool => $sentence->from + $token->start < $span[1] && $sentence->from + $token->end > $span[0]));
    }

    /**
     * Where the line takes something back: "sorry", "no", «بل». In Urdu the last one is the bill, and that can be another price.
     *
     * @return list<array{0: int, 1: int}>
     */
    private static function sorries(Line $line): array
    {
        $lang = $line->lang();
        $bills = $lang === 'ar' ? [] : Words::spans('fee', $line->text, $lang);

        return array_values(array_filter([...Nearby::free('take_back', $line), ...Nearby::free('slip', $line)], static fn (array $span): bool => ! Nearby::isInside($span[0], $span[1], $bills)));
    }

    /**
     * «معاف کیجیے، پانچ ہزار», «معاف کیجیے گا پانچ ہزار»: Urdu says "sorry" with a verb behind it. It is one when it stands with the
     * "sorry" in a part of the sentence of its own, or when "will" follows it.
     *
     * @return list<array{0: int, 1: int}>
     */
    private static function sorry(Line $line, Span $sentence): array
    {
        $lang = $line->lang();
        if (! in_array($lang, ['ur', 'ur-Latn'], true)) {
            return [];
        }
        $words = Text::tokens($sentence->text(), $lang);
        $isLast = static fn (int $from, int $to): bool => array_any(Sentences::parts($line->text), static fn (array $part): bool => $part[0] <= $from && $part[1] >= $to && Nearby::words($line, $part[0], $from) === 0 && Nearby::words($line, $to, $part[1]) === 0);
        $free = [];
        foreach ($words as $n => $word) {
            $verb = Words::has('slip', $word->text, $lang) ? $words[$n + 1] ?? null : null;
            if ($verb === null || array_any($line->facts(), static fn (Fact $fact): bool => $fact->start < $sentence->from + $verb->end && $fact->end > $sentence->from + $verb->start)) {
                continue;
            }
            $place = [$sentence->from + $word->start, $sentence->from + $verb->end];
            if ($isLast(...$place) || (isset($words[$n + 2]) && Words::has('will_words', $words[$n + 2]->text, $lang))) {
                $free[] = $place;
            }
        }

        return $free;
    }

    /**
     * "6,000 plus tax", "ٹیکس سمیت 6000": the tax belongs to the price. "The tax for the printer is 340" is a price of its own.
     *
     * @param  list<Fact>  $values
     * @return list<array{0: int, 1: int}>
     */
    private static function taxes(Line $line, Span $sentence, array $values): array
    {
        [$text, $lang] = [$line->text, $line->lang()];
        $with = [...Words::spans('tax_with', $text, $lang), ...Words::spans('tax_without', $text, $lang)];
        $isBeside = static fn (int $from, int $to): bool => array_any($values, static fn (Fact $value): bool => $from >= $value->end ? Nearby::words($line, $value->end, $from) === 0 : ($to <= $value->start && Nearby::words($line, $to, $value->start) === 0));
        $free = [];
        foreach (Words::spans('tax', $text, $lang) as $tax) {
            foreach ($with as $word) {
                [$from, $to] = [min($tax[0], $word[0]), max($tax[1], $word[1])];
                // "Plus tax" stands in the list as one phrase.
                $isOne = ($tax[0] >= $word[0] && $tax[1] <= $word[1]) || Nearby::words($line, min($tax[1], $word[1]), max($tax[0], $word[0])) === 0;
                if ($isOne && $sentence->holds($from, $to) && $isBeside($from, $to)) {
                    $free[] = [$from, $to];
                }
            }
        }

        return $free;
    }

    /**
     * "That for the printer", «هذي للطابعة», «یہ پرنٹر کے لیے»: something else is meant that was named before.
     *
     * @param  array{0: int, 1: int}  $place  where the thing is named
     */
    private static function isForIt(Line $line, Span $sentence, array $place): bool
    {
        $lang = $line->lang();
        $isFor = preg_match('/^[وف]?لل/u', mb_substr($line->text, $place[0], $place[1] - $place[0], 'UTF-8')) === 1
            || array_any(Words::spans('for_thing_behind', $line->text, $lang), static fn (array $span): bool => $span[0] >= $place[1] && Nearby::words($line, $place[1], $span[0]) === 0);

        return array_any(Words::spans('this_one', $line->text, $lang), static fn (array $this_): bool => $sentence->holds($this_[0], $this_[1]) && $this_[1] <= $place[0]
            && ($isFor || Nearby::words($line, $this_[1], $place[0]) > 0));
    }

    /**
     * "340 for that", «340 لهذي», «اس کے لیے 340»: the price is for something that somebody points at.
     *
     * @param  list<array{0: int, 1: int}>  $places  where the thing itself is named
     */
    private static function isForAnother(Line $line, Span $sentence, array $places): bool
    {
        [$text, $lang] = [$line->text, $line->lang()];
        $isBeside = static fn (array $first, array $second): bool => $first[1] <= $second[0] && Nearby::words($line, $first[1], $second[0]) === 0;
        $for = Words::spans('for_thing', $text, $lang);
        $forYou = array_merge(...array_map(static fn (string $list): array => Words::spans($list, $text, $lang), ['gives_way', 'after_name', 'ends_offer']));

        return array_any(Words::spans('this_one', $text, $lang), static fn (array $this_): bool => $sentence->holds($this_[0], $this_[1])
                && (preg_match('/^[وف]?ل/u', mb_substr($text, $this_[0], $this_[1] - $this_[0], 'UTF-8')) === 1 || array_any($for, static fn (array $span): bool => $isBeside($span, $this_))))
            || array_any(Words::spans('for_thing_behind', $text, $lang), static fn (array $span): bool => $sentence->holds($span[0], $span[1]) && ! Nearby::isInside($span[0], $span[1], $forYou)
                && ! array_any($places, static fn (array $place): bool => $isBeside($place, $span)));
    }

    /**
     * @param  list<string>  $names
     * @return list<array{0: int, 1: int}> where the sentence names the thing
     */
    private static function places(array $names, Span $sentence): array
    {
        return $names === [] ? [] : array_values(array_filter(Words::places($names, $sentence->line->text, $sentence->line->lang()), static fn (array $place): bool => $sentence->holds($place[0], $place[1])));
    }
}

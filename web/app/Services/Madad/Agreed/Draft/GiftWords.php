<?php

declare(strict_types=1);

namespace App\Services\Madad\Agreed\Draft;

use App\Services\Madad\Facts\Answers;
use App\Services\Madad\Facts\Line;
use App\Services\Madad\Facts\Nearby;
use App\Services\Madad\Facts\ScopeGate;
use App\Services\Madad\Facts\Sentences;
use App\Services\Madad\Facts\Span;
use App\Services\Madad\Facts\Thing;
use App\Services\Madad\Facts\Words;
use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\Text;

/**
 * "The delivery is free": nobody can tell from every "but" behind it whether it still holds, and no rule can tell which words of a call may
 * go to the other person. So a page has the name of such a thing alone, and only a tap of the owner says that it is in the price
 * ([inPrice]). What was said, and what was said about it later ([later]), is for the owner's own eyes. There a sentence that has nothing to
 * do with it does no harm.
 */
final class GiftWords
{
    /** So many later sentences stand beside the first one. */
    public const MOST_LATER = 2;

    /** So many lines behind it a "but" without a name is still about it. */
    private const NEAR = 4;

    /** "We can't.", "That is not possible." */
    private const SHORT = 4;

    /** "Really?", "Are you sure?", and nothing more. */
    private const REALLY = ['filler', 'with_yes', 'yes_weak', 'yes_strong', 'tags', 'tag_ends', 'asks_again', 'asks_agreement', 'this_one', 'is_words'];

    /** Of a longer sentence only the part with the "no" is shown. */
    private const LONG = 160;

    /** What is left out of a line that was not heard for sure: two ears can have two numbers. */
    private const NUMBERS = ['amount', 'percent', 'number', 'code'];

    /** With one of these a yes is not a whole one: "yes, for now", "yes, if you take two". */
    private const LIMITS = ['but', 'slip', 'condition', 'hesitates', 'maybe', 'usual', 'roughly', 'for_the_moment', 'only_there'];

    /** So many lines behind it any "but" is about it, whatever comes with it. */
    private const CLOSE = 3;

    /** These say "but", and "on" or "only": the first only where a sentence begins. */
    private const BUT_OR_ON = ['پر', 'par', 'only', 'بس'];

    /** @return array<string, string> what stands there after the owner's tap, and never before it, by language */
    public static function inPrice(): array
    {
        return array_intersect_key(DraftWords::said()['in_price'], ['en' => 0, 'ar' => 0, 'ur' => 0]);
    }

    /** Whether these words say that something is free or in the price. */
    public static function areIn(string $text, string $lang): bool
    {
        return trim($text) !== '' && ScopeGate::given(new Line(ref: '', text: $text, language: Said::language($text, $lang))) !== [];
    }

    /** Whether the name of a thing says so already: "Free delivery". In a name one such word is enough. */
    public static function areInName(string $name, string $lang): bool
    {
        return self::areIn($name, $lang) || array_any(['included', 'for_free', 'is_free', 'is_included'], static fn (string $list): bool => Words::has($list, $name, Said::language($name, $lang)));
    }

    /** @param  list<string>  $sentences */
    public static function quoted(array $sentences): string
    {
        return implode(' · ', array_map(static function (string $said): string {
            [$before, $after] = Said::language($said, null) === 'ar' ? ['«', '»'] : ['“', '”'];

            return $before.Said::squeezed($said).$after;
        }, $sentences));
    }

    /** Whether a name that a model wrote has more in it than a name: a number, health, a family matter, a court or a bank code. */
    public static function isMoreThanAName(string $name, string $lang): bool
    {
        $lang = Said::language($name, $lang);

        return array_any((new Line(ref: '', text: $name, language: $lang))->facts(), static fn (Fact $fact): bool => in_array($fact->kind, self::NUMBERS, true)) || PrivateSubject::of([['text' => $name, 'lang' => $lang]]) !== null;
    }

    /**
     * Whether the whole sentence says that this is free or in the price, and no more: every word of it is known. "Two photos are included"
     * says how many, and the name of the thing does not.
     *
     * @param  list<string>  $names  what the thing is called
     */
    public static function isAll(Span $quote, array $names): bool
    {
        return self::isPlainYes($quote->sentence(PHP_INT_MAX), $names);
    }

    /**
     * Whether the sentence says it of this very thing, and maybe more: "The delivery is free, my boss must agree", read as a rule. "The
     * report must include all photos" and "the cake must be sugar free" are no gifts: other words stand between the two.
     *
     * @param  list<string>  $names
     */
    public static function isOf(Span $quote, array $names): bool
    {
        [$line, $here] = [$quote->line, $quote->sentence(PHP_INT_MAX)];
        $isBeside = static fn (array $one, array $other): bool => $one[1] <= $other[0]
            && Nearby::isOnly(['filler', 'is_words', 'any', 'fee'], mb_substr($line->text, $one[1], $other[0] - $one[1], 'UTF-8'), $line->lang());

        return array_any(ScopeGate::given($line), static fn (array $free): bool => $here->holds($free[0], $free[1])
            && array_any(Thing::places($names, $line), static fn (array $name): bool => $here->holds(...$name) && ($isBeside($name, $free) || $isBeside($free, $name) || Nearby::isInside($name[0], $name[1], [$free]))));
    }

    /**
     * Whether every word of the name was said in this call. The memory has it from another one too, and "Khalid" may stand in it.
     *
     * @param  list<Line>  $lines
     */
    public static function wasSaid(string $name, array $lines): bool
    {
        return array_all(preg_split('/[^\p{L}\p{N}]+/u', $name, flags: PREG_SPLIT_NO_EMPTY) ?: [], static fn (string $word): bool => array_any($lines, static fn (Line $line): bool => Thing::places([$word], $line) !== []));
    }

    /**
     * What anybody said about it later: a "no", a "not", a "but", a "sorry", or a question back with its answer.
     *
     * @param  list<Line>  $lines  the whole call
     * @param  list<string>  $names  what the thing is called
     * @return list<string> its sentences as they were said, in the order of the call; of a line that was not heard for sure without the numbers
     */
    public static function later(Span $quote, array $lines, array $names): array
    {
        $first = $quote->sentence(PHP_INT_MAX);
        $said = [];
        $behind = 0;
        foreach ($lines as $line) {
            if ($line->index < $quote->line->index) {
                continue;
            }
            $isFiller = Nearby::isOnly(['filler'], $line->text, $line->lang());
            // "Right" behind a question is its answer; else such words say nothing.
            if ($isFiller && ($said === [] || Answers::yes($line->text, $line->lang()) === [] && ! Words::has('tags', $line->text, $line->lang()) || ! self::asksPrice(end($said)[0], true, $names))) {
                continue;
            }
            $behind += $line === $quote->line || $isFiller ? 0 : 1;
            foreach (self::sentencesOf($line) as $here) {
                if ($line !== $quote->line || $here->from >= $first->to) {
                    $said[] = [$here, $behind <= self::NEAR, $behind <= self::CLOSE];
                }
            }
        }
        $asked = self::otherQuestions($said, $quote->line, $names);
        $isDoubt = array_map(static fn (array $one): bool => self::isDoubt($one[0], $one[1], $one[2], in_array($one[0]->line, $asked, true), $names), $said);
        $doubts = array_keys(array_filter($isDoubt));
        $show = count($doubts) > self::MOST_LATER ? [$doubts[0], end($doubts)] : $doubts;
        foreach ($said as $n => [$here, $isNear]) {
            if ($isDoubt[$n] || count($show) >= self::MOST_LATER || ! self::asksBack($here, $isNear, $quote->line, $names)) {
                continue;
            }
            $answer = array_find_key($said, static fn (array $one, int $at): bool => $at > $n && $one[0]->line->side !== $here->line->side);
            if ($answer !== null && self::isPlainYes($said[$answer][0], $names)) {
                continue;
            }
            $show = array_unique([...$show, $n, ...($answer === null ? [] : [$answer])]);
        }
        sort($show);

        return array_map(static function (int $n) use ($said): string {
            $here = self::shortened($said[$n][0]);

            return $here->line->clear ? $here->text() : self::withoutNumbers($here);
        }, array_slice($show, 0, self::MOST_LATER));
    }

    private static function withoutNumbers(Span $here): string
    {
        [$text, $at] = ['', $here->from];
        foreach ($here->line->facts() as $fact) {
            if (in_array($fact->kind, self::NUMBERS, true) && $here->holds($fact->start, $fact->end) && $fact->start >= $at) {
                $text .= mb_substr($here->line->text, $at, $fact->start - $at, 'UTF-8').'…';
                $at = $fact->end;
            }
        }

        return $text.mb_substr($here->line->text, $at, $here->to - $at, 'UTF-8');
    }

    /** @return list<Span> */
    private static function sentencesOf(Line $line): array
    {
        $all = [];
        foreach (Sentences::parts($line->text) as $part) {
            $here = (new Span($line, ...$part))->sentence(PHP_INT_MAX);
            $all[$here->from] = $here;
        }

        return array_values($all);
    }

    /**
     * The lines that answer a question about something else: the "no" to "Can you come at five?" says nothing about the delivery.
     *
     * @param  list<array{0: Span, 1: bool, 2: bool}>  $said
     * @param  list<string>  $names
     * @return list<Line>
     */
    private static function otherQuestions(array $said, Line $gift, array $names): array
    {
        $answers = [];
        foreach (array_slice($said, 1, preserve_keys: true) as $n => [$here]) {
            [$before, $isNear] = $said[$n - 1];
            if ($before->line !== $here->line && $before->line->side !== $here->line->side && Nearby::asksAnything($before->text(), $before->line->lang()) && ! self::asksBack($before, $isNear, $gift, $names)
                && ! self::isNamed($before, $names)) {
                $answers[] = $here->line;
            }
        }

        return $answers;
    }

    /** @param  list<string>  $names */
    private static function isDoubt(Span $here, bool $isNear, bool $isClose, bool $isAnswer, array $names): bool
    {
        [$line, $lang, $text] = [$here->line, $here->line->lang(), $here->text()];
        $stands = static fn (array $spans): bool => array_any($spans, static fn (array $words): bool => $here->holds($words[0], $words[1]));
        $isNamed = self::isNamed($here, $names);
        $isBut = array_any(Words::spans('but', $line->text, $lang), static fn (array $but): bool => $here->holds(...$but) && ! Nearby::isInside($but[0], $but[1], Words::spans('only_there', $line->text, $lang))
            && (! in_array(mb_strtolower(mb_substr($line->text, $but[0], $but[1] - $but[0], 'UTF-8')), self::BUT_OR_ON, true) || trim(mb_substr($line->text, $here->from, $but[0] - $here->from, 'UTF-8')) === ''));
        $isSlip = $stands(Words::spans('slip', $line->text, $lang));
        if ($isAnswer && ! $isNamed && ! $isBut) {
            return false;
        }
        // "Is it free or not?" waits for its answer ([asksBack]).
        if (! $isBut && ! $isSlip && self::asksPrice($here, $isNear, $names)) {
            return false;
        }
        $prices = array_filter([...ScopeGate::denied($line), ...ScopeGate::ownPrices($line)], static fn (array $words): bool => $here->holds($words[0], $words[1]));
        // "The fitting is not free" says it of the fitting.
        if ($prices !== [] && ! $isNamed && array_all($prices, static fn (array $words): bool => ScopeGate::namesOwn(new Span($line, $words[0], $words[1])))) {
            return false;
        }
        if ((! $isNear && ! $isNamed) || ($prices === [] && self::isPlainYes($here, $names))) {
            return false;
        }
        $yes = Answers::yes($line->text, $lang);
        $nots = array_filter([...Answers::no($line->text, $lang), ...self::notsIn($here)], static fn (array $not): bool => $here->holds($not[0], $not[1]) && ! Nearby::isInside($not[0], $not[1], $yes));
        // "We are not open on Friday" is about something else; "no", "that was not right" and "I can't promise" are about what was said.
        $isAboutIt = $isNamed || array_any(['this_one', 'hesitates', 'maybe'], static fn (string $list): bool => Words::has($list, $text, $lang));
        $isShort = count(Text::tokens($text, $lang)) <= self::SHORT;

        return $prices !== [] || (($isBut || $isSlip) && ($isClose || $isAboutIt || $nots !== [])) || (($nots !== [] || Nearby::isRefusal($text, $lang)) && ($isAboutIt || $isShort));
    }

    /** @return list<array{0: int, 1: int}> each "not" of the whole sentence: [Nearby::nots] sees only one part of it */
    private static function notsIn(Span $here): array
    {
        $parts = array_filter(Sentences::parts($here->line->text), static fn (array $part): bool => $here->holds(...$part));

        return array_merge(...array_map(static fn (array $part): array => Nearby::nots(new Span($here->line, ...$part)), array_values($parts)));
    }

    /** @param  list<string>  $names */
    private static function asksBack(Span $here, bool $isNear, Line $gift, array $names): bool
    {
        [$line, $lang] = [$here->line, $here->line->lang()];

        return self::asksPrice($here, $isNear, $names)
            || ($isNear && $line->side !== $gift->side && Nearby::asksAnything($here->text(), $lang) && Nearby::isOnly(self::REALLY, $here->text(), $lang));
    }

    /** @param  list<string>  $names */
    private static function asksPrice(Span $here, bool $isNear, array $names): bool
    {
        $line = $here->line;
        $prices = array_filter([...ScopeGate::given($line), ...ScopeGate::denied($line), ...ScopeGate::ownPrices($line)], static fn (array $words): bool => $here->holds($words[0], $words[1]));

        return $prices !== [] && Nearby::asksAnything($here->text(), $line->lang())
            && (self::isNamed($here, $names) || ($isNear && ! array_any($prices, static fn (array $words): bool => ScopeGate::namesOwn(new Span($line, ...$words)))));
    }

    /**
     * Whether it says no more than yes, or the same again: "of course", "yes, the delivery is free", "you pay nothing".
     *
     * @param  list<string>  $names
     */
    private static function isPlainYes(Span $here, array $names): bool
    {
        [$line, $text, $lang] = [$here->line, $here->text(), $here->line->lang()];
        $inside = static fn (array $spans): array => array_values(array_filter($spans, static fn (array $words): bool => $here->holds($words[0], $words[1])));
        [$given, $yes] = [$inside(ScopeGate::given($line)), $inside(Answers::yes($line->text, $lang))];
        $nots = array_filter(self::notsIn($here), static fn (array $not): bool => $here->holds($not[0], $not[1]) && ! Nearby::isInside($not[0], $not[1], [...$given, ...$yes]));
        if ($nots !== [] || Nearby::asksAnything($text, $lang) || array_any(self::LIMITS, static fn (string $list): bool => Words::has($list, $text, $lang)) || $inside(ScopeGate::denied($line)) !== [] || $inside(ScopeGate::ownPrices($line)) !== []) {
            return false;
        }

        $known = array_map(static fn (array $words): array => [$words[0] - $here->from, $words[1] - $here->from], [...$given, ...$yes, ...$inside(Thing::places($names, $line))]);

        return Nearby::isOnly(['filler', 'with_yes', 'yes_weak', 'yes_strong', 'thanks', 'friends', 'tags', 'any', 'fee', 'is_words'], $text, $lang, $known);
    }

    /** @param  list<string>  $names */
    private static function isNamed(Span $here, array $names): bool
    {
        return array_any(Thing::places($names, $here->line), static fn (array $name): bool => $here->holds(...$name));
    }

    /** Of a long sentence the part with the first "no" or "but", so that it is never cut in front of one. */
    private static function shortened(Span $here): Span
    {
        if ($here->to - $here->from <= self::LONG) {
            return $here;
        }
        [$line, $lang] = [$here->line, $here->line->lang()];
        $words = array_filter([...Nearby::nots($here), ...Answers::no($line->text, $lang), ...Words::spans('but', $line->text, $lang), ...Words::spans('slip', $line->text, $lang), ...ScopeGate::ownPrices($line)], static fn (array $one): bool => $here->holds($one[0], $one[1]));

        return $words === [] ? $here : (new Span($line, ...array_slice(min($words), 0, 2)))->clause();
    }
}

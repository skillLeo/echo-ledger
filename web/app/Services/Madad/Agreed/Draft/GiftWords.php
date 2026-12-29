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
 * "The delivery is free": such a line stands in the words that were said, in quotation marks. Nobody can tell from every "but" behind it
 * whether it still holds, so our reading never writes that something is in the price. Only a tap of the owner does ([inPrice]).
 *
 * The page has the sentence of the gift alone ([sentences]). What was said about it later ([later]) is for the owner's own eyes and
 * stands on no page, so a sentence that has nothing to do with it does no harm there.
 */
final class GiftWords
{
    /** So many later sentences stand beside the first one. */
    public const MOST_LATER = 2;

    /** As long as a field of "Check" may be: the owner can still change the name beside it. */
    public const LETTERS = 300;

    /** So many lines behind it a "but" without a name is still about it. */
    private const NEAR = 4;

    /** "We can't.", "That is not possible." */
    private const SHORT = 4;

    /** "Really?", "Are you sure?", and nothing more. */
    private const REALLY = ['filler', 'with_yes', 'yes_weak', 'yes_strong', 'tags', 'tag_ends', 'asks_again', 'asks_agreement', 'this_one', 'is_words'];

    /** Of a longer sentence only the part with the "no" is shown. */
    private const LONG = 160;

    /** What no page has in its words. */
    private const NEVER = ['amount', 'percent', 'date', 'day'];

    /** What it has not in its words when they stand beside a value. */
    private const NOT_BESIDE = [...self::NEVER, 'number', 'weekday', 'month', 'time', 'code', 'duration'];

    /** A number of any kind, in digits or in words. "Fifteen" can be the lowest price of the owner. */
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

    /** Whether a number stands in these words, however it was said. */
    public static function haveNumber(string $text, ?string $lang): bool
    {
        return self::numbersIn(new Line(ref: '', text: $text, language: Said::language($text, $lang)), 0, PHP_INT_MAX) !== [];
    }

    /**
     * How the gift can stand in its words on a page. The other person reads them, so what is about something else stays behind: a number or
     * a private matter beside the gift goes with its part of the sentence ("the boxes are 3,200, and the delivery is free"). A number that
     * can be about something else is a "…", and then the owner is asked. So is each amount and each day, which stand in no words of a page.
     *
     * @param  list<string>  $names  what the thing is called
     * @param  bool  $hasSecrets  the owner has private numbers: nobody can tell that a number in a call is none of them
     * @return list<array{0: string, 1: bool}> the best first; true: the owner is asked what goes with it
     */
    public static function sentences(Span $quote, array $names, bool $hasSecrets): array
    {
        [$whole, $line] = [$quote->sentence(self::LETTERS - 2), $quote->line];
        $lang = $line->lang();
        $gift = array_find(ScopeGate::given($line), static fn (array $words): bool => $quote->touches(...$words)) ?? [$quote->from, $quote->to];
        $part = self::withoutAnd((new Span($line, ...$gift))->clause());
        $around = mb_substr($line->text, $whole->from, max(0, $part->from - $whole->from), 'UTF-8').' … '.mb_substr($line->text, $part->to, max(0, $whole->to - $part->to), 'UTF-8');
        $isIf = Said::isIf($whole->text(), $lang);
        // "Free, but …", "free, if …", "free, not …": without that part it would say more than was said.
        $isMore = $isIf || array_any(self::LIMITS, static fn (string $list): bool => Words::has($list, $around, $lang)) || array_any(self::notsIn($whole), static fn (array $not): bool => ! $part->holds(...$not));
        $isPrivate = self::isPrivateSubject($around, $lang);
        $isBeside = array_any(self::numbersIn($line, $whole->from, $whole->to), static fn (Fact $fact): bool => ! $part->holds($fact->start, $fact->end));
        $here = $isPrivate || ($isBeside && ! $isMore) ? $part : $whole;

        $isOpen = $hasSecrets || self::isJoined($part) || ($here === $whole && $isBeside && ! $isIf);
        // "The medical test is free" is only called so; "free for my wife's operation" is more than that.
        $called = array_reduce(Thing::places($names, $line), static fn (string $text, array $name): string => str_replace(mb_substr($line->text, $name[0], $name[1] - $name[0], 'UTF-8'), ' ', $text), $part->text());
        $isAsked = ($isPrivate && $isMore) || self::isPrivateSubject($called, $lang);

        return array_map(static fn (array $one): array => [$one[0], $isAsked || array_any($one[1], static fn (Fact $fact): bool => $isIf || $part->touches($fact->start, $fact->end) || in_array($fact->kind, self::NUMBERS, true))],
            self::ways($here, $isOpen ? self::NUMBERS : []));
    }

    /**
     * The same for a line that only its writer called free: the sentence that it was made of.
     *
     * @return list<array{0: string, 1: bool}>
     */
    public static function ofNoGift(string $sentence, string $lang, bool $hasSecrets): array
    {
        $line = new Line(ref: '', text: $sentence, language: $lang);
        $isPrivate = self::isPrivateSubject($sentence, $line->lang());

        return array_map(static fn (array $one): array => [$one[0], $isPrivate || $one[1] !== []], self::ways(new Span($line, 0, mb_strlen($sentence, 'UTF-8')), $hasSecrets ? self::NUMBERS : []));
    }

    /** @return list<Fact> */
    private static function numbersIn(Line $line, int $from, int $to): array
    {
        return array_values(array_filter($line->facts(), static fn (Fact $fact): bool => in_array($fact->kind, self::NUMBERS, true) && $fact->start >= $from && $fact->end <= $to));
    }

    /** "and the delivery is free": the "and" goes with what is left behind. */
    private static function withoutAnd(Span $part): Span
    {
        $and = array_find(Words::spans('just_and', $part->line->text, $part->line->lang()), static fn (array $and): bool => $and[0] === $part->from);

        return $and === null ? $part : new Span($part->line, $and[1] + strspn(mb_substr($part->line->text, $and[1], null, 'UTF-8'), ' '), $part->to);
    }

    /** Whether something is joined on in the part with a number: "my lowest is fifteen and the delivery is free". */
    private static function isJoined(Span $part): bool
    {
        $numbers = self::numbersIn($part->line, $part->from, $part->to);
        if ($numbers === []) {
            return false;
        }
        $text = $part->text();
        foreach ($numbers as $fact) {
            $text = str_replace(mb_substr($part->line->text, $fact->start, $fact->end - $fact->start, 'UTF-8'), ' ', $text);
        }
        preg_match_all('/(?<!\pL)و\pL+/u', $text, $words);

        return Words::has('just_and', $text, $part->line->lang()) || array_any($words[0], static fn (string $word): bool => ! Words::has('no_and', $word, 'ar'));
    }

    /**
     * Whether these words are about health, a family matter, a court or a bank code, or stand in a language in which nobody can look for it.
     */
    private static function isPrivateSubject(string $text, string $lang): bool
    {
        return preg_match('/\pL/u', $text) === 1 && PrivateSubject::of([['text' => $text, 'lang' => $lang]]) !== null;
    }

    /**
     * @param  list<string>  $never  what may not stand in the first way either
     * @return list<array{0: string, 1: list<Fact>}> the words, and what is left out of them
     */
    private static function ways(Span $here, array $never): array
    {
        $ways = [];
        foreach ([$never, [...$never, ...self::NEVER], self::NOT_BESIDE] as $n => $kinds) {
            $out = array_values(array_filter($here->line->facts(), static fn (Fact $fact): bool => in_array($fact->kind, $kinds, true) && $here->holds($fact->start, $fact->end)));
            [$text, $at] = ['', $here->from];
            foreach ($out as $fact) {
                if ($fact->start >= $at) {
                    $text .= mb_substr($here->line->text, $at, $fact->start - $at, 'UTF-8').'…';
                    $at = $fact->end;
                }
            }
            $text .= mb_substr($here->line->text, $at, $here->to - $at, 'UTF-8');
            if (($n === 0 || $out !== []) && preg_match('/\pL/u', $text) === 1) {
                $ways[] = [$out === [] ? $text : (string) preg_replace('/…[\s….۔]*…|…[.۔]+/u', '…', $text), $out];
            }
        }

        return $ways;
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

            return self::ways($here, $here->line->clear ? [] : self::NUMBERS)[0][0] ?? '…';
        }, array_slice($show, 0, self::MOST_LATER));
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

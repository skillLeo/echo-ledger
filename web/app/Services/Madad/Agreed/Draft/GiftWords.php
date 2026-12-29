<?php

declare(strict_types=1);

namespace App\Services\Madad\Agreed\Draft;

use App\Services\Madad\Agreed\PageMoney;
use App\Services\Madad\Facts\Answers;
use App\Services\Madad\Facts\Line;
use App\Services\Madad\Facts\Nearby;
use App\Services\Madad\Facts\ScopeGate;
use App\Services\Madad\Facts\Sentences;
use App\Services\Madad\Facts\Span;
use App\Services\Madad\Facts\Thing;
use App\Services\Madad\Facts\Words;
use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\KeyFacts;
use App\Services\Madad\KeyFacts\Text;

/**
 * "The delivery is free": such a line stands in the words that were said, in quotation marks. Nobody can tell from every "but" behind it
 * whether it still holds, so our reading never writes that something is in the price. Only a tap of the owner does ([inPrice]).
 *
 * What was said about it later stands beside it ([later]). That only chooses which words are shown: whatever it misses, nothing false
 * is said.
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

    /** With one of these a yes is not a whole one: "yes, for now", "yes, if you take two". */
    private const LIMITS = ['but', 'slip', 'condition', 'hesitates', 'maybe', 'usual', 'roughly', 'for_the_moment', 'only_there'];

    /** A "but" with one of these is about what something costs, or when it holds: "but only with the big package", "but we charge for it". */
    private const ABOUT_A_PRICE = ['condition', 'only_there', 'usual', 'for_the_moment', 'fee', 'i_said', 'told', 'asks_again', 'decides', 'rejected', 'pays', 'limit_before'];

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

    /** Whether these words are about health, a family matter, a court or a bank code. */
    public static function isPrivateSubject(string $text, ?string $lang): bool
    {
        return ! in_array(PrivateSubject::of([['text' => $text, 'lang' => $lang]]), [null, PrivateSubject::UNREAD], true);
    }

    /**
     * Whether one of the owner's private numbers stands in these words, also without its money and as "twenty six" for twenty six
     * thousand.
     *
     * @param  list<array{0: int, 1: string}>  $private  in the smallest money, each with its money
     */
    public static function hasPrivateNumber(string $text, ?string $lang, array $private): bool
    {
        foreach ($private === [] ? [] : KeyFacts::read($text, Said::language($text, $lang)) as $fact) {
            foreach ([$fact->value, $fact->withOne ?? null, ...array_column($fact->also, 1)] as $value) {
                $values = is_numeric($value) ? [(float) $value, ...(float) $value < 1000 ? [$value * 1000] : []] : [];
                if (array_any($private, static fn (array $one): bool => array_any($values, static fn (float $said): bool => (int) round($said * 10 ** PageMoney::places($one[1])) === $one[0]))) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * How the gift can stand in its words: its whole sentence first, then the same with a "…" for each amount and each day, which stand
     * in no words of a page. At last only the part that says it.
     *
     * @return non-empty-list<array{0: string, 1: bool}> the best first; true: what is left out belongs to the gift ("free above 500 riyals")
     */
    public static function sentences(Span $quote): array
    {
        $whole = $quote->sentence(self::LETTERS - 2);
        $gift = array_find(ScopeGate::given($quote->line), static fn (array $words): bool => $quote->touches(...$words)) ?? [$quote->from, $quote->to];
        $clause = (new Span($quote->line, ...$gift))->clause();
        $isIf = Said::isIf($whole->text(), $quote->line->lang());

        $ways = array_map(static fn (array $one): array => [$one[0], array_any($one[1], static fn (Fact $fact): bool => $isIf || $clause->touches($fact->start, $fact->end))], self::ways($whole));

        return [...$ways, [$clause->text(), true]];
    }

    /** @return list<array{0: string, 1: list<Fact>}> the words, and what is left out of them */
    private static function ways(Span $here): array
    {
        $ways = [[$here->text(), []]];
        foreach ([self::NEVER, self::NOT_BESIDE] as $kinds) {
            $out = array_values(array_filter($here->line->facts(), static fn (Fact $fact): bool => in_array($fact->kind, $kinds, true) && $here->holds($fact->start, $fact->end)));
            [$text, $at] = ['', $here->from];
            foreach ($out as $fact) {
                if ($fact->start >= $at) {
                    $text .= mb_substr($here->line->text, $at, $fact->start - $at, 'UTF-8').'…';
                    $at = $fact->end;
                }
            }
            $text .= mb_substr($here->line->text, $at, $here->to - $at, 'UTF-8');
            if ($out !== [] && preg_match('/\pL/u', $text) === 1) {
                $ways[] = [(string) preg_replace('/…[\s….۔]*…|…[.۔]+/u', '…', $text), $out];
            }
        }

        return $ways;
    }

    /**
     * What anybody said about it later: a "no", a "not", a "but", a "sorry", or a question back with its answer.
     *
     * @param  list<Line>  $lines  the whole call
     * @param  list<string>  $names  what the thing is called
     * @return list<array{0: string, 1: list<string>}> the line and how its words can stand, the whole sentence first, in the order of the call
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
                    $said[] = [$here, $behind <= self::NEAR];
                }
            }
        }
        $asked = self::otherQuestions($said, $quote->line, $names);
        $isDoubt = array_map(static fn (array $one): bool => self::isDoubt($one[0], $one[1], in_array($one[0]->line, $asked, true), $names), $said);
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

        return array_map(static fn (int $n): array => [$said[$n][0]->line->ref, array_column(self::ways(self::shortened($said[$n][0])), 0)], array_slice($show, 0, self::MOST_LATER));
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
     * @param  list<array{0: Span, 1: bool}>  $said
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
    private static function isDoubt(Span $here, bool $isNear, bool $isAnswer, array $names): bool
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
        // "We are not open on Friday" and "but my wife is ill" are about something else; "no", "that was not right" and "I can't promise"
        // are about what was said.
        $has = static fn (string $list): bool => Words::has($list, $text, $lang);
        $isAboutIt = $isNamed || $prices !== [] || count(Text::tokens($text, $lang)) <= self::SHORT || array_any(['this_one', 'hesitates', 'maybe'], $has);
        if (! $isNamed && $prices === [] && self::isPrivateSubject($text, $lang)) {
            return false;
        }

        return $prices !== [] || (($isBut || $isSlip) && ($isAboutIt || array_any(self::ABOUT_A_PRICE, $has) || array_any($line->facts(), static fn (Fact $fact): bool => in_array($fact->kind, ['amount', 'percent'], true) && $here->holds($fact->start, $fact->end)))) || (($nots !== [] || Nearby::isRefusal($text, $lang)) && $isAboutIt);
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

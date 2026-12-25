<?php

declare(strict_types=1);

namespace App\Services\Madad\Facts;

use App\Services\Madad\KeyFacts\Book;
use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\KeyFacts;
use App\Services\Madad\KeyFacts\Text;

/**
 * What an answer says. There are two kinds of yes. A strong one closes a deal by itself ("agreed", "منظور ہے"): behind it
 * people already talk about the contract. A weak one ("okay", "تمام") is said all day long to show that one listens, so it
 * counts only when nothing else is said that we do not know.
 */
final class Answers
{
    /** Words that take a yes back, or keep it open, wherever they stand behind it. */
    private const SPOILS = ['rejected', 'condition', 'hesitates', 'take_back', 'but', 'maybe', 'change', 'limit_in_clause'];

    /** So many small words may stand between "send" and "the contract". */
    private const BETWEEN = 3;

    /** Words that may stand around a yes without changing it. */
    private const SMALL = ['filler', 'with_yes', 'yes_strong', 'yes_weak'];

    /**
     * Where a yes stands: the shared answer book and our own lists. "No problem" and "ما في مشكلة" are one, whatever
     * words they hold.
     *
     * @return list<array{0: int, 1: int}> in characters
     */
    public static function yes(string $text, string $lang): array
    {
        return [...Words::spans('yes_strong', $text, $lang), ...Words::spans('yes_weak', $text, $lang), ...self::inBook('yes', $text, $lang)];
    }

    /**
     * What somebody says who has agreed: "when do we start?", or that the papers are to be sent: "invoice بھیج دیں", "ابعتلي
     * العقد", "please prepare the agreement". The two words may stand a little apart, in the order of any language.
     *
     * @return list<array{0: int, 1: int}>
     */
    public static function seals(string $text, string $lang): array
    {
        $spans = Words::spans('seals', $text, $lang);
        $sends = Words::spans('sends', $text, $lang);
        $line = new Line(ref: '', text: $text, language: $lang);
        foreach ($sends === [] ? [] : Words::spans('papers', $text, $lang) as [$from, $to]) {
            $part = (new Span($line, $from, $to))->clause();
            foreach ($sends as [$start, $end]) {
                $between = $start >= $to ? [$to, $start] : [$end, $from];
                if ($part->holds($start, $end) && Nearby::words($line, ...$between) <= self::BETWEEN && Nearby::isOnly(['links', 'filler', 'with_yes', 'before_thing', 'in_front'], mb_substr($text, $between[0], $between[1] - $between[0], 'UTF-8'), $lang)) {
                    $spans[] = [min($from, $start), max($to, $end)];
                }
            }
        }

        return $spans;
    }

    /** @return list<array{0: int, 1: int}> */
    public static function no(string $text, string $lang): array
    {
        return self::inBook('no', $text, $lang);
    }

    /** @return list<array{0: int, 1: int}> */
    private static function inBook(string $wanted, string $text, string $lang): array
    {
        $tokens = Text::tokens($text, $lang);
        $book = Book::for($lang);
        $spans = [];
        for ($i = 0; $i < count($tokens); $i += $length) {
            [$answer, $length] = $book->at('answer', $tokens, $i) ?? [null, 1];
            if ($answer === $wanted) {
                $spans[] = [$tokens[$i]->start, $tokens[$i + $length - 1]->end];
            }
        }

        return $spans;
    }

    /**
     * The answer says yes to this value and takes nothing of it back.
     *
     * @param  string  $rest  what the same person says in the same breath, in the next lines
     * @param  list<string>  $topicWords  what the source calls the thing it is about
     */
    public static function isClearYes(string $text, string $rest, string $lang, Value $value, array $topicWords, bool $mustBeStrong): bool
    {
        $all = trim("{$text} {$rest}");
        if (Nearby::free('never_yes', new Line(ref: '', text: $all, language: $lang)) !== [] || in_array(KeyFacts::answer($all, $lang), ['no', 'not yet'], true) || self::isDenied($all, $lang, $value)) {
            return false;
        }

        return self::isStrong($text, $all, $lang, $value, $topicWords) || (! $mustBeStrong && self::isWeak($text, $rest, $lang, $value, $topicWords));
    }

    /** @param  list<string>  $topicWords */
    private static function isStrong(string $text, string $all, string $lang, Value $value, array $topicWords): bool
    {
        foreach (Words::spans('yes_strong', $text, $lang) as [$from, $to]) {
            $before = mb_substr($text, 0, $from, 'UTF-8');
            $isKnown = Nearby::isOnly([...self::SMALL, 'thanks'], $before, $lang, self::again($before, $lang, $value, $topicWords));
            if ($isKnown && self::isWhole($text, $to, $lang, self::again($text, $lang, $value, $topicWords)) && ! self::isAsked(self::sentence($text, $to), $lang) && ! self::isSpoiled(mb_substr($all, $to, null, 'UTF-8'), $lang, $value)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Every word of the answer is known to belong to a yes: the yes itself, the same value again, what it is about, "that
     * works for me", a name. No list of words could name everything that takes a yes back: "okay, I will ask my boss".
     *
     * @param  list<string>  $topicWords
     */
    private static function isWeak(string $text, string $rest, string $lang, Value $value, array $topicWords): bool
    {
        if (self::yes($text, $lang) === [] || self::isAsked($text, $lang) || self::isSpoiled("{$text} {$rest}", $lang, $value)) {
            return false;
        }

        return Nearby::isOnly(self::SMALL, $text, $lang, [...self::seals($text, $lang), ...self::again($text, $lang, $value, $topicWords), ...self::names($text, $lang)])
            && (Words::startsWith('then_next', $rest, $lang) || self::startsWithSeal($rest, $lang) || Nearby::isOnly([...self::SMALL, 'thanks'], $rest, $lang, self::again($rest, $lang, $value, $topicWords)));
    }

    /**
     * "Agreed in principle", "منظور ہے پہلے کنٹریکٹ دیکھ لوں": what follows without a pause limits the yes, unless it begins
     * with a word we know or a day ("done, we start tomorrow").
     *
     * @param  list<array{0: int, 1: int}>  $free
     */
    private static function isWhole(string $text, int $to, string $lang, array $free): bool
    {
        $line = new Line(ref: '', text: $text, language: $lang);
        $next = Nearby::wordAfter((new Span($line, $to - 1, $to))->clause(), $to);
        array_push($free, ...self::seals($text, $lang), ...array_map(static fn (Fact $fact): array => [$fact->start, $fact->end], $line->facts()));
        foreach ([...self::SMALL, 'thanks', 'then_next', 'calls'] as $list) {
            array_push($free, ...Words::spans($list, $text, $lang));
        }

        return $next === null || Nearby::isInside($next[0], $next[1], $free);
    }

    /** The next thing they say is about the papers or the start. */
    private static function startsWithSeal(string $text, string $lang): bool
    {
        $first = Text::tokens($text, $lang)[0] ?? null;

        return $first !== null && in_array($first->start, array_column(self::seals($text, $lang), 0), true);
    }

    private static function sentence(string $text, int $at): string
    {
        [$from, $to] = Sentences::around($text, $at, $at, clauses: false);

        return mb_substr($text, $from, $to - $from, 'UTF-8');
    }

    /** "Agreed?", "okay, with tax?"; but "agreed, when do we sign?" and "agreed, where do I send the logo?" leave nothing open. */
    private static function isAsked(string $text, string $lang): bool
    {
        $line = new Line(ref: '', text: $text, language: $lang);
        $seals = array_column(self::seals($text, $lang), 0);
        foreach (Sentences::parts($text) as [$from, $to]) {
            $part = new Span($line, $from, $to);
            $isNextStep = $from > 0 && Nearby::stands('asks_next', $part, 'clause');
            if (preg_match('/^\s*[?؟]/u', mb_substr($text, $to, null, 'UTF-8')) === 1 && ! $isNextStep && ! in_array(Nearby::firstWord($part), $seals, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A "not" anywhere in the answer: "okay, I don't want to cancel it". Only "no problem" and the like hold one and are a
     * yes, and "not included" when just that was offered.
     */
    public static function isDenied(string $text, string $lang, Value $value): bool
    {
        $free = $value->value === 'not_included' ? Words::spans('not_included', $text, $lang) : [];
        $line = new Line(ref: '', text: $text, language: $lang);
        foreach (Sentences::parts($text) as [$from, $to]) {
            if (Nearby::nots(new Span($line, $from, $to), $free) !== []) {
                return true;
            }
        }

        return false;
    }

    /** Something in [$text] takes the yes back or asks for more: a "but", a condition, another value. */
    private static function isSpoiled(string $text, string $lang, Value $value): bool
    {
        $line = new Line(ref: '', text: $text, language: $lang);
        $free = array_merge(self::yes($text, $lang), self::seals($text, $lang), ...array_map(static fn (string $list): array => Words::spans($list, $text, $lang), ['then_next', 'with_yes']));
        foreach (self::SPOILS as $list) {
            foreach (Nearby::free($list, $line) as [$from, $to]) {
                if (! Nearby::isInside($from, $to, $free)) {
                    return true;
                }
            }
        }

        $facts = array_values(array_filter($line->facts(), static fn (Fact $fact): bool => ! Nearby::isInside($fact->start, $fact->end, $free)));

        return self::isOther($facts, $value, ['amount', 'percent', 'number']);
    }

    /**
     * Where the answer says the same value again, or names what it is about.
     *
     * @param  list<string>  $topicWords
     * @return list<array{0: int, 1: int}>
     */
    public static function again(string $text, string $lang, Value $value, array $topicWords): array
    {
        $same = array_filter(KeyFacts::read($text, $lang), static fn (Fact $fact): bool => ($value->fact !== null && KeyFacts::same($value->fact, $fact)) || ($fact->kind === 'per' && $fact->value === $value->per));
        $spans = [...Words::places($topicWords, $text, $lang), ...array_map(static fn (Fact $fact): array => [$fact->start, $fact->end], array_values($same))];
        foreach (ScopeGate::listsOf($value) as $list) {
            array_push($spans, ...Words::spans($list, $text, $lang));
        }

        return $spans;
    }

    /**
     * One of [$facts] is a value of these kinds, and not this one.
     *
     * @param  list<Fact>  $facts
     * @param  list<string>  $kinds
     */
    public static function isOther(array $facts, Value $value, array $kinds, int $from = 0): bool
    {
        foreach ($facts as $fact) {
            if ($fact->start >= $from && in_array($fact->kind, $kinds, true) && ($value->fact === null || ! KeyFacts::same($value->fact, $fact))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Who the yes is said to: one word behind "يا" or "mr", or in front of "bhai".
     *
     * @return list<array{0: int, 1: int}>
     */
    private static function names(string $text, string $lang): array
    {
        $line = new Span(new Line(ref: '', text: $text, language: $lang), 0, mb_strlen($text, 'UTF-8'));
        $names = [];
        foreach (Words::spans('calls', $text, $lang) as [$from, $to]) {
            $name = Nearby::wordAfter($line, $to);
            array_push($names, [$from, $to], ...($name === null ? [] : [$name]));
        }
        foreach (Words::spans('called', $text, $lang) as [$from, $to]) {
            $name = Nearby::wordBefore($line, $from);
            array_push($names, [$from, $to], ...($name === null ? [] : [$name]));
        }

        return $names;
    }
}

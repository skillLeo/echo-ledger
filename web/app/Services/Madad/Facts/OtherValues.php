<?php

declare(strict_types=1);

namespace App\Services\Madad\Facts;

use App\Services\Madad\KeyFacts\Book;
use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\KeyFacts;
use App\Services\Madad\KeyFacts\Text;

/** Other values in the same line: a range, a choice, or a second one that takes the place of the first. */
final class OtherValues
{
    private const NUMBERS = ['amount', 'number', 'percent', 'duration', 'date', 'time', 'code'];

    private const DAYS = ['date', 'day', 'weekday', 'month', 'time'];

    /** So many words may stand between a value and the "sorry" that takes it back. */
    private const SORRY = 4;

    /** "4 to 5 thousand", "چار پانچ ہزار", "14 أو 15 يناير", "between four and five": neither of the two is it. */
    public static function isRange(Line $line, Fact $fact): bool
    {
        $isDay = in_array($fact->kind, self::DAYS, true);
        $family = $isDay ? self::DAYS : ['amount', 'number', 'percent', 'duration'];
        // "Eight five" for 8,500 is one price in two numbers.
        $all = array_values(array_filter($line->facts(), static fn (Fact $f): bool => in_array($f->kind, $family, true) && ($f->start < $fact->start || $f->end > $fact->end)));
        $all[] = $fact;
        usort($all, static fn (Fact $a, Fact $b): int => $a->start <=> $b->start);
        foreach ($all as $n => $one) {
            $next = $all[$n + 1] ?? null;
            if ($next !== null && in_array($fact->start, [$one->start, $next->start], true) && self::isLinked($line, $one, $next, $isDay)) {
                return true;
            }
        }

        return false;
    }

    private static function isLinked(Line $line, Fact $one, Fact $next, bool $isDay): bool
    {
        $lang = $line->lang();
        $fold = static fn (array $list): array => array_map(static fn (string $word): string => Text::fold($word, $lang), $list);
        $between = mb_substr($line->text, $one->end, $next->start - $one->end, 'UTF-8');
        $words = array_values(array_diff(array_map(static fn ($token): string => $token->word, Text::tokens($between, $lang)), ['the', 'a', 'an']));
        $link = Book::data()['range_link'];
        if ($words === []) {
            // "chaar paanch hazaar", "4-5", "جمعرات جمعہ". A comma or a full stop parts them, "Thursday 14 January" is one
            // day, and in "five five thousand" somebody only starts again.
            // "300 riyals one hour": the first one is whole, the second says something else.
            if (! $isDay && $one->unit !== null && $one->kind !== $next->kind) {
                return false;
            }
            $isPair = $isDay ? $one->kind === $next->kind && $one->value !== $next->value && ! self::isDenied($line, $one) : ! self::isStutter($one, $next, $lang);

            return $isPair && preg_match('/^[\s\-–—~]*$/u', $between) === 1;
        }
        if (count($words) !== 1) {
            return false;
        }
        $before = Text::tokens(mb_substr($line->text, 0, $one->start, 'UTF-8'), $lang);

        return in_array($words[0], $fold($link['words']), true)
            || ($before !== [] && in_array(end($before)->word, $fold($link['between']), true) && in_array($words[0], $fold(['and', 'و', 'اور', 'aur']), true));
    }

    /** "مو الخميس الأحد": the first of the two is only named to be put away. */
    private static function isDenied(Line $line, Fact $one): bool
    {
        return array_filter($line->facts(), static fn (Fact $not): bool => $not->kind === 'not' && $not->end <= $one->start && Nearby::words($line, $not->end, $one->start) === 0) !== [];
    }

    /** "Five five thousand", "پانچ پانچ ہزار": the first word is said twice. */
    private static function isStutter(Fact $one, Fact $next, string $lang): bool
    {
        $words = static fn (Fact $fact): array => array_map(static fn ($token): string => $token->word, Text::tokens($fact->text, $lang));

        return count($words($one)) === 1 && $words($one)[0] === ($words($next)[0] ?? null);
    }

    /**
     * A second value takes the place of this one: "four thousand, sorry, five thousand", "it is 5,000 but for you 4,500",
     * "four thousand uh five thousand".
     */
    public static function isGone(Line $line, Fact $fact): bool
    {
        $lang = $line->lang();
        $sentence = (new Span($line, $fact->start, $fact->end))->sentence(PHP_INT_MAX);
        if (self::isGivenUp($line, $sentence, $fact)) {
            return true;
        }
        foreach ($line->facts() as $next) {
            if ($next->start < $fact->end || ! in_array($next->kind, self::NUMBERS, true)) {
                continue;
            }
            $between = mb_substr($line->text, $fact->end, $next->start - $fact->end, 'UTF-8');
            $free = [...Words::spans('harmless', $between, $lang), ...Answers::yes($between, $lang)];
            $sorry = array_filter(Words::spans('take_back', $between, $lang), static fn (array $span): bool => ! Nearby::isInside($span[0], $span[1], $free));
            $words = Text::tokens($between, $lang);
            // "Sorry" right behind the value is for it, however long the excuse is.
            if ($sorry !== [] && (count($words) <= self::SORRY || current($sorry)[0] === $words[0]->start)) {
                return true;
            }
            if ($next->kind !== $fact->kind || ! $sentence->holds($next->start, $next->end)) {
                return false;
            }

            // "5,000 or do we make it 4,500?" leaves both open.
            return ! KeyFacts::same($fact, $next) && ! Sentences::isAsked($line->text, $next->end) && (self::givesWay($between, $lang) || ($words !== [] && Nearby::isOnly(['filler'], $between, $lang)));
        }

        return false;
    }

    /** "That makes 5,000. But as you take two, I give you both for 4,500.": the next sentence makes a better offer for the same. */
    private static function isGivenUp(Line $line, Span $sentence, Fact $fact): bool
    {
        if (! in_array($fact->kind, ['amount', 'number'], true) || ! is_numeric($fact->value)) {
            return false;
        }
        $lang = $line->lang();
        $first = array_find(Sentences::parts($line->text), static fn (array $part): bool => $part[0] >= $sentence->to);
        if ($first === null) {
            return false;
        }
        $next = (new Span($line, $first[0], $first[1]))->sentence(PHP_INT_MAX);

        return Words::startsWith('but_then', $next->text(), $lang) && Words::has('gives_for', $next->text(), $lang)
            && array_any($line->facts(), static fn (Fact $other): bool => $next->holds($other->start, $other->end) && $other->kind === $fact->kind && is_numeric($other->value) && $other->value < $fact->value && $other->value >= $fact->value / 2);
    }

    /** "But for you I make it": and then the second value follows. "And we can do the app for" names another thing. */
    public static function givesWay(string $between, string $lang): bool
    {
        foreach (Words::spans('gives_way', $between, $lang) as [$from]) {
            $behind = mb_substr($between, $from, null, 'UTF-8');
            if (Nearby::isOnly(['gives_way', 'filler', 'with_yes', 'yes_weak', 'links', 'ends_offer', 'fee'], $behind, $lang)) {
                return true;
            }
        }

        return false;
    }
}

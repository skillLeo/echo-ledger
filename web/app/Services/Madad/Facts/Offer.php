<?php

declare(strict_types=1);

namespace App\Services\Madad\Facts;

use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\KeyFacts;
use App\Services\Madad\KeyFacts\Text;

/**
 * What a yes would be for: the words that were said, the value the reader found in them, and what the source calls the
 * thing. An answer that says the value again is an answer to exactly this, whatever was said in between.
 */
final readonly class Offer
{
    /** People leave out "thousand" and "lakh" when they say a price again: "twelve nine" is 12,900, "پچاس" is 50,000. */
    private const LEFT_OUT = [1000, 100_000, 10_000_000];

    private const DAYS = ['date', 'weekday', 'day', 'month', 'time'];

    /** People who haggle stay within this many times the price. */
    private const HAGGLED = 4;

    /** A shorter word tells too little about what an answer is for. */
    private const LETTERS = 3;

    /** Words that are in every other sentence, so they name nothing. */
    private const SMALL = ['links', 'filler', 'with_yes', 'tags', 'yes_strong', 'yes_weak', 'ends_offer', 'is_words', 'will_words', 'of_it', 'asks', 'asks_first', 'asks_agreement', 'moves_on', 'not_words', 'any', 'thanks', 'but', 'take_back'];

    /** @param  list<string>  $topicWords  what the source calls the thing it is about */
    public function __construct(public Span $quote, public ?Value $value, public array $topicWords = []) {}

    /**
     * Where [$text] says the value itself again, in full or as people shorten it.
     *
     * @return list<array{0: int, 1: int}> in characters
     */
    public function said(string $text, string $lang): array
    {
        $value = $this->value?->fact;
        if ($value === null) {
            return [];
        }
        $line = new Line(ref: '', text: $text, language: $lang);
        $facts = $line->facts();
        $spans = [];
        foreach ($facts as $n => $fact) {
            $next = $facts[$n + 1] ?? null;
            if (KeyFacts::same($value, $fact) || $this->isSameDay($fact)) {
                $spans[] = [$fact->start, $fact->end];
            } elseif (self::isShort($value, $fact, null) && ! self::isCount($line, $fact->end)) {
                $spans[] = [$fact->start, $fact->end];
            } elseif ($next !== null && Nearby::words($line, $fact->end, $next->start) === 0 && self::isShort($value, $fact, $next) && ! self::isCount($line, $next->end)) {
                $spans[] = [$fact->start, $next->end];
            }
        }

        return [...$spans, ...array_values(array_filter($this->sameWords($line), static fn (array $span): bool => ! self::isCount($line, $span[1])))];
    }

    /**
     * Where [$text] says a word of the thing itself: "the back" for "let them come in from the back". It tells what an answer
     * is about where there is no value to say again.
     *
     * @return list<array{0: int, 1: int}>
     */
    public function touched(string $text, string $lang): array
    {
        $words = [];
        $said = $this->quote->text();
        $own = $this->quote->line->lang();
        $small = array_merge(...array_map(static fn (string $list): array => Words::spans($list, $said, $own), self::SMALL));
        foreach (Text::tokens($said, $own) as $token) {
            if (mb_strlen($token->word, 'UTF-8') >= self::LETTERS && ! Nearby::isInside($token->start, $token->end, $small)) {
                $words[] = $token->text;
            }
        }

        return Words::places($words, $text, $lang);
    }

    /**
     * Everything in [$text] that belongs to the offer and so changes nothing about a yes: the value, how often it is paid,
     * what is in it, what it is about.
     *
     * @return list<array{0: int, 1: int}>
     */
    public function again(string $text, string $lang): array
    {
        $spans = [...Words::places($this->topicWords, $text, $lang), ...($this->value?->fact === null ? $this->touched($text, $lang) : $this->said($text, $lang))];
        foreach (KeyFacts::read($text, $lang) as $fact) {
            if ($fact->kind === 'per' && $this->value?->per !== null && $fact->value === $this->value->per) {
                $spans[] = [$fact->start, $fact->end];
            }
        }
        foreach ($this->value === null ? [] : ScopeGate::listsOf($this->value) as $list) {
            array_push($spans, ...Words::spans($list, $text, $lang));
        }

        return $spans;
    }

    /** A price or a share of it: the one thing people hide behind a polite "okay". */
    public function isMoney(): bool
    {
        return in_array($this->value?->kind, ['amount', 'percent'], true);
    }

    /**
     * A value of the kind that was offered, and not this one: "4,500" for 5,000. A number of other things is none: "two menus"
     * for ninety guests.
     */
    public function isRival(Line $line, Fact $fact): bool
    {
        $value = $this->value;
        if ($value?->fact === null) {
            return false;
        }
        $isMoney = $this->isMoney();
        $kinds = match (true) {
            $isMoney => ['amount', 'percent', 'number'],
            in_array($value->kind, self::DAYS, true) => self::DAYS,
            default => [$value->kind],
        };
        if (! in_array($fact->kind, $kinds, true) || $this->isIt($fact) || $this->isSameDay($fact)) {
            return false;
        }
        // "I give seven thousand" for nine: a number near the price is a price, whatever stands behind it.
        $isNear = $isMoney && is_numeric($fact->value) && is_numeric($value->value) && $fact->value >= $value->value / self::HAGGLED && $fact->value <= $value->value * self::HAGGLED;

        return $fact->kind !== 'number' || $isNear || ! self::isCount($line, $fact->end);
    }

    /** The value itself. */
    public function isIt(Fact $fact): bool
    {
        return $this->value?->fact !== null && KeyFacts::same($this->value->fact, $fact);
    }

    /** It stands in the line of the offer too: "fifty today, a hundred on the first" is answered as a whole. */
    public function wasSaidWith(Fact $fact): bool
    {
        return array_any($this->quote->line->facts(), static fn (Fact $said): bool => KeyFacts::same($said, $fact));
    }

    /** "The 15th" for Thursday the 15th of October, "Thursday" for the same day, "five" for five in the afternoon. */
    private function isSameDay(Fact $fact): bool
    {
        if (! in_array($this->value?->fact?->kind, self::DAYS, true)) {
            return false;
        }
        $sentence = $this->quote->sentence(PHP_INT_MAX);
        $said = array_filter($this->quote->line->facts(), static fn (Fact $own): bool => $sentence->holds($own->start, $own->end) && in_array($own->kind, self::DAYS, true));
        foreach ($said as $own) {
            $isNumber = $fact->kind === 'number' && $fact->unit === null && is_int($fact->value);
            $isSame = match (true) {
                ! $isNumber => in_array($fact->kind, self::DAYS, true) && KeyFacts::same($own, $fact),
                $own->kind === 'date' => explode('-', (string) $own->value)[0] === (string) $fact->value,
                $own->kind === 'time' => $fact->value <= 12 && is_numeric($own->value) && ((int) $own->value - 60 * $fact->value) % 720 === 0,
                default => false,
            };
            if ($isSame) {
                return true;
            }
        }

        return false;
    }

    /** "Okay, with five pages" is no short way to say 5,000: behind the number stands what is counted. */
    public static function isCount(Line $line, int $at): bool
    {
        $next = Nearby::wordAfter((new Span($line, max(0, $at - 1), $at))->clause(), $at);
        if ($next === null) {
            return false;
        }
        $known = array_map(static fn (Fact $fact): array => [$fact->start, $fact->end], $line->facts());
        foreach (['links', 'filler', 'with_yes', 'tags', 'yes_strong', 'yes_weak', 'thanks', ...Belongs::HOW_OFTEN, 'piece', 'piece_of', 'tax', 'tax_with', 'tax_without'] as $list) {
            array_push($known, ...Words::spans($list, $line->text, $line->lang()));
        }

        return ! Nearby::isInside($next[0], $next[1], $known);
    }

    /** "Twelve nine" for 12,900, "ثمانية وثمانمية" for 8,800, "four and a half" for 4,500. */
    private static function isShort(Fact $value, Fact $fact, ?Fact $next): bool
    {
        $isNumber = static fn (?Fact $one): bool => $one !== null && $one->kind === 'number' && $one->unit === null && (is_int($one->value) || is_float($one->value)) && $one->value > 0;
        if (! in_array($value->kind, ['amount', 'number'], true) || ! is_numeric($value->value) || $value->value < min(self::LEFT_OUT) || ! $isNumber($fact) || ($next !== null && ! $isNumber($next))) {
            return false;
        }
        foreach (self::LEFT_OUT as $times) {
            $whole = $fact->value * $times;
            foreach ($next === null ? [0] : [$next->value, $next->value * $times / 10, $next->value * $times / 100] as $rest) {
                if (abs($whole + $rest - $value->value) < 0.001) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The words of the number again, without some of them: "دو ساٹھ" for "دو ساٹھ", "خمسة وثمانمية" for "خمسة آلاف وثمانمية".
     *
     * @return list<array{0: int, 1: int}>
     */
    private function sameWords(Line $line): array
    {
        $fact = $this->value?->fact;
        if ($fact === null || $this->quote->line->written || ! in_array($fact->kind, ['amount', 'number'], true)) {
            return [];
        }
        $lang = $line->lang();
        $said = array_map(static fn ($token): string => $token->word, Text::tokens(mb_substr($this->quote->line->text, $fact->start, $fact->end - $fact->start, 'UTF-8'), $this->quote->line->lang()));
        $tokens = Text::tokens($line->text, $lang);
        $taken = array_map(static fn (Fact $other): array => [$other->start, $other->end], array_filter($line->facts(), static fn (Fact $other): bool => ! in_array($other->kind, ['amount', 'number'], true)));
        $spans = [];
        foreach ($tokens as $n => $token) {
            if ($said === [] || ! Words::isSame($token->word, $said[0], $lang)) {
                continue;
            }
            [$last, $at] = [$n, 0];
            while (isset($tokens[$last + 1])) {
                $next = array_find_key($said, static fn (string $word, int $place): bool => $place > $at && Words::isSame($tokens[$last + 1]->word, $word, $lang));
                if ($next === null) {
                    break;
                }
                [$last, $at] = [$last + 1, $next];
            }
            $span = [$token->start, $tokens[$last]->end];
            $isNumber = $last > $n || array_any($line->facts(), static fn (Fact $other): bool => $other->kind === 'number' && $other->start === $span[0] && $other->end === $span[1]);
            if ($isNumber && ! Nearby::isInside($span[0], $span[1], $taken, touching: true)) {
                $spans[] = $span;
            }
        }

        return $spans;
    }
}

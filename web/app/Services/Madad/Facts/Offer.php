<?php

declare(strict_types=1);

namespace App\Services\Madad\Facts;

use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\KeyFacts;
use App\Services\Madad\KeyFacts\Text;
use App\Services\Madad\KeyFacts\Token;
use Illuminate\Support\Carbon;

/**
 * What a yes would be for: the words that were said, the value the reader found in them, and what the source calls the
 * thing. An answer that says the value again is an answer to exactly this, whatever was said in between.
 */
final class Offer
{
    /** People leave out "thousand" and "lakh" when they say a price again: "twelve nine" is 12,900, "پچاس" is 50,000. */
    private const LEFT_OUT = [1000, 100_000, 10_000_000];

    private const DAYS = ['date', 'weekday', 'day', 'month', 'time'];

    /** People who haggle stay within this many times the price. */
    public const HAGGLED = 4;

    /** A shorter word tells too little about what an answer is for. */
    private const LETTERS = 3;

    /** Words that are in every other sentence, so they name nothing. */
    private const SMALL = ['links', 'filler', 'with_yes', 'tags', 'yes_strong', 'yes_weak', 'ends_offer', 'is_words', 'will_words', 'of_it', 'asks', 'asks_first', 'asks_agreement', 'moves_on', 'not_words', 'any', 'thanks', 'but', 'take_back'];

    /** "Two payments": the unit of the parts something is paid in. */
    private const PARTS = 'installment';

    /** The gates ask the same of a few lines again and again. */
    private const TEXTS_KEPT = 200;

    /** So many numbers beside the offer in its line can be meant with it; a line can hold hundreds. */
    private const BESIDE = 12;

    /** @var array<string, list<array{0: int, 1: int}>> where the value stands in a text, by language and text */
    private array $said = [];

    /** @var array<string, Line> */
    private array $read = [];

    /** @var array<string, list<array{0: int, 1: int}>> where the other sums of its line stand in a text */
    private array $others = [];

    /**
     * @param  list<string>  $topicWords  what the source calls the thing it is about
     * @param  string  $kind  the kind of fact that is offered
     * @param  Carbon|null  $on  the day it was said
     */
    public function __construct(public readonly Span $quote, public readonly ?Value $value, public readonly array $topicWords = [], public readonly string $kind = '', public readonly ?Carbon $on = null) {}

    /** The same offer where its value is said again. */
    public function at(Span $quote): self
    {
        return new self($quote, $this->value, $this->topicWords, $this->kind, $this->on);
    }

    /** [$text] with the numbers and days that only this kind of offer lets one see: "the ninth", "half of it", "two floors". */
    public function read(string $text, string $lang): Line
    {
        $key = $lang.' '.$text;
        if (! isset($this->read[$key])) {
            $this->read = count($this->read) < self::TEXTS_KEPT ? $this->read : [];
            $this->read[$key] = $this->withMore(new Line(ref: '', text: $text, language: $lang));
        }

        return $this->read[$key];
    }

    /** The same for a line of the call. */
    public function withMore(Line $line): Line
    {
        return ValueGate::withMore(new Span($line, 0, 0), $this->kind, [$this->quote->line], $this->on)->line;
    }

    /**
     * Where [$text] says the value itself again, in full or as people shorten it.
     *
     * @return list<array{0: int, 1: int}> in characters
     */
    public function said(string $text, string $lang): array
    {
        $key = $lang.' '.$text;
        if (! isset($this->said[$key])) {
            $this->said = count($this->said) < self::TEXTS_KEPT ? $this->said : [];
            $this->said[$key] = $this->findSaid($this->read($text, $lang));
        }

        return $this->said[$key];
    }

    /** @return list<array{0: int, 1: int}> */
    private function findSaid(Line $line): array
    {
        $value = $this->value?->fact;
        if ($value === null) {
            return [];
        }
        $facts = $line->facts();
        $spans = [];
        foreach ($facts as $n => $fact) {
            $next = $facts[$n + 1] ?? null;
            // "Two weeks" says nothing about two floors, and "five eight" for 5,800 nothing about eight films.
            if ($this->kind === 'quantity' && (! in_array($fact->kind, ['number', $value->kind], true) || self::isInPair($line, $facts, $n))) {
                continue;
            }
            // "Twenty chairs" is no twentieth of March.
            $isDay = $this->isSameDay($fact) && ! ($fact->kind === 'number' && MoreNumbers::isCounted($line, $fact->end));
            if (KeyFacts::same($value, $fact) || $isDay || $this->isSameShare($line, $fact)) {
                $spans[] = [$fact->start, $fact->end];
            } elseif (($end = self::endOfDay($value, $line, $fact, $next)) !== null && ! self::isCount($line, $end)) {
                $spans[] = [$fact->start, $end];
            } elseif (self::isShort($value, $fact, null) && ! self::isCount($line, $fact->end)) {
                $spans[] = [$fact->start, $fact->end];
            } elseif ($next !== null && Nearby::words($line, $fact->end, $next->start) === 0 && self::isShort($value, $fact, $next) && ! self::isCount($line, $next->end)) {
                $spans[] = [$fact->start, $next->end];
            }
        }

        return [...$spans, ...array_values(array_filter($this->sameWords($line), static fn (array $span): bool => ! self::isCount($line, $span[1])))];
    }

    /**
     * "واحد خمسة" for the first of May, "عشرين ثلاثة" for the twentieth of March: where the day said in two numbers ends. The reader takes
     * two small ones for one number, digit by digit.
     */
    private static function endOfDay(Fact $value, Line $line, Fact $fact, ?Fact $next): ?int
    {
        if ($value->kind !== 'date' || $fact->kind !== 'number' || preg_match('/^(\d{1,2})-(\d{1,2})(?!\d)/', (string) $value->value, $day) !== 1) {
            return null;
        }
        if ($next?->kind === 'number' && [(int) $day[1], (int) $day[2]] === [$fact->value, $next->value] && Nearby::words($line, $fact->end, $next->start) === 0) {
            return $next->end;
        }

        // "خمسة عشر" is fifteen of something: its last word is no five.
        $words = Text::tokens($fact->text, $line->lang());

        return $fact->value === (int) ($day[1].$day[2]) && count($words) === 2 && (KeyFacts::read($words[1]->text, $line->lang())[0] ?? null)?->value === (int) $day[2] ? $fact->end : null;
    }

    /**
     * Where [$text] says a word of the thing itself: "the back" for "let them come in from the back". It tells what an answer
     * is about where there is no value to say again.
     *
     * @return list<array{0: int, 1: int}>
     */
    public function touched(string $text, string $lang): array
    {
        $words = array_map(static fn (Token $token): string => $token->text, self::names($this->quote->text(), $this->quote->line->lang()));

        return Words::places($words, $text, $lang);
    }

    /**
     * The words of [$text] that name something: none that stands in every other sentence.
     *
     * @return list<Token>
     */
    public static function names(string $text, string $lang): array
    {
        $small = array_merge(...array_map(static fn (string $list): array => Words::spans($list, $text, $lang), self::SMALL));

        return array_values(array_filter(Text::tokens($text, $lang), static fn (Token $token): bool => mb_strlen($token->word, 'UTF-8') >= self::LETTERS && ! Nearby::isInside($token->start, $token->end, $small)));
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
        if ($this->value?->per !== null) {
            array_push($spans, ...Belongs::places($text, $lang, $this->value->per));
        }
        foreach ($this->value === null ? [] : ScopeGate::listsOf($this->value) as $list) {
            array_push($spans, ...Words::spans($list, $text, $lang));
        }

        return $spans;
    }

    /** Words that are offered to those who want it: "if you want the training, that is free". */
    public function isWhatTheyWant(): bool
    {
        return $this->value === null && Nearby::stands('if_you_want', $this->quote, 'sentence');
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
        // "Half after six months" is no other number of payments.
        if ($fact->kind === 'duration' && $value->kind === 'duration' && ($fact->unit === self::PARTS) !== ($value->fact->unit === self::PARTS)) {
            return false;
        }
        // "We come on Tuesday." – "Tuesday at seven, okay.": the hour only says more exactly when. "On Tuesday morning" says when already.
        $behind = $value->fact === null ? '' : mb_substr($this->quote->line->text, $value->fact->end, null, 'UTF-8');
        if ($fact->kind === 'time' && in_array($value->kind, ['weekday', 'day', 'date'], true) && preg_match('/^\s*(?:[.,!?،؟۔]|$|(?:کو|ko)(?!\p{L}))/u', $behind) === 1
            && ! array_any($this->quote->line->facts(), static fn (Fact $one): bool => $one->kind === 'time')) {
            return false;
        }
        $isMoney = $this->isMoney();
        $kinds = match (true) {
            $isMoney => ['amount', 'percent', 'number'],
            in_array($value->kind, self::DAYS, true) => self::DAYS,
            default => [$value->kind],
        };
        if (! in_array($fact->kind, $kinds, true) || $this->isIt($fact) || $this->isSameDay($fact) || $this->isSameShare($line, $fact)) {
            return false;
        }

        return $fact->kind !== 'number' || $this->isNearPrice($fact) || ! self::isCount($line, $fact->end);
    }

    /** "I give seven thousand" for nine: a number near the price is a price, whatever stands behind it. */
    public function isNearPrice(Fact $fact): bool
    {
        return $this->isMoney() && in_array($fact->kind, ['amount', 'percent', 'number'], true) && is_numeric($fact->value) && is_numeric($this->value?->value)
            && $fact->value >= $this->value->value / self::HAGGLED && $fact->value <= $this->value->value * self::HAGGLED;
    }

    /** The value itself. */
    public function isIt(Fact $fact): bool
    {
        return $this->value?->fact !== null && KeyFacts::same($this->value->fact, $fact);
    }

    /**
     * It stands in the line of the offer too, whole or as people shorten it: "fifty today, a hundred on the first" is answered
     * as a whole, and so is "5,800, and the eight stay" with "five eight, deal".
     */
    public function wasSaidWith(Line $line, Fact $fact): bool
    {
        $all = $this->quote->line->facts();
        $first = count(array_filter($all, fn (Fact $said): bool => $said->end <= $this->quote->from)) - intdiv(self::BESIDE, 2);
        $beside = array_slice($all, max(0, $first), self::BESIDE);
        if (array_any($beside, static fn (Fact $said): bool => KeyFacts::same($said, $fact))) {
            return true;
        }
        $key = $line->lang().' '.$line->text;
        if (! isset($this->others[$key])) {
            $sums = array_filter($beside, static fn (Fact $said): bool => in_array($said->kind, ['amount', 'number'], true) && $said->value >= self::LEFT_OUT[0]);
            $this->others = count($this->others) < self::TEXTS_KEPT ? $this->others : [];
            $this->others[$key] = array_merge([], ...array_map(fn (Fact $said): array => (new self(new Span($this->quote->line, $said->start, $said->end), new Value(kind: $said->kind, value: $said->value, fact: $said), kind: 'price'))->findSaid($line), $sums));
        }

        return Nearby::isInside($fact->start, $fact->end, $this->others[$key]);
    }

    /**
     * Another number stands right beside it: "five eight".
     *
     * @param  list<Fact>  $facts
     */
    private static function isInPair(Line $line, array $facts, int $n): bool
    {
        $isBeside = static fn (?Fact $one, ?Fact $two): bool => $one !== null && $two !== null && $one->kind === 'number' && $two->kind === 'number' && trim(mb_substr($line->text, $one->end, $two->start - $one->end, 'UTF-8')) === '';

        return $isBeside($facts[$n - 1] ?? null, $facts[$n]) || $isBeside($facts[$n], $facts[$n + 1] ?? null);
    }

    /** "The 15th" for Thursday the 15th of October, "Thursday" for the same day, "five" for five in the afternoon. */
    public function isSameDay(Fact $fact): bool
    {
        if (! in_array($this->value?->fact?->kind, self::DAYS, true)) {
            return false;
        }
        $sentence = $this->quote->sentence(PHP_INT_MAX);
        $said = array_filter($this->quote->line->facts(), static fn (Fact $own): bool => $sentence->holds($own->start, $own->end) && in_array($own->kind, self::DAYS, true));
        foreach ($said as $own) {
            $isNumber = $fact->kind === 'number' && $fact->unit === null && is_int($fact->value);
            $isSame = match (true) {
                $fact->kind === 'date' && $own->kind === 'date' => self::isOneDate($own, $fact),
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

    /** "The ninth" for the ninth of March: where one of them names no month, the day tells. */
    private static function isOneDate(Fact $own, Fact $fact): bool
    {
        [$one, $other] = [explode('-', (string) $own->value), explode('-', (string) $fact->value)];

        return $one[0] === $other[0] && (! isset($one[1], $other[1]) || $one[1] === $other[1]);
    }

    /** "Make it thirty percent." – "Thirty, okay." */
    private function isSameShare(Line $line, Fact $fact): bool
    {
        return $this->value?->kind === 'percent' && $fact->kind === 'number' && $fact->unit === null && is_numeric($fact->value) && $fact->value == $this->value->value && ! self::isCount($line, $fact->end);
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
            $isNumber = $last > $n || self::isAlone($line, $span) || array_any($line->facts(), static fn (Fact $other): bool => $other->kind === 'number' && $other->start === $span[0] && $other->end === $span[1]);
            // "Five eight" for 5,800 is no eight films.
            $isInPair = $this->kind === 'quantity' && array_any($line->facts(), static fn (Fact $other): bool => $other->kind === 'number' && ! Nearby::isInside($other->start, $other->end, [$span])
                && trim(mb_substr($line->text, min($other->end, $span[1]), max(0, max($other->start, $span[0]) - min($other->end, $span[1])), 'UTF-8')) === '');
            if ($isNumber && ! $isInPair && ! Nearby::isInside($span[0], $span[1], $taken, touching: true)) {
                $spans[] = $span;
            }
        }

        return $spans;
    }

    /**
     * "Two, fine." for two floors: the word stands alone in its part of the sentence.
     *
     * @param  array{0: int, 1: int}  $span
     */
    private static function isAlone(Line $line, array $span): bool
    {
        $part = (new Span($line, $span[0], $span[1]))->clause();

        return Nearby::isOnly(['filler', 'with_yes'], $part->text(), $line->lang(), [[$span[0] - $part->from, $span[1] - $part->from]]);
    }
}

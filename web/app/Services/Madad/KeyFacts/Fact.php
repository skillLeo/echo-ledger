<?php

namespace App\Services\Madad\KeyFacts;

/**
 * One thing that must never be wrong: amount, percent, number, duration, time, date, code, per, month, weekday, day,
 * prayer, event or not. [start] and [end] are characters of the line; [text] is the words as heard.
 */
final class Fact
{
    /**
     * @param  list<array{0: string, 1: int|float}>  $also  other right readings: "nine fifty" = 950 or 9:50
     * @param  list<string>  $twoMeanings  Urdu "kal" = yesterday or tomorrow
     */
    public function __construct(
        public string $kind,
        public int|float|string|null $value,
        public ?string $unit = null,
        public string $text = '',
        public int $start = -1,
        public int $end = -1,
        public array $also = [],
        public array $twoMeanings = [],
        /** Urdu "kal" that may be kul too, "in total": کل کتنے جوڑے چاہییں. Its translation may say either. */
        public bool $orTotal = false,
        /** "a week": never a reason for a red line when the other side leaves it out. */
        public bool $soft = false,
        /** The scale of the last part (1000 in "fifteen thousand"), for ranges; null counts as 1. */
        public int|float|null $size = null,
        /** "two" in "two or three days": kept only as the start of a range. */
        public bool $maybe = false,
        /** A number word that is often an ordinary word ("one", ألف, دو) and stood alone: compared, never listed. */
        public bool $weak = false,
        /** It began with a scale and nothing in front of it ("thousand riyals"). */
        public bool $bare = false,
        /** A "no" that answers ("No, we can"), not a "not" inside the sentence. */
        public bool $reply = false,
        /**
         * Written as nobody says it: an end of "6-6,000 dollars" (sixty-six thousand), or a part of a word such as "3hirtwo".
         * Never clear, not even when both readings have it.
         */
        public bool $odd = false,
        /**
         * An engine writes two things so: ولا for "and not" and "or", 56,00 for 56 and 5,600, سارے 6,000 for 6,000 and 6,500. During the call it is clear
         * only when the other ear wrote it plainly; after the call nothing is agreed on it. A text that says the same is still right.
         */
        public bool $late = false,
        /** "this one fifty riyals" is 50 riyals; this is the value if the "one" is a part of the number: 150. */
        public int|float|null $withOne = null,
        /** A "not" that takes one thing out: "except", إلا, سوائے. "But" is its partner in another language too. */
        public bool $except = false,
    ) {}

    /**
     * [kind, value, unit], the shape of the shared table.
     *
     * @return array{0: string, 1: mixed, 2: mixed}
     */
    public function row(): array
    {
        return [$this->kind, $this->value, $this->unit];
    }
}

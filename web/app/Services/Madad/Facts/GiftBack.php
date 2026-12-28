<?php

declare(strict_types=1);

namespace App\Services\Madad\Facts;

use App\Services\Madad\KeyFacts\Fact;

/**
 * "The delivery is free." – "Great." – "The delivery is not free, sorry.": somebody says of a gift, anywhere behind it in the call, that it is
 * none, or that it costs extra. The gift is gone then, also behind a yes, and it is asked. When nobody can tell which gift the "not" is for, it is for all of them.
 * One that names another thing and nothing else ("the fitting is not free") leaves this one alone.
 */
final class GiftBack
{
    /** A bare number from here on is a price. */
    private const PRICE = 100;

    /** "I'm not free on Friday", "main kal free nahi hoon": a person has no time. */
    private const NO_TIME = [
        'en' => '/(?<![\p{L}\'’])(?:i|we|he|she)(?:[\'’]m|[\'’]re|[\'’]s|\s+am|\s+are|\s+is|\s+was|\s+were|\s+will|\s+won[\'’]?t)?(?:\s+(?:not|never|be|really|all|both|even|just))*\s+free(?!\p{L})/iu',
        'ur' => '/(?<!\p{L})فری\s+(?:بھی\s+)?نہیں\s+(?:ہوں|ہوں گا|ہوں گی)(?!\p{L})/u',
        'ur-Latn' => '/(?<!\p{L})free\s+(?:bhi\s+)?(?:nahi|nahin)\s+(?:hoon|hun|hoonga|hoongi|hunga|hungi)(?!\p{L})/iu',
    ];

    /**
     * @param  list<Line>  $lines  the whole call
     * @param  int  $at  the line of the gift
     * @param  list<string>  $names  what the topic is called
     * @param  list<Line>  $denials  lines that hold a fact of their own about the topic: "not included", said by the other side, stands beside it
     */
    public static function isIn(Span $quote, array $lines, int $at, array $names, array $denials = []): bool
    {
        $line = $quote->line;
        // "Filters are in the price. But parts, no.": a mere "no" is for the name it stands beside, not for another name of the same topic.
        $own = Thing::places($names, $line);
        $sentence = $quote->sentence(PHP_INT_MAX);
        $own = array_values(array_unique(array_map(static fn (array $name): string => mb_substr($line->text, $name[0], $name[1] - $name[0], 'UTF-8'), array_filter($own, static fn (array $name): bool => $sentence->holds(...$name)))));
        // Behind the quote in the same line: "The delivery is free. The delivery is not free, sorry."
        if (self::isTaken($line, null, $names, $own, $quote->to)) {
            return true;
        }
        for ($i = $at + 1; isset($lines[$i]); $i++) {
            $other = $lines[$i];
            $isTheirs = $other->side !== null && $line->side !== null && $other->side !== $line->side;
            if (! ($isTheirs && in_array($other, $denials, true)) && self::isTaken($other, $lines[$i - 1], $names, $own)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $names
     * @param  list<string>  $own  the names that the gift itself has where it is given
     */
    private static function isTaken(Line $line, ?Line $before, array $names, array $own, int $from = 0): bool
    {
        $isMine = static function (array $no) use ($line, $before, $names, $own, $from): bool {
            if ($no['from'] < $from) {
                return false;
            }
            $here = new Span($line, $no['from'], $no['to']);
            $isNamed = ScopeGate::isNamedIn($here, $no['isBare'] ? $own : $names);
            if ($isNamed !== null) {
                return $isNamed || $no['isBack'];
            }
            // "This is not in the price", behind "The tissues are on you.": it is for what stands there.
            $isOfOther = $no['front'] === null ? $no['isOfOther'] : ScopeGate::isNamedIn(new Span($line, ...$no['front']), $names) !== true;

            return ($no['isBack'] || ! $isOfOther) && ! self::isAskedOfOther($before, $line, $names, $no['isClear']);
        };

        return array_any(self::nots($line), $isMine) || ScopeGate::hasOwnPrice($line, $names, $from) || ($from === 0 && $line->second !== null && self::isTaken(self::second($line), $before, $names, $own));
    }

    /** What the second engine heard: a "not" that only one of the two heard makes it unsure as well. */
    private static function second(Line $line): Line
    {
        return $line->once('second line', static fn (): Line => new Line(ref: $line->ref, text: (string) $line->second, side: $line->side, speaker: $line->speaker, language: $line->language));
    }

    /**
     * Where the line says that something is not free or not in the price. Found out once: each gift of a call asks each line behind it.
     *
     * @return list<array{from: int, to: int, isBare: bool, isClear: bool, isBack: bool, isOfOther: bool, front: array{0: int, 1: int}|null}>
     */
    private static function nots(Line $line): array
    {
        return $line->once('gift nots', static function () use ($line): array {
            $found = [];
            foreach (ScopeGate::denied($line) as [$from, $to, $isBare]) {
                $here = new Span($line, $from, $to);
                if (self::isNoTime($here)) {
                    continue;
                }
                $said = ScopeGate::sayings($here);
                $isAlone = Thing::unknown($here, $said) === [] && ! ($isBare && self::hasThingBefore($here));
                // "So it's not free?" can be for any gift. "Doesn't it come as a gift with the contract?" takes nothing back.
                $isOpen = $isAlone || (! $here->isAsked() && ! Nearby::asks($here) && self::isClear($here) && ! ScopeGate::namesOwn($here));
                $found[] = ['from' => $from, 'to' => $to, 'isBare' => $isBare, 'isClear' => self::isClear($here), 'isBack' => self::isBack($here), 'isOfOther' => ! $isOpen, 'front' => $isAlone ? self::front($here) : null];
            }

            return $found;
        });
    }

    /** "But parts, no.": the thing of a mere "no" stands in front of the comma. */
    private static function hasThingBefore(Span $no): bool
    {
        [$line, $sentence, $clause] = [$no->line, $no->sentence(PHP_INT_MAX), $no->clause()];
        $part = array_find(array_reverse(Sentences::parts($line->text)), static fn (array $part): bool => $part[1] <= $clause->from);

        return $part !== null && $sentence->holds(...$part) && Thing::unknown(new Span($line, ...$part), []) !== [];
    }

    /** Beside words that nobody knows only a clear word is about a price: "we can't let them in", "without sugar" are not. */
    public static function isClear(Span $here): bool
    {
        [$text, $lang] = [$here->clause()->text(), $here->line->lang()];
        $isOnUs = Words::spans('on_me', $text, $lang);

        return array_any(['is_free', 'is_included'], static fn (string $list): bool => array_any(Words::spans($list, $text, $lang), static fn (array $one): bool => ! Nearby::isInside($one[0], $one[1], $isOnUs)));
    }

    /**
     * What stands right in front of a "that" or a "this" in the same line, when it names something: "and the big picture, the one for the
     * hall, that's not included", or says what it costs: "The tissues are on you. Those don't count."
     *
     * @return array{0: int, 1: int}|null
     */
    private static function front(Span $here): ?array
    {
        [$line, $clause, $sentence] = [$here->line, $here->clause(), $here->sentence(PHP_INT_MAX)];
        $lang = $line->lang();
        if (! Words::has('this_one', $clause->text(), $lang)) {
            return null;
        }
        $before = array_values(array_filter(Sentences::parts($line->text), static fn (array $part): bool => $part[1] <= $clause->from));
        foreach (array_reverse($before) as [$from, $to]) {
            $part = new Span($line, $from, $to);
            $isHere = $sentence->holds($from, $to);
            if (! $isHere && ! $part->sentence(PHP_INT_MAX)->holds(...end($before))) {
                break;
            }
            $first = Nearby::wordAfter($part, $from);
            $isNew = Words::startsWithAnd($part->text(), $lang) || ($lang === 'en' && $first !== null && Nearby::isInside($first[0], $first[1], Words::spans('before_thing', $line->text, $lang)));
            $said = array_values(array_filter(ScopeGate::sayings($part), static fn (array $words): bool => $part->holds(...$words)));
            $isPrice = $said !== [] || array_any($line->facts(), static fn (Fact $fact): bool => $part->holds($fact->start, $fact->end)
                && ($fact->kind === 'amount' || ($fact->kind === 'number' && is_numeric($fact->value) && $fact->value >= self::PRICE)));
            if (($isPrice || ($isHere && $isNew && ! Words::has('persons', $part->text(), $lang))) && Thing::unknown($part, $said) !== []) {
                return [$from, $to];
            }
        }

        return null;
    }

    /**
     * "And the fitting?", "is the fitting free?" – "No, that's not free.": the other side asked for another thing right before it.
     *
     * @param  list<string>  $names
     * @param  bool  $isClear  the answer says that it is not free; "we don't do that" can answer any question
     */
    private static function isAskedOfOther(?Line $before, Line $line, array $names, bool $isClear): bool
    {
        if ($before === null || $before->side === null || $before->side === $line->side || Thing::places($names, $before) !== []) {
            return false;
        }

        return $before->once('asks for one '.($isClear ? 1 : 0), static function () use ($before, $isClear): bool {
            $parts = Sentences::parts($before->text);
            $last = end($parts);
            if ($last === false) {
                return false;
            }
            $here = new Span($before, ...$last);
            [$text, $lang, $said] = [$here->text(), $before->lang(), ScopeGate::sayings($here)];
            $asks = static fn (): bool => array_any(['asks', 'asks_first', 'asks_else'], static fn (string $list): bool => Words::has($list, $text, $lang));

            return Thing::unknown($here, $said) !== [] && ($said !== [] || ! $isClear ? $here->isAsked() || Nearby::asks($here) : Words::startsWithAnd($text, $lang) && ! $asks());
        });
    }

    /** "Sorry, the fitting is not free": who takes something back may mean the gift, whatever name it gets. A mere "no" is an answer. */
    private static function isBack(Span $here): bool
    {
        [$line, $sentence] = [$here->line, $here->sentence(PHP_INT_MAX)];
        $lang = $line->lang();
        $no = Answers::no($line->text, $lang);
        $starts = [Nearby::firstWord($sentence), Nearby::firstWord($here->clause())];

        return Words::has('slip', $sentence->text(), $lang)
            || array_any(Nearby::free('take_back', $line), static fn (array $back): bool => in_array($back[0], $starts, true) && ! Nearby::isInside($back[0], $back[1], $no));
    }

    private static function isNoTime(Span $here): bool
    {
        $pattern = self::NO_TIME[$here->line->lang()] ?? null;

        return $pattern !== null && preg_match($pattern, $here->clause()->text()) === 1;
    }
}

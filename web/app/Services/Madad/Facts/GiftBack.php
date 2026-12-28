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
        'ur' => '/(?<!\p{L})فری\s+(?:(?:بھی|تو)\s+)?نہیں\s+(?:ہوں|ہوں گا|ہوں گی)(?!\p{L})/u',
        'ur-Latn' => '/(?<!\p{L})free\s+(?:(?:bhi|to)\s+)?(?:nahi|nahin)\s+(?:hoon|hun|hoonga|hoongi|hunga|hungi)(?!\p{L})/iu',
    ];

    /** "And to Jeddah?", "aur Jeddah tak?" ask for a place, a day or a whole house, not for another thing. The words that begin or end that. */
    private const WHERE = [
        'en' => '/(?<!\p{L})(?:to|for|in|on|at|from|with|outside|after|before|if|when)(?!\p{L})/iu',
        'ar' => '/(?<!\p{L})و?(?:إلى|الى|في|من|على|خارج|برا|يوم|لو|إذا|اذا|ل(?=\p{L}{2}))/u',
        'ur' => '/(?<!\p{L})(?:تک|میں|پر|سے|کو|کے لیے|کے لئے|باہر)(?!\p{L})/u',
        'ur-Latn' => '/(?<!\p{L})(?:tak|mein|main|par|pe|se|ko|ke liye|bahar)(?!\p{L})/iu',
    ];

    /** "I'm afraid not", "I think not", but not "why not". */
    private const MERE_NOT = '/^\s*(?:[\p{L}\'’]+\s+){0,3}(?<!why )not[.!\s]*$/iu';

    /** In Roman Urdu "free to" is no English "free to choose". */
    private const FREE_TO = '/(?<!\p{L})free\s+toh?\s+(?:\p{L}+\s+){0,2}(?:nahi|nahin)(?!\p{L})/iu';

    /** "We said it is free, but it is not", "free? no, sorry": so many parts of a sentence behind the gift can end in the "not". */
    private const PARTS_BEHIND = 3;

    /** More of them in one line are for any gift: nobody can tell, and looking at each takes minutes. */
    private const MOST_NOTS = 40;

    /** A longer rest is no mere "not" and is not read: a very long line can name the gift hundreds of times. */
    private const LONGEST_REST = 150;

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
        // Behind the gift in the same line: "The delivery is free. The delivery is not free, sorry.", also when the quote holds both.
        $gifts = array_filter(ScopeGate::given($line), static fn (array $gift): bool => $quote->touches($gift[0], $gift[1]));
        if (self::isTaken($line, null, $lines[$at + 1] ?? null, $names, $own, $gifts === [] ? $quote->to : min(array_column($gifts, 1)))) {
            return true;
        }
        $asked = $line;
        for ($i = $at + 1; isset($lines[$i]); $i++) {
            $other = $lines[$i];
            if (self::isAnsweredNo($asked, $other, $names)) {
                return true;
            }
            $asked = $other->once('only filler', static fn (): bool => Nearby::isOnly(['filler'], $other->text, $other->lang())) ? $asked : $other;
            $isTheirs = $other->side !== null && $line->side !== null && $other->side !== $line->side;
            if (! ($isTheirs && in_array($other, $denials, true)) && self::isTaken($other, $lines[$i - 1], $lines[$i + 1] ?? null, $names, $own)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $names
     * @param  list<string>  $own  the names that the gift itself has where it is given
     */
    private static function isTaken(Line $line, ?Line $before, ?Line $next, array $names, array $own, int $from = 0): bool
    {
        $isNotExtra = $before !== null && self::isNotExtra($before, $line);
        $isDeniedNext = $next !== null && self::isNotExtra($line, $next);
        $isOfIt = static fn (Span $here, array $no): bool => $no['at'] > $no['to'] || array_any(['this_one', 'no_longer'], static fn (string $list): bool => Words::has($list, $here->clause()->text(), $line->lang()));
        $isMine = static function (array $no) use ($isOfIt, $line, $before, $names, $own, $from, $isNotExtra, $isDeniedNext): bool {
            if ($no['at'] < $from || ($no['isPrice'] && $isDeniedNext) || ($no['isBare'] && ! $no['isBack'] && $isNotExtra)) {
                return false;
            }
            $here = new Span($line, $no['from'], $no['to']);
            $isNamed = ScopeGate::isNamedIn($here, $no['isBare'] ? $own : $names);
            // "I said the delivery is free, but it's extra", "the delivery is free, no longer free": that is for the name before it.
            if ($isNamed === true || ($isNamed === false && ($no['isBare'] || $no['isOfOther'] || $no['isBack'] || ! $isOfIt($here, $no)))) {
                return $isNamed || $no['isBack'];
            }
            // "Sorry, the fitting is extra" has its own thing. Only "it's extra" can be for any gift.
            if ($no['isPrice'] && $no['isOfOther']) {
                return false;
            }
            // "This is not in the price", behind "The tissues are on you.": it is for what stands there.
            $isOfOther = $no['front'] === null ? $no['isOfOther'] : ScopeGate::isNamedIn(new Span($line, ...$no['front']), $names) !== true;

            return ($no['isBack'] || ! $isOfOther) && ! self::isAskedOfOther($before, $line, $names, $no['isClear']);
        };

        return array_any(self::nots($line), $isMine) || ($from === 0 && $line->second !== null && self::isTaken(self::second($line), $before, $next, $names, $own));
    }

    /** "Is the delivery extra?" – "No, it is free.": that takes nothing back. "Nahi, alag hai" does. */
    private static function isNotExtra(Line $question, Line $answer): bool
    {
        return $question->side !== null && $answer->side !== null && $question->side !== $answer->side && ScopeGate::ownPrices($question) !== []
            && array_all(ScopeGate::ownPrices($question), static fn (array $words): bool => (new Span($question, ...$words))->isAsked() || Nearby::asks(new Span($question, ...$words)))
            && in_array(Nearby::start($answer), array_column(Answers::no($answer->text, $answer->lang()), 0), true)
            && ScopeGate::ownPrices($answer) === [] && ! Words::has('slip', $answer->text, $answer->lang()) && Answers::yes($answer->text, $answer->lang()) === [];
    }

    /**
     * "Is the delivery free?" – "No, sorry.": the "no" is for the gift that the question names, or for any when it names nothing.
     *
     * @param  list<string>  $names
     */
    private static function isAnsweredNo(Line $question, Line $answer, array $names): bool
    {
        if ($question->side === null || $answer->side === null || $question->side === $answer->side || ScopeGate::given($question) === []) {
            return false;
        }
        $isNo = in_array(Nearby::start($answer), array_column(Answers::no($answer->text, $answer->lang()), 0), true) || TwoLines::isRest($answer, ['slip']) || Nearby::isRefusal($answer->text, $answer->lang())
            || ($answer->lang() === 'en' && preg_match(self::MERE_NOT, $answer->text) === 1);
        // "Do I pay for it or is it free?" – "No, it is free."
        $isGivenAgain = self::nots($answer) === [] && array_any(ScopeGate::given($answer), static fn (array $gift): bool => ! ScopeGate::namesOwn(new Span($answer, ...$gift)));

        return $isNo && ! $isGivenAgain && array_any(ScopeGate::given($question), static function (array $gift) use ($question, $names): bool {
            $here = new Span($question, ...$gift);

            return ($here->isAsked() || Nearby::asksAnything($question->text, $question->lang()))
                && (ScopeGate::isNamedIn($here, $names) ?? (Thing::unknown($here, ScopeGate::sayings($here)) === [] || self::isOfPlace($here)));
        });
    }

    /** What is asked for besides stands behind a "to" or a "for": "is it free to Jeddah?", «وإلى جدة؟», "Jeddah tak free hai?". */
    private static function isOfPlace(Span $question): bool
    {
        $line = $question->line;
        $clause = $question->clause();
        $unknown = Thing::unknown($question, ScopeGate::sayings($question));
        if ($unknown === [] || preg_match_all(self::WHERE[$line->lang()] ?? self::WHERE['en'], $clause->text(), $found, PREG_OFFSET_CAPTURE) < 1) {
            return false;
        }
        $places = array_map(static fn (array $one): int => $clause->from + mb_strlen(substr($clause->text(), 0, $one[1]), 'UTF-8'), $found[0]);

        return in_array($line->lang(), ['ur', 'ur-Latn'], true) ? max($places) >= max(array_column($unknown, 1)) : min($places) <= min(array_column($unknown, 0));
    }

    /** What the second engine heard: a "not" that only one of the two heard makes it unsure as well. */
    private static function second(Line $line): Line
    {
        return $line->once('second line', static fn (): Line => new Line(ref: $line->ref, text: (string) $line->second, side: $line->side, speaker: $line->speaker, language: $line->language));
    }

    /**
     * Where the line says that something is not free, not in the price or costs extra. Found out once: each gift of a call asks each line behind it.
     *
     * @return list<array{from: int, to: int, at: int, isBare: bool, isPrice: bool, isClear: bool, isBack: bool, isOfOther: bool, front: array{0: int, 1: int}|null}>
     */
    private static function nots(Line $line): array
    {
        return $line->once('gift nots', static function () use ($line): array {
            $found = [];
            if (ScopeGate::isCrowded($line)) {
                return [self::ofAny(0, mb_strlen($line->text, 'UTF-8'))];
            }
            $all = [
                ...array_map(static fn (array $no): array => [...$no, $no[0], false], ScopeGate::denied($line)),
                ...array_map(static fn (array $no): array => [...$no, false], self::saidAgain($line)),
                ...array_map(static fn (array $price): array => [...$price, false, $price[0], true], ScopeGate::ownPrices($line)),
            ];
            if (count($all) > self::MOST_NOTS) {
                return [self::ofAny($all[0][0], max(array_column($all, 3)))];
            }
            foreach ($all as [$from, $to, $isBare, $at, $isPrice]) {
                $here = new Span($line, $from, $to);
                if (self::isNoTime($here) || self::isForNothing($here)) {
                    continue;
                }
                $said = [...ScopeGate::sayings($here), ...Words::spans('no_longer', $line->text, $line->lang())];
                $isAlone = Thing::unknown($here, $said) === [] && ! ($isBare && self::hasThingBefore($here));
                // "So it's not free?" can be for any gift. "Doesn't it come as a gift with the contract?" takes nothing back.
                $isOpen = $isAlone || (! $here->isAsked() && ! Nearby::asks($here) && self::isClear($here) && ! ScopeGate::namesOwn($here));
                $found[] = ['from' => $from, 'to' => $to, 'at' => $at, 'isBare' => $isBare, 'isPrice' => $isPrice, 'isClear' => ! $isPrice && self::isClear($here), 'isBack' => self::isBack($here), 'isOfOther' => ! $isOpen, 'front' => $isAlone ? self::front($here) : null];
            }

            return $found;
        });
    }

    /** @return array{from: int, to: int, at: int, isBare: bool, isPrice: bool, isClear: bool, isBack: bool, isOfOther: bool, front: null} a "not" that is for any gift */
    private static function ofAny(int $from, int $at): array
    {
        return ['from' => $from, 'to' => $at, 'at' => $at, 'isBare' => false, 'isPrice' => false, 'isClear' => true, 'isBack' => true, 'isOfOther' => false, 'front' => null];
    }

    /** "Free without any charges", «مجاني بدون أي رسوم»: the only "not" of this part is for the cost. */
    private static function isForNothing(Span $here): bool
    {
        [$line, $clause] = [$here->line, $here->clause()];
        $without = Words::spans('without', $line->text, $line->lang());
        $nots = Nearby::nots($clause);

        return $nots !== [] && Words::has('fee', $clause->text(), $line->lang()) && array_all($nots, static fn (array $not): bool => Nearby::isInside($not[0], $not[1], $without));
    }

    /**
     * "We said it's free, but it's not", "free? no, sorry", "free to nahi hai": the gift is named again and a "not" behind it is all that follows.
     *
     * @return list<array{0: int, 1: int, 2: bool, 3: int}> the words of the gift, and where the "not" ends
     */
    private static function saidAgain(Line $line): array
    {
        $found = [];
        if ($line->lang() === 'ur-Latn' && preg_match_all(self::FREE_TO, $line->text, $all, PREG_OFFSET_CAPTURE) > 0) {
            foreach ($all[0] as [$words, $byte]) {
                $from = mb_strlen(substr($line->text, 0, $byte), 'UTF-8');
                $found[] = [$from, $from + mb_strlen('free', 'UTF-8'), false, $from + mb_strlen($words, 'UTF-8')];
            }
        }
        [$parts, $buts] = [Sentences::parts($line->text), Words::spans('but', $line->text, $line->lang())];
        foreach (ScopeGate::given($line) as [$from, $to]) {
            $behind = array_slice(array_values(array_filter($parts, static fn (array $part): bool => $part[1] > $to)), 0, self::PARTS_BEHIND);
            // "Free delivery? No, sorry.", "it was free last year, now it's not": the part right behind the gift's own needs no "but", unless a
            // sentence ends between the two: "It is included. No." can answer anything.
            $next = $behind[1][0] ?? 0;
            $next = preg_match('/[.!۔]/u', mb_substr($line->text, $to, max(0, $next - $to), 'UTF-8')) === 1 ? 0 : $next;
            foreach ($behind as [$start, $end]) {
                if ($end - max($start, $to) > self::LONGEST_REST) {
                    break;
                }
                $read = static fn (int $first): Line => new Line(ref: '', text: mb_substr($line->text, $first, $end - $first, 'UTF-8'), side: $line->side, speaker: $line->speaker, language: $line->language);
                $rest = $read($to);
                // "Muft kaha tha, magar nahi hai": behind a "but" it can stand alone.
                $starts = array_filter([$to, ...($start <= $next ? [$start] : []), ...array_column($buts, 0)], static fn (int $first): bool => $first >= $to && $first < $end && ($first === $to || $first >= $start));
                // "It's free, isn't it?", "free, no?" ask for a yes.
                $isTag = Words::has('tag_ends', $rest->text, $line->lang()) || preg_match('/[?؟]\s*$/u', $rest->text) === 1 || preg_match('/^\s*[?؟]/u', mb_substr($line->text, $end, null, 'UTF-8')) === 1;
                // "Included. Not separately." says the same again; "it is not extra" too.
                if (! $isTag && ! Words::has('own_price', $rest->text, $line->lang()) && array_any($starts, static fn (int $first): bool => TwoLines::isRest($read($first), ['slip', 'but']))) {
                    $found[] = [$from, $to, false, $end];
                    break;
                }
            }
        }

        return $found;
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
            // "I know I said free, but it is not free" tells what was said before and names no other thing.
            if (array_any(['goes_on', 'i_said', 'told'], static fn (string $list): bool => Words::has($list, $part->text(), $lang)) && ! ScopeGate::namesOwn($part)) {
                continue;
            }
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

            return Thing::unknown($here, $said) !== [] && ! self::isOfPlace($here) && ($said !== [] || ! $isClear ? $here->isAsked() || Nearby::asks($here) : Words::startsWithAnd($text, $lang) && ! $asks());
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

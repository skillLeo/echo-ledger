<?php

declare(strict_types=1);

namespace App\Services\Madad\Facts;

use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\Text;

/**
 * "Not included", "separate price", "included", "cancelled": said by words from our list, about something the sentence
 * names. These facts have no number a person could check at a glance and are used in the next call as they are, so
 * everything unclear around the words throws them away.
 */
final class ScopeGate
{
    /** What each list says. */
    private const SAYS = ['cancel' => 'cancelled', 'not_included' => 'not_included', 'own_price' => 'own_price', 'included' => 'included', 'for_free' => 'included', 'bare_no' => 'not_included'];

    private const LISTS = ['cancel', 'not_included', 'own_price', 'included', 'for_free'];

    /** What says that something costs nothing more. */
    private const GIFTS = ['included', 'for_free', 'in_at_end'];

    /** A "not" right at the words turns these round: "can't be included", "no extra cost". "Not free" says no price. */
    private const TURNED = ['included' => 'not_included', 'own_price' => 'included'];

    /** Behind so many small words nothing stands beside these any more. */
    private const BESIDE = 12;

    /** "You don't pay anything for it" has so many words at the most. */
    private const NOTHING = 7;

    /** More words for a gift than this in one line are no talk. */
    private const CROWDED = 60;

    /** Nobody says "included", "extra" and "cancelled" so often in one line: an engine wrote the same words over and over. */
    private const OVER_AND_OVER = 20;

    /** So many letters beside a "not" that tears a phrase apart are enough to find it. */
    private const TORN = 200;

    /** Words that leave it open: [list, where it stands, why]. */
    private const AGAINST = [
        ['condition', 'sentence', Refusal::Condition],
        ['elsewhere', 'sentence', Refusal::Use],
        ['past', 'sentence', Refusal::Use],
        ['later', 'sentence', Refusal::Use],
        ['except', 'sentence', Refusal::Doubt],
        ['only_there', 'sentence', Refusal::Condition],
        ['maybe', 'clause', Refusal::Doubt],
    ];

    /** @return list<string> the lists whose words say this value */
    public static function listsOf(Value $value): array
    {
        return $value->kind === 'scope' ? array_values(array_intersect(self::LISTS, array_keys(self::SAYS, $value->value, true))) : [];
    }

    /**
     * @param  list<string>  $topicWords  what the source calls the thing it is about
     * @param  bool  $answered  the other side's yes is there, so it may be a question
     */
    public static function find(Span $quote, array $topicWords, bool $answered = false): Value|Refusal
    {
        $whole = self::one($quote, $topicWords, $answered);
        $isUnclear = static fn (Value|Refusal $said): bool => in_array($said, [Refusal::NoValue, Refusal::Doubt, Refusal::Condition], true);
        if (! $isUnclear($whole)) {
            return $whole;
        }
        // "The marble is not from me, you bring it from his shop": one part of a long quote says it, and no other part another thing.
        $parts = array_filter(Sentences::parts($quote->line->text), static fn (array $part): bool => $quote->touches($part[0], $part[1]));
        $said = array_map(static fn (array $part): Value|Refusal => self::one(new Span($quote->line, max($part[0], $quote->from), min($part[1], $quote->to)), $topicWords, $answered), array_values($parts));
        $clear = array_values(array_filter($said, static fn (Value|Refusal $one): bool => ! $isUnclear($one)));

        if (count($said) > 1 && count($clear) === 1 && $clear[0] instanceof Value) {
            return $clear[0];
        }
        // "Two hooks. Those are free.", with only "free" in the quote: its "those are" belongs to it.
        $clause = $quote->clause();
        $front = new Span($quote->line, $clause->from, $quote->from);
        $isBehindIt = trim($front->text()) !== '' && Nearby::isOnly(['this_one', 'is_words'], $front->text(), $quote->line->lang());
        $it = $isBehindIt ? self::one(new Span($quote->line, $clause->from, $quote->to), $topicWords, $answered) : null;

        return $it instanceof Value ? $it : $whole;
    }

    /** @param  list<string>  $topicWords */
    private static function one(Span $quote, array $topicWords, bool $answered): Value|Refusal
    {
        if (! $answered && Nearby::asks($quote)) {
            return Refusal::Question;
        }
        $said = self::said($quote->sentence(PHP_INT_MAX));
        $isAskedFor = Nearby::stands('condition', $quote, 'sentence') && Thing::isAskedFor($quote, $topicWords, self::places($said));
        $open = self::leftOpen($quote, $isAskedFor);
        if ($open !== null) {
            return $open;
        }
        $mine = array_values(array_filter($said, static fn (array $words): bool => $quote->touches($words[1], $words[2])));
        $says = array_unique(array_column($mine, 0));
        if (count($says) !== 1) {
            return $says === [] ? Refusal::NoValue : Refusal::Doubt;
        }
        // "You don't pay anything now", "we don't need it yet": later it may be another matter.
        if (($isAskedFor && $says[0] === 'cancelled') || (($says[0] === 'cancelled' || in_array($mine[0][3], ['for_free', 'on_me'], true)) && Nearby::stands('for_the_moment', $quote, 'clause'))) {
            return Refusal::Condition;
        }
        // What stands inside a long quote counts as what stands around a short one: "free? No.", "free, not really".
        $words = new Span($quote->line, min(array_column($mine, 1)), max(array_column($mine, 2)));
        if (! $answered && $words->isAsked()) {
            return Refusal::Question;
        }
        // "Free, isn't it?" asks for a yes, and its "not" turns nothing down.
        $isTag = $says[0] === 'included' && self::endsWithTag($quote, $words);
        if ($isTag && ! $answered) {
            return Refusal::Question;
        }
        // "Not included, no way" only says it again.
        if ($says[0] === null || ($says[0] === 'included' && (Nearby::isTurnedDown($quote) || (! $isTag && (Nearby::isTurnedDown($words) || self::endsWithNo($quote, $words) || self::isUnsaidBehind($words)))))) {
            return Refusal::Not;
        }
        if ($says[0] === 'included' && self::isLeftOut($words, $topicWords)) {
            return Refusal::Doubt;
        }
        if ($says[0] !== 'cancelled' && ! $answered && Nearby::stands('wished', $quote, 'clause')) {
            return Refusal::Doubt;
        }
        if (array_filter($mine, static fn (array $words): bool => self::isOfAnotherWord($quote->line, $words, $topicWords)) !== []) {
            return Refusal::Doubt;
        }
        // "It can be included" is an offer, as a question is one: it counts when the other side says yes. "It cannot be included",
        // "شامل نہیں ہو سکتی", is no offer: it is not included.
        $isPossible = array_filter($mine, static fn (array $words): bool => self::isOnlyPossible($quote, $words)) !== [];
        if (! in_array($says[0], ['cancelled', 'not_included'], true) && $isPossible && ! $answered) {
            return Refusal::Question;
        }
        if ($says[0] === 'cancelled' && ($isPossible || array_filter($mine, static fn (array $words): bool => self::isOnlyNamed($quote->line, $words, $topicWords)) !== [])) {
            return Refusal::Doubt;
        }
        $thing = self::thing($quote, $topicWords, $mine, $said);
        if ($thing === null) {
            return Refusal::NoValue;
        }
        $known = [...self::places($said), ...self::named($quote, $topicWords, $says[0]), ...(is_array($thing) ? [$thing] : []), ...self::ways($quote)];
        if (! PlainWords::areInFront($quote, $answered, $known) || ! PlainWords::areBehind($quote, $answered, $known)) {
            return Refusal::Doubt;
        }
        // "He said the soil is on you", "let the soil be on you": these words are too common to stand beside any word nobody
        // knows, also inside the quote, or in what is asked for.
        $strange = array_filter(Thing::unknown($quote, $known), static fn (array $word): bool => $quote->holds($word[0], $word[1]));
        if (array_diff(array_column($mine, 3), self::LISTS) !== [] && ($strange !== [] || (! $answered && Nearby::stands('let_it', $quote, 'clause')))) {
            return Refusal::Doubt;
        }

        return self::isHeardTwice($quote->line, $says[0]) ? new Value('scope', $says[0]) : Refusal::Unclear;
    }

    /**
     * "صحن سے موٹر تک 20 میٹر پائپ شامل ہے": from where to where it goes. "From Monday to Friday" is another matter.
     *
     * @return list<array{0: int, 1: int}>
     */
    private static function ways(Span $quote): array
    {
        $line = $quote->line;
        $clause = $quote->clause();
        if ($line->lang() !== 'ur' || preg_match_all('/(?<![\p{L}\p{M}])(?:[\p{L}\p{M}]+\s+){1,3}(?:سے|se)\s+(?:[\p{L}\p{M}]+\s+){1,3}(?:تک|tak)(?![\p{L}\p{M}])/u', $clause->text(), $found, PREG_OFFSET_CAPTURE) < 1) {
            return [];
        }
        $ways = array_map(static fn (array $way): array => [$from = $clause->from + mb_strlen(substr($clause->text(), 0, $way[1]), 'UTF-8'), $from + mb_strlen($way[0], 'UTF-8')], $found[0]);

        return array_values(array_filter($ways, static fn (array $way): bool => ! array_any($line->facts(), static fn (Fact $fact): bool => $fact->start < $way[1] && $fact->end > $way[0])
            && ! Words::has('persons', mb_substr($line->text, $way[0], $way[1] - $way[0], 'UTF-8'), $line->lang())));
    }

    /**
     * What stands in the quote is said about the topic. Else it is only about a thing of its own.
     *
     * @param  list<string>  $topicWords
     */
    public static function isOfTopic(Span $quote, array $topicWords): bool
    {
        $said = self::said($quote->sentence(PHP_INT_MAX));
        $mine = array_values(array_filter($said, static fn (array $words): bool => $quote->touches($words[1], $words[2])));

        return $mine === [] || self::thing($quote, $topicWords, $mine, $said) === true;
    }

    /**
     * What it is said about: the topic, named here or in the sentence before; or the one thing this part names itself. "The
     * frames are in" alone can say where they are: it says that they are in the price when the line says so of something else.
     *
     * @param  list<string>  $topicWords
     * @param  non-empty-list<array{0: string|null, 1: int, 2: int, 3: string}>  $mine
     * @param  list<array{0: string|null, 1: int, 2: int, 3: string}>  $said
     * @return true|array{0: int, 1: int}|null
     */
    private static function thing(Span $quote, array $topicWords, array $mine, array $said): true|array|null
    {
        $line = $quote->line;
        $clause = $quote->clause();
        $isNamed = array_filter(Thing::places($topicWords, $line), static fn (array $name): bool => $clause->holds($name[0], $name[1])) !== [];
        // "I'll send it with a taxi, the fare is yours": the fare, not the taxi.
        $cost = $isNamed ? null : Thing::cost($quote, self::places($said));
        if ($cost !== null) {
            return $cost;
        }
        // "Frames are in the price. Thanks, no.": a bare "no" is only for a thing beside it.
        if (self::isAbout($quote, $topicWords, $mine[0], $said) || ($mine[0][3] !== 'bare_no' && Thing::isNamedBefore($quote, $topicWords, self::places($said)))) {
            return true;
        }
        $isAlone = $mine[0][3] === 'in_at_end' && count(self::said(new Span($line, 0, mb_strlen($line->text, 'UTF-8')))) === count($mine);

        if ($isAlone || $mine[0][0] === 'cancelled') {
            return null;
        }

        // "The cable for the printer is not included" names the printer, and is still about the cable.
        return ($isNamed ? null : Thing::own($quote, self::places($said))) ?? Thing::long($quote, self::places($said));
    }

    /**
     * Where a line says of anything that it is not free or not in the price, or where a "not" stands beside such words and nobody can tell
     * what it is for.
     *
     * @return list<array{0: int, 1: int, 2: bool}> with true for a "no" that stands alone: "but the hooks, no"
     */
    public static function denied(Line $line): array
    {
        $isDenied = static fn (array $words): bool => $words[0] === 'not_included' || ($words[0] === null && in_array($words[3], self::GIFTS, true));

        return array_values(array_map(static fn (array $words): array => [$words[1], $words[2], $words[3] === 'bare_no'], array_filter(self::said(new Span($line, 0, mb_strlen($line->text, 'UTF-8'))), $isDenied)));
    }

    /** @return list<array{0: int, 1: int}> where the sentence says what something costs or that it costs nothing */
    public static function sayings(Span $words): array
    {
        return self::places(self::said($words->sentence(PHP_INT_MAX)));
    }

    /**
     * Whether what stands here is said of the topic; null when its sentence does not name it.
     *
     * @param  list<string>  $topicWords
     */
    public static function isNamedIn(Span $words, array $topicWords): ?bool
    {
        $sentence = $words->sentence(PHP_INT_MAX);
        if (! array_any(Thing::places($topicWords, $words->line), static fn (array $name): bool => $sentence->holds($name[0], $name[1]))) {
            return null;
        }
        $said = self::said($sentence);
        $mine = array_find($said, static fn (array $one): bool => $words->touches($one[1], $one[2]));

        return $mine === null || self::isAbout($words, $topicWords, $mine, $said);
    }

    /** "The fitting is not free": this part names one thing of its own in front of the words. "It is not free", "ab free nahi rahi" name none. */
    public static function namesOwn(Span $words): bool
    {
        // The "not" belongs to what is said, not to the thing.
        $said = [...self::sayings($words), ...Nearby::nots($words)];
        $thing = Thing::own($words, $said) ?? Thing::long($words, $said);

        return $thing !== null && $thing[0] < $words->from;
    }

    /** @return list<array{0: int, 1: int}> where the line says of anything that it is free or in the price */
    public static function given(Line $line): array
    {
        return self::isCrowded($line) ? [] : $line->once('given', static fn (): array => self::places(array_filter(self::said(new Span($line, 0, mb_strlen($line->text, 'UTF-8'))), static fn (array $words): bool => $words[0] === 'included' && in_array($words[3], self::GIFTS, true))));
    }

    /**
     * Where the line says of anything that it costs extra: "it's extra", «إضافي», and «نہیں جی ڈلیوری الگ ہے», whose "no" is an answer. "If it is
     * far, it is extra" is another matter.
     *
     * @return list<array{0: int, 1: int}>
     */
    public static function ownPrices(Line $line): array
    {
        return self::isCrowded($line) ? [] : $line->once('own prices', static fn (): array => self::places(array_filter(self::said(new Span($line, 0, mb_strlen($line->text, 'UTF-8'))), static function (array $words) use ($line): bool {
            $here = new Span($line, $words[1], $words[2]);
            $clause = $here->clause();
            $answers = array_column(Answers::no($line->text, $line->lang()), 0);
            $isAnswer = static fn (array $not): bool => $not[0] === Nearby::firstWord($clause) && in_array($not[0], $answers, true) && Nearby::words($line, $not[1], $here->from) > 0;
            $isAnswered = static fn (): bool => $words[0] === null && $words[3] === 'own_price' && array_all(Nearby::nots($clause), $isAnswer);

            return ($words[0] === 'own_price' || $isAnswered()) && ! Nearby::stands('condition', $here, 'sentence');
        })));
    }

    /** A line that names gifts so often is no talk: nobody can tell what is meant, and reading it takes long. */
    public static function isCrowded(Line $line): bool
    {
        return $line->once('crowded', static fn (): bool => array_sum(array_map(static fn (string $list): int => count(Words::spans($list, $line->text, $line->lang())), self::GIFTS)) > self::CROWDED);
    }

    /**
     * "Sorry, it is not included.", "No wait, only the domain.": what is said next begins like that and does not say the same
     * again ("no extra cost"), nor "no" to a thing that was not named ("The lids are in. No spoons, nobody uses them.").
     */
    public static function isTakenBack(Line $next, Value $value, ?Span $quote = null): bool
    {
        return Nearby::startsAt('take_back', $next, Nearby::start($next))
            && ($quote === null || ! Thing::isNoOther($next, $quote))
            && ! in_array($value->value, array_column(self::said(new Span($next, 0, mb_strlen($next->text, 'UTF-8'))), 0), true);
    }

    /**
     * Where the thing is named, with what belongs to its name: "training for all your staff | is", "صفائی کا بل". Somebody who
     * thinks or says something in between is no part of a name.
     *
     * @param  list<string>  $topicWords
     * @return list<array{0: int, 1: int}>
     */
    private static function named(Span $quote, array $topicWords, string $says): array
    {
        $line = $quote->line;
        $lang = $line->lang();
        $clause = $quote->clause();
        $names = Thing::places($topicWords, $line);
        // "But the hooks are not included."
        array_push($names, ...array_filter(Words::spans('but_then', $line->text, $lang), static fn (array $but): bool => $but[0] === $clause->from));
        foreach ($names as [$from, $to]) {
            if (! $clause->holds($from, $to)) {
                continue;
            }
            // "The wall outside", "السور من برا".
            array_push($names, ...array_filter(Words::spans('which_side', $line->text, $lang), static fn (array $side): bool => $side[0] >= $to && Nearby::words($line, $to, $side[0]) === 0));
            foreach (Words::spans('is_words', $line->text, $lang) as [$is]) {
                $between = mb_substr($line->text, $to, max(0, $is - $to), 'UTF-8');
                if ($is > $to && $is <= $quote->to && ! Words::has('persons', $between, $lang)) {
                    $names[] = [$to, $is];
                }
            }
            $of = Nearby::wordAfter($clause, $to);
            $owned = $of !== null && Nearby::isInside($of[0], $of[1], Words::spans('of_it', $line->text, $lang)) ? Nearby::wordAfter($clause, $of[1]) : null;
            if ($owned !== null) {
                $names[] = $owned;
            }
            // "Maintenance visit", "training sessions", "زيارة صيانة" are how such a thing is given. A cancelled visit is another matter,
            // and "the app meeting" is no app.
            $beside = $lang === 'ar' ? Nearby::wordBefore($clause, $from) : $of;
            if ($says !== 'cancelled' && $beside !== null && Nearby::isInside($beside[0], $beside[1], Words::spans('given_as', $line->text, $lang))) {
                $names[] = $beside;
            }
        }

        return $names;
    }

    /**
     * What one may do is not done: "orders can be cancelled within 14 days", "hosting can be included", "کینسل کر سکتے ہیں".
     * "As you can see, it is included" says that it is.
     *
     * @param  array{0: string|null, 1: int, 2: int, 3: string}  $words
     */
    private static function isOnlyPossible(Span $quote, array $words): bool
    {
        [$line, $clause, $lang] = [$quote->line, (new Span($quote->line, $words[1], $words[2]))->clause(), $quote->line->lang()];
        $isBeside = static fn (int $from, int $to): bool => Nearby::isOnly(['may_between'], mb_substr($line->text, $from, $to - $from, 'UTF-8'), $lang);
        foreach (['may_do' => true, 'may_do_behind' => false] as $list => $isInFront) {
            foreach (Words::spans($list, $line->text, $lang) as [$from, $to]) {
                if ($clause->holds($from, $to) && ($isInFront ? $to <= $words[1] && $isBeside($to, $words[1]) : $from >= $words[2] && $isBeside($words[2], $from))) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * "Cancelling", "the cancellation", "إلغاء" is only a name in "cancelling the visit costs 50" and "to request the cancellation,
     * write to us". Something is cancelled where somebody is doing it ("we are cancelling the logo"), wants or confirms it right
     * in front of the name, says behind the thing that it is done and nothing after that, or asks for it and for nothing else
     * ("إلغاء الشعار لو سمحت").
     *
     * @param  list<string>  $topicWords
     */
    private static function isDoneByName(Span $clause, int $from, int $to, array $topicWords): bool
    {
        [$line, $lang] = [$clause->line, $clause->line->lang()];
        $text = static fn (int $start, int $end): string => mb_substr($line->text, $start, max(0, $end - $start), 'UTF-8');
        $isOnly = static fn (array $lists, int $start, int $end): bool => Nearby::isOnly($lists, $text($start, $end), $lang);
        $spans = static fn (string $list): array => array_filter(Words::spans($list, $line->text, $lang), static fn (array $one): bool => $clause->holds($one[0], $one[1]));
        if (array_any($spans('am_doing'), static fn (array $one): bool => $one[1] <= $from && $isOnly(['may_between'], $one[1], $from)) && ! Words::has('whoever', $text($clause->from, $from), $lang)) {
            return true;
        }
        // "For cancelling": "لإلغاء".
        if ($lang === 'ar' && $text($from, $from + 1) === 'ل') {
            return false;
        }
        $ends = array_map(static fn (array $one): int => $one[1], array_filter(Thing::places($topicWords, $line), static fn (array $one): bool => $clause->holds($one[0], $one[1])));
        $behind = max([$to, ...$ends]); // The thing can stand in another clause: "About the logo. Cancellation confirmed."
        $isHowTo = static fn (string $front): bool => Words::has('how_to', $front, $lang) && Nearby::isOnly(['how_to'], $front, $lang);
        $isDone = static fn (array $one): bool => $one[1] <= $from
            ? $isOnly(['name_between', 'may_between'], $one[1], $from) && ! $isHowTo($text($clause->from, $one[0]))
            : $one[0] >= $behind && $isOnly(['name_is'], $behind, $one[0]) && $isOnly(['asks_nicely', 'tags'], $one[1], $clause->to);
        $rest = $text($clause->from, $from).' '.$text($behind, $clause->to);

        return array_any($spans('cancel_is_done'), $isDone) || (Words::has('asks_nicely', $rest, $lang) && Nearby::isOnly(['asks_nicely'], $rest, $lang));
    }

    /**
     * A paper says how cancelling works, and nothing is cancelled: "cancellation fee", "cancelled visits are charged", "visits
     * cancelled on the same day are charged", "to cancel the visit, call us", "رسوم إلغاء الزيارة".
     *
     * @param  array{0: string|null, 1: int, 2: int, 3: string}  $words
     * @param  list<string>  $topicWords
     */
    private static function isOnlyNamed(Line $line, array $words, array $topicWords): bool
    {
        [, $from, $to] = $words;
        [$clause, $lang] = [(new Span($line, $from, $to))->clause(), $line->lang()];
        $text = static fn (int $start, int $end): string => mb_substr($line->text, $start, max(0, $end - $start), 'UTF-8');
        $front = $text($clause->from, $from);
        if (Words::has('cancel_as_name', $text($from, $to), $lang)) {
            return ! self::isDoneByName($clause, $from, $to, $topicWords);
        }
        if ($front !== '' && Words::has('how_to', $front, $lang) && Nearby::isOnly(['how_to'], $front, $lang)) {
            return true;
        }
        if (! Words::has('cancel_attribute', $text($from, $to), $lang)) {
            return false;
        }
        [$before, $after] = [Nearby::wordBefore($clause, $from), Nearby::wordAfter($clause, $to)];
        foreach (Thing::places($topicWords, $line) as [$start, $end]) {
            if ($after !== null && $start === $after[0] && ($before === null || $lang !== 'en' || Words::has('before_a_name', $text($before[0], $before[1]), $lang))) {
                return true;
            }
            if ($before !== null && $end === $before[1] && Words::has('is_now', $text($to, $clause->to), $lang)) {
                return true;
            }
        }

        return false;
    }

    /** Something in the sentence leaves it open, whatever the words say. */
    private static function leftOpen(Span $quote, bool $isAskedFor): ?Refusal
    {
        foreach (self::AGAINST as [$list, $where, $why]) {
            // "If you want it, it is free", "that's extra"; "the second party" of a contract is one of the two.
            $isHarmless = ($list === 'condition' && $isAskedFor) || ($list === 'elsewhere' && $quote->line->written && self::isOnlyParty($quote));
            if (! $isHarmless && Nearby::stands($list, $quote, $where)) {
                return $why;
            }
        }

        return Nearby::isOnlyAtFirst($quote) ? Refusal::Condition : null;
    }

    private static function isOnlyParty(Span $quote): bool
    {
        $line = $quote->line;
        $sentence = $quote->sentence(PHP_INT_MAX);
        $parties = Words::spans('parties', $line->text, $line->lang());

        return array_filter(Nearby::free('elsewhere', $line), static fn (array $span): bool => $sentence->holds($span[0], $span[1]) && ! Nearby::isInside($span[0], $span[1], $parties)) === [];
    }

    /**
     * @param  array<int, array{0: string|null, 1: int, 2: int, 3: string}>  $said
     * @return list<array{0: int, 1: int}>
     */
    private static function places(array $said): array
    {
        return array_values(array_map(static fn (array $words): array => [$words[1], $words[2]], $said));
    }

    /**
     * The words of our lists in a sentence and what each says with the "not" that belongs to it; null when a "not" stands
     * further away and nobody can tell.
     *
     * @return list<array{0: string|null, 1: int, 2: int, 3: string}> with the list they stand in
     */
    private static function said(Span $sentence): array
    {
        $line = $sentence->line;

        // Kept: each "not" of a line and each gift before it ask for the same sentence. Who sells is found out later than the words.
        return $line->once("said {$sentence->from} {$sentence->to} ".json_encode($line->sells), static fn (): array => self::told($line, [...self::words($sentence), ...self::bareNo($sentence)]));
    }

    /** @return list<array{0: string, 1: int, 2: int}> the words that say it, without a "no" that stands alone */
    private static function words(Span $sentence): array
    {
        $line = $sentence->line;
        $found = [];
        foreach (self::LISTS as $list) {
            foreach (Nearby::free($list, $line) as [$from, $to]) {
                if ($sentence->holds($from, $to)) {
                    $found[] = [$list, $from, $to];
                }
            }
        }
        $pays = WhoPays::in($sentence);
        // "It is on us" is a gift of the seller. The client who says so pays it.
        $isOnMe = static fn (array $one): bool => $one[0] === 'for_free' && array_filter($pays, static fn (array $other): bool => $other[0] === 'on_me' && $other[1] < $one[2] && $other[2] > $one[1]) !== [];
        $found = $line->sells === false ? array_filter($found, static fn (array $one): bool => ! $isOnMe($one)) : $found;
        $free = array_map(static fn (array $one): array => [$one[1], $one[2]], $found);
        $pays = array_filter($pays, static fn (array $one): bool => ! Nearby::isInside($one[1], $one[2], $free));

        return [...array_values($found), ...array_values($pays), ...self::costsNothing($sentence), ...self::torn($sentence)];
    }

    /**
     * @param  list<array{0: string, 1: int, 2: int}>  $found
     * @return list<array{0: string|null, 1: int, 2: int, 3: string}>
     */
    private static function told(Line $line, array $found): array
    {
        // "Not included" holds the word "included" too: the longer phrase counts.
        $found = array_filter($found, static fn (array $one): bool => array_filter($found, static fn (array $other): bool => $other[2] - $other[1] > $one[2] - $one[1] && $one[1] >= $other[1] && $one[2] <= $other[2]) === []);
        $found = self::joined($line, $found);
        $said = $used = $phrases = [];
        foreach ($found as [$list, $from, $to]) {
            [$says, $not] = self::turned($list, new Span($line, $from, $to), $found, $phrases);
            // "غير included", "غير داخل" say that it is not in the price. "غير مجاني", "non-free" say no price.
            $un = UnWords::at(new Span($line, $from, $to), $found);
            if ($un !== null) {
                $says = $un === UnWords::RIGHT && $not === [] && in_array($list, ['included', 'in_at_end'], true) ? 'not_included' : null;
            }
            $said[] = [$says, $from, $to, $list];
            array_push($used, ...$not);
        }

        // "Without any extra cost": the "without" only turns the cost round.
        return array_values(array_filter($said, static fn (array $words): bool => ! Nearby::isInside($words[1], $words[2], $used)));
    }

    /**
     * Urdu puts the "not" into the middle: "ساتھ نہیں آتے", "saath nahi milega". The words are looked for without it.
     *
     * @return list<array{0: string, 1: int, 2: int}>
     */
    private static function torn(Span $sentence): array
    {
        $line = $sentence->line;
        $found = [];
        foreach (Sentences::parts($line->text) as [$from, $to]) {
            foreach ($sentence->holds($from, $to) ? Nearby::nots(new Span($line, $from, $to)) : [] as [$no, $not]) {
                // Of a very long part only what stands near: it can hold a thousand of them.
                [$first, $last] = $to - $from <= self::TORN ? [$from, $to] : [max($from, $no - self::TORN), min($to, $not + self::TORN)];
                $without = mb_substr($line->text, $first, $no - $first, 'UTF-8').str_repeat(' ', $not - $no).mb_substr($line->text, $not, $last - $not, 'UTF-8');
                foreach (Words::spans('included', $without, $line->lang()) as [$start, $end]) {
                    if ($first + $start < $no && $first + $end > $not) {
                        $found[] = ['not_included', $first + $start, $first + $end];
                    }
                }
            }
        }

        return $found;
    }

    /**
     * "Frames are in the price. But hooks, no.", "بس المسامير لا", "کیلیں نہیں": a "no" that ends its part, behind something that is in
     * the price. Alone it can answer anything.
     *
     * @return list<array{0: string, 1: int, 2: int}>
     */
    private static function bareNo(Span $sentence): array
    {
        $line = $sentence->line;
        $found = [];
        $before = $sentence->from;
        $told = null;
        foreach (Sentences::parts($line->text) as [$from, $to]) {
            if (! $sentence->holds($from, $to)) {
                continue;
            }
            foreach (Nearby::nots(new Span($line, $from, $to)) as [$no, $not]) {
                if (Nearby::words($line, $not, $to) > 0) {
                    continue;
                }
                // Told once for the whole line: a line can hold hundreds of them.
                $told ??= self::told($line, self::words(new Span($line, 0, $sentence->to)));
                $end = $no > $from && Nearby::words($line, $from, $no) > 0 ? $from : $before;
                $said = array_values(array_filter($told, static fn (array $words): bool => $words[2] <= $end));
                $isTakenBack = array_any(['included', 'for_free', 'take_back'], static fn (string $list): bool => array_any(Words::spans($list, $line->text, $line->lang()), static fn (array $words): bool => $words[0] >= $to && $words[1] <= $sentence->to));
                if ($said !== [] && end($said)[0] === 'included' && ! $isTakenBack) {
                    $found[] = ['bare_no', $no, $not];
                }
            }
            $before = $from;
        }

        return $found;
    }

    /**
     * "Everything is free, not the delivery", "everything is free but the delivery", "ڈلیوری نہیں، باقی سب مفت ہے": it is said of all but
     * the topic.
     *
     * @param  list<string>  $topicWords
     */
    private static function isLeftOut(Span $words, array $topicWords): bool
    {
        $sentence = $words->sentence(PHP_INT_MAX);

        return array_any(TwoLines::leftOut($words->line, $topicWords), static fn (array $one): bool => (! $one['isAfterOnly'] || $one['from'] >= $words->to)
            && (! $one['isInSentence'] || $sentence->holds($one['from'], $one['to'])));
    }

    /** "The delivery is free. Sorry, it's not.", "free, sorry, not free": the line goes on with nothing but a "not". */
    private static function isUnsaidBehind(Span $words): bool
    {
        $line = $words->line;

        return $line->once("unsaid {$words->to}", static function () use ($line, $words): bool {
            $ends = Words::spans('un_behind', $line->text, $line->lang());
            foreach (Sentences::parts($line->text) as [$from, $to]) {
                if ($from < $words->to) {
                    continue;
                }
                if (Sentences::isAsked($line->text, $to)) {
                    return false;
                }
                // Each part for itself, and only one with a "not" is read anew: a line can go on with a thousand times "um".
                $text = mb_substr($line->text, $from, $to - $from, 'UTF-8');
                $isNot = Nearby::nots(new Span($line, $from, $to)) !== [] || array_any($ends, static fn (array $end): bool => $end[0] >= $from && $end[1] <= $to);
                if ($isNot && self::isUnsaid(new Line(ref: '', text: $text, language: $line->lang()))) {
                    return true;
                }
                if (! Nearby::isOnly(['filler', 'with_yes', 'take_back', 'thanks'], $text, $line->lang())) {
                    return false;
                }
            }

            return false;
        });
    }

    /** "It's not.", "sorry, not free": it only takes back that something is free or in the price. "No extra cost" says it again. */
    public static function isUnsaid(Line $next): bool
    {
        return TwoLines::isRest($next, array_keys(self::SAYS, 'included', true))
            && ! in_array('included', array_column(self::said(new Span($next, 0, mb_strlen($next->text, 'UTF-8'))), 0), true);
    }

    /** "The delivery is free, isn't it?", "مجاني، مو كذا؟", "مفت ہے، نہیں؟": the part behind the words only asks for a yes. */
    private static function endsWithTag(Span $quote, Span $words): bool
    {
        [$line, $lang, $sentence] = [$quote->line, $quote->line->lang(), $quote->sentence(PHP_INT_MAX)];
        $next = array_find(Sentences::parts($line->text), static fn (array $part): bool => $part[0] >= $words->to && $sentence->holds($part[0], $part[1]));
        if ($next === null) {
            return false;
        }
        [$from, $to] = $next;
        $text = mb_substr($line->text, $from, $to - $from, 'UTF-8');
        $nots = array_map(static fn (array $not): array => [$not[0] - $from, $not[1] - $from], Nearby::nots(new Span($line, $from, $to)));

        return (Words::has('tag_ends', $text, $lang) && Nearby::isOnly(['tag_ends', 'filler'], $text, $lang))
            || ($nots !== [] && Sentences::isAsked($line->text, $to) && Nearby::isOnly(['filler', 'tags'], $text, $lang, $nots));
    }

    /**
     * "The soil is on me, haha, no.", "free, it is not": a part of the sentence behind the words is only a "no". Or it puts a sum in
     * their place: "free, sorry, 20 riyals".
     */
    private static function endsWithNo(Span $quote, Span $words): bool
    {
        [$line, $lang] = [$quote->line, $quote->line->lang()];
        $end = $quote->sentence(PHP_INT_MAX)->to;
        $small = ['filler', 'with_yes', 'thanks', 'rejected', 'links', 'is_words', 'behind'];
        $wasBack = false;
        foreach (Sentences::parts($line->text) as [$from, $to]) {
            if ($from < min($quote->to, $words->to) || $to > $end) {
                continue;
            }
            $text = mb_substr($line->text, $from, $to - $from, 'UTF-8');
            $isOnly = static fn (array $lists, array $places): bool => Nearby::isOnly($lists, $text, $lang, array_map(static fn (array $one): array => [$one[0] - $from, $one[1] - $from], $places));
            $nots = Nearby::nots(new Span($line, $from, $to));
            if ($nots !== [] && $isOnly($small, $nots)) {
                return true;
            }
            $sums = array_map(static fn (Fact $fact): array => [$fact->start, $fact->end], array_values(array_filter($line->facts(), static fn (Fact $fact): bool => in_array($fact->kind, ['amount', 'number', 'percent'], true) && $fact->start >= $from && $fact->end <= $to)));
            // "Free, not 20 riyals", "مفت ہے، 20 نہیں" only say it again.
            $isBack = Words::has('take_back', $sums === [] ? $text : mb_substr($text, 0, $sums[0][0] - $from, 'UTF-8'), $lang);
            if ($sums !== [] && ($isBack || $wasBack) && $isOnly([...$small, 'take_back'], [...$sums, ...array_filter($nots, static fn (array $not): bool => Nearby::isInside($not[0], $not[1], Answers::no($line->text, $lang)))])) {
                return true;
            }
            $wasBack = ($isBack || $wasBack) && $isOnly(['filler', 'harmless', 'take_back'], []);
        }

        return false;
    }

    /**
     * "You don't pay anything for it", "مش هتدفع فيه حاجة", "الگ سے کچھ نہیں دینا": to pay, a "not" and "anything", in the order of any
     * language with only small words between them, say that it is free.
     *
     * @return list<array{0: string, 1: int, 2: int}>
     */
    private static function costsNothing(Span $sentence): array
    {
        $line = $sentence->line;
        $nothing = Nearby::free('nothing', $line);
        $found = [];
        foreach ($nothing === [] ? [] : Nearby::free('pays', $line) as [$from, $to]) {
            if (! $sentence->holds($from, $to)) {
                continue;
            }
            $clause = (new Span($line, $from, $to))->clause();
            $nots = Nearby::nots($clause);
            // Nothing is said without a "not", and an engine can write both words hundreds of times: "it costs extra and it costs extra and".
            foreach ($nots === [] ? [] : $nothing as [$start, $end]) {
                // Only a "nothing" close by is looked at with each "not": a long line would take minutes else.
                if (! $clause->holds($start, $end) || Nearby::words($line, min($from, $start), max($to, $end)) > self::NOTHING) {
                    continue;
                }
                foreach ($nots as [$no, $not]) {
                    [$first, $last] = [min($from, $start, $no), max($to, $end, $not)];
                    $isOne = Nearby::words($line, $first, $last) <= self::NOTHING
                        && Nearby::isOnly(['links', 'filler', 'with_yes', 'in_front', 'any', 'pays', 'nothing'], mb_substr($line->text, $first, $last - $first, 'UTF-8'), $line->lang(), [[$no - $first, $not - $first]]);
                    if ($isOne) {
                        $found[] = ['for_free', $first, $last];
                    }
                }
            }
        }

        return $found;
    }

    /**
     * "محسوبة في السعر", "پیکج میں شامل", "included, part of the package": the same thing said twice side by side is one saying.
     *
     * @param  array<int, array{0: string, 1: int, 2: int}>  $found
     * @return list<array{0: string, 1: int, 2: int}>
     */
    private static function joined(Line $line, array $found): array
    {
        usort($found, static fn (array $a, array $b): int => $a[1] <=> $b[1]);
        $joined = [];
        foreach ($found as $one) {
            $last = array_key_last($joined);
            if ($last !== null && $one[0] === 'included' && $joined[$last][0] === $one[0] && (new Span($line, $joined[$last][1], $joined[$last][2]))->clause()->holds($one[1], $one[2])
                && Nearby::isOnly(['links', 'filler'], mb_substr($line->text, $joined[$last][2], max(0, $one[1] - $joined[$last][2]), 'UTF-8'), $line->lang())) {
                $joined[$last][2] = max($joined[$last][2], $one[2]);
            } else {
                $joined[] = $one;
            }
        }

        return $joined;
    }

    /**
     * What the words say with the "not" in the same part of the sentence. Right beside them it turns them round; further
     * away nobody can tell what it is for. A "not" that has its own phrase counts only when that one stands beside them:
     * "ما نبي نلغي".
     *
     * @param  array<int, array{0: string, 1: int, 2: int}>  $found
     * @param  array<int, array{0: string, 1: int, 2: int}|false>  $phrases  the phrase of each "not" by its place, kept for the next words
     * @return array{0: string|null, 1: list<array{0: int, 1: int}>} what it says, and the "not" that was used for it
     */
    private static function turned(string $list, Span $words, array $found, array &$phrases): array
    {
        $line = $words->line;
        $isBeside = static function (int $from, int $to) use ($line, $words): bool {
            [$start, $end] = [min($to, $words->to), max($from, $words->from)];

            return $end <= $start || (Nearby::words($line, $start, $end) <= self::BESIDE
                && Nearby::isOnly(['links', 'fee', 'any', 'filler'], mb_substr($line->text, $start, $end - $start, 'UTF-8'), $line->lang()));
        };
        $near = $used = [];
        foreach (Nearby::nots($words, [[$words->from, $words->to]]) as $not) {
            $phrase = $phrases[$not[0]] ??= array_find($found, static fn (array $one): bool => $not[0] < $one[2] && $not[1] > $one[1]) ?? false;
            // "It is in the package, you don't pay anything for it": that "not" says the same.
            if ($phrase !== false && $phrase[0] === 'for_free' && $list === 'included') {
                continue;
            }
            [$from, $to] = $phrase === false ? $not : [$phrase[1], $phrase[2]];
            if ($phrase === false || $isBeside($from, $to)) {
                $near[] = $isBeside($from, $to);
                $used[] = $not;
            }
        }
        if ($near === []) {
            return [self::SAYS[$list] ?? WhoPays::says($list, $line), []];
        }
        $says = $near === [true] ? self::TURNED[$list] ?? WhoPays::turned($list, $line) : null;

        return [$says, $says === null ? [] : $used];
    }

    /**
     * "A separate meeting", "a free demo", "اجتماع منفصل": the word belongs to a thing that is no price.
     *
     * @param  array{0: string|null, 1: int, 2: int, 3: string}  $words
     * @param  list<string>  $topicWords
     */
    private static function isOfAnotherWord(Line $line, array $words, array $topicWords): bool
    {
        [, $from, $to, $list] = $words;
        if (! in_array($list, ['own_price', 'for_free'], true)) {
            return false;
        }
        $lang = $line->lang();
        $clause = (new Span($line, $from, $to))->clause();
        $names = [...Thing::places($topicWords, $line), ...Nearby::nots($clause)];
        foreach (['fee', 'any', 'links', 'filler', 'tags', 'with_yes', 'after_price', 'harmless', 'this_one', $lang === 'ar' ? 'in_front' : 'behind'] as $small) {
            array_push($names, ...Words::spans($small, $line->text, $lang));
        }
        // Arabic says the thing first and then what it is like.
        $beside = $lang === 'ar' ? Nearby::wordBefore($clause, $from) : Nearby::wordAfter($clause, $to);
        // "الكراتين | والتغليف | علينا": one more thing of the same kind; what counts is the first one.
        while ($lang === 'ar' && $beside !== null && preg_match('/^وال\p{L}{2}/u', mb_substr($line->text, $beside[0], $beside[1] - $beside[0], 'UTF-8')) === 1) {
            $beside = Nearby::wordBefore($clause, $beside[0]);
        }

        return $beside !== null && ! Nearby::isInside($beside[0], $beside[1], $names)
            && ! Verbs::carries(Text::fold(mb_substr($line->text, $beside[0], $beside[1] - $beside[0], 'UTF-8'), $lang), Nearby::wordAfter($clause, $beside[1]), $line);
    }

    /**
     * The sentence names the thing, and nearer to these words than to others that say something else: "the website comes
     * with hosting and the app is not included".
     *
     * @param  list<string>  $topicWords
     * @param  array{0: string|null, 1: int, 2: int, 3: string}  $mine
     * @param  list<array{0: string|null, 1: int, 2: int, 3: string}>  $said
     */
    private static function isAbout(Span $quote, array $topicWords, array $mine, array $said): bool
    {
        $line = $quote->line;
        $sentence = $quote->sentence(PHP_INT_MAX);
        // At the same distance the words behind the name are meant for it.
        $far = static fn (int $from, int $to, array $words): int => 2 * ($words[1] >= $to ? Nearby::words($line, $to, $words[1]) : Nearby::words($line, $words[2], $from)) + ($words[1] >= $to ? 0 : 1);
        foreach (Thing::places($topicWords, $line) as [$from, $to]) {
            if (! $sentence->holds($from, $to)) {
                continue;
            }
            // What is said behind the next comma is nearer to nothing in this part.
            $part = (new Span($line, $from, $to))->clause();
            $isHere = $part->holds($mine[1], $mine[2]);
            $near = $far($from, $to, $mine);
            if (! array_any($said, static fn (array $words): bool => $words[0] !== $mine[0] && (! $isHere || $part->holds($words[1], $words[2])) && $far($from, $to, $words) < $near)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a second engine did not hear what this line says of "included", "extra" or "cancelled", so nothing of that is kept. The same
     * words with other stops are the same, and a line that says it over and over is not read.
     */
    public static function isHeardInTwoWays(Line $line): bool
    {
        if ($line->second === null) {
            return false;
        }
        $second = new Line(ref: $line->ref, text: $line->second, language: $line->language);
        $second->sells = $line->sells;
        $whole = static fn (Line $one): Span => new Span($one, 0, mb_strlen($one->text, 'UTF-8'));
        $words = static fn (Line $one): array => array_column(Text::tokens($one->text, $line->lang()), 'word');
        if ($words($line) === $words($second) || array_any([$line, $second], static fn (Line $one): bool => count(self::words($whole($one))) > self::OVER_AND_OVER)) {
            return false;
        }
        $says = static fn (Line $one): array => array_filter(array_column(self::said($whole($one)), 0), is_string(...));

        return array_diff($says($line), $says($second)) !== [];
    }

    /** A second engine heard other words in this line: it must say the same there. */
    private static function isHeardTwice(Line $line, string $says): bool
    {
        if ($line->second === null) {
            return true;
        }
        $second = new Line(ref: $line->ref, text: $line->second, language: $line->language);
        $second->sells = $line->sells;

        return in_array($says, array_column(self::said(new Span($second, 0, mb_strlen($second->text, 'UTF-8'))), 0), true);
    }
}

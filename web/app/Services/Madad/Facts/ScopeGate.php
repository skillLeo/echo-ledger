<?php

declare(strict_types=1);

namespace App\Services\Madad\Facts;

use App\Services\Madad\KeyFacts\Text;

/**
 * "Not included", "separate price", "included", "cancelled": said by words from our list, about something the sentence
 * names. These facts have no number a person could check at a glance and are used in the next call as they are, so
 * everything unclear around the words throws them away.
 */
final class ScopeGate
{
    /** What each list says. */
    private const SAYS = ['cancel' => 'cancelled', 'not_included' => 'not_included', 'own_price' => 'own_price', 'included' => 'included', 'for_free' => 'included'];

    /** A "not" right at the words turns these round: "can't be included", "no extra cost". "Not free" says no price. */
    private const TURNED = ['included' => 'not_included', 'own_price' => 'included'];

    /** "You don't pay anything for it" has so many words at the most. */
    private const NOTHING = 7;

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
        return $value->kind === 'scope' ? array_keys(self::SAYS, $value->value, true) : [];
    }

    /**
     * @param  list<string>  $topicWords  what the source calls the thing it is about
     * @param  bool  $answered  the other side's yes is there, so it may be a question
     */
    public static function find(Span $quote, array $topicWords, bool $answered = false): Value|Refusal
    {
        if (! $answered && Nearby::asks($quote)) {
            return Refusal::Question;
        }
        $open = self::leftOpen($quote);
        if ($open !== null) {
            return $open;
        }
        $said = self::said($quote->sentence(PHP_INT_MAX));
        $mine = array_values(array_filter($said, static fn (array $words): bool => $quote->touches($words[1], $words[2])));
        $says = array_unique(array_column($mine, 0));
        if (count($says) !== 1) {
            return $says === [] ? Refusal::NoValue : Refusal::Doubt;
        }
        // "You don't pay anything now", "we don't need it yet": later it may be another matter.
        if (($says[0] === 'cancelled' || $mine[0][3] === 'for_free') && Nearby::stands('for_the_moment', $quote, 'clause')) {
            return Refusal::Condition;
        }
        // "Not included, no way" only says it again.
        if ($says[0] === null || ($says[0] === 'included' && Nearby::isTurnedDown($quote))) {
            return Refusal::Not;
        }
        if ($says[0] !== 'cancelled' && ! $answered && Nearby::stands('wished', $quote, 'clause')) {
            return Refusal::Doubt;
        }
        if (array_filter($mine, static fn (array $words): bool => self::isOfAnotherWord($quote->line, $words, $topicWords)) !== []) {
            return Refusal::Doubt;
        }
        if (! self::isAbout($quote, $topicWords, $mine[0], $said)) {
            return Refusal::NoValue;
        }
        $known = [...self::places($said), ...self::named($quote, $topicWords, $says[0])];
        if (! PlainWords::areInFront($quote, $answered, $known) || ! PlainWords::areBehind($quote, $answered, $known)) {
            return Refusal::Doubt;
        }

        return self::isHeardTwice($quote->line, $says[0]) ? new Value('scope', $says[0]) : Refusal::Unclear;
    }

    /**
     * "Sorry, it is not included.", "No wait, only the domain.": what is said next begins like that and does not say the same
     * again ("no extra cost").
     */
    public static function isTakenBack(Line $next, Value $value): bool
    {
        return Nearby::startsAt('take_back', $next, Nearby::start($next))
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
        $names = Words::places($topicWords, $line->text, $lang);
        foreach ($names as [$from, $to]) {
            if (! $clause->holds($from, $to)) {
                continue;
            }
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

    /** Something in the sentence leaves it open, whatever the words say. */
    private static function leftOpen(Span $quote): ?Refusal
    {
        foreach (self::AGAINST as [$list, $where, $why]) {
            if (Nearby::stands($list, $quote, $where)) {
                return $why;
            }
        }

        return Nearby::isOnlyAtFirst($quote) ? Refusal::Condition : null;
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
        $found = [];
        foreach (array_keys(self::SAYS) as $list) {
            foreach (Nearby::free($list, $line) as [$from, $to]) {
                if ($sentence->holds($from, $to)) {
                    $found[] = [$list, $from, $to];
                }
            }
        }
        array_push($found, ...self::costsNothing($sentence), ...self::torn($sentence));
        // "Not included" holds the word "included" too: the longer phrase counts.
        $found = array_filter($found, static fn (array $one): bool => array_filter($found, static fn (array $other): bool => $other[2] - $other[1] > $one[2] - $one[1] && $one[1] >= $other[1] && $one[2] <= $other[2]) === []);
        $found = self::joined($line, $found);
        $said = $used = [];
        $unWords = Words::spans('un_words', $line->text, $line->lang());
        foreach ($found as [$list, $from, $to]) {
            [$says, $not] = self::turned($list, new Span($line, $from, $to), $found);
            // "غير included", "non inclusive": the word is a "not" only right in front of these.
            $before = Nearby::wordBefore(new Span($line, 0, $from), $from);
            if ($list === 'included' && $before !== null && in_array($before, $unWords, true)) {
                $says = $not === [] ? self::TURNED['included'] : null;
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
                $without = mb_substr($line->text, 0, $no, 'UTF-8').str_repeat(' ', $not - $no).mb_substr($line->text, $not, null, 'UTF-8');
                foreach (Words::spans('included', $without, $line->lang()) as [$start, $end]) {
                    if ($start < $no && $end > $not) {
                        $found[] = ['not_included', $start, $end];
                    }
                }
            }
        }

        return $found;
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
        $found = [];
        foreach (Nearby::free('pays', $line) as [$from, $to]) {
            $pay = new Span($line, $from, $to);
            if (! $sentence->holds($from, $to)) {
                continue;
            }
            foreach (Nearby::free('nothing', $line) as [$start, $end]) {
                foreach (Nearby::nots($pay) as [$no, $not]) {
                    [$first, $last] = [min($from, $start, $no), max($to, $end, $not)];
                    $isOne = $pay->clause()->holds($start, $end) && Nearby::words($line, $first, $last) <= self::NOTHING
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
     * @return array{0: string|null, 1: list<array{0: int, 1: int}>} what it says, and the "not" that was used for it
     */
    private static function turned(string $list, Span $words, array $found): array
    {
        $line = $words->line;
        $isBeside = static fn (int $from, int $to): bool => Nearby::isOnly(['links', 'fee', 'any', 'filler'],
            mb_substr($line->text, min($to, $words->to), max(0, max($from, $words->from) - min($to, $words->to)), 'UTF-8'), $line->lang());
        $near = $used = [];
        foreach (Nearby::nots($words, [[$words->from, $words->to]]) as $not) {
            $phrase = array_values(array_filter($found, static fn (array $one): bool => $not[0] < $one[2] && $not[1] > $one[1]))[0] ?? null;
            // "It is in the package, you don't pay anything for it": that "not" says the same.
            if ($phrase !== null && $phrase[0] === 'for_free' && $list === 'included') {
                continue;
            }
            [$from, $to] = $phrase === null ? $not : [$phrase[1], $phrase[2]];
            if ($phrase === null || $isBeside($from, $to)) {
                $near[] = $isBeside($from, $to);
                $used[] = $not;
            }
        }
        if ($near === []) {
            return [self::SAYS[$list], []];
        }
        $says = $near === [true] ? self::TURNED[$list] ?? null : null;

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
        $names = [...Words::places($topicWords, $line->text, $lang), ...Nearby::nots($clause)];
        foreach (['fee', 'any', 'links', 'filler', 'tags', 'with_yes', 'after_price', 'harmless', $lang === 'ar' ? 'in_front' : 'behind'] as $small) {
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
        foreach (Words::places($topicWords, $line->text, $line->lang()) as [$from, $to]) {
            $others = array_filter($said, static fn (array $words): bool => $words[0] !== $mine[0] && $far($from, $to, $words) < $far($from, $to, $mine));
            if ($sentence->holds($from, $to) && $others === []) {
                return true;
            }
        }

        return false;
    }

    /** A second engine heard other words in this line: it must say the same there. */
    private static function isHeardTwice(Line $line, string $says): bool
    {
        if ($line->second === null) {
            return true;
        }
        $second = new Line(ref: $line->ref, text: $line->second, language: $line->language);

        return in_array($says, array_column(self::said(new Span($second, 0, mb_strlen($second->text, 'UTF-8'))), 0), true);
    }
}

<?php

declare(strict_types=1);

namespace App\Services\Madad\Facts;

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
        if ($says[0] === null || self::isRejected($quote, $mine)) {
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
        $known = [...self::places($said), ...Words::places($topicWords, $quote->line->text, $quote->line->lang())];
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
     * Turned down in the same part of the sentence, by other words than the ones that say it: "we can't" of "we can't
     * include it" is no second "no".
     *
     * @param  list<array{0: string|null, 1: int, 2: int, 3: string}>  $mine
     */
    private static function isRejected(Span $quote, array $mine): bool
    {
        $clause = $quote->clause();

        return array_filter(Nearby::free('rejected', $quote->line), static fn (array $span): bool => $clause->holds($span[0], $span[1]) && ! Nearby::isInside($span[0], $span[1], self::places($mine))) !== [];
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
        // "Not included" holds the word "included" too: the longer phrase counts.
        $found = array_filter($found, static fn (array $one): bool => array_filter($found, static fn (array $other): bool => $other[2] - $other[1] > $one[2] - $one[1] && $one[1] >= $other[1] && $one[2] <= $other[2]) === []);
        $said = $used = [];
        foreach ($found as [$list, $from, $to]) {
            [$says, $not] = self::turned($list, new Span($line, $from, $to), $found);
            $said[] = [$says, $from, $to, $list];
            array_push($used, ...$not);
        }

        // "Without any extra cost": the "without" only turns the cost round.
        return array_values(array_filter($said, static fn (array $words): bool => ! Nearby::isInside($words[1], $words[2], $used)));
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
        foreach (['fee', 'any', 'links', 'filler', 'tags', 'with_yes', 'after_price', 'harmless', 'behind'] as $small) {
            array_push($names, ...Words::spans($small, $line->text, $lang));
        }
        // Arabic says the thing first and then what it is like.
        $beside = $lang === 'ar' ? Nearby::wordBefore($clause, $from) : Nearby::wordAfter($clause, $to);

        return $beside !== null && ! Nearby::isInside($beside[0], $beside[1], $names);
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

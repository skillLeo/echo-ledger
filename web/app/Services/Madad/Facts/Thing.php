<?php

declare(strict_types=1);

namespace App\Services\Madad\Facts;

use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\Text;

/**
 * What "it is in the price" is said about: the topic by one of its names, in another form too ("lanterns", "the hooks" for
 * "picture hooks"), or named in the sentence before ("Fitting takes two days. That's included."). A sentence that names
 * another thing says nothing about the topic; what it says about that thing is still true and is kept without a topic.
 */
final class Thing
{
    /** So many words may stand between the words of one name: "the link to your cash register". */
    private const APART = 3;

    /** "The coffee machine" is still one thing, a longer row of unknown words is a sentence. */
    private const LONGEST = 3;

    /** So many words that no list knows are still the name of one thing. */
    private const WORDS = 6;

    /** Words that name no thing. */
    private const SMALL = ['this_one', 'in_front', 'behind', 'filler', 'links', 'fee', 'any', 'with_yes', 'is_words', 'but', 'and', 'not_words', 'tags', 'calls', 'called', 'thanks', 'before_thing', 'of_it', 'which_side', 'thing_words', 'counts'];

    private const SAID = ['included', 'not_included', 'own_price', 'for_free', 'cancel', 'on_you', 'on_me', 'yours', 'by_client', 'we_do', 'in_at_end'];

    /** What may stand beside the last word of a longer name: "the hooks", never "the coat hooks". */
    private const BARE = ['before_thing', 'but', 'and', 'filler', 'links', 'which_side', 'if_you_want'];

    /**
     * @param  list<string>  $names  what the source calls the topic
     * @return list<array{0: int, 1: int}> where one of them stands
     */
    public static function places(array $names, Line $line): array
    {
        return $line->once('places '.json_encode($names, JSON_THROW_ON_ERROR), static fn (): array => self::findPlaces($names, $line));
    }

    /**
     * @param  list<string>  $names
     * @return list<array{0: int, 1: int}>
     */
    private static function findPlaces(array $names, Line $line): array
    {
        $lang = $line->lang();
        $places = [];
        foreach ($names as $name) {
            $words = array_map(static fn ($token): string => $token->word, Text::tokens($name, $lang));
            if ($words === []) {
                continue;
            }
            array_push($places, ...Words::places([$name], $line->text, $lang));
            if (count($words) === 1) {
                array_push($places, ...self::otherForms($words[0], $line));

                continue;
            }
            array_push($places, ...self::apart($words, $line), ...self::shortName($name, $words, $line));
        }

        return array_values(array_unique($places, SORT_REGULAR));
    }

    /**
     * The sentence before begins with the topic and names no second thing, and this one only says "it" or nothing.
     *
     * @param  list<string>  $names
     * @param  list<array{0: int, 1: int}>  $said  where the words stand that say it
     */
    public static function isNamedBefore(Span $quote, array $names, array $said): bool
    {
        if (self::unknown($quote, $said) !== []) {
            return false;
        }
        $line = $quote->line;
        $before = self::sentenceBefore($line, $quote->sentence(PHP_INT_MAX)->from);
        // "And the fitting?" – "Yes. That's included.": the other side's question names it.
        while ($before !== null && self::unknown($before, []) === [] && self::places($names, $line) === []) {
            $before = self::sentenceBefore($line, $before->from);
        }
        if ($before === null && $line->answers !== null) {
            $before = self::sentenceBefore($line->answers, mb_strlen($line->answers->text, 'UTF-8'));
            $before = $before?->isAsked() ? $before : null;
        }

        return $before !== null && self::isAllAbout($before, $names);
    }

    /** A sentence keeps its last mark, and what begins behind the mark is the next one. */
    private static function withoutMark(Span $span): Span
    {
        return new Span($span->line, $span->from, $span->from + mb_strlen(preg_replace('/[\s.?!؟۔]+$/u', '', $span->text()) ?? '', 'UTF-8'));
    }

    private static function sentenceBefore(Line $line, int $at): ?Span
    {
        $end = mb_strlen(rtrim(mb_substr($line->text, 0, $at, 'UTF-8')), 'UTF-8');

        return $end === 0 ? null : (new Span($line, $end - 1, $end - 1))->sentence(PHP_INT_MAX);
    }

    /**
     * "If you want gift wrapping, that's free": the part with the "if" asks only for the topic, with no day and no number.
     *
     * @param  list<string>  $names
     * @param  list<array{0: int, 1: int}>  $said
     */
    public static function isAskedFor(Span $quote, array $names, array $said): bool
    {
        $line = $quote->line;
        $sentence = $quote->sentence(PHP_INT_MAX);
        $if = array_values(array_filter(Words::spans('if_you_want', $line->text, $line->lang()), static fn (array $span): bool => $sentence->holds(...$span)));
        $others = array_filter(Nearby::free('condition', $line), static fn (array $span): bool => $sentence->holds(...$span) && ! Nearby::isInside($span[0], $span[1], $if, touching: true));
        if (count($if) !== 1 || $others !== [] || self::unknown($quote, $said) !== []) {
            return false;
        }
        $wanted = (new Span($line, ...$if[0]))->clause();
        $facts = array_filter($line->facts(), static fn (Fact $fact): bool => $wanted->holds($fact->start, $fact->end));

        // "اگر آپ کو پیکنگ چاہیے": the "want" of Urdu ends that part.
        $want = array_filter(Words::spans('brings_in', $line->text, $line->lang()), static fn (array $span): bool => $wanted->holds(...$span) && Nearby::wordAfter($wanted, $span[1]) === null);

        return $wanted->to <= $quote->from && $facts === [] && self::isAllAbout($wanted, $names, [...$if, ...$want]);
    }

    /**
     * The one thing this part names itself, when it is short and stands right in front of what is said: "gas is in the
     * price", "the flower stand". "Hopefully frames are in it" and "everything is in it" name none.
     *
     * @param  list<array{0: int, 1: int}>  $said  where the words stand that say it
     * @return array{0: int, 1: int}|null
     */
    public static function own(Span $quote, array $said): ?array
    {
        $line = $quote->line;
        $lang = $line->lang();
        $unknown = self::unknown($quote, $said);
        $clause = $quote->clause();
        // "Make sure it is in the price", "I hope the frames are": somebody speaks about more than the thing.
        $holds = static fn (string $list): bool => array_filter(Words::spans($list, $line->text, $lang), static fn (array $span): bool => $clause->holds(...$span) && ! Nearby::isInside($span[0], $span[1], $said, touching: true)) !== [];
        if (count($unknown) === 0) {
            return $holds('no_own_thing') ? null : self::cost($quote, $said);
        }
        if (count($unknown) > self::LONGEST || $holds('no_own_thing') || $holds('own_money') || $holds('persons') || $holds('this_one')) {
            return null;
        }
        [$from, $to] = [$unknown[0][0], end($unknown)[1]];
        $word = static fn (array $span): string => Text::fold(mb_substr($line->text, $span[0], $span[1] - $span[0], 'UTF-8'), $lang);
        $isTogether = count($unknown) === Nearby::words($line, $from, $to);
        $before = Nearby::wordBefore($clause, $from);
        $isBehind = static fn (string $list): bool => $before !== null && Nearby::isInside($before[0], $before[1], Words::spans($list, $line->text, $lang));
        $isOne = match (true) {
            $lang === 'ar' => $isTogether && array_filter($unknown, static fn (array $span): bool => ! PlainWords::hasArticle($word($span)) && preg_match('/^[a-z]/', $word($span)) !== 1) === [],
            $lang === 'en' => $isTogether && (count($unknown) === 1 || $isBehind('before_thing')) && ! str_ends_with($word($unknown[0]), 'ly'),
            // "20 میٹر رسی": what is counted stands between the number and the thing; "دیوار کا رنگ" is one thing.
            default => count($unknown) === 1
                || (count($unknown) === 2 && $isTogether && $before !== null && array_filter($line->facts(), static fn (Fact $fact): bool => $fact->end === $before[1]) !== [])
                || (count($unknown) === 2 && Nearby::isOnly(['of_it'], mb_substr($line->text, $unknown[0][1], $unknown[1][0] - $unknown[0][1], 'UTF-8'), $lang)),
        };

        return $isOne ? [$from, $to] : null;
    }

    /**
     * "Kiraya aap ka", "the fare is yours": this part names one cost and nothing else.
     *
     * @param  list<array{0: int, 1: int}>  $said  where the words stand that say it
     * @return array{0: int, 1: int}|null
     */
    public static function cost(Span $quote, array $said): ?array
    {
        $line = $quote->line;
        $clause = $quote->clause();
        $costs = array_values(array_filter(Words::spans('expense', $line->text, $line->lang()), static fn (array $span): bool => $clause->holds(...$span) && ! Nearby::isInside($span[0], $span[1], $said, touching: true)));

        return count($costs) === 1 && self::unknown($quote, [...$said, ...$costs]) === [] ? $costs[0] : null;
    }

    /**
     * A name of several parts in front of what is said: "the link to your booking system", «توصيل الطلبات للفرع الجديد», «نئی برانچ
     * تک ڈیلیوری». Each part but the first is led in by a small word ("to", «تک») or by what Arabic writes onto the word. Where one
     * begins without it, somebody says or does something: "the baker promised delivery to the branch".
     *
     * @param  list<array{0: int, 1: int}>  $said  where the words stand that say it
     * @return array{0: int, 1: int}|null
     */
    public static function long(Span $quote, array $said): ?array
    {
        $line = $quote->line;
        $lang = $line->lang();
        $clause = $quote->clause();
        $starts = array_column(array_filter($said, static fn (array $span): bool => $clause->holds(...$span)), 0);
        if ($starts === []) {
            return null;
        }
        $area = new Span($line, $clause->from, min($starts));
        $isIn = static fn (array $word, array $spans): bool => Nearby::isInside($word[0], $word[1], $spans);
        $spans = static fn (string ...$lists): array => array_values(array_filter(array_merge(...array_map(static fn (string $list): array => Words::spans($list, $line->text, $lang), $lists)), static fn (array $span): bool => $clause->holds(...$span)));
        $names = [...self::unknown($quote, $said), ...$spans('which_one', 'more_of', 'thing_words', 'given_as')];
        $numbers = array_map(static fn (Fact $fact): array => [$fact->start, $fact->end], $line->facts());
        // «انگریزی میں ترجمہ»: behind a word of the name it is "in"; at the beginning it is "I".
        $joins = array_filter($spans('joins_names'), static fn (array $span): bool => $isIn(Nearby::wordBefore($clause, $span[0]) ?? [0, PHP_INT_MAX], [...$names, ...$numbers]));
        $unknown = array_values(array_filter(self::unknown($quote, $said), static fn (array $word): bool => ! $isIn($word, $joins)));
        if ($unknown === [] || ($joins === [] && ($lang !== 'ar' || count($unknown) < 2)) || count($unknown) > self::WORDS || end($unknown)[1] > $area->to
            || array_any($spans('own_money', 'persons', 'this_one', 'somebody_does'), static fn (array $span): bool => ! $isIn($span, $joins) && ! Nearby::isInside($span[0], $span[1], $said, touching: true))) {
            return null;
        }
        // "The decision about the colour" is a decision, "training for all your staff" is a training. Urdu says it at the end.
        $head = $joins === [] ? $area : ($lang === 'ur' ? new Span($line, max(array_column($joins, 1)), $area->to) : new Span($line, $area->from, min(array_column($joins, 0))));
        if (array_any($spans('no_own_thing'), static fn (array $span): bool => $head->holds(...$span))) {
            return null;
        }
        [$is, $before] = [$spans('is_words'), $spans('before_thing')];
        // Where the name begins and ends so far; how many words this part has; whether one of them has the Arabic "the".
        [$from, $to, $words, $hasThe, $isLast] = [null, 0, 0, false, false];
        foreach (Text::tokens($area->text(), $lang) as $token) {
            $at = [$area->from + $token->start, $area->from + $token->end];
            if ($from !== null && $isIn($at, $joins)) {
                [$words, $hasThe, $isLast] = [0, false, false];
            } elseif ($isIn($at, $names)) {
                if ($lang === 'ar' && (Words::startsWithAnd($token->text, $lang) || array_any(Text::arabicPrefixes($token->word), static fn (array $one): bool => preg_match('/^و?(?:لل?|ب(?:ال)?)$/u', $one[0]) === 1))) {
                    [$words, $hasThe] = [0, false];
                }
                $isThe = $lang === 'ar' && PlainWords::hasArticle($token->word);
                $words += in_array($at, $unknown, true) ? 1 : 0;
                // "The baker promised delivery", «الزبون توصيل»: here something new begins. So it does behind "is".
                if (($to > 0 && ! $isLast && $words > 1) || ($hasThe && ! $isThe) || $words > ($lang === 'ar' ? 3 : 2)) {
                    return null;
                }
                [$from, $to, $hasThe, $isLast] = [$from ?? $at[0], $at[1], $hasThe || $isThe, true];
            } elseif (! $isIn($at, $is) && $isIn($at, [...$before, ...$numbers])) {
                if ($words > 0) {
                    return null;
                }
                $from ??= $at[0];
            } elseif ($from !== null) {
                [$words, $isLast] = [max(1, $words), false];
            }
        }

        return $isLast || $words > 0 ? [$from ?? $unknown[0][0], $to] : null;
    }

    /**
     * English says "no lamps" of a thing the quote did not name. "No, the lids are extra" and "no lids" take back what was said.
     */
    public static function isNoOther(Line $next, Span $quote): bool
    {
        $lang = $next->lang();
        $whole = new Span($next, 0, mb_strlen($next->text, 'UTF-8'));
        $no = Nearby::wordAfter($whole, Nearby::start($next));
        $other = $no === null ? null : Nearby::wordAfter((new Span($next, $no[0], $no[1]))->clause(), $no[1]);
        if ($lang !== 'en' || $no === null || $other === null || Text::fold(mb_substr($next->text, $no[0], $no[1] - $no[0], 'UTF-8'), $lang) !== 'no') {
            return false;
        }
        $unknown = array_column(self::unknown(new Span($next, $no[0], $no[1]), Words::spans('take_back', $next->text, $lang)), 0);
        $sentence = self::withoutMark($quote)->sentence(PHP_INT_MAX);
        $named = array_filter(Text::tokens($next->text, $lang), static fn ($token): bool => in_array($token->start, $unknown, true)
            && array_filter(self::places([$token->text], $quote->line), static fn (array $span): bool => $sentence->holds(...$span)) !== []);

        return in_array($other[0], $unknown, true) && $named === [];
    }

    /**
     * The words of this part that no list knows.
     *
     * @param  list<array{0: int, 1: int}>  $said  more places that are known
     * @return list<array{0: int, 1: int}>
     */
    public static function unknown(Span $quote, array $said): array
    {
        $line = $quote->line;
        $clause = self::withoutMark($quote)->clause();
        $area = new Span($line, $clause->from, max($quote->to, $clause->to));
        $small = $line->once('small words', static fn (): array => array_merge(array_map(static fn (Fact $fact): array => [$fact->start, $fact->end], $line->facts()), ...array_map(static fn (string $list): array => Words::spans($list, $line->text, $line->lang()), self::SMALL)));
        $free = [...$said, ...array_filter($small, static fn (array $span): bool => $area->touches($span[0], $span[1]))];
        $words = array_map(static fn ($token): array => [$area->from + $token->start, $area->from + $token->end], Text::tokens($area->text(), $line->lang()));

        return array_values(array_filter($words, static fn (array $word): bool => ! Nearby::isInside($word[0], $word[1], $free)));
    }

    /**
     * The topic is the first thing this sentence names, and nothing in it brings in a second one: "the shop needs hosting. It
     * is not included." can be about either.
     *
     * @param  list<string>  $names
     * @param  list<array{0: int, 1: int}>  $free
     */
    private static function isAllAbout(Span $area, array $names, array $free = []): bool
    {
        $line = $area->line;
        $lang = $line->lang();
        $places = array_values(array_filter(self::places($names, $line), static fn (array $span): bool => $area->holds(...$span)));
        if ($places === []) {
            return false;
        }
        usort($places, static fn (array $a, array $b): int => [$a[0], $b[1]] <=> [$b[0], $a[1]]);
        $unknown = self::unknown($area, [...$free, ...$places]);
        // "Folding chairs take a day": the word right in front may belong to the name.
        $first = Nearby::wordBefore($area, $places[0][0]);
        $front = array_filter($unknown, static fn (array $word): bool => $word[1] <= $places[0][0] && $word !== $first);
        // "And the fitting?" only goes on.
        $start = Nearby::wordAfter($area, $area->from)[0] ?? $area->from;
        $second = array_filter([...Words::spans('brings_in', $line->text, $lang), ...Words::spans('tax', $line->text, $lang)], static fn (array $span): bool => $area->holds(...$span) && $span[0] !== $start && ! Nearby::isInside($span[0], $span[1], [...$free, ...$places], touching: true));
        // "The sofa goes to the truck": another word with "the" is another thing.
        $things = array_filter($unknown, static function (array $word) use ($line, $lang, $area, $places): bool {
            $before = Nearby::wordBefore($area, $word[0]);

            return $word[0] >= $places[0][1] && match ($lang) {
                'ar' => PlainWords::hasArticle(Text::fold(mb_substr($line->text, $word[0], $word[1] - $word[0], 'UTF-8'), $lang)),
                'en' => $before !== null && Nearby::isInside($before[0], $before[1], Words::spans('before_thing', $line->text, $lang)),
                default => false,
            };
        });

        // "I like the sofa cushion", "the sofa cushion is nice": the name belongs to another thing.
        $next = Nearby::wordAfter($area, $places[0][1]);
        $behind = $next === null || ! in_array($next, $unknown, true) ? false : Nearby::wordAfter($area, $next[1]);
        $isPart = $lang === 'en' && $behind !== false && ($behind === null || Nearby::isInside($behind[0], $behind[1], Words::spans('is_words', $line->text, $lang)));

        return $front === [] && $second === [] && $things === [] && ! $isPart;
    }

    /**
     * The words of a longer name in another order, close together: "the link to your cash register" for "cash register link".
     *
     * @param  list<string>  $words
     * @return list<array{0: int, 1: int}>
     */
    private static function apart(array $words, Line $line): array
    {
        $places = [];
        foreach (Sentences::parts($line->text) as [$from, $to]) {
            $part = new Span($line, $from, $to);
            $found = [];
            foreach ($words as $word) {
                $at = array_values(array_filter([...Words::places([$word], $line->text, $line->lang()), ...self::otherForms($word, $line)], static fn (array $span): bool => $part->holds(...$span)))[0] ?? null;
                if ($at === null) {
                    continue 2;
                }
                $found[] = $at;
            }
            [$start, $end] = [min(array_column($found, 0)), max(array_column($found, 1))];
            if (Nearby::words($line, $start, $end) <= count($words) + self::APART) {
                $places[] = [$start, $end];
            }
        }

        return $places;
    }

    /**
     * "The hooks" for "picture hooks", "البوابة" for "البوابة الخلفية": the word that names the thing, without the one that says
     * which. Another one beside it makes it another thing, and "extra rope" is not the rope.
     *
     * @param  list<string>  $words
     * @return list<array{0: int, 1: int}>
     */
    private static function shortName(string $name, array $words, Line $line): array
    {
        $lang = $line->lang();
        if (Words::hasInAnyReading('more_of', $name)) {
            return [];
        }
        $isArabic = $lang === 'ar' && preg_match('/\p{Arabic}/u', $name) === 1;
        $word = $isArabic ? $words[0] : end($words);
        $bare = $behind = [];
        // "The key of the shed", "گیراج کا دروازہ": which one it is stands beside it in another way.
        [$ofWhich, $whose] = [Words::spans('which_of', $line->text, $lang), Words::spans('of_it', $line->text, $lang)];
        foreach (self::BARE as $list) {
            array_push($bare, ...Words::spans($list, $line->text, $lang));
        }
        foreach ([...self::SMALL, ...self::SAID] as $list) {
            array_push($behind, ...Words::spans($list, $line->text, $lang));
        }

        return array_values(array_filter([...Words::places([$word], $line->text, $lang), ...self::otherForms($word, $line)], static function (array $place) use ($line, $lang, $isArabic, $bare, $behind, $ofWhich, $whose): bool {
            $clause = (new Span($line, ...$place))->clause();
            $next = Nearby::wordAfter($clause, $place[1]);
            if ($next !== null && Nearby::isInside($next[0], $next[1], $ofWhich)) {
                return false;
            }
            if ($isArabic) {
                return PlainWords::hasArticle(Text::fold(mb_substr($line->text, $place[0], $place[1] - $place[0], 'UTF-8'), $lang))
                    && ($next === null || ! PlainWords::hasArticle(Text::fold(mb_substr($line->text, $next[0], $next[1] - $next[0], 'UTF-8'), $lang)));
            }
            $before = Nearby::wordBefore($clause, $place[0]);
            if ($before !== null && Nearby::isInside($before[0], $before[1], $whose)) {
                return false;
            }

            // "The hook set" is no hook.
            return ($before === null || Nearby::isInside($before[0], $before[1], $bare)) && ($next === null || Nearby::isInside($next[0], $next[1], $behind));
        }));
    }

    /** @return list<array{0: int, 1: int}> where the line says "lanterns" for "lantern" */
    private static function otherForms(string $word, Line $line): array
    {
        return Words::places(Words::oneAndMany($word, $line->lang()), $line->text, $line->lang());
    }
}

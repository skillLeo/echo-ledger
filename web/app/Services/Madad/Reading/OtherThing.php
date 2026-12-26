<?php

declare(strict_types=1);

namespace App\Services\Madad\Reading;

use App\Services\Madad\Facts\Line;
use App\Services\Madad\Facts\Nearby;
use App\Services\Madad\Facts\PlainWords;
use App\Services\Madad\Facts\Span;
use App\Services\Madad\Facts\Verbs;
use App\Services\Madad\Facts\Words;
use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\Text;

/**
 * What is said for a thing that no topic is called: "the stand is 90", "40 for delivery", «القاعدة بتسعين». It is no price of the
 * printer, whatever was named before. In a longer name the topic can only tell which one is meant: "the cable for the printer",
 * «قاعدة الطابعة», «پرنٹر کا سٹینڈ». "The price of the printer", "the design of the website" and "a box of flyers" are the
 * topic itself; "the repair of the printer" is it only when the topic is that work.
 */
final readonly class OtherThing
{
    /** The longest name: "the new cable for the second printer" has two of its parts. */
    private const LONGEST = 4;

    /** Words that stand for the topic itself, for its price or for how it is given. */
    private const SAME = ['same_thing', 'thing_words', 'given_as', 'in_total', 'piece'];

    /** Things with a price of their own that other lists know too: "delivery", "the fare". */
    private const OWN = ['own_thing', 'expense'];

    /** Before a name in its own part of a sentence: "and the stand", "well, delivery". */
    private const BEGINS = ['just_and', 'but', 'starts_new', 'filler', 'with_yes', 'links', 'for_thing', 'is_words'];

    /** Behind a name that is whole: "the printer stand *is* 90". */
    private const TELLS = ['is_words', 'comes_to', 'becomes', 'will_words', 'included', 'not_included', 'own_price', 'for_free', 'roughly'];

    /** This list tells how a word is written and not what it says: «ورق» is paper and no "and". */
    private const SPELLED = ['no_and'];

    /** What these lists count or number is a thing where a thing has to stand: "a table for the printer", «پرنٹر کا کور». */
    private const COUNTED = [...self::SPELLED, 'piece', 'no_count_before', 'id_before', 'no_own_thing', 'included'];

    /** With "a" before them these are something new too: "a page", "a course for the printer", but "the course for the printer" is how it is given. */
    private const ANOTHER = [...self::COUNTED, 'given_as', 'thing_words', 'paper_day', 'units', 'happens', 'do_first'];

    /** Behind one of these no name goes on: "the best *I can* manage". */
    private const STOPS = ['says_which', 'just_and', 'is_words', 'persons', 'may_do', 'he_pays'];

    /**
     * @param  list<array{0: int, 1: int, 2: string, 3: string}>  $words  of one sentence: where each stands, how it is read, as it is written
     * @param  list<int>  $parts  with which of the words a new part of the sentence begins
     * @param  list<Named>  $names
     * @param  list<string>  $own  the words of the topic that is asked for: "the stand" can be the "printer stand"
     * @param  bool  $isWork  the topic is work on what it is called
     */
    private function __construct(private Line $line, private string $lang, private array $words, private array $parts, private array $names, private array $own, private bool $isWork) {}

    /**
     * Whether [$value] is said for a thing without a topic.
     *
     * @param  list<Named>  $names  what the line of the value names
     */
    public static function has(Span $value, array $names, NamedTopic $topic): bool
    {
        $it = self::in($value, $names, $topic);
        $head = $it->paidFor($value) ?? $it->inFront($value->from) ?? $it->behind($value->to) ?? $it->inPartBefore($value->from);

        return $head !== null && $it->kind($head) === 'thing';
    }

    /**
     * Whether [$name] only tells which one: "the cable for the printer", "training for the app".
     *
     * @param  list<Named>  $names
     */
    public static function isOnlyWhich(Line $line, Named $name, array $names, NamedTopic $topic): bool
    {
        $it = self::in(new Span($line, $name->from, $name->to), $names, $topic);
        $last = array_find_key(array_reverse($it->words, true), static fn (array $word): bool => $word[0] < $name->to);
        if ($last === null) {
            return false;
        }
        $head = $it->isUrdu() ? $it->behindOf($last) : $it->head($it->lang === 'ar' ? $last : $it->end($last));

        return $head !== null && ($it->words[$head][1] <= $name->from || $it->words[$head][0] >= $name->to);
    }

    /** @param  list<Named>  $names */
    private static function in(Span $here, array $names, NamedTopic $topic): self
    {
        $line = $here->line;
        $lang = $line->lang();
        $sentence = $here->sentence(PHP_INT_MAX);
        [$words, $parts, $last] = [[], [], null];
        foreach (Text::tokens($sentence->text(), $lang) as $n => $token) {
            $words[] = [$sentence->from + $token->start, $sentence->from + $token->end, $token->word, $token->text];
            $part = (new Span($line, $words[$n][0], $words[$n][1]))->clause()->from;
            if ($part !== $last) {
                [$parts[], $last] = [$n, $part];
            }
        }
        $own = array_merge(...array_map(static fn (string $name): array => array_map(static fn ($token): string => $token->word, Text::tokens($name, $lang)), $topic->all()));
        $own = array_filter($own, static fn (string $word): bool => ! Nearby::isOnly(['before_thing', 'says_which', 'of_it'], $word, $lang));

        return new self($line, $lang, $words, $parts, $names, array_values(array_unique([...$own, ...array_merge(...array_map(static fn (string $word): array => Words::oneAndMany($word, $lang), array_values($own)))])), $topic->isWork);
    }

    /** "Omar pays 5,000 for the website", «ویب سائٹ کے لیے عمر پانچ ہزار دے گا»: who gives or takes the money is no thing with a price. */
    private function paidFor(Span $value): ?int
    {
        $i = array_find_key(array_reverse($this->words, true), static fn (array $word): bool => $word[1] <= $value->from) ?? -1;
        if ($this->isUrdu()) {
            for (; $i >= 0 && ! $this->begins($i) && ! $this->isIn($i, 'for_thing_behind') && ! in_array($this->kind($i), ['name', 'number'], true); $i--);

            return $this->isIn($i, 'for_thing_behind') && $this->isGivenFor($i) ? $this->head($i) : null;
        }
        for (; $i >= 0 && ! $this->begins($i) && ! $this->isIn($i, 'he_pays') && $this->kind($i) === 'small'; $i--);

        return $this->isIn($i, 'he_pays') ? $this->behind($value->to) : null;
    }

    /** «… کے لیے *عمر پانچ ہزار دے گا*»: behind the "for" at [$i] stands one who gives the money, and no thing. */
    private function isGivenFor(int $i): bool
    {
        for ($first = ++$i, $isTold = false; $this->isHere($i) && $this->kind($i) !== 'number'; $i++) {
            if (in_array($this->kind($i), ['name', 'same', 'which'], true) || ($isTold && ! $this->isIn($i, 'roughly', 'filler'))) {
                return false;
            }
            $isTold = $isTold || $this->kind($i) === 'thing';
        }
        if ($i === $first) {
            return false; // Nobody: «ویب سائٹ کے لیے پانچ ہزار دیں گے».
        }
        for (; $this->isHere($i) && $this->kind($i) === 'number'; $i++);

        return $this->isHere($i) && $this->isIn($i, 'he_pays');
    }

    /** What the words before the value name, in its own part of the sentence: the place of the word that says it. */
    private function inFront(int $at): ?int
    {
        $i = array_find_key(array_reverse($this->words, true), static fn (array $word): bool => $word[1] <= $at);
        $isNear = true;
        for (; $i !== null && $i >= 0 && $this->kind($i) === 'small'; $i--) {
            if ($this->isIn($i, 'starts_new', 'just_and') || $this->begins($i)) {
                return null;
            }
            $isNear = $isNear && $this->isIn($i, ...WhatFor::JOINS, ...($this->isUrdu() ? ['of_it', 'for_thing_behind'] : []));
        }
        // The value begins its own part.
        if ($i === null || $i < 0 || $this->kind($i) === 'number' || $this->beginsBehind($i, $at)) {
            return null;
        }
        $head = $this->head($i);

        return $head !== null && $this->kind($head) === 'thing' && ! $isNear && ! $this->hasThe($i) ? null : $head;
    }

    /** What stands behind the value: "40 for delivery", «تسعين ريال للقاعدة», «نوے روپے سٹینڈ کے». */
    private function behind(int $at): ?int
    {
        $i = array_find_key($this->words, static fn (array $word): bool => $word[0] >= $at);
        $leads = array_values(array_diff(WhatFor::LEADS, ['for_thing', 'before_thing']));
        for (; $i !== null && $this->isHere($i) && $this->kind($i) === 'small' && ! $this->isIn($i, 'for_thing') && $this->isIn($i, ...$leads); $i++);
        if ($i === null || ! $this->isHere($i)) {
            return null;
        }
        if ($this->isUrdu()) {
            for ($last = null; $this->isHere($i) && $this->isName($i); $i++) {
                $i = $this->end($i);
                if (! $this->isJoined($i) || ! $this->isIn($i + 1, 'of_it', 'for_thing_behind')) {
                    break;
                }
                $last = $i++;
            }

            return $last === null ? null : $this->head($last);
        }
        $isFor = $this->isIn($i, 'for_thing');
        if (! $isFor && ! $this->isFor($i)) {
            return null;
        }
        $i = $this->nameFrom($i + ($isFor ? 1 : 0));
        if ($i === null || $this->lang === 'ar') {
            return $i === null ? null : $this->first($i, $i);
        }
        $end = $this->end($i);
        $head = $this->head($end);
        // "For the design of the stand" is for the stand.
        $next = $head === null && $this->isJoined($end) && $this->isIn($end + 1, 'says_which') ? $this->nameFrom($end + 2) : null;

        return $next === null ? $head : $this->last($next, $this->end($next));
    }

    /** "The stand, that's 90", "delivery is extra, 40": the part before begins with one name and has no second one. */
    private function inPartBefore(int $at): ?int
    {
        $value = array_find_key($this->words, static fn (array $word): bool => $word[1] > $at) ?? 0;
        $own = max([0, ...array_filter($this->parts, static fn (int $n): bool => $n <= $value)]);
        if ($own === 0 || array_any(range($own, $value), fn (int $n): bool => $n < $value && ! $this->isIn($n, ...WhatFor::JOINS))) {
            return null;
        }
        $begin = max([0, ...array_filter($this->parts, static fn (int $n): bool => $n < $own)]);
        for ($i = $begin; $i < $own && $this->kind($i) === 'small' && $this->isIn($i, 'before_thing', ...self::BEGINS); $i++);
        if (! $this->isName($i)) {
            return null;
        }
        $joins = $this->isUrdu() ? ['of_it', 'for_thing_behind'] : ['says_which', 'before_thing'];
        for ($end = $this->end($i), $next = $end + 1; $next < $own; $next++) {
            if ($this->isName($next)) {
                $end = $next = $this->end($next);
            } elseif (! $this->isIn($next, ...$joins)) {
                break;
            }
        }

        return array_any(range($next, $own), fn (int $n): bool => $n < $own && in_array($this->kind($n), ['name', 'thing', 'number'], true)) ? null : $this->head($end);
    }

    /** The word of the name that ends with [$i] which says what it is: "the *cable* for the printer", «*قاعدة* الطابعة». */
    private function head(int $i): ?int
    {
        if ($this->isUrdu()) {
            return $this->headOfUrdu($i);
        }
        if (! $this->isName($i)) {
            return null;
        }
        $from = $this->start($i);
        $isArabic = $this->lang === 'ar';
        $head = $isArabic ? $this->first($from, $i) : $this->last($from, $i);
        // "The cable for the printer", «التدريب على التطبيق»: what stands before it is the thing.
        for ($before = $from; ! $this->begins($before) && ($this->tellsMore($before - 1) || ($this->isIn($before - 1, 'before_thing') && ! $this->isIn($before - 1, 'says_which'))); $before--);
        if (! $this->begins($before) && ! $this->begins($before - 1) && $this->isIn($before - 1, 'says_which') && $this->isName($before - 2)) {
            return $this->head($before - 2) ?? ($this->isCalled($this->start($before - 2), true) && $this->kind($before - 2) === 'thing' ? $before - 2 : $head);
        }
        $isTold = $isArabic || $before < $from || $this->begins($from) || $this->kind($from - 1) === 'number' || $this->isIn($from - 1, ...self::BEGINS) || $this->isCalled($from);

        return $head !== null && $this->kind($head) === 'thing' && ! $isTold ? null : $head; // "I could manage 900".
    }

    /** English says what it is with the last word: "the printer *stand* is 90", "the *website* design". "The *DJ* plays for hours" does something. */
    private function last(int $from, int $to): ?int
    {
        for ($i = $to; $i >= $from && ! in_array($this->kind($i), ['name', 'thing'], true); $i--);
        $name = array_find(array_reverse(range($from, $to)), fn (int $n): bool => $this->kind($n) === 'name');
        $isTold = ! $this->isHere($to + 1) || $this->kind($to + 1) === 'number' || $this->isIn($to + 1, ...self::TELLS);

        return $i < $from ? null : ($name === null || $isTold ? $i : $name);
    }

    /** Arabic says it with the first word: «*قاعدة* الطابعة», «سعر *تركيب* الباب». */
    private function first(int $from, int $to): ?int
    {
        for ($i = $from; $i <= $to && ! in_array($this->kind($i), ['name', 'thing'], true); $i++);
        if ($i > $to) {
            return null;
        }
        $isNext = $this->isJoined($i) && in_array($this->kind($i + 1), ['name', 'thing'], true) && ! Words::startsWithAnd($this->words[$i + 1][3], 'ar') && PlainWords::hasArticle($this->words[$i + 1][2]);

        return $this->kind($i) === 'name' || PlainWords::hasArticle($this->bare($i)) || $isNext || ($this->begins($i) && ! $this->isFor($i)) ? $i : null;
    }

    /** «پرنٹر کے *سٹینڈ* کی قیمت»: the last thing, without the words for its price. */
    private function headOfUrdu(int $i): ?int
    {
        for ($isFor = false; $i >= 0 && $this->isIn($i, 'of_it', 'for_thing_behind'); $i--) {
            $isFor = $isFor || $this->isIn($i, 'for_thing_behind');
        }
        while ($i >= 0 && $this->isName($i) && ! in_array($this->kind($i), ['name', 'thing'], true)) {
            if ($this->begins($i)) {
                return null;
            }
            for ($i--; $i > 0 && ! $this->begins($i + 1) && $this->isIn($i, 'of_it'); $i--);
        }
        if ($i < 0 || ! $this->isName($i)) {
            return null;
        }
        $isFirst = $this->begins($i);
        if ($this->kind($i) === 'name') {
            // «ٹریننگ ایپ کے لیے آٹھ سو», but «عمر ایپ کے لیے آٹھ سو دے گا» gives the money.
            $isFor = ($isFor || $this->isIn($i + 1, 'for_thing_behind')) && ! $isFirst && $this->kind($i - 1) === 'thing' && ($this->begins($i - 1) || $this->tellsMore($i - 2) || $this->isIn($i - 2, 'more_of'));

            return $isFor && ! array_any(range($i, count($this->words) - 1), fn (int $n): bool => $this->isIn($n, 'he_pays')) ? $i - 1 : $i;
        }

        return $isFirst || $this->isName($i - 1) || $this->kind($i - 1) === 'number' || $this->isIn($i - 1, 'of_it', 'before_thing', ...self::BEGINS) || (! $isFor && ! $this->isIn($i + 1, 'for_thing_behind') && $this->isCalled($i)) ? $i : null; // «ایک کاؤنٹر کے لیے»: the price of one.
    }

    /** «پرنٹر کا سٹینڈ», "app ke liye training": the thing that follows a name and the word that joins them. */
    private function behindOf(int $i): ?int
    {
        for ($next = $i + 1; $this->isHere($next) && $this->isIn($next, 'of_it', 'for_thing_behind'); $next++);
        if ($next === $i + 1 || $this->isGivenFor($next - 1)) {
            return null;
        }
        while ($this->isHere($next) && (in_array($this->kind($next), ['same', 'which'], true) || $this->tellsMore($next))) {
            for ($next++; $this->isHere($next) && $this->isIn($next, 'of_it'); $next++);
        }

        return $this->isHere($next) && in_array($this->kind($next), ['name', 'thing'], true) ? $next : null;
    }

    /** The first word of a name that begins at [$i] or behind its "the". */
    private function nameFrom(int $i): ?int
    {
        for (; $this->isHere($i) && ($this->isIn($i, 'before_thing') || ($this->tellsMore($i) && ! $this->isIn($i, 'one'))); $i++);

        return $this->isHere($i) && $this->isName($i) ? $i : null;
    }

    /** "A *spare* drum", "*one* drum", «*ایک* کیبل»: a small word that stands before a name and belongs to it. */
    private function tellsMore(int $i): bool
    {
        return isset($this->words[$i]) && $this->kind($i) === 'small' && ! $this->isIn($i, 'says_which')
            && ($this->isIn($i, 'one', 'for_one') || ($this->isUrdu() && $this->isIn($i, 'weak_counts')) || ($this->isIn($i, 'in_front', 'more_of', 'which_one') && ! $this->isIn($i, 'no_thing', 'persons', 'before_thing')));
    }

    /**
     * Before the name that begins with [$i] stands "a", "the" or "one", also with a word between: "a spare drum", "some paper".
     *
     * @param  bool  $withForOne  also "for one drum", which alone is the price of one: "the app is 900 for one shop"
     */
    private function isCalled(int $i, bool $withForOne = false): bool
    {
        if (! $withForOne && ! $this->isUrdu() && $this->isIn($i - 1, 'for_one')) {
            return false;
        }
        if (! $this->begins($i) && $this->tellsMore($i - 1)) {
            return true;
        }
        for ($n = $i; $i - $n < self::LONGEST && ! $this->begins($n) && in_array($this->kind($n - 1), ['small', 'same', 'which', 'thing'], true); $n--) {
            if ($this->isIn($n - 1, 'before_thing', 'roughly') && ! $this->isIn($n - 1, 'just_and', 'says_which')) {
                return true;
            }
            if ($this->isIn($n - 1, ...self::STOPS)) {
                return false;
            }
        }

        return false;
    }

    /**
     * What stands before the noun at [$i]: "a", "one" or "another" (true), "the" or "our" (false). Null: nothing, or words that tell
     * when: "this week", "the first phase", "in a week".
     */
    private function isNew(int $i): ?bool
    {
        for ($n = $i - 1, $isRank = false; $n >= 0 && $i - $n <= self::LONGEST && ! $this->begins($n + 1); $n--) {
            $isA = $this->isIn($n, 'one', 'for_one', 'roughly') || ($this->isIn($n, 'more_of') && $this->isIn($n, 'other_one')) || ($this->isIn($n, 'before_thing') && $this->isIn($n, 'links') && ! $this->isIn($n, 'after_name'));
            if ($isA || ($this->isIn($n, 'before_thing') && ! $this->isIn($n, 'just_and', 'says_which', 'this_one', 'each'))) {
                $isWhen = ! $this->begins($n) && $this->isIn($n - 1, 'says_which') && ! $this->isIn($n - 1, 'for_thing');

                return $isWhen || ($isRank && ! $isA) ? null : $isA;
            }
            if ($this->isIn($n, 'this_one', 'each', ...self::STOPS)) {
                return null;
            }
            $isRank = $isRank || ($this->isIn($n, 'which_one') && ! $this->isIn($n, 'more_of'));
        }

        return null;
    }

    /**
     * A word that a list only counts or numbers stands where a thing has to: "a *table* for the printer", "the printer *table*",
     * «پرنٹر کا *کور*», «*غرفة* الطابعة».
     *
     * @return 'thing'|'given'|null 'given': it can also be how the topic is given, "a *course* for the exam"
     */
    private function counted(int $i): ?string
    {
        if (mb_strlen($this->words[$i][2], 'UTF-8') <= 2) {
            return null;
        }
        $next = $this->isJoined($i) ? $i + 1 : null;
        if ($this->isUrdu()) {
            $isNew = ! $this->begins($i) && ($this->tellsMore($i - 1) || $this->isIn($i - 1, 'more_of')) ? true : ($this->begins($i) || ! $this->isIn($i - 1, 'of_it', 'for_thing_behind', 'one', 'for_one') ? null : $this->isIn($i - 1, 'one', 'for_one'));
        } elseif ($this->lang === 'ar' && $this->isArabicVerb($i)) {
            $isNew = null;
        } elseif ($this->lang === 'ar') {
            // «صفحة للموقع», «دورة على التطبيق», and «غرفة الطابعة» as one name.
            $next = $next !== null && $this->isIn($next, 'more_of') && $this->isJoined($next) ? $next + 1 : $next; // «صفحة إضافية للموقع».
            $isFor = $next !== null && (($this->isFor($next) && $this->isNamed($next)) || ($this->isIn($next, 'says_which') && $this->isJoined($next) && $this->isNamed($next + 1)));
            $isNew = PlainWords::hasArticle($this->bare($i)) || $this->isFor($i) || $next === null || ! ($isFor || $this->isNamed($next)) ? null : $isFor;
        } elseif (! $this->begins($i) && $this->isNamed($i - 1)) {
            $isNew = $this->isIn($i, 'no_own_thing') ? null : false; // "The website part is 5,000" is the website.
        } else {
            $isNew = $next !== null && $this->isIn($next, 'says_which') ? $this->isNew($i) : null;
            $isNew = $isNew === true && $this->isIn($next, 'before_thing') ? null : $isNew; // "A box of flyers".
        }

        return match (true) {
            $isNew === null => null,
            ! $this->isKnown($i, self::COUNTED) => 'thing',
            $isNew && ! $this->isKnown($i, self::ANOTHER) => 'given',
            default => null,
        };
    }

    /** «وصلنا», «عندهم»: something that is done, or a word with "our" or "their" on it. */
    private function isArabicVerb(int $i): bool
    {
        [$from, $to, $word] = $this->words[$i];

        return ! PlainWords::hasArticle($this->bare($i)) && (preg_match('/(?:نا|كم|هم|ها)$/u', $word) === 1 || Verbs::isAhead(new Span($this->line, $from, $to), false));
    }

    /** "One *piece* is 900": of the topic. */
    private function isPiece(int $i): bool
    {
        return $i > 0 && $this->isIn($i - 1, 'one') && array_any(Words::phrasesOf('piece'), fn (string $phrase): bool => str_ends_with($phrase, ' '.$this->words[$i][2]));
    }

    /** @param  list<string>  $besides  lists that do not count */
    private function isKnown(int $i, array $besides): bool
    {
        return Nearby::isInside($this->words[$i][0], $this->words[$i][1], Words::known($this->line->text, $this->lang, $besides));
    }

    /** The word stands in the name of a topic. */
    private function isNamed(int $i): bool
    {
        [$from, $to] = $this->words[$i];

        return array_any($this->names, static fn (Named $one): bool => $one->from < $to && $one->to > $from);
    }

    /** The first word of the words of a name that stand together up to [$i]. */
    private function start(int $i): int
    {
        for ($from = $i; $i - $from < self::LONGEST && ! $this->begins($from) && $this->isName($from - 1) && ! ($this->lang === 'ar' && Words::startsWithAnd($this->words[$from][3], 'ar')); $from--);

        return $from;
    }

    private function end(int $i): int
    {
        for ($end = $i; $end - $i < self::LONGEST && $this->isJoined($end) && $this->isName($end + 1); $end++);

        return $end;
    }

    /** The word can be a part of a name. */
    private function isName(int $i): bool
    {
        return isset($this->words[$i]) && ! in_array($this->kind($i), ['small', 'number'], true);
    }

    /** @return 'name'|'number'|'same'|'thing'|'which'|'small' */
    private function kind(int $i): string
    {
        [$from, $to, $word, $text] = $this->words[$i];
        $isLatin = preg_match('/^[a-z]/', $word) === 1;
        $isNumber = array_any($this->line->facts(), static fn (Fact $fact): bool => ! in_array($fact->kind, ['not', 'per', 'event'], true) && $fact->start < $to && $fact->end > $from);

        return match (true) {
            // A topic can be called "the price", and «ریال» stands in the value.
            $this->isIn($i, 'fee') => $isNumber ? 'number' : 'same',
            $this->isNamed($i), in_array($word, $this->own, true), in_array($this->bare($i), $this->own, true) => 'name',
            $isNumber => 'number',
            ($counted = $this->counted($i)) !== null => $counted === 'given' && $this->isWork ? 'same' : 'thing',
            $this->isIn($i, 'work_on') => $this->isWork ? 'same' : 'thing',
            $this->isIn($i, ...self::OWN) => 'thing',
            $this->isIn($i, ...self::SAME), $this->isPiece($i) => 'same',
            $this->isIn($i, 'more_of', 'which_one'), $this->lang === 'ar' && $this->isIn($i, 'one') => 'which',
            mb_strlen($word, 'UTF-8') <= 2, $this->isKnown($i, self::SPELLED) => 'small',
            // "For Ahmed", "honestly".
            $isLatin && ($this->lang === 'en' || $this->lang === 'ar') && (str_ends_with($word, 'ly') || ($i > 0 && preg_match('/^\p{Lu}/u', $text) === 1)) => 'small',
            $this->lang === 'ar' && ! $isLatin && $this->isArabicVerb($i) => 'small',
            $this->isUrdu() && Verbs::carries($word, isset($this->words[$i + 1]) ? [$this->words[$i + 1][0], $this->words[$i + 1][1]] : null, $this->line) => 'small',
            default => 'thing',
        };
    }

    /** The word without "for", "with" and "and" written onto it: «للقاعدة», «والقاعدة». */
    private function bare(int $i): string
    {
        $word = $this->words[$i][2];
        if ($this->lang !== 'ar' || PlainWords::hasArticle($word)) {
            return $word;
        }
        $rest = array_find(Text::arabicPrefixes($word), static fn (array $one): bool => preg_match('/^و?لل$/u', $one[0]) === 1);

        return $rest === null ? $word : 'ال'.$rest[1];
    }

    /** «للقاعدة», «لتركيب الباب». */
    private function isFor(int $i): bool
    {
        return $this->lang === 'ar' && array_any(Text::arabicPrefixes($this->words[$i][2]), static fn (array $one): bool => preg_match('/^و?لل?$/u', $one[0]) === 1);
    }

    private function isIn(int $i, string ...$lists): bool
    {
        if (! isset($this->words[$i])) {
            return false;
        }
        [$from, $to] = $this->words[$i];
        // The English "is" is also written like the Urdu "this".
        $isVerb = Nearby::isInside($from, $to, Words::spans('is_words', $this->line->text, $this->lang));

        return array_any($lists, fn (string $list): bool => ($list !== 'before_thing' || ! $isVerb) && Nearby::isInside($from, $to, Words::spans($list, $this->line->text, $this->lang)));
    }

    /** A new part of the sentence begins with this word. */
    private function begins(int $i): bool
    {
        return in_array($i, $this->parts, true);
    }

    /** A new part begins behind the word [$i] and before [$at]. */
    private function beginsBehind(int $i, int $at): bool
    {
        return array_any($this->parts, fn (int $n): bool => $n > $i && $this->words[$n][0] <= $at);
    }

    /** The word is there and does not begin a new part. */
    private function isHere(int $i): bool
    {
        return isset($this->words[$i]) && ! $this->begins($i);
    }

    /** The next word stands in the same part. */
    private function isJoined(int $i): bool
    {
        return $this->isHere($i + 1);
    }

    private function hasThe(int $i): bool
    {
        for ($from = $i; ! $this->begins($from) && $this->isName($from); $from--);

        // "Sara said 5,000": the name is also written like the Urdu word for "whole".
        return $this->lang === 'ar' ? PlainWords::hasArticle($this->words[$i][2]) : ! $this->isName($from) && ($this->isIn($from, 'before_thing') || $this->tellsMore($from));
    }

    private function isUrdu(): bool
    {
        return in_array($this->lang, ['ur', 'ur-Latn'], true);
    }
}

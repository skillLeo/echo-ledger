<?php

declare(strict_types=1);

namespace App\Services\Madad\Facts;

use App\Services\Madad\KeyFacts\Book;
use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\KeyFacts;
use App\Services\Madad\KeyFacts\Reader;
use App\Services\Madad\KeyFacts\Text;
use App\Services\Madad\KeyFacts\Token;

/**
 * Numbers the shared reader leaves out, because alone they say something else as often: "two" and "دو" (give), an Arabic
 * word that says two of a thing by its ending, "half" of the money, "make it thirty" for a percentage. For the kind of fact
 * that is asked for and with the words around them they are clear.
 */
final class MoreNumbers
{
    /** From so many letters on an Arabic word can end in "two of it": "شقتين". */
    private const DUAL = 5;

    /** A share of the money that somebody makes more or less: "forty percent" – "make it thirty". */
    private const SHARE = [5, 95];

    /** Two numbers said as a range are close: "two three", "ten fifteen". */
    private const PAIR = 2;

    /** Nobody counts that many days; and behind "the day" stands what happens then. */
    private const MONEY_FROM = 400;

    private const DAY_WHEN = '/^\s+(?!(?:عمل|من|في|على|إلى|بعد|قبل|تقريبا|كامل|كاملة|متواصل|ضمان|دوام)(?!\p{L}))\p{L}{3}/u';

    /** So many lines back the share can have been named. */
    private const NAMED = 3;

    /** @return list<Fact> what is there more than the reader found, and what it found */
    public static function ofQuantity(Line $line): array
    {
        // "Two thirds of it" are no two.
        $facts = array_values(array_filter($line->facts(), static fn (Fact $fact): bool => $fact->kind !== 'number' || ! self::startsWith($line, 'fractions', $fact->end)));
        $facts = self::add($facts, self::weak($line, static fn (int $at): bool => self::isCounted($line, $at) || self::startsWith($line, 'wanted_behind', $at)));
        $facts = self::add($facts, self::twos($line));

        return self::withMetres($line, self::add($facts, self::ones($line)));
    }

    /**
     * @param  list<Line>  $before
     * @return list<Fact>
     */
    public static function ofPayment(Line $line, array $before): array
    {
        $facts = self::add($line->facts(), self::weak($line, static fn (int $at): bool => self::startsWith($line, 'instalments', $at)));
        foreach (Words::spans('two_parts', $line->text, $line->lang()) as [$from, $to]) {
            $facts = self::add($facts, [self::fact($line, 'duration', 2, $from, $to, 'installment')]);
        }
        $halves = array_map(static fn (array $span): Fact => self::fact($line, 'percent', 50, ...$span), Words::spans('halves', $line->text, $line->lang()));
        $shares = array_filter(KeyFacts::read($line->text, $line->lang()), static fn (Fact $fact): bool => ! $fact->odd && self::isShareWord($fact, $line->lang()));
        $facts = self::add($facts, array_values(array_filter(self::add(array_values($shares), $halves), static fn (Fact $share): bool => self::isOfAll($line, $share, $before))));

        return array_map(static fn (Fact $fact): Fact => self::isShareAgain($line, $fact, $before) ? self::fact($line, 'percent', $fact->value, $fact->start, $fact->end) : $fact, $facts);
    }

    /**
     * What is said in "الباقي سبعمية، يوم أركب الستارة" is no 700 days: a comma stands between them. Nor are "ثلاثة آلاف يوم أسلمك"
     * and "ألفين يوم التسليم": a number that high is the money, and "the day" goes on with what happens then.
     *
     * @param  list<Fact>  $facts
     * @return list<Fact>
     */
    public static function apart(Line $line, array $facts): array
    {
        return array_map(static function (Fact $fact) use ($line): Fact {
            if ($fact->kind !== 'duration' || (preg_match('/^(.*\S)\s*[,،]\s+\D+$/u', $fact->text, $parts) !== 1
                && ! ($fact->value >= self::MONEY_FROM && preg_match('/^(.*\S)\s+يوم$/u', $fact->text, $parts) === 1 && preg_match(self::DAY_WHEN, mb_substr($line->text, $fact->end, 12, 'UTF-8')) === 1))) {
                return $fact;
            }

            return self::fact($line, 'number', $fact->value, $fact->start, $fact->start + mb_strlen($parts[1], 'UTF-8'));
        }, $facts);
    }

    /** Behind [$at] stands a thing that can be counted: no small word, no verb, no other number, in Arabic none with "the". */
    public static function isCounted(Line $line, int $at): bool
    {
        $next = self::next($line, $at);
        if ($next === null || Text::startsWithDigit($next[2]) || ($line->lang() === 'ar' && PlainWords::hasArticle($next[2]))) {
            return false;
        }

        return ! Nearby::isInside($next[0], $next[1], Words::spans('no_thing', $line->text, $line->lang()))
            && array_filter($line->facts(), static fn (Fact $fact): bool => $fact->start === $next[0]) === [];
    }

    /**
     * Numbers that are other words too, when [$isClear] says so of the place behind them. In "two or three" and "دو تین" both are
     * needed to see that neither is it.
     *
     * @param  callable(int): bool  $isClear
     * @return list<Fact>
     */
    private static function weak(Line $line, callable $isClear): array
    {
        $lang = $line->lang();
        $reader = new Reader($line->text, $lang);
        $tokens = $reader->toks;
        $book = Book::for($lang);
        $known = Words::spans('weak_counts', $line->text, $lang);
        $each = Words::spans('each_one', $line->text, $lang);
        $found = [];
        foreach ($tokens as $n => $token) {
            $number = $reader->isWeak($n) ? $reader->number($n) : null;
            if ($number === null || $number['next'] !== $n + 1 || Nearby::isInside($token->start, $token->end, $each)) {
                continue;
            }
            $isLinked = isset($tokens[$n + 1]) && $book->has('range', $tokens[$n + 1]->word);
            $second = $isLinked ? $n + 2 : $n + 1;
            $other = isset($tokens[$second]) && preg_match('/^[\s\-–]*$/u', $tokens[$second]->gap) === 1 ? $reader->number($second) : null;
            // "دو تین ہزار" is a pair, "ke saath saat hazaar" and "one forty" are none.
            $behind = $other === null ? 0 : $other['value'] / $other['range'];
            $isPair = $number['value'] < $behind && ($isLinked || self::PAIR * $number['value'] + 1 >= $behind);
            $isGiven = self::isBehind($line, 'no_count_before', $token->start);
            if ($isPair || (! $isGiven && Nearby::isInside($token->start, $token->end, $known) && $isClear($token->end))) {
                $found[] = self::fact($line, 'number', $number['value'], $token->start, $token->end);
            }
        }

        return $found;
    }

    /**
     * "فرعين" is two branches, "غرفتين" two rooms, "اثنين" two. "مهندسين" can be two engineers or all of them, so without the ت only
     * things of our list count, and "كراتين" and "فساتين" are many.
     *
     * @return list<Fact>
     */
    private static function twos(Line $line): array
    {
        $lang = $line->lang();
        if (! in_array($lang, ['ar', 'ur'], true)) {
            return [];
        }
        $spans = Words::spans('two_things', $line->text, $lang);
        $not = Words::spans('no_dual', $line->text, $lang);
        foreach ($lang === 'ar' ? Text::tokens($line->text, $lang) : [] as $token) {
            if (mb_strlen($token->word, 'UTF-8') >= self::DUAL && preg_match('/[^ا]تين$/u', $token->word) === 1 && ! Nearby::isInside($token->start, $token->end, $not)) {
                $spans[] = [$token->start, $token->end];
            }
        }
        foreach (Words::spans('two_alone', $line->text, $lang) as [$from, $to]) {
            $next = self::next($line, $to);
            // «كرسيين اثنين» says the two again: one two, not two of them.
            $pair = $lang === 'ar' ? array_find(Text::tokens($line->text, $lang), static fn (Token $token): bool => $token->end < $from && preg_match('/\p{L}{2}ين$/u', $token->word) === 1
                && trim(mb_substr($line->text, $token->end, $from - $token->end, 'UTF-8')) === '') : null;
            if ($pair !== null) {
                $spans = [...array_filter($spans, static fn (array $span): bool => $span[1] <= $pair->start || $span[0] >= $pair->end), [$pair->start, $to]];
            } elseif (! self::isBehind($line, 'no_count_before', $from) && ($next === null || ! PlainWords::hasArticle($next[2]))) {
                $spans[] = [$from, $to];
            }
        }

        return array_map(static fn (array $span): Fact => self::fact($line, 'number', 2, $span[0], $span[1]), array_values($spans));
    }

    /**
     * "يوم واحد", "ساعة وحدة": the one stands behind.
     *
     * @return list<Fact>
     */
    private static function ones(Line $line): array
    {
        $lang = $line->lang();
        $tokens = Text::tokens($line->text, $lang);
        $ones = Words::spans('one_behind', $line->text, $lang);
        $found = [];
        foreach ($tokens as $n => $token) {
            $unit = Book::for($lang)->at('duration', $tokens, $n);
            $next = $tokens[$n + ($unit[1] ?? 1)] ?? null;
            if ($unit !== null && $unit[0] !== 'installment' && $next !== null && Nearby::isInside($next->start, $next->end, $ones) && trim($next->gap) === '') {
                $found[] = self::fact($line, 'duration', 1, $token->start, $next->end, (string) $unit[0]);
            }
        }

        return $found;
    }

    /**
     * "Three metres forty", "ثلاثة متر وأربعين": the second number is the centimetres, when nothing counted stands behind it.
     *
     * @param  list<Fact>  $facts
     * @return list<Fact>
     */
    private static function withMetres(Line $line, array $facts): array
    {
        $lang = $line->lang();
        $metres = Words::spans('metres', $line->text, $lang);
        foreach ($facts as $n => $fact) {
            $more = $facts[$n + 1] ?? null;
            if ($more === null || $fact->kind !== 'number' || $more->kind !== 'number' || ! is_int($more->value) || $more->value < 10 || $more->value > 99) {
                continue;
            }
            $between = array_filter($metres, static fn (array $span): bool => $span[1] <= $more->start && ($span[0] === $fact->start || ($span[0] >= $fact->end && Nearby::words($line, $fact->end, $span[0]) === 0)));
            $end = $between === [] ? null : end($between)[1];
            if ($end !== null && preg_match('/^\s*$/u', mb_substr($line->text, $end, $more->start - $end, 'UTF-8')) === 1 && ! self::isCounted($line, $more->end)) {
                $facts[$n] = self::fact($line, 'number', round($fact->value + $more->value / 100, 2), $fact->start, $more->end);
                unset($facts[$n + 1]);
            }
        }

        return array_values($facts);
    }

    /** "A third", «نص»: a share said in one word, without "percent". The reader finds it near words for paying. */
    public static function isShareWord(Fact $fact, string $lang): bool
    {
        return $fact->kind === 'percent' && ! array_any(KeyFacts::read($fact->text, $lang), static fn (Fact $alone): bool => $alone->kind === 'percent');
    }

    /**
     * "Half now, half on delivery": half of the whole sum. Half of a number, of an hour or of the team is none, and the line or
     * the ones before it must be about money.
     *
     * @param  list<Line>  $before
     */
    private static function isOfAll(Line $line, Fact $share, array $before): bool
    {
        $lang = $line->lang();
        $clause = (new Span($line, $share->start, $share->end))->clause();
        $rest = mb_substr($line->text, $share->end, max(0, $clause->to - $share->end), 'UTF-8');
        $of = Words::startsWith('half_of', $rest, $lang) ? Words::spans('half_of', $rest, $lang)[0][1] : 0;
        $next = self::next($line, $share->end + $of);
        // "آدھے تین مہینے بعد": the half is paid three months later.
        if ($next !== null && array_any($line->facts(), static fn (Fact $fact): bool => $fact->start === $next[0] && $fact->kind === 'duration' && self::startsWith($line, 'span_after', $fact->end))) {
            return Days::isAboutMoney($line, $before);
        }
        $isOfNumber = $next !== null && array_any($line->facts(), static fn (Fact $fact): bool => $fact->start === $next[0] && in_array($fact->kind, ['number', 'amount', 'percent', 'duration', 'time'], true));
        $isOfMoney = $next === null || array_any(['fee', 'share', 'pays', 'half_when', 'for_the_moment'], static fn (string $list): bool => self::startsWith($line, $list, $share->end + $of));

        return ! $isOfNumber && ($isOfMoney || (str_starts_with($lang, 'ur') && Words::has('on_doing', $rest, $lang))) && Days::isAboutMoney($line, $before);
    }

    /**
     * "Forty percent upfront." – "Make it thirty.": the number changes the share that was named last. Nothing counted stands
     * behind it, and no sum was named since.
     *
     * @param  list<Line>  $before
     */
    private static function isShareAgain(Line $line, Fact $fact, array $before): bool
    {
        if ($fact->kind !== 'number' || ! is_int($fact->value) || $fact->value < self::SHARE[0] || $fact->value > self::SHARE[1] || self::isCounted($line, $fact->end) && ! self::startsWith($line, 'after_price', $fact->end)) {
            return false;
        }
        foreach (array_reverse([...array_slice($before, -self::NAMED), $line]) as $other) {
            foreach (array_reverse($other->facts()) as $named) {
                if (($other === $line && $named->start >= $fact->start) || ! in_array($named->kind, ['amount', 'percent'], true)) {
                    continue;
                }
                $here = new Span($other, $named->start, $named->end);

                return $named->kind === 'percent' && (Nearby::stands('share', $here, 'sentence') || Nearby::stands('pays', $here, 'sentence'));
            }
        }

        return false;
    }

    // ---- Small helpers ---------------------------------------------------------------------------------------------

    /**
     * Both together in the order of the line; what touches one that is there already is left out.
     *
     * @param  list<Fact>  $facts
     * @param  list<Fact>  $more
     * @return list<Fact>
     */
    public static function add(array $facts, array $more): array
    {
        foreach ($more as $fact) {
            if (array_filter($facts, static fn (Fact $other): bool => $fact->start < $other->end && $fact->end > $other->start) === []) {
                $facts[] = $fact;
            }
        }
        usort($facts, static fn (Fact $a, Fact $b): int => $a->start <=> $b->start);

        return $facts;
    }

    public static function fact(Line $line, string $kind, int|float|string $value, int $from, int $to, ?string $unit = null, bool $soft = false): Fact
    {
        return new Fact($kind, $value, $unit, mb_substr($line->text, $from, $to - $from, 'UTF-8'), $from, $to, soft: $soft);
    }

    /** A phrase of [$list] begins with the word behind [$at], in the same part of the sentence. */
    public static function startsWith(Line $line, string $list, int $at): bool
    {
        $clause = (new Span($line, max(0, $at - 1), $at))->clause();

        return Words::startsWith($list, mb_substr($line->text, $at, max(0, $clause->to - $at), 'UTF-8'), $line->lang());
    }

    /** The word before [$at] in the same part of the sentence is the end of a phrase of [$list]. */
    public static function isBehind(Line $line, string $list, int $at): bool
    {
        $word = Nearby::wordBefore((new Span($line, $at, $at + 1))->clause(), $at);

        return $word !== null && Nearby::isInside($word[0], $word[1], Words::spans($list, $line->text, $line->lang()));
    }

    /** @return array{0: int, 1: int, 2: string}|null the word behind [$at] in the same part of the sentence */
    public static function next(Line $line, int $at): ?array
    {
        $clause = (new Span($line, max(0, $at - 1), $at))->clause();
        $token = Text::tokens(mb_substr($line->text, $at, max(0, $clause->to - $at), 'UTF-8'), $line->lang())[0] ?? null;

        return $token === null ? null : [$at + $token->start, $at + $token->end, $token->word];
    }
}

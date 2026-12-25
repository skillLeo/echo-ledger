<?php

declare(strict_types=1);

namespace App\Services\Madad\Facts;

use App\Services\Madad\KeyFacts\Book;
use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\Text;

/**
 * What stands around a piece of a line: words of a list, a question without its mark, a "not" that is meant for it.
 * A phrase of the list `harmless` counts for nothing ("if you please", "don't worry").
 */
final class Nearby
{
    /**
     * A phrase of [$list] stands there: in the sentence, in the part between two commas, or at the piece with at most so
     * many words between them ([before, after]; null: not looked for on that side).
     *
     * @param  string|array{0: int|null, 1: int|null}  $where
     */
    public static function stands(string $list, Span $here, string|array $where): bool
    {
        $line = $here->line;
        $area = $where === 'clause' ? $here->clause() : $here->sentence(PHP_INT_MAX);
        foreach (self::free($list, $line) as [$from, $to]) {
            if (! $area->holds($from, $to)) {
                continue;
            }
            if (is_string($where)) {
                return true;
            }
            [$before, $after] = $where;
            if (($before !== null && $to <= $here->from && self::words($line, $to, $here->from) <= $before)
                || ($after !== null && $from >= $here->to && self::words($line, $here->to, $from) <= $after)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A question the engine gave no mark. English shows it by how the part begins ("is it", "why"); in the other languages
     * one word is enough, wherever it stands ("هل", "کیا", "kis"). "What do you think?" behind a price asks for a yes to it,
     * and in "پانچ ہزار ہے کیا ایپ بھی چاہیے" the next question begins behind the "ہے".
     */
    public static function asks(Span $here): bool
    {
        [$line, $clause] = [$here->line, $here->clause()];
        $lang = $line->lang();
        $tags = Words::spans('tags', $line->text, $lang);
        $first = self::firstWord($clause);
        foreach (['asks' => false, 'asks_first' => true] as $list => $mustBeFirst) {
            foreach (self::free($list, $line) as [$from, $to]) {
                if ($clause->holds($from, $to) && ! self::isInside($from, $to, $tags) && (! $mustBeFirst || $from === $first) && ! self::isNextQuestion($here, $clause, $from, $to)) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function isNextQuestion(Span $here, Span $clause, int $from, int $to): bool
    {
        $before = self::wordBefore($clause, $from);
        if ($here->to <= $here->from || $before === null || $before[0] < $here->to || self::wordAfter($clause, $to) === null) {
            return false;
        }

        return self::isInside($before[0], $before[1], [...Words::spans('closes', $here->line->text, $here->line->lang()), ...Words::spans('filler', $here->line->text, $here->line->lang())]);
    }

    /** Somebody asks something in one of the parts of [$text], with a question mark or without. */
    public static function asksAnything(string $text, string $lang): bool
    {
        $line = new Line(ref: '', text: $text, language: $lang);

        return preg_match('/[?؟]/u', $text) === 1
            || array_filter(Sentences::parts($text), static fn (array $part): bool => self::asks(new Span($line, $part[0], $part[1]))) !== [];
    }

    /** Where the line begins once "so", "oh" and "okay" are left out. */
    public static function start(Line $line): int
    {
        return self::firstWord(new Span($line, 0, mb_strlen($line->text, 'UTF-8')));
    }

    /** A phrase of [$list] begins at [$at]. */
    public static function startsAt(string $list, Line $line, int $at): bool
    {
        return array_filter(self::free($list, $line), static fn (array $span): bool => $span[0] === $at) !== [];
    }

    /** Where [$span] begins once "so", "well" and "okay" are left out. */
    public static function firstWord(Span $span): int
    {
        $lang = $span->line->lang();
        $skip = [...Words::spans('filler', $span->line->text, $lang), ...Answers::yes($span->line->text, $lang)];
        foreach (Text::tokens($span->text(), $lang) as $token) {
            if (! self::isInside($span->from + $token->start, $span->from + $token->end, $skip)) {
                return $span->from + $token->start;
            }
        }

        return $span->from;
    }

    /**
     * Phrases of [$list] in the line, but those inside a phrase of `harmless` or inside a number: "ألفين" ends like "فين".
     *
     * @return list<array{0: int, 1: int}>
     */
    public static function free(string $list, Line $line): array
    {
        $free = Words::spans('harmless', $line->text, $line->lang());
        foreach ($line->facts() as $fact) {
            if (in_array($fact->kind, ['amount', 'number', 'percent'], true)) {
                $free[] = [$fact->start, $fact->end];
            }
        }

        return array_values(array_filter(Words::spans($list, $line->text, $line->lang()), static fn (array $span): bool => ! self::isInside($span[0], $span[1], $free)));
    }

    /**
     * A "not" in the same part of the sentence that is meant for this. It is not when it belongs to "included" ("5,000 and
     * the app is not included"), to a yes ("no problem") or to the value right beside it ("5,000, not 4,000"); and an
     * English "no" takes back what stands before it, never what follows, nor what stands before "no app".
     *
     * @param  bool  $isCount  how many of something: "40 pages and no app" says nothing about the 40
     */
    public static function isDenied(Span $here, bool $isCount = false): bool
    {
        $line = $here->line;
        foreach (self::nots($here, Words::spans('not_included', $line->text, $line->lang())) as [$from, $to]) {
            $isForOther = self::isForAnother($line, $from, $to, $here)
                || (self::word($line, $from, $to) === 'no' && ($from < $here->from || self::isForWhatFollows($here->clause(), $to)))
                || ($from >= $here->to && self::isForSomeNoun($here, $from, $to))
                || ($isCount && $from >= $here->to && self::isNextThing($here, $from));
            if (! $isForOther) {
                return true;
            }
        }

        return false;
    }

    /**
     * Every "not" in the same part of the sentence, outside of [$free], a yes ("no problem") and the harmless phrases: the
     * reader's, and "مقدرش" where it is grown into the verb.
     *
     * @param  list<array{0: int, 1: int}>  $free
     * @return list<array{0: int, 1: int}>
     */
    public static function nots(Span $here, array $free = []): array
    {
        [$line, $clause] = [$here->line, $here->clause()];
        $lang = $line->lang();
        array_push($free, ...Answers::yes($line->text, $lang), ...Words::spans('harmless', $line->text, $lang), ...Words::spans('tags', $line->text, $lang));
        $nots = array_map(static fn (Fact $fact): array => [$fact->start, $fact->end], array_values(array_filter($line->facts(), static fn (Fact $fact): bool => $fact->kind === 'not')));
        foreach (Words::spans('not_words', $line->text, $lang) as $not) {
            $nots = self::isInside($not[0], $not[1], $nots, touching: true) ? $nots : [...$nots, $not];
        }

        return array_values(array_filter($nots, static fn (array $not): bool => $clause->holds($not[0], $not[1]) && ! self::isInside($not[0], $not[1], $free, touching: true)));
    }

    /** English and Arabic say the "not" in front of the value it is for, Urdu says it behind: "چار ہزار نہیں، پانچ ہزار". */
    private static function isForAnother(Line $line, int $from, int $to, Span $here): bool
    {
        $not = self::word($line, $from, $to);
        $isBehind = ! isset(Book::for('en')->not[$not]) && ! isset(Book::for('ar')->not[$not]);
        foreach ($line->facts() as $value) {
            $isBeside = $isBehind ? $value->end <= $from && self::words($line, $value->end, $from) === 0 : $value->start >= $to && self::words($line, $to, $value->start) === 0;
            if ($isBeside && ! in_array($value->kind, ['not', 'per'], true)) {
                return ! $here->touches($value->start, $value->end);
            }
        }

        return false;
    }

    /** "No app", "no hidden fees": the word behind it is none of the small words of an answer. */
    private static function isForWhatFollows(Span $clause, int $to): bool
    {
        $lang = $clause->line->lang();
        $rest = mb_substr($clause->line->text, $to, $clause->to - $to, 'UTF-8');
        $next = Text::tokens($rest, $lang)[0] ?? null;
        $small = array_merge(...array_map(static fn (string $list): array => Words::spans($list, $rest, $lang), ['filler', 'with_yes', 'thanks', 'rejected']));

        return $next !== null && ! self::isInside($next->start, $next->end, $small);
    }

    /** "No such thing": "کوئی چھپا خرچہ نہیں", "وما فيه أي رسوم". It is about the thing it names, not about the value. */
    private static function isForSomeNoun(Span $here, int $from, int $to): bool
    {
        $clause = $here->clause();
        foreach (Words::spans('any', $here->line->text, $here->line->lang()) as [$start, $end]) {
            if (($start >= $here->to && $end <= $from) || ($start >= $to && $end <= $clause->to && self::words($here->line, $to, $start) <= 2)) {
                return true;
            }
        }

        return false;
    }

    /** "40 pages and we don't want an app", "چالیس صفحے چاہییں ایپ نہیں چاہیے": the next thing begins before the "not". */
    private static function isNextThing(Span $here, int $from): bool
    {
        $lang = $here->line->lang();
        $between = mb_substr($here->line->text, $here->to, $from - $here->to, 'UTF-8');
        $not = Text::tokens(mb_substr($here->line->text, $from, null, 'UTF-8'), $lang)[0] ?? null;

        return Words::has('next_thing', $between, $lang) || ($not !== null && $lang === 'ar' && str_starts_with($not->word, 'و'));
    }

    /** Only for the first time: "free for the first three months", "أول سنة", "پہلے سال". What it costs then is left open. */
    public static function isOnlyAtFirst(Span $here): bool
    {
        $line = $here->line;
        $lang = $line->lang();
        $clause = $here->clause();
        foreach (self::free('first', $line) as [$from, $to]) {
            $next = Text::tokens(mb_substr($line->text, $to, $clause->to - $to, 'UTF-8'), $lang);
            $isTime = Book::for($lang)->at('duration', $next, 0) !== null
                || array_filter($line->facts(), static fn (Fact $fact): bool => $fact->kind === 'duration' && $fact->start >= $to && self::words($line, $to, $fact->start) === 0) !== [];
            if ($clause->holds($from, $to) && $isTime) {
                return true;
            }
        }

        return false;
    }

    /** @return array{0: int, 1: int}|null */
    public static function wordBefore(Span $area, int $at): ?array
    {
        $tokens = Text::tokens(mb_substr($area->line->text, $area->from, max(0, $at - $area->from), 'UTF-8'), $area->line->lang());

        return $tokens === [] ? null : [$area->from + end($tokens)->start, $area->from + end($tokens)->end];
    }

    /** @return array{0: int, 1: int}|null */
    public static function wordAfter(Span $area, int $at): ?array
    {
        $token = Text::tokens(mb_substr($area->line->text, $at, max(0, $area->to - $at), 'UTF-8'), $area->line->lang())[0] ?? null;

        return $token === null ? null : [$at + $token->start, $at + $token->end];
    }

    /** @param  list<array{0: int, 1: int}>  $spans */
    public static function isInside(int $from, int $to, array $spans, bool $touching = false): bool
    {
        return array_filter($spans, static fn (array $span): bool => $touching ? $from < $span[1] && $to > $span[0] : $from >= $span[0] && $to <= $span[1]) !== [];
    }

    /** How many words stand between two places of the line. */
    public static function words(Line $line, int $from, int $to): int
    {
        return count(Text::tokens(mb_substr($line->text, $from, max(0, $to - $from), 'UTF-8'), $line->lang()));
    }

    /**
     * Every word of [$text] belongs to a phrase of these lists.
     *
     * @param  list<string>  $lists
     * @param  list<array{0: int, 1: int}>  $free  more places that count as such
     */
    public static function isOnly(array $lists, string $text, string $lang, array $free = []): bool
    {
        foreach ($lists as $list) {
            array_push($free, ...Words::spans($list, $text, $lang));
        }
        foreach (Text::tokens($text, $lang) as $token) {
            if (! self::isInside($token->start, $token->end, $free)) {
                return false;
            }
        }

        return true;
    }

    private static function word(Line $line, int $from, int $to): string
    {
        return Text::fold(mb_substr($line->text, $from, $to - $from, 'UTF-8'), $line->lang());
    }
}

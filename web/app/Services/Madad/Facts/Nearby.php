<?php

declare(strict_types=1);

namespace App\Services\Madad\Facts;

use App\Services\Madad\KeyFacts\Book;
use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\Text;
use App\Services\Madad\KeyFacts\Token;

/**
 * What stands around a piece of a line: words of a list, a question without its mark, a "not" that is meant for it.
 * A phrase of the list `harmless` counts for nothing ("if you please", "don't worry").
 */
final class Nearby
{
    /** A longer sentence behind a value is about something else. */
    private const MAX_REFUSAL = 8;

    /** "Can't go any lower than that": so many words from the "not" to "lower than that". */
    private const BEFORE_THAN = 4;

    /**
     * A phrase of [$list] stands there: in the sentence, in the part between two commas, in that part before the piece with
     * no other number in between, or at the piece with at most so many words between them ([before, after]; null: not
     * looked for on that side). In the part between two commas a phrase right before another number is for that one: "5,000
     * riyals and at least three pages".
     *
     * @param  string|array{0: int|null, 1: int|null}  $where
     * @param  list<array{0: int, 1: int}>  $not  places that do not count
     */
    public static function stands(string $list, Span $here, string|array $where, array $not = []): bool
    {
        $line = $here->line;
        $area = in_array($where, ['clause', 'before'], true) ? $here->clause() : $here->sentence(PHP_INT_MAX);
        foreach (self::free($list, $line) as [$from, $to]) {
            if (! $area->holds($from, $to) || self::isInside($from, $to, $not)) {
                continue;
            }
            $stands = match (true) {
                $where === 'sentence' => true,
                $where === 'clause' => ! self::isForNumber($here, $from, $to, 0) && ! ($list === 'rejected' && self::isBelowThis($here, $from)),
                $where === 'before' => $to <= $here->from && ! self::isForNumber($here, $from, $to, PHP_INT_MAX),
                default => ($where[0] !== null && $to <= $here->from && self::words($line, $to, $here->from) <= $where[0])
                    || ($where[1] !== null && $from >= $here->to && self::words($line, $here->to, $from) <= $where[1]),
            };
            if ($stands) {
                return true;
            }
        }

        return false;
    }

    /**
     * "6,800 and I can't go below that", "اس سے نیچے نہیں آ سکتے": what is refused behind the value is another price, a lower or a
     * higher one. The "not" stands right in front of those words or anywhere behind them.
     */
    private static function isBelowThis(Span $here, int $at): bool
    {
        $clause = $here->clause();
        foreach (Words::spans('than_this', $here->line->text, $here->line->lang()) as [$from, $to]) {
            if ($from >= $here->to && $clause->holds($from, $to) && $at >= $here->to && ($at >= $to || self::words($here->line, $at, $from) <= self::BEFORE_THAN)) {
                return true;
            }
        }

        return false;
    }

    /** Another number than this one is the first behind the phrase, with at most so many words between them. */
    private static function isForNumber(Span $here, int $from, int $to, int $words): bool
    {
        foreach ($here->line->facts() as $fact) {
            if ($fact->start >= $to && in_array($fact->kind, ['amount', 'number', 'percent', 'duration'], true)) {
                return ! $here->touches($fact->start, $fact->end) && ($here->from < $from || $fact->start < $here->from) && self::words($here->line, $to, $fact->start) <= $words;
            }
        }

        return false;
    }

    /**
     * The next thing that is said turns the value down: "5,000 riyals, no thank you.", "5,000 riyals. That is too much."
     * Only a short sentence without a number of its own is about it.
     */
    public static function isTurnedDown(Span $here): bool
    {
        $end = $here->clause()->to;
        $text = $here->line->text;
        foreach (Sentences::parts($text) as [$from, $to]) {
            if ($from >= $end) {
                return self::isRefusal(mb_substr($text, $from, $to - $from, 'UTF-8'), $here->line->lang());
            }
        }

        return false;
    }

    /** "No.", "no thank you", "that is too much", "نہیں بھائی": the words turn down what was said before them. */
    public static function isRefusal(string $text, string $lang): bool
    {
        $line = new Line(ref: '', text: $text, language: $lang);
        $numbers = array_filter($line->facts(), static fn (Fact $fact): bool => in_array($fact->kind, ['amount', 'number', 'percent'], true));
        if ($numbers !== [] || count(Text::tokens($text, $lang)) > self::MAX_REFUSAL || self::free('elsewhere', $line) !== []) {
            return false;
        }
        if (self::free('rejected', $line) !== []) {
            return true;
        }
        $nots = self::nots(new Span($line, 0, mb_strlen($text, 'UTF-8')));
        $start = self::firstWord(new Span($line, 0, mb_strlen($text, 'UTF-8')));

        return array_filter($nots, static fn (array $not): bool => $not[0] === $start) !== [] && self::isOnly(['filler', 'with_yes', 'thanks', 'rejected', 'links'], $text, $lang, $nots);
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
        // "What do you say, 3,000?" asks for a yes; in front of the value and without a pause it only tries: "وش رأيك أعطيك ٣ آلاف".
        if (array_filter(Words::spans('what_you_think', $line->text, $lang), static fn (array $span): bool => $clause->holds($span[0], $span[1]) && $span[1] <= $here->from) !== []) {
            return true;
        }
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
        [$line, $lang] = [$span->line, $span->line->lang()];
        // Found out once: a line can have a thousand places to begin at, and its rest is not cut into words for each.
        $own = $line->once('own words', static fn (): array => self::outside(Text::tokens($line->text, $lang), [...Words::spans('filler', $line->text, $lang), ...Answers::yes($line->text, $lang)]));
        $word = $own[Line::search($own, static fn (Token $token): bool => $token->end > $span->from)] ?? null;

        return $word !== null && $word->start < $span->to ? max($span->from, $word->start) : $span->from;
    }

    /**
     * Phrases of [$list] in the line. One that shares a word with a phrase of `harmless` belongs to that ("I can't do
     * less"), unless it is the longer one ("not less than"); and "ألفين" only ends like "فين".
     *
     * @return list<array{0: int, 1: int}>
     */
    public static function free(string $list, Line $line): array
    {
        return $line->once("free {$list}", static fn (): array => self::findFree($list, $line));
    }

    /** @return list<array{0: int, 1: int}> */
    private static function findFree(string $list, Line $line): array
    {
        $harmless = Words::spans('harmless', $line->text, $line->lang());
        $numbers = array_map(static fn (Fact $fact): array => [$fact->start, $fact->end], array_filter($line->facts(), static fn (Fact $fact): bool => in_array($fact->kind, ['amount', 'number', 'percent'], true)));
        $spans = [...Words::spans($list, $line->text, $line->lang()), ...($list === 'elsewhere' ? Others::spans($line) : []), ...($list === 'past' ? Verbs::were($line) : []), ...($list === 'condition' ? Verbs::conditions($line) : [])];

        return array_values(array_filter($spans, static fn (array $span): bool => ! self::isInside($span[0], $span[1], $numbers)
            && array_filter($harmless, static fn (array $free): bool => $span[0] < $free[1] && $span[1] > $free[0] && $span[1] - $span[0] <= $free[1] - $free[0]) === []));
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
                || self::isAnswer($here, $from, $to)
                || (self::word($line, $from, $to) === 'no' && ($from < $here->from || self::isForWhatFollows($here->clause(), $to)))
                || ($from >= $here->to && self::isForSomeNoun($here, $from, $to))
                || ($isCount && $from >= $here->to && self::isNextThing($here, $from))
                || self::isBelowThis($here, $from)
                || self::isPurpose($here, $from, $to);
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

        return array_values(array_filter($line->once('nots', static fn (): array => self::allNots($line)),
            static fn (array $not): bool => $clause->holds($not[0], $not[1]) && ! self::isInside($not[0], $not[1], $free, touching: true)));
    }

    /** @return list<array{0: int, 1: int}> */
    private static function allNots(Line $line): array
    {
        $lang = $line->lang();
        $nots = array_map(static fn (Fact $fact): array => [$fact->start, $fact->end], array_values(array_filter($line->facts(), static fn (Fact $fact): bool => $fact->kind === 'not')));
        foreach (Words::spans('not_words', $line->text, $lang) as $not) {
            if (! self::isInside($not[0], $not[1], $nots, touching: true)) {
                $nots[] = $not;
            }
        }
        // "أول ما نوقع" is "as soon as we sign", and what «غير» says is known by its phrase: "غير الضريبة", "غير شامل".
        $free = Answers::yes($line->text, $lang);
        foreach (['harmless', 'tags', 'no_not', 'un_words'] as $list) {
            array_push($free, ...Words::spans($list, $line->text, $lang));
        }

        return array_values(array_filter($nots, static fn (array $not): bool => ! self::isInside($not[0], $not[1], $free, touching: true)));
    }

    /**
     * "Four instalments so that it isn't too much for you", "عشان ما تثقل عليك", "تاکہ آپ پر بوجھ نہ پڑے": what shall not happen is told
     * behind the value. "عشان" is "because" too, so the verb must be about you or it: "عشان ما نبي" is a refusal.
     */
    private static function isPurpose(Span $here, int $from, int $to): bool
    {
        [$line, $clause] = [$here->line, $here->clause()];
        $lang = $line->lang();
        foreach (Words::spans('so_that', $line->text, $lang) as [$start, $end]) {
            if ($start >= $here->to && $clause->holds($start, $end) && $from >= $start) {
                $next = Text::tokens(mb_substr($line->text, $from, $clause->to - $from, 'UTF-8'), $lang);

                return $lang !== 'ar' || preg_match('/^(?:ما?)?[يت]\p{L}{2}/u', ($to - $from > 3 ? $next[0]->word : $next[1]->word ?? '')) === 1;
            }
        }

        return false;
    }

    /** English and Arabic say the "not" in front of the value it is for, Urdu says it behind: "چار ہزار نہیں، پانچ ہزار". */
    private static function isForAnother(Line $line, int $from, int $to, Span $here): bool
    {
        $not = self::word($line, $from, $to);
        $isBehind = ! Book::for('en')->has('not', $not) && ! Book::for('ar')->has('not', $not);
        foreach ($line->facts() as $value) {
            $isBeside = $isBehind ? $value->end <= $from && self::words($line, $value->end, $from) === 0 : $value->start >= $to && self::words($line, $to, $value->start) === 0;
            // "آدھا کل نہیں ہوگا": the day belongs to the half, and the "not" to both.
            if ($isBeside && $isBehind && in_array($value->kind, ['day', 'weekday'], true) && $value->start >= $here->to && self::words($line, $here->to, $value->start) === 0) {
                return false;
            }
            if ($isBeside && ! in_array($value->kind, ['not', 'per'], true)) {
                return ! $here->touches($value->start, $value->end);
            }
        }

        return false;
    }

    /**
     * "لا يا طويل العمر، السعر خمسة آلاف", "نہیں جناب قیمت پانچ ہزار ہے": a "no" that begins the sentence and is followed by
     * whom it is said to, or by the word "price", answers what was said before.
     */
    private static function isAnswer(Span $here, int $from, int $to): bool
    {
        $line = $here->line;
        $lang = $line->lang();
        $rest = mb_substr($line->text, $to, $here->from - $to, 'UTF-8');

        return $from < $here->from && $from === self::firstWord($here->sentence(PHP_INT_MAX)) && self::isInside($from, $to, Answers::no($line->text, $lang))
            && array_filter(['calls', 'called', 'filler', 'fee'], static fn (string $list): bool => Words::startsWith($list, $rest, $lang)) !== [];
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
            // "The first instalment is 4,000": a part of the money, no time.
            $isTime = ($next !== [] && ! in_array(Book::for($lang)->at('duration', $next, 0)[0] ?? 'installment', ['installment'], true))
                || array_filter($line->facts(), static fn (Fact $fact): bool => $fact->kind === 'duration' && $fact->unit !== 'installment' && $fact->start >= $to && self::words($line, $to, $fact->start) === 0) !== [];
            if ($clause->holds($from, $to) && $isTime) {
                return true;
            }
        }

        return false;
    }

    /** @return array{0: int, 1: int}|null */
    public static function wordBefore(Span $area, int $at): ?array
    {
        return $area->line->between($area->from, $at)[2];
    }

    /** @return array{0: int, 1: int}|null */
    public static function wordAfter(Span $area, int $at): ?array
    {
        return $area->line->between($at, $area->to)[1];
    }

    /** @param  list<array{0: int, 1: int}>  $spans */
    public static function isInside(int $from, int $to, array $spans, bool $touching = false): bool
    {
        foreach ($spans as $span) {
            if ($touching ? $from < $span[1] && $to > $span[0] : $from >= $span[0] && $to <= $span[1]) {
                return true;
            }
        }

        return false;
    }

    /** How many words stand between two places of the line. */
    public static function words(Line $line, int $from, int $to): int
    {
        return $line->between($from, $to)[0];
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

        return self::outside(Text::tokens($text, $lang), $free) === [];
    }

    /**
     * The words that stand in none of [$places]. Each word and each place is looked at once: a line can have a thousand of both.
     *
     * @param  list<Token>  $tokens
     * @param  list<array{0: int, 1: int}>  $places
     * @return list<Token>
     */
    private static function outside(array $tokens, array $places): array
    {
        usort($places, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $next = $reach = 0;
        $outside = [];
        foreach ($tokens as $token) {
            for (; isset($places[$next]) && $places[$next][0] <= $token->start; $next++) {
                $reach = max($reach, $places[$next][1]);
            }
            if ($reach < $token->end) {
                $outside[] = $token;
            }
        }

        return $outside;
    }

    private static function word(Line $line, int $from, int $to): string
    {
        return Text::fold(mb_substr($line->text, $from, $to - $from, 'UTF-8'), $line->lang());
    }
}

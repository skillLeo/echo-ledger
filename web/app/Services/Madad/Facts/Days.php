<?php

declare(strict_types=1);

namespace App\Services\Madad\Facts;

use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\Text;

/**
 * A day or a time counts only when something is to happen then: a word for ready, deliver, start, pay, send or meet stands
 * with it, or what the source calls the topic, or the sentence is nothing but the day (the answer to "when?"). People name
 * days for many other reasons: "I am busy on Thursday", "ten years of experience".
 */
final class Days
{
    /** "Monday, I am travelling", «الاثنين، أنا مسافر»: this is about the one who answers. */
    private const OF_US = '/(?<!\p{L})(?:i|we|my|our|أنا|انا|[إا]حنا|نحن|عندي|عندنا)(?!\p{L})/ui';

    /** «متى فتحتوا المحل؟»: behind "when" a word that ends like "you did" and does not begin like "you do". */
    private const PAST_AR = '/متى\s+(?!ال|[تيناأ])\p{L}+(?:توا|تم|تو|ت)(?!\p{L})/u';

    /** So many lines back the talk was about the same thing. */
    private const LINES = 3;

    /** @param  list<string>  $topicWords  what the source calls the thing it is about */
    public static function counts(Span $here, Fact $fact, array $topicWords): bool
    {
        $line = $here->line;
        $clause = $here->clause();
        if (self::isOfPaper($here) || Nearby::stands('called_off', $here, 'clause', self::afterWhat($here)) || (in_array($fact->kind, ['weekday', 'day'], true) && self::isEach($here))) {
            return false;
        }
        $names = array_filter(Words::places($topicWords, $line->text, $line->lang()), static fn (array $span): bool => $clause->holds($span[0], $span[1]));
        if ($names !== [] || Nearby::stands('happens', $here, 'clause') || Verbs::isAhead($clause, onlyFuture: $fact->kind === 'duration') || self::isOn($here, $fact) || self::isAfterSomething($here, $fact) || self::label($here) !== null) {
            return true;
        }
        $sentence = $here->sentence(PHP_INT_MAX);

        return self::isOnlyDay($clause) && (self::isOnlyDay($sentence) || Nearby::stands('happens', $here, 'sentence'));
    }

    /**
     * "The new prices start from 5 March", "کام پانچ مارچ سے شروع ہوگا": the day something begins is its day. "Waiting since" and a
     * day that is called off are none. When the line before said that it begins, the day alone is enough: "Yes, from 5 March."
     *
     * @param  list<Line>  $before
     */
    public static function begins(Span $here, array $before): bool
    {
        $line = $here->line;
        if (! self::isFrom($here) || self::isNone($here)) {
            return false;
        }
        $clause = $here->clause();
        $last = end($before);
        $froms = array_filter(Words::spans('from_day', $line->text, $line->lang()), static fn (array $span): bool => $clause->holds($span[0], $span[1]) && $span[1] <= $here->from);
        $from = $froms === [] ? $here->from : end($froms)[0];

        return Nearby::stands('begins', $here, 'sentence') || ($last !== false && Words::has('begins', $last->text, $last->lang())
            && Nearby::words($line, $clause->from, $from) <= 1 && self::isOnlyDay(new Span($line, $from, $clause->to), ['from_day', 'from_day_behind']));
    }

    /** "From the sixteenth", "سولہ سے". */
    public static function isFrom(Span $here): bool
    {
        return Nearby::stands('from_day', $here, [1, null]) || Nearby::stands('from_day_behind', $here, [null, 0]);
    }

    /** It is called off, or it is every such day. */
    public static function isNone(Span $here): bool
    {
        return Nearby::stands('called_off', $here, 'clause') || self::isEach($here);
    }

    /**
     * The day of a payment: money is named with it, or it answers what was said about money ("And the balance?" – "Make it 7
     * May."). Every Sunday is no day.
     *
     * @param  list<Line>  $before
     */
    public static function isPaidOn(Span $here, array $before): bool
    {
        if (self::isNone($here)) {
            return false;
        }

        return Nearby::stands('money_day', $here, 'sentence') || (self::isOnlyDay($here->clause(), ['make_it', 'of_the_month', 'every_month']) && self::isAboutMoney($here->line, $before));
    }

    /** «بارہ دن میں کر دیتا ہوں»: in twelve days. */
    public static function isWithin(Span $here): bool
    {
        return in_array($here->line->lang(), ['ur', 'ur-Latn'], true) && preg_match('/^\s*(?:میں|mein|me)(?!\p{L})/ui', mb_substr($here->line->text, $here->to, null, 'UTF-8')) === 1
            && ! array_any(['past', 'has_done', 'elsewhere'], static fn (string $list): bool => Nearby::stands($list, $here, 'sentence'));
    }

    /** The line says a day or how long, and nothing else. */
    public static function isAlone(Line $line): bool
    {
        return self::isOnlyDay(new Span($line, 0, mb_strlen($line->text, 'UTF-8')));
    }

    /** "The binding takes a week", "ہفتہ لگے گا": the words beside it say that this long is needed. */
    public static function lasts(Span $here): bool
    {
        return MoreNumbers::isBehind($here->line, 'takes', $here->from) || MoreNumbers::startsWith($here->line, 'takes_behind', $here->to);
    }

    /** "Let us meet in April. The ninth, around noon.": the sentence before says what happens, this one only when. */
    public static function goesOn(Span $here): bool
    {
        $line = $here->line;
        $start = $here->sentence(PHP_INT_MAX)->from;
        $before = $start === 0 ? null : Nearby::wordBefore(new Span($line, 0, $start), $start);
        if ($before === null || ! self::isOnlyDay($here->clause()) || Nearby::stands('called_off', $here, 'sentence')) {
            return false;
        }
        $last = new Span($line, $before[0], $before[1]);

        return Nearby::stands('happens', $last, 'sentence') && ! Nearby::isDenied($last) && ! $last->isAsked()
            && array_any($line->facts(), static fn (Fact $fact): bool => $last->sentence(PHP_INT_MAX)->holds($fact->start, $fact->end) && in_array($fact->kind, ['month', 'date', 'weekday', 'day'], true));
    }

    /**
     * "When can you deliver it?" – "On the ninth of May.": the other side has just asked for the day, so it is the day of what they asked
     * about. "Can you come on Monday?" – "Monday, I am travelling.": with anything more in the line it can be a no. Behind a "when" a whole
     * date may have more beside it, but nothing about us or that nothing is open. "Sunday is bad. Monday?" asks for one too. "When did you open?" asks for a day that is over.
     *
     * @param  list<Line>  $before
     */
    public static function answers(Span $here, array $before): bool
    {
        [$line, $last] = [$here->line, end($before)];
        if ($last === false || $last->side === null || $line->side === null || $last->side === $line->side || self::isNone($here) || ! self::isOnlyDay($here->clause())
            || ! Nearby::isOnly(['filler', 'with_yes', 'yes_weak', 'thanks'], mb_substr($line->text, 0, $here->clause()->from, 'UTF-8'), $line->lang())) {
            return false;
        }
        [$text, $lang] = [$last->text, $last->lang()];
        $all = new Span($line, 0, mb_strlen($line->text, 'UTF-8'));
        $isAlone = self::isAlone($line);
        $isDate = array_any($line->facts(), static fn (Fact $fact): bool => $here->touches($fact->start, $fact->end) && $fact->kind === 'date');
        $isFree = $isAlone || ($isDate && in_array($line->lang(), ['en', 'ar'], true) && ! Words::has('hesitates', $line->text, $line->lang()) && preg_match(self::OF_US, $line->text) !== 1 && Nearby::nots($all) === [] && ! Words::has('called_off', $line->text, $line->lang()));

        return array_any(Sentences::parts($text), static function (array $part) use ($last, $text, $lang, $isAlone, $isFree): bool {
            $asked = new Span($last, $part[0], $part[1]);
            $isAsked = preg_match('/^\s*[?؟]/u', mb_substr($text, $part[1], null, 'UTF-8')) === 1 || Nearby::asks($asked);
            $isDay = Words::has('asks_when', $asked->text(), $lang) || array_any($last->facts(), static fn (Fact $fact): bool => $asked->holds($fact->start, $fact->end) && in_array($fact->kind, ['date', 'day', 'weekday', 'month'], true));

            return $isAsked && $isDay && ($isAlone || ($isFree && Words::has('asks_when', $asked->text(), $lang))) && ! array_any(['asks_past', 'past', 'has_done'], static fn (string $list): bool => Words::has($list, $asked->text(), $lang)) && preg_match(self::PAST_AR, $asked->text()) !== 1
                && Nearby::free('elsewhere', $last) === [];
        });
    }

    /**
     * The line or one of the last ones speaks of paying.
     *
     * @param  list<Line>  $before
     */
    public static function isAboutMoney(Line $line, array $before): bool
    {
        return array_any([$line, ...array_slice($before, -self::LINES)], static fn (Line $one): bool => array_any(['money_day', 'share', 'pays'], static fn (string $list): bool => Words::has($list, $one->text, $one->lang())));
    }

    /** "The appointment is on 9 April", "ملاقات نو اپریل کو ہے": something is on that day. */
    private static function isOn(Span $here, Fact $fact): bool
    {
        if ($fact->kind === 'duration') {
            return false;
        }
        $clause = $here->clause();
        [$text, $lang] = [$here->line->text, $here->line->lang()];
        $words = [...Words::spans('is_on', $text, $lang)];

        return array_filter($words, static fn (array $span): bool => $clause->holds($span[0], $span[1]) && ($span[1] <= $here->from ? $span[0] > $clause->from && Nearby::words($here->line, $span[1], $here->from) === 0
            : $here->from > $clause->from && Nearby::words($here->line, $here->to, $span[0]) === 0)) !== [];
    }

    /**
     * "After the wedding", "قبل العطلة": the day off is what the time is counted from.
     *
     * @return list<array{0: int, 1: int}>
     */
    private static function afterWhat(Span $here): array
    {
        $line = $here->line;
        $places = [];
        foreach (Words::spans('span_before', $line->text, $line->lang()) as [, $to]) {
            $next = array_slice(Text::tokens(mb_substr($line->text, $to, null, 'UTF-8'), $line->lang()), 0, 2);
            $places[] = [$to, $next === [] ? $to : $to + end($next)->end];
        }

        return $places;
    }

    /** "Two weeks after the wedding", "بعد العرس بأسبوعين", "ایک ہفتے بعد": so long after something is a day. "Ten years of it" is none. */
    private static function isAfterSomething(Span $here, Fact $fact): bool
    {
        if ($fact->kind !== 'duration') {
            return false;
        }
        [$line, $clause] = [$here->line, $here->clause()];
        $lang = $line->lang();
        $isBy = $lang === 'ar' && str_starts_with($fact->text, 'ب') && Words::has('span_before', mb_substr($line->text, $clause->from, $here->from - $clause->from, 'UTF-8'), $lang);

        return $isBy || Words::startsWith('span_after', mb_substr($line->text, $here->to, $clause->to - $here->to, 'UTF-8'), $lang);
    }

    /** The day of the paper itself, on a page: "Date:", "Invoice date:", "Valid until:". It is no day of the project. */
    public static function isOfPaper(Span $here): bool
    {
        $label = self::label($here);

        return $label !== null && Nearby::isOnly(['paper_day', 'filler', 'links', 'day_word', 'around_day'], $label, $here->line->lang());
    }

    /**
     * What a page says in front of the colon before this day: "In the stores: 30 November", "Date of the dinner: Thursday". That
     * happens then. The reader can take the label into the day itself: "تاریخ: 3 دسمبر".
     */
    private static function label(Span $here): ?string
    {
        $isThere = $here->line->written && preg_match('/([^\p{Nd}:|]*):[^:]*$/u', mb_substr($here->line->text, 0, $here->to, 'UTF-8'), $parts) === 1;

        return $isThere && trim($parts[1]) !== '' ? $parts[1] : null;
    }

    /** "Every Thursday" is no day but a habit. */
    private static function isEach(Span $here): bool
    {
        return Nearby::stands('each', $here, [0, null]);
    }

    /** @param  list<string>  $more  lists of more words that say nothing else */
    private static function isOnlyDay(Span $part, array $more = []): bool
    {
        $facts = array_filter($part->line->facts(), static fn (Fact $fact): bool => $part->holds($fact->start, $fact->end));

        return Nearby::isOnly(['around_day', 'filler', 'with_yes', 'yes_weak', 'harmless', 'day_after', 'tags', 'thanks', 'but', 'take_back', 'not_words', ...$more], $part->text(), $part->line->lang(),
            array_map(static fn (Fact $fact): array => [$fact->start - $part->from, $fact->end - $part->from], array_values($facts)));
    }
}

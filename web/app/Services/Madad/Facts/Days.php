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
    /** @param  list<string>  $topicWords  what the source calls the thing it is about */
    public static function counts(Span $here, Fact $fact, array $topicWords): bool
    {
        $line = $here->line;
        $clause = $here->clause();
        if (Nearby::stands('called_off', $here, 'clause', self::afterWhat($here)) || (in_array($fact->kind, ['weekday', 'day'], true) && self::isEach($here))) {
            return false;
        }
        $names = array_filter(Words::places($topicWords, $line->text, $line->lang()), static fn (array $span): bool => $clause->holds($span[0], $span[1]));
        if ($names !== [] || Nearby::stands('happens', $here, 'clause') || Verbs::isAhead($clause, onlyFuture: $fact->kind === 'duration') || self::isOn($here, $fact) || self::isAfterSomething($here, $fact) || self::isLabelled($here)) {
            return true;
        }
        $sentence = $here->sentence(PHP_INT_MAX);

        return self::isOnlyDay($clause) && (self::isOnlyDay($sentence) || Nearby::stands('happens', $here, 'sentence'));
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

    /**
     * "In the stores: 30 November", "Date of the dinner: Thursday" on a page: what stands in front of the colon happens then. The
     * day of the paper itself ("Date:", "Invoice date:", "Valid until:") is none.
     */
    private static function isLabelled(Span $here): bool
    {
        [$line, $lang] = [$here->line, $here->line->lang()];
        $label = mb_strstr(mb_substr($line->text, 0, $here->from, 'UTF-8'), ':', true, 'UTF-8');

        return $line->written && $label !== false && trim($label) !== '' && ! Nearby::isOnly(['paper_day', 'filler', 'links', 'day_word', 'around_day'], $label, $lang);
    }

    /** "Every Thursday" is no day but a habit. */
    private static function isEach(Span $here): bool
    {
        return Nearby::stands('each', $here, [0, null]);
    }

    private static function isOnlyDay(Span $part): bool
    {
        $facts = array_filter($part->line->facts(), static fn (Fact $fact): bool => $part->holds($fact->start, $fact->end));

        return Nearby::isOnly(['around_day', 'filler', 'with_yes', 'yes_weak', 'harmless', 'day_after', 'tags', 'thanks', 'but', 'take_back', 'not_words'], $part->text(), $part->line->lang(),
            array_map(static fn (Fact $fact): array => [$fact->start - $part->from, $fact->end - $part->from], array_values($facts)));
    }
}

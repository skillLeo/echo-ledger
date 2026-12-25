<?php

declare(strict_types=1);

namespace App\Services\Madad\Facts;

use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\Text;

/**
 * Arabic and Urdu build who does it and when into the verb: "هنسلمك" is "we will hand it to you", "pohanchega" "will arrive". No
 * list could hold every verb with every ending, so its form is read. Words that only look like one ("هناك", "نهاية",
 * "بيانات") stand in the list `no_verb`.
 */
final class Verbs
{
    /** "هنسلم", "هبعت", "حنسلم": something that will be done. */
    private const WILL = '/^[وف]?(?:ه\p{L}{3,}|ح[ينت]\p{L}{3,})$/u';

    /**
     * "بنسلم", "بيوصل", "نسلم", "يوصل", "توصل": done now, soon or every day. A noun like "تصميم" has its ي in the fourth place, and
     * "تكلمنا" is over.
     */
    private const DOES = '/^[وف]?(?:ب(?!ال)[اينت]\p{L}{3,}|[ين]\p{L}{3,}|ت(?!\p{L}{2}ي\p{L})\p{L}{3,}(?<!نا))$/u';

    /** "Pohanchega", "karenge", "bhejunga". */
    private const ROMAN_WILL = '/^[a-z]{2,}(?:e?ga|e?gi|e?nge|e?ngi|u?nga|u?ngi)$/';

    /** "Banta hai", "aate hain"; "بنتا ہے". */
    private const HABIT = ['ur' => '/(?:تا|تي)$/u', 'ur-Latn' => '/^[a-z]{2,}t(?:a|i|e|ay)$/'];

    /** "Loge to", "lein to", "کریں گے تو": a verb of what is still to come and "then" are an "if" without the word for it. */
    private const IF = ['ur' => '/(?:گي|گا|ين|و|يي)$/u', 'ur-Latn' => '/(?:[oe]g[ei]|eng[ei]|[eu]n?g[ai]|ein|ayen|aen|ao|iye)$/'];

    /** @param  bool  $onlyFuture  a present may be a habit: "نشتغل من عشر سنين" */
    public static function isAhead(Span $area, bool $onlyFuture): bool
    {
        $line = $area->line;
        $lang = $line->lang();
        $forms = match ($lang) {
            'ar' => $onlyFuture ? [self::WILL] : [self::WILL, self::DOES],
            'ur-Latn' => [self::ROMAN_WILL],
            default => [],
        };
        if ($forms === []) {
            return false;
        }
        $free = [...Words::spans('no_verb', $line->text, $lang), ...array_map(static fn (Fact $fact): array => [$fact->start, $fact->end], $line->facts())];
        foreach (Text::tokens($area->text(), $lang) as $token) {
            // "تجربة", "تكلفة": a word with ة at its end is a noun.
            $isVerb = ! str_ends_with($token->text, 'ة') && array_filter($forms, static fn (string $form): bool => preg_match($form, $token->word) === 1) !== [];
            if ($isVerb && ! Nearby::isInside($area->from + $token->start, $area->from + $token->end, $free)) {
                return true;
            }
        }

        return false;
    }

    /**
     * An Urdu verb behind "included" or "separate" only carries it: "الگ بنے گا", "alag banega", "saath aata hai".
     *
     * @param  array{0: int, 1: int}|null  $next  the word behind it
     */
    public static function carries(string $word, ?array $next, Line $line): bool
    {
        $lang = $line->lang();
        if (! isset(self::HABIT[$lang])) {
            return false;
        }
        if (Nearby::isOnly(['seems'], $word, $lang)) {
            return false;
        }
        $isBefore = static fn (string $list): bool => $next !== null && Nearby::isInside($next[0], $next[1], Words::spans($list, $line->text, $lang));

        return ($lang === 'ur-Latn' && preg_match(self::ROMAN_WILL, $word) === 1) || $isBefore('will_words') || (preg_match(self::HABIT[$lang], $word) === 1 && $isBefore('is_words'));
    }

    /**
     * An "if" that is said without the word for it: "do loge to 1,900", "تین لیں تو", the verb with its "then"; and "pay the year and
     * it drops to 1,800", "ادفع السنة وهتبقى بألف", an order and what comes of it. "Main to", "یہ تو" only lean on the word: they are in
     * `no_verb`.
     *
     * @return list<array{0: int, 1: int}>
     */
    public static function conditions(Line $line): array
    {
        $lang = $line->lang();
        $spans = [];
        $orders = Words::spans('do_first', $line->text, $lang);
        foreach ($orders === [] ? [] : Words::spans('becomes', $line->text, $lang) as [$from, $to]) {
            $sentence = (new Span($line, $from, $to))->sentence(PHP_INT_MAX);
            $first = array_filter($orders, static fn (array $order): bool => $order[0] === Nearby::firstWord($sentence) && $order[1] <= $from);
            array_push($spans, ...array_map(static fn (array $order): array => [$order[0], $to], array_values($first)));
        }
        if (! isset(self::IF[$lang])) {
            return $spans;
        }
        $free = Words::spans('no_verb', $line->text, $lang);
        $last = null;
        foreach (Text::tokens($line->text, $lang) as $word) {
            $isThen = $last !== null && in_array($word->word, ['to', 'tou', 'تو'], true) && preg_match(self::IF[$lang], $last->word) === 1;
            if ($isThen && ! Nearby::isInside($last->start, $last->end, $free)) {
                $spans[] = [$last->start, $word->end];
            }
            $last = $word;
        }

        return $spans;
    }

    /**
     * Roman Urdu writes تھے like the English article: "12,000 lage the". The article never ends a part of a sentence.
     *
     * @return list<array{0: int, 1: int}>
     */
    public static function were(Line $line): array
    {
        if ($line->lang() !== 'ur-Latn') {
            return [];
        }
        $spans = [];
        foreach (Sentences::parts($line->text) as [$from, $to]) {
            $words = Text::tokens(mb_substr($line->text, $from, $to - $from, 'UTF-8'), 'ur-Latn');
            $last = end($words);
            if ($last !== false && count($words) > 1 && $last->word === 'the') {
                $spans[] = [$from + $last->start, $from + $last->end];
            }
        }

        return $spans;
    }
}

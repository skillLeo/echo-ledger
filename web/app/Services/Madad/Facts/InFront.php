<?php

declare(strict_types=1);

namespace App\Services\Madad\Facts;

use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\Text;

/**
 * What stands in front of a piece in its part of the sentence. No list could name everything that leaves open what follows
 * ("I thought", "let me see if", "make", "حسبت", "dekhta hoon"), so it is the other way round: only small words and the
 * name of one thing may stand there ("so we will", "the website comes with", "ویب سائٹ کے ساتھ").
 */
final class InFront
{
    private const SMALL = ['in_front', 'filler', 'links', 'fee', 'any', 'thanks', 'not_words', 'tags', 'calls', 'called'];

    private const QUESTION = ['asks', 'asks_first', 'asks_agreement'];

    /**
     * @param  bool  $asked  it may be a question: "shall we cancel"
     * @param  list<array{0: int, 1: int}>  $free  more places that say nothing against it
     */
    public static function isPlain(Span $here, bool $asked, array $free = []): bool
    {
        $line = $here->line;
        $lang = $line->lang();
        array_push($free, ...Answers::yes($line->text, $lang), ...array_map(static fn (Fact $fact): array => [$fact->start, $fact->end], $line->facts()));
        foreach ([...self::SMALL, ...($asked ? self::QUESTION : [])] as $list) {
            array_push($free, ...Words::spans($list, $line->text, $lang));
        }
        $from = $here->clause()->from;
        foreach (Text::tokens(mb_substr($line->text, $from, $here->from - $from, 'UTF-8'), $lang) as $token) {
            [$start, $end] = [$from + $token->start, $from + $token->end];
            if (! Nearby::isInside($start, $end, $free) && ! self::isThing($here, $start, $end) && ! ($lang === 'ar' && self::hasArticle($token->word))) {
                return false;
            }
        }

        return true;
    }

    /** "The website", "ہماری ایپ", "website ke saath": the small word beside it shows that it names a thing. */
    private static function isThing(Span $here, int $start, int $end): bool
    {
        $line = $here->line;
        $before = Nearby::wordBefore($here->clause(), $start);
        $after = Nearby::wordAfter($here->clause(), $end);

        return ($before !== null && Nearby::isInside($before[0], $before[1], Words::spans('before_thing', $line->text, $line->lang())))
            || ($after !== null && $after[1] <= $here->from && Nearby::isInside($after[0], $after[1], Words::spans('behind_thing', $line->text, $line->lang())));
    }

    /** Arabic writes "the" onto the word: "والاستضافة", "للموقع". */
    public static function hasArticle(string $word): bool
    {
        return preg_match('/^[وف]?(?:ال|لل|بال)/u', $word) === 1;
    }
}

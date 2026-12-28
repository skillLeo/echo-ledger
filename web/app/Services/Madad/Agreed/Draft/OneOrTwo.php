<?php

declare(strict_types=1);

namespace App\Services\Madad\Agreed\Draft;

use App\Services\Madad\KeyFacts\KeyFacts;

/**
 * One and two in words: "once" is not مرتين and "two changes" is not تعديل واحد. The reader of facts leaves these words open, because in a
 * call "one" and دو are often no number. On a page both people must read the same count. Arabic hides a two in the end of a word.
 */
final class OneOrTwo
{
    private const ONE = [
        'en' => '/\b(?<!the )(?<!no )(?<!any )(?<!every )(?<!which )one(?=\s+\p{L})|\b(?:once|single)\b|(?<!\p{Nd})(?<!\p{Nd}[.,:\/])1(?!\p{Nd}|[.,:\/]\p{Nd})/ui',
        'ar' => '/(?<!\p{L})[وبلف]?(?:ال)?(?:واحدة?|وحدة|مرة|[أإا]حد[ىي]?)(?!\p{L})|(?<!\p{Nd})(?<!\p{Nd}[.,:\/])1(?!\p{Nd}|[.,:\/]\p{Nd})/u',
        'ur' => '/(?<!\p{L})(?:ایک|اک)(?!\p{L})|(?<!\p{Nd})(?<!\p{Nd}[.,:\/])1(?!\p{Nd}|[.,:\/]\p{Nd})/u',
    ];

    private const TWO = [
        'en' => '/\b(?:two|twice|both|double|couple)\b|(?<!\p{Nd})(?<!\p{Nd}[.,:\/])2(?!\p{Nd}|[.,:\/]\p{Nd})/ui',
        'ar' => '/(?<!\p{L})[وبلف]?(?:ال)?(?:[اإ]?ثن[ات]?[اي]ن|كلا|كلتا|كلاهما|كليهما|\p{L}{2,}(?<!س)(?:تان|(?<!ا)تين))(?!\p{L})|(?<!\p{Nd})(?<!\p{Nd}[.,:\/])2(?!\p{Nd}|[.,:\/]\p{Nd})/u',
        // At the end دو is "give" too: بھیج دو.
        'ur' => '/(?<!\p{L})(?:دو(?!\s*(?:[.,،۔!؟؛:]|$))|دونوں|دگنا|ڈبل|جوڑا)(?!\p{L})|(?<!\p{Nd})(?<!\p{Nd}[.,:\/])2(?!\p{Nd}|[.,:\/]\p{Nd})/u',
    ];

    /** Two of something, or many (مهندسين, كراتين), or a word that only ends so (ضمان, باكستان). */
    private const PERHAPS_TWO = ['ar' => '/\p{L}{2,}(?:ان|ين)(?!\p{L})/u', 'ur' => '/(?<!\p{L})دو(?!\p{L})/u'];

    /** The other counts that the reader leaves open when they stand alone. All others it knows. */
    private const OPEN = [
        'ar' => [10 => '/(?<!\p{L})[وبلف]?(?:ال)?عشرة?(?!\p{L})/u', 100 => '/(?<!\p{L})[وبلف]?(?:ال)?(?:مئة|مائة|مية|ميه)(?!\p{L})/u', 1000 => '/(?<!\p{L})[وبلف]?(?:ال)?[أا]لف(?!\p{L})/u'],
        'ur' => [9 => '/(?<!\p{L})نو(?!\p{L})/u', 100 => '/(?<!\p{L})سو(?!\p{L})/u'],
    ];

    /** The Arabic "one year" is the word alone, and it stands after a warranty (ضمان) as well. */
    private const ONE_TIME = '/(?<!\p{L})[وبلف]?(?:ساعة|يوم|[أا]سبوع|شهر|سنة|عام)(?:ًا|اً|ا)?(?!\p{L})/u';

    public static function differ(string $first, string $firstLang, string $second, string $secondLang): bool
    {
        [$one, $other] = [self::said($first, $firstLang), self::said($second, $secondLang)];
        if (self::isLost($one, $other, $second, $secondLang) || self::isLost($other, $one, $first, $firstLang)) {
            return true;
        }
        $isSame = static function (array $here, array $there): bool {
            sort($here);
            sort($there);

            return $here === $there;
        };

        // Both have the same counts, but of other things: "one page and two photos".
        return $one !== $other && $isSame($one, $other);
    }

    /**
     * Whether a two of one language is not in the other one, or its one became something that can be two, or another count.
     *
     * @param  list<int|float>  $here
     * @param  list<int|float>  $there
     */
    private static function isLost(array $here, array $there, string $other, string $lang): bool
    {
        $isPerhaps = isset(self::PERHAPS_TWO[$lang]) && preg_match(self::PERHAPS_TWO[$lang], $other) === 1;
        $small = array_intersect($here, [1, 2]);
        if (in_array(2, $here, true) && ! in_array(2, $there, true) && ! $isPerhaps) {
            return true;
        }
        if ($small !== [] && array_intersect($there, [1, 2]) === [] && array_diff($there, $here) !== []) {
            return true; // "One photo" and "نو تصاویر": a word that is often no number is one here.
        }

        return $here !== [] && ! in_array(2, $here, true) && $small !== [] && array_intersect($there, [1, 2]) === [] && $isPerhaps && ! ($lang === 'ar' && preg_match(self::ONE_TIME, $other) === 1);
    }

    /** @return list<int|float> each count in its order. Hours, days and prices are compared as values and stand not here. */
    private static function said(string $text, string $lang): array
    {
        $said = [];
        foreach (array_reverse(KeyFacts::read($text, $lang)) as $fact) {
            $isCount = $fact->kind === 'number' && is_numeric($fact->value);
            if ($fact->start < 0 || ($isCount && in_array((float) $fact->value, [1.0, 2.0], true)) || (! $isCount && ! in_array($fact->kind, ['time', 'weekday', 'date', 'day', 'month', 'percent', 'amount'], true) && ! ($fact->kind === 'duration' && $fact->value > 2))) {
                continue;
            }
            [$before, $is] = [mb_substr($text, 0, $fact->start), mb_substr($text, $fact->start, $fact->end - $fact->start)];
            if ($isCount) {
                $said[strlen($before)] = $fact->value + 0;
            }
            // Its place stays as long as it was, so that the places of the others stay right.
            $text = $before.str_repeat('.', strlen($is)).mb_substr($text, $fact->end);
        }
        foreach ([1 => self::ONE[$lang] ?? self::ONE['en'], 2 => self::TWO[$lang] ?? self::TWO['en']] + (self::OPEN[$lang] ?? []) as $count => $words) {
            preg_match_all($words, $text, $found, PREG_OFFSET_CAPTURE);
            $said += array_fill_keys(array_column($found[0], 1), $count);
        }
        ksort($said);

        return array_values($said);
    }
}

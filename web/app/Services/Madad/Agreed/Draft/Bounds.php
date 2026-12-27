<?php

declare(strict_types=1);

namespace App\Services\Madad\Agreed\Draft;

use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\KeyFacts;

/**
 * Whether a number, an hour or a day is a limit: "until 5 pm" is not "from 5 pm", and "at least 5 changes" is not "5 changes". The
 * reader of facts gives the same 5 for all of them. Where a limit stands in only one of two languages, they do not say the same.
 */
final class Bounds
{
    private const DAYS = ['time', 'weekday', 'date', 'day', 'month'];

    private const NUMBERS = ['number', 'amount', 'percent', 'duration'];

    /** What stands right before an hour or a day; in Urdu right behind it. */
    private const TO = ['en' => '/\b(?:until|till|by|before|up to|to|through|latest)$/ui', 'ar' => '/(?<!\p{L})[وف]?(?:حتى|إلى|الى|لين|لحد|لغاية|قبل|بحلول)$/u', 'ur' => '/^(?:سے\s+(?:پہلے|قبل)|تک|تلک)(?!\p{L})/u'];

    private const FROM = ['en' => '/\b(?:from|since|after|starting|as of)$/ui', 'ar' => '/(?<!\p{L})[وف]?(?:من|منذ|بعد)$/u', 'ur' => '/^(?:سے(?!\s+(?:پہلے|قبل))|کے\s+بعد)(?!\p{L})/u'];

    /** What can stand between the limit and the hour or the day. */
    private const BESIDE = ['en' => '/\s*\b(?:the|on|at|of)?\s*$/ui', 'ar' => '/\s*(?<!\p{L})(?:الساعة|ساعة|يوم|شهر|تاريخ)?\s*$/u', 'ur' => '/^\s*(?:بجے|کے دن|کے روز|تاریخ)?\s*/u'];

    /** "9 am to 11 pm" is both, in whatever words. */
    private const RANGE = '/^\s*(?:to|till|until|through|and|-|–|—|و?إلى|و?الى|حتى|لين|لحد|لغاية|بجے\s+سے|سے|تا)\s*(?:the|الساعة|يوم|صبح|شام|رات|دوپہر)?\s*$/ui';

    /** "Work starts on Sunday" and "کام اتوار سے شروع ہوگا": beside such a word "from" says nothing new, but "after" does. */
    private const STARTS = '/\b(?:start(?:s|ing)?|begin(?:s|ning)?)\b|(?<!\p{L})(?:[وال]{0,3}[يتن]?بد[أاءئ]|(?:شروع|آغاز)(?!\p{L}))/ui';

    private const PLAIN_FROM = ['en' => '/\b(?:from|starting|as of)$/ui', 'ar' => '/(?<!\p{L})[وف]?(?:من|منذ)$/u', 'ur' => '/^سے(?!\p{L})/u'];

    /** Which side of a length of time: "within 30 days", "after 30 days", "2 days before". Right before it, or right behind it. */
    private const LENGTH = [
        'en' => ['within' => ['/\b(?:within|in|inside)(?:\s+the)?(?:\s+(?:next|first))?\s*$/ui', null], 'after' => ['/\bafter\s*$/ui', '/^\s+(?:after|from|later)\b/ui'], 'before' => ['/\bbefore\s*$/ui', '/^\s+(?:before|prior|ahead|earlier)\b/ui']],
        'ar' => ['within' => ['/(?<!\p{L})[وف]?(?:خلال|في غضون|في ظرف|ضمن|في)\s*$/u', null], 'after' => ['/(?<!\p{L})[وف]?بعد(?:\s*|\s+(?:\p{L}+\s+){1,4}بـ?\s*)$/u', null], 'before' => ['/(?<!\p{L})[وف]?قبل(?:\s*|\s+(?:\p{L}+\s+){1,4}بـ?\s*)$/u', null]],
        'ur' => ['within' => [null, '/^\s*(?:کے\s+)?(?:اندر|میں)(?!\p{L})/u'], 'after' => [null, '/^\s*(?:کے\s+)?بعد(?!\p{L})/u'], 'before' => [null, '/^\s*(?:پہلے|قبل)(?!\p{L})/u']],
    ];

    /** Before, after and within, wherever they stand and whatever is counted: "after a week", "before delivery". An Urdu پہلے alone is also "first". */
    private const SIDES = [
        'en' => ['/\b(?:before|prior to|ahead of)\b/ui', '/\bafter\b(?!\s+that\b)|\bnot\s+later\b(?!\s+than)|\b(?:hour|day|week|month|year)s?\s+later\b/ui', '/\b(?:within|during|inside of)\b|\bin\s+(?:the\s+next\s+)?(?:\p{Nd}+|an?|one|two|three|few)\s+(?:hour|day|week|month|year)s?\b/ui'],
        'ar' => ['/(?<!\p{L})[وف]?قبل(?:ها?|هم)?(?!\p{L})/u', '/(?<!\p{L})(?<!عن )[وف]?بعد(?:ها?|هم)?(?!\p{L})(?!\s+ذلك)/u', '/(?<!\p{L})[وف]?(?:خلال|غضون|ظرف|ضمن|أثناء)(?!\p{L})|(?<!\p{L})في\s+(?:\p{Nd}+\s+(?:ساع|يوم|[أا]يام|[أا]سبوع|[أا]سابيع|شهر|شهور|[أا]شهر|سن)|(?:ساعة|[أا]سبوع|شهر|سنة|يومين|ساعتين|[أا]سبوعين|شهرين|سنتين)(?!\p{L}))/u'],
        'ur' => ['/(?<!\p{L})(?:سے|دن|گھنٹے|ہفتے|ہفتہ|مہینے|مہینہ|ماہ|سال)\s+(?:پہلے|قبل)(?!\p{L})|(?<!\p{L})پہلے\s+اور\s+بعد(?!\p{L})/u', '/(?<!\p{L})(?<!اس کے )بعد(?!\p{L})/u', '/(?<!\p{L})(?:اندر|دوران)(?!\p{L})|(?<!\p{L})(?:\p{Nd}+|ایک|دو|تین)\s+(?:گھنٹ|دن|ہفت|مہین|ماہ|سال)\p{L}*\s+میں(?!\p{L})(?!\s+\p{Nd})/u'],
    ];

    private const LEAST = ['en' => '/\b(?:at least|minimum|min|more than|over(?=\s*\p{Nd})|or more|(?:start(?:s|ing)?|from) (?:from|at)(?=\s*(?:\p{L}+\s*)?\p{Nd}))(?!\p{L})/ui',
        'ar' => '/(?<!\p{L})(?:(?:على|ع)\s*ال[أا]قل|[أا]قل شيء?|(?:[كب]|ال)?حد\s*(?:ال)?[أا]دنى|الحد الأدنى|[أا]كثر من|فوق(?=\s*\p{Nd})|[أا]و [أا]كثر|و[أا]كثر|[وال]{0,3}[يتن]?بد[أاءئ]\p{M}*ا?\s+من(?=\s*\p{Nd}))(?!\p{L})/u',
        'ur' => '/(?<!\p{L})(?:کم از کم|کم سے کم|(?<!زیادہ )سے (?:زیادہ|زائد)|یا (?:اس سے )?زیادہ|\p{Nd}+\s+(?:\p{L}+\s+)?سے\s+شروع)(?!\p{L})/u'];

    private const MOST = ['en' => '/\b(?:at most|maximum|max|(?:up to|until|till)(?=\s*\p{Nd})|less than|(?:under|below)(?=\s*\p{Nd}))\b/ui',
        'ar' => '/(?<!\p{L})(?:(?:على|ع)\s*ال[أا]كثر|[أا]كثر شيء?|(?:[كب]|ال)?حد\s*(?:ال)?[أا]قصى|الحد الأقصى|[أا]قل من|(?:حتى|لين|لحد|لغاية|دون|تحت)(?=\s*\p{Nd}))(?!\p{L})/u',
        'ur' => '/(?<!\p{L})(?:زیادہ سے زیادہ|سے کم(?! کم)|\p{Nd}+\s+(?:\p{L}+\s+)?تک)(?!\p{L})/u'];

    /** Whether two texts set other limits. Where they do not have the same numbers and days for the reader, it says so itself. */
    public static function differ(string $first, string $firstLang, string $second, string $secondLang): bool
    {
        [$sides, $others] = [self::sides($first, $firstLang), self::sides($second, $secondLang)];
        [$one, $other] = [self::facts($first, $firstLang), self::facts($second, $secondLang)];
        $isStart = preg_match(self::STARTS, $first."\n".$second) === 1;
        [$bounds, $itsBounds] = [self::of($one, $first, $firstLang, $isStart), self::of($other, $second, $secondLang, $isStart)];
        // "By 5 pm" is "قبل الساعة 5" too: both set the same end.
        $isEnd = $bounds === $itsBounds && in_array('most', $bounds, true) && ! self::isBefore($first, $firstLang) && ! self::isBefore($second, $secondLang);

        return $sides[1] !== $others[1] || $sides[2] !== $others[2] || ($sides[0] !== $others[0] && ! $isEnd) || (count($one) === count($other) && $bounds !== $itsBounds);
    }

    /** Whether it says before of something else than its hours and days. */
    private static function isBefore(string $text, string $lang): bool
    {
        [$to, $beside] = [self::TO[$lang] ?? self::TO['en'], self::BESIDE[$lang] ?? self::BESIDE['en']];
        $cut = static fn (string $part): string => (string) preg_replace($to, ' ', (string) preg_replace($beside, '', $part, 1), 1);
        foreach (array_reverse(self::facts($text, $lang)) as $fact) {
            if (in_array($fact->kind, self::DAYS, true)) {
                [$before, $behind] = [mb_substr($text, 0, $fact->start), mb_substr($text, $fact->end)];
                $text = $lang === 'ur' ? $before.' … '.$cut($behind) : $cut($before).' … '.$behind;
            }
        }

        return self::sides($text, $lang)[0];
    }

    /** @return list<bool> whether a text says before, after and within */
    private static function sides(string $text, string $lang): array
    {
        return array_map(static fn (string $words): bool => preg_match($words, $text) === 1, self::SIDES[$lang] ?? self::SIDES['en']);
    }

    /** @return list<Fact> */
    private static function facts(string $text, string $lang): array
    {
        return array_values(array_filter(KeyFacts::read($text, $lang), static fn (Fact $fact): bool => in_array($fact->kind, [...self::DAYS, ...self::NUMBERS], true) && ! $fact->soft));
    }

    /**
     * @param  list<Fact>  $facts
     * @return list<string> least or most for each limit, and the side of each length of time
     */
    private static function of(array $facts, string $text, string $lang, bool $isStart): array
    {
        $alone = self::withoutRanges($facts, $text);
        $days = array_values(array_filter($alone, static fn (Fact $fact): bool => in_array($fact->kind, self::DAYS, true)));
        $bounds = array_filter(array_map(static fn (Fact $fact): ?string => self::ofDay($fact, $text, $lang, $isStart), $days));
        $lengths = array_filter($alone, static fn (Fact $fact): bool => $fact->kind === 'duration');
        $bounds = [...$bounds, ...array_filter(array_map(static fn (Fact $fact): ?string => self::ofLength($fact, $text, $lang), $lengths))];
        if (count($alone) > count($days)) {
            // Hours, days and ranges are looked at already: "until 5 pm" is no "up to 5".
            $over = array_filter($facts, static fn (Fact $fact): bool => in_array($fact, $days, true) || ! in_array($fact, $alone, true));
            $rest = array_reduce(array_reverse($over), static fn (string $rest, Fact $fact): string => mb_substr($rest, 0, $fact->start).'…'.mb_substr($rest, $fact->end), $text);
            foreach (['least' => self::LEAST, 'most' => self::MOST] as $bound => $words) {
                $bounds = preg_match($words[$lang] ?? $words['en'], $rest) === 1 ? [...$bounds, $bound] : $bounds;
            }
        }
        sort($bounds);

        return $bounds;
    }

    private static function ofDay(Fact $fact, string $text, string $lang, bool $isStart): ?string
    {
        [$before, $behind] = [mb_substr($text, 0, $fact->start), mb_substr($text, $fact->end)];
        $beside = (string) preg_replace(self::BESIDE[$lang] ?? self::BESIDE['en'], '', $lang === 'ur' ? $behind : $before, 1);

        if ($isStart && preg_match(self::PLAIN_FROM[$lang] ?? self::PLAIN_FROM['en'], $beside) === 1) {
            return null;
        }

        return match (1) {
            preg_match(self::TO[$lang] ?? self::TO['en'], $beside) => 'most',
            preg_match(self::FROM[$lang] ?? self::FROM['en'], $beside) => 'least',
            default => null,
        };
    }

    private static function ofLength(Fact $fact, string $text, string $lang): ?string
    {
        // The Arabic "with" of قبل المناسبة بيومين can be a letter of the length itself.
        $before = mb_substr($text, 0, $fact->start).($lang === 'ar' && str_starts_with($fact->text, 'ب') ? 'ب' : '');
        $behind = mb_substr($text, $fact->end);

        return array_find_key(self::LENGTH[$lang] ?? self::LENGTH['en'], static fn (array $words): bool => ($words[0] !== null && preg_match($words[0], $before) === 1) || ($words[1] !== null && preg_match($words[1], $behind) === 1));
    }

    /**
     * @param  list<Fact>  $days
     * @return list<Fact>
     */
    private static function withoutRanges(array $days, string $text): array
    {
        $both = [];
        foreach ($days as $n => $day) {
            $next = $days[$n + 1] ?? null;
            if ($next !== null && $next->start >= $day->end && preg_match(self::RANGE, mb_substr($text, $day->end, $next->start - $day->end)) === 1) {
                $both = [...$both, $n, $n + 1];
            }
        }

        return array_values(array_diff_key($days, array_flip($both)));
    }
}

<?php

declare(strict_types=1);

namespace App\Services\Madad\Agreed\Draft;

use App\Exceptions\ApiError;
use App\Services\Madad\Agreed\PageWords;
use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\KeyFacts;
use App\Services\Madad\KeyFacts\Text;
use App\Services\Madad\Reading\NotRead;
use Closure;

/**
 * The owner changes a line in one language, and the other one is written anew. A day goes out of the words and into the value of
 * the line, where code prints it in both languages. A line that code knows, and another number in the same words, need no model.
 * All else is written by one (OtherWords) and compared by code, twice at most. What still differs is not taken: then only the
 * owner's own words stand, and both people read those.
 *
 * @phpstan-type Typed array<string, mixed>
 * @phpstan-type Was array<string, array<string, string>>
 */
final class OwnerWords
{
    public const FIELDS = ['label', 'text', 'words'];

    /** As Checking\Press takes them. */
    private const LETTERS = 300;

    /** What stands in front of a day and goes with it: "on Friday", "يوم الجمعة". Behind it: "جمعے کو". */
    private const IN_FRONT = '/(?:(?<!\p{L})(?:on|this|coming|في|يوم|بتاريخ)\s+)+$/ui';

    private const BEHIND = '/^\s*(?:کے دن|کے روز|کو)(?!\p{L})/u';

    /** Behind "on Friday" the thought ends, or an hour comes. In "on Friday evening" and "Friday's list" the day belongs to the next word. */
    private const ENDS = '/^\s*(?:$|[.,;:،؛۔]|at\s|الساعة\s)/ui';

    public function __construct(private readonly OtherWords $writer) {}

    /**
     * What was typed, with the day beside the words: "Send the photos on Friday" becomes the day of the line, which code prints in both
     * languages. Null: it can be more than one day, or the words name another day than the line, and nobody guesses.
     *
     * @param  Typed  $typed
     * @param  Was  $was
     * @param  string|null  $date  the day of the line until now
     * @param  non-empty-list<string>  $since  the day of the call, and the one on which this was typed: "Friday" must be the same one from both
     * @return Typed|null
     */
    public static function withDay(array $typed, array $was, ?string $date, array $since): ?array
    {
        $new = is_string($typed['date'] ?? null) ? $typed['date'] : (string) $date;
        $picked = $new !== '' && $new !== $date ? $new : null;
        foreach (self::changed($typed, $was) as $field => $in) {
            foreach ($in as $lang => $text) {
                $days = self::days($text, $lang);
                $from = array_map(static fn (string $day): array => PossibleDays::of($text, $lang, $day), $since);
                // "Sunday to Thursday", "before Friday" and "every Friday" are no day of the calendar: they stay, or the page refuses them.
                if ($days === [] || in_array([], $from, true) || count(array_filter($days, static fn (Fact $fact): bool => $fact->kind === 'weekday')) > 1) {
                    continue;
                }
                $all = array_values(array_unique(array_merge(...$from)));
                $left = self::withoutDay($text, $lang, $days);
                $is = $picked ?? ($left === null ? $new : (count($all) === 1 ? $all[0] : ''));
                if ($left === null && $is === '' && ! array_any($days, static fn (Fact $fact): bool => $fact->kind === 'day')) {
                    continue; // "Black Friday campaign", and the line has no day
                }
                if (! in_array($is, $all, true)) {
                    return null;
                }
                if ($left !== null) {
                    $typed['date'] = $picked = $is;
                    $typed[$field][$lang] = $left === '' ? $was[$field][$lang] ?? '' : $left;
                }
            }
        }

        return $typed;
    }

    /**
     * The words of a line in both languages, where the owner wrote one of them.
     *
     * @param  Typed  $typed
     * @param  Was  $was
     * @param  list<string>  $languages  of the page
     * @param  list<array<string, string>>  $people
     * @param  string|null  $form  HeOrShe, when the owner said it
     * @param  Closure(array{input_tokens: int, output_tokens: int, model: string}, Closure(int): array<string, mixed>): array<string, mixed>|null  $pay  null: no model may be asked
     * @return array<string, array<string, string>> by field, only those whose two languages say the same
     */
    public function inBoth(array $typed, array $was, array $languages, array $people, ?string $form, ?Closure $pay): array
    {
        [$both, $ask] = [[], []];
        foreach (count($languages) === 2 ? self::changed($typed, $was) + self::alone($typed, $was) : [] as $field => $new) {
            $from = array_key_first($new);
            if (count($new) !== 1 || ! in_array($from, $languages, true)) {
                continue;
            }
            $to = $languages[0] === $from ? $languages[1] : $languages[0];
            $text = Said::squeezed($new[$from]);
            $old = $was[$field] ?? [];
            if (count($old) === 1 && is_string($typed[$field][$to] ?? null) && trim($typed[$field][$to]) !== '') {
                continue; // The owner wrote the missing language beside their other words: both are theirs, and Press holds them against each other.
            }
            // One language was put right, and now both say the same: the other one stays as it is.
            if (count($old) === 2 && TwoLanguages::differ($old[$from], $from, $old[$to], $to, $people) !== [] && TwoLanguages::differ($text, $from, $old[$to], $to, $people) === []) {
                $both[$field] = [$from => $text, $to => $old[$to]];

                continue;
            }
            $other = FixedLines::say($text, $from, $to) ?? self::otherNumber($text, $was[$field] ?? [], $from, $to);
            if ($other !== null && TwoLanguages::differ($text, $from, $other, $to, $people) === []) {
                $both[$field] = [$from => $text, $to => $other];
            } elseif (self::mayStand($text)) {
                $ask[$from][$field] = $text;
            }
        }
        foreach ($pay === null ? [] : $ask as $from => $words) {
            $to = $languages[0] === $from ? $languages[1] : $languages[0];
            foreach ($this->written($words, $from, $to, $people, $form, $pay) as $field => $text) {
                $both[$field] = [$from => $words[$field], $to => $text];
            }
        }

        return $both;
    }

    /**
     * @param  non-empty-array<string, string>  $words
     * @param  list<array<string, string>>  $people
     * @return array<string, string> only what says the same
     */
    private function written(array $words, string $from, string $to, array $people, ?string $form, Closure $pay): array
    {
        [$good, $again] = [[], []];
        for ($try = 0; $try < 2 && ($left = array_diff_key($words, $good)) !== []; $try++) {
            try {
                $answer = $this->writer->write($left, $from, $to, $again, $form, $pay);
            } catch (NotRead|ApiError) {
                break; // The owner's own words stand, as they always did.
            }
            foreach ($left as $field => $text) {
                $other = Said::squeezed($answer[$field] ?? '');
                $why = match (true) {
                    $other === '' || ! self::mayStand($other) => ['no words'],
                    ! HeOrShe::fits($other, $to, $form ?? HeOrShe::in($text, $from)) => ['a form that fits only a man or only a woman'],
                    default => TwoLanguages::differ($text, $from, $other, $to, $people),
                };
                $why === [] ? $good[$field] = $other : $again[$field] = $why;
            }
        }

        return $good;
    }

    /**
     * The words that are new, by field and language. What was left as it is, or empty, is none.
     *
     * @param  Typed  $typed
     * @param  Was  $was
     * @return array<string, array<string, string>>
     */
    private static function changed(array $typed, array $was): array
    {
        $new = [];
        foreach (self::FIELDS as $field) {
            foreach (is_array($typed[$field] ?? null) ? $typed[$field] : [] as $lang => $text) {
                if (is_string($text) && in_array($lang, ['en', 'ar', 'ur'], true) && Said::squeezed($text) !== '' && Said::squeezed($text) !== Said::squeezed($was[$field][$lang] ?? '')) {
                    $new[$field][$lang] = $text;
                }
            }
        }

        return $new;
    }

    /**
     * Words that stand in one language only, because nobody could write the other one the last time: saved once more, they get it.
     *
     * @param  Typed  $typed
     * @param  Was  $was
     * @return array<string, array<string, string>>
     */
    private static function alone(array $typed, array $was): array
    {
        $alone = array_filter($was, static fn (array $in, string $field): bool => count($in) === 1 && is_array($typed[$field] ?? null)
            && array_keys(array_filter($typed[$field], static fn (mixed $text): bool => is_string($text) && trim($text) !== '')) === array_keys($in), ARRAY_FILTER_USE_BOTH);

        return array_diff_key($alone, self::changed($typed, $was));
    }

    /** Whether a page takes these words at all: nobody pays for others. */
    private static function mayStand(string $text): bool
    {
        return mb_check_encoding($text, 'UTF-8') && mb_strlen($text) <= self::LETTERS && PageWords::forbidden($text) === [];
    }

    /**
     * "8 pages" became "9 pages": the same words with one other number. In Arabic the word behind it goes by the number, so there
     * only a number of the same kind takes its place: 8 and 9 صفحات, and not 80.
     *
     * @param  array<string, string>  $was
     */
    private static function otherNumber(string $text, array $was, string $from, string $to): ?string
    {
        $old = Said::squeezed($was[$from] ?? '');
        $other = $was[$to] ?? '';
        if ($old === '' || $other === '' || TwoLanguages::differ($old, $from, $other, $to) !== []) {
            return null;
        }
        [$mine, $its] = [self::numbers($text), self::numbers($old)];
        if (count($mine) !== 1 || count($its) !== 1 || str_replace($mine[0], '#', $text) !== str_replace($its[0], '#', $old) || ! ctype_digit($mine[0]) || ! ctype_digit($its[0])) {
            return null;
        }
        $kind = static fn (int $n): int => $to !== 'ar' ? ($n === 1 ? 1 : 2) : ($n < 3 || $n > 99 ? -1 - $n : ($n < 11 ? 1 : 2));
        if ($kind((int) $mine[0]) !== $kind((int) $its[0]) || self::numbers($other) !== [$its[0]]) {
            return null;
        }

        return str_replace($its[0], $mine[0], $other);
    }

    /** @return list<string> */
    private static function numbers(string $text): array
    {
        preg_match_all('/\p{Nd}+(?:[.,:\/٬٫]\p{Nd}+)*/u', $text, $found);

        return $found[0];
    }

    /** @return list<Fact> the words for a day, a weekday, a date or a month */
    private static function days(string $text, string $lang): array
    {
        return array_values(array_filter(KeyFacts::read($text, $lang), static fn (Fact $fact): bool => in_array($fact->kind, ['weekday', 'date', 'day', 'month'], true)));
    }

    /**
     * The text without its day and without the little words that belong to it. Null: the day is a part of something else there.
     *
     * @param  non-empty-list<Fact>  $days
     */
    private static function withoutDay(string $text, string $lang, array $days): ?string
    {
        [$front, $behind] = [mb_substr($text, 0, $days[0]->start), mb_substr($text, $days[count($days) - 1]->end)];
        $isNear = count($days) === 1 && $days[0]->kind === 'day';
        [$before, $after] = [(string) preg_replace(self::IN_FRONT, '', $front), (string) preg_replace(self::BEHIND, '', $behind)];
        $isAlone = trim($before) === '' || preg_match(self::ENDS, $after) === 1;
        $isDay = match (true) {
            $lang === 'ur' => $isNear || $after !== $behind,
            // "اليوم" is "today" and "the day": قائمة اليوم.
            $isNear => $isAlone && ! ($lang === 'ar' && preg_match('/اليوم\s*$/u', $front.mb_substr($text, $days[0]->start, $days[0]->end - $days[0]->start)) === 1),
            default => $before !== $front && $isAlone,
        };
        $left = (string) preg_replace('/^[\s,،;؛:]+|[\s,،;؛:]+$/u', '', (string) preg_replace('/\s+(?=[.,،;؛:!?؟۔])/u', '', Said::squeezed($before.' '.$after)));

        return $isDay && self::days($left, $lang) === [] ? $left : null;
    }
}

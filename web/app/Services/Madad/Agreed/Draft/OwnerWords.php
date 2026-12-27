<?php

declare(strict_types=1);

namespace App\Services\Madad\Agreed\Draft;

use App\Exceptions\ApiError;
use App\Services\Madad\Agreed\PageText;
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

    public function __construct(private readonly OtherWords $writer) {}

    /**
     * What was typed, with the day beside the words: "Send the photos on Friday". Null: it can be more than one day, and nobody guesses.
     *
     * @param  Typed  $typed
     * @param  Was  $was
     * @param  non-empty-list<string>  $since  the day of the call, and the one on which this was typed: "Friday" must be the same one from both
     * @return Typed|null
     */
    public static function withDay(array $typed, array $was, ?string $date, array $since): ?array
    {
        foreach (self::changed($typed, $was) as $field => $new) {
            foreach ($new as $lang => $text) {
                $days = array_values(array_filter(KeyFacts::read($text, $lang), static fn (Fact $fact): bool => in_array($fact->kind, ['weekday', 'date', 'day', 'month'], true)));
                $from = array_map(static fn (string $day): array => PossibleDays::of($text, $lang, $day), $since);
                // "Sunday to Thursday", "before Friday" and "every Friday" are no day of the calendar: they stay, or the page refuses them.
                if ($days === [] || in_array([], $from, true) || count(array_filter($days, static fn (Fact $fact): bool => $fact->kind === 'weekday')) > 1) {
                    continue;
                }
                $all = array_values(array_unique(array_merge(...$from)));
                $typedDay = is_string($typed['date'] ?? null) && $typed['date'] !== '' && $typed['date'] !== $date ? $typed['date'] : null;
                if (count($all) > 1 && $typedDay === null) {
                    return null;
                }
                $left = self::without($text, $days[0]->start, $days[count($days) - 1]->end);
                if (array_any(KeyFacts::read($left, $lang), static fn (Fact $fact): bool => in_array($fact->kind, ['weekday', 'date', 'day', 'month'], true))) {
                    return null;
                }
                $typed['date'] = $typedDay ?? $all[0];
                $typed[$field][$lang] = $left === '' ? $was[$field][$lang] ?? '' : $left;
            }
        }

        return $typed;
    }

    /**
     * What was typed, with the words of the other language where only one was written.
     *
     * @param  Typed  $typed
     * @param  Was  $was
     * @param  list<string>  $languages  of the page
     * @param  list<array<string, string>>  $people
     * @param  Closure(array{input_tokens: int, output_tokens: int, model: string}, Closure(int): array<string, mixed>): array<string, mixed>|null  $pay  null: no model may be asked
     * @return Typed
     */
    public function inBoth(array $typed, array $was, array $languages, array $people, ?string $form, ?Closure $pay): array
    {
        if (count($languages) !== 2) {
            return $typed;
        }
        $ask = [];
        foreach (self::changed($typed, $was) as $field => $new) {
            $from = array_key_first($new);
            if (count($new) !== 1 || ! in_array($from, $languages, true)) {
                continue;
            }
            $to = $languages[0] === $from ? $languages[1] : $languages[0];
            $text = Said::squeezed($new[$from]);
            $other = FixedLines::say($text, $from, $to) ?? self::otherNumber($text, $was[$field] ?? [], $from, $to);
            if ($other !== null && TwoLanguages::differ($text, $from, $other, $to, $people) === []) {
                $typed[$field][$to] = $other;
            } elseif (self::mayStand($text)) {
                $ask[$from][$field] = $text;
            }
        }
        foreach ($pay === null ? [] : $ask as $from => $words) {
            $to = $languages[0] === $from ? $languages[1] : $languages[0];
            foreach ($this->written($words, $from, $to, $people, $form, $pay) as $field => $text) {
                $typed[$field][$to] = $text;
            }
        }

        return $typed;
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

    /** The text without its day and without the little words that belong to it. */
    private static function without(string $text, int $start, int $end): string
    {
        $front = (string) preg_replace(self::IN_FRONT, '', mb_substr($text, 0, $start));
        $behind = (string) preg_replace(self::BEHIND, '', mb_substr($text, $end));

        return trim(Said::squeezed($front.' '.$behind), " \t\n,،;؛:");
    }
}

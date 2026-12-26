<?php

declare(strict_types=1);

namespace App\Services\Madad\Agreed\Draft;

use App\Services\Madad\Agreed\PageMoney;
use App\Services\Madad\Agreed\PageWords;
use App\Services\Madad\Facts\Line;
use App\Services\Madad\Facts\Orders;
use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\KeyFacts;
use App\Services\Madad\KeyFacts\Lists;

/**
 * May this point stand on the page? The words and the value of a point, in one language, are held against the very words of
 * the call. In doubt it may not. Nothing here believes a model: not its quote, not its number, not that the other side said yes.
 *
 * @phpstan-type Value array{money?: int, unit?: string, percent?: int, date?: string, time?: string, ...}
 * @phpstan-type Point array{lang: string, text: string, value?: Value, proof: list<array{0: string, 1: string}>, both_yes?: bool}
 * @phpstan-type Call array{day: string, private?: list<array{0: int, 1: string}>, lines: array<string, array{side: string|null, lang: string, text: string, red?: bool}>}
 */
final class PointGate
{
    /** What the words of a line may not say when nobody said it in the call: numbers of any kind, and days of any kind. */
    private const NUMBERS = ['amount', 'percent', 'number', 'duration', 'time', 'code'];

    private const DAYS = ['date', 'weekday', 'day', 'month', 'event', 'prayer'];

    /**
     * @param  Point  $point
     * @param  Call  $call
     * @return list<Problem> empty: fine
     */
    public static function problems(array $point, array $call): array
    {
        if ($point['proof'] === []) {
            return [Problem::NoProof];
        }
        $lines = $call['lines'];
        $said = [];
        foreach ($point['proof'] as [$ref, $quote]) {
            $line = $lines[$ref] ?? null;
            $text = $line === null ? '' : Said::squeezed($line['text']);
            $quote = Said::squeezed($quote);
            if ($line === null || $quote === '' || ! str_contains($text, $quote)) {
                return [Problem::NoQuote];
            }
            $lang = Said::language($line['text'], $line['lang']);
            $said[] = ['side' => $line['side'], 'quote' => $quote, 'lang' => $lang, 'line' => $text, 'around' => Said::around($text, $quote), 'sentence' => Said::around($text, $quote, sentence: true), 'red' => $line['red'] ?? false,
                'answer' => KeyFacts::answer($quote, $lang), 'facts' => KeyFacts::read($quote, $lang)];
        }
        if (array_any($said, static fn (array $one): bool => Orders::isOne(new Line(ref: '', text: $one['line'], language: $one['lang'])))) {
            return [Problem::Order];
        }
        $text = Said::squeezed($point['text']);
        if ($text === '') {
            return [Problem::NoWords];
        }
        $facts = array_merge(...array_column($said, 'facts'));
        $value = $point['value'] ?? [];
        // A yes has no "not" and no "if" of the point in it: "no problem" is one. What it holds is asked for below.
        $itself = array_values(array_filter($said, static fn (array $one): bool => $one['answer'] !== 'yes')) ?: $said;
        $out = [...self::ofValue($value, $said, $facts, $call), ...self::ofWords($text, $point['lang'], $facts, $itself)];
        if (array_any($said, static fn (array $one): bool => Said::isMaybe($one['sentence'], $one['lang']) || ($one['answer'] === 'yes' && Said::isMaybe($one['line'], $one['lang']))) && ! Said::isMaybe($text, $point['lang'])) {
            $out[] = Problem::Maybe;
        }
        if (isset($value['money']) && array_any($itself, static fn (array $one): bool => Said::isAbout($one['around'], $one['lang']))) {
            $out[] = Problem::About;
        }
        if (array_any($said, static fn (array $one): bool => $one['red'])) {
            $out[] = Problem::Red;
        }
        if (($point['both_yes'] ?? false) && ! array_all(['me', 'them'], static fn (string $side): bool => array_any($said, static fn (array $one): bool => $one['side'] === $side && self::says($one, $value)))) {
            $out[] = Problem::OneSide;
        }

        return array_values(array_unique($out, SORT_REGULAR));
    }

    /**
     * @param  Value  $value
     * @param  list<array<string, mixed>>  $said
     * @param  list<Fact>  $facts
     * @param  Call  $call
     * @return list<Problem>
     */
    private static function ofValue(array $value, array $said, array $facts, array $call): array
    {
        $out = [];
        if (isset($value['money'], $value['unit'])) {
            $hits = array_filter($facts, static fn (Fact $fact): bool => in_array($fact->kind, ['amount', 'number'], true) && self::isMoney($fact, $value['money'], $value['unit']));
            if ($hits === []) {
                $out[] = in_array([$value['money'], $value['unit']], $call['private'] ?? [], true) ? Problem::Private : Problem::NoNumber;
            } elseif (PageMoney::places($value['unit']) === 3 && array_any($hits, static fn (Fact $fact): bool => $fact->also !== []) || (PageMoney::places($value['unit']) === 3 && array_any($said, self::isThousandOrPart(...)))) {
                $out[] = Problem::TwoReadings; // 12.500 dinar
            }
        }
        if (isset($value['percent']) && ! array_any($facts, static fn (Fact $fact): bool => $fact->kind === 'percent' && $fact->value == $value['percent'])
            && ($value['percent'] !== 50 || ! array_any($said, static fn (array $one): bool => Said::has('half', $one['quote'], $one['lang'])))) {
            $out[] = Problem::NoNumber;
        }
        if (isset($value['time']) && ! array_any($facts, static fn (Fact $fact): bool => self::isTime($fact, $value['time']))) {
            $out[] = Problem::NoNumber;
        }
        if (isset($value['date'])) {
            $days = array_values(array_unique(array_merge(...array_map(static fn (array $one): array => PossibleDays::of($one['quote'], $one['lang'], $call['day']), $said))));
            if (! in_array($value['date'], $days, true)) {
                $out[] = Problem::OtherDay;
            } elseif (count($days) > 1) {
                $out[] = Problem::TwoDays;
            }
        }

        return $out;
    }

    /**
     * @param  list<Fact>  $facts  of the quotes
     * @param  list<array<string, mixed>>  $itself  the quotes that are no yes
     * @return list<Problem>
     */
    private static function ofWords(string $text, string $lang, array $facts, array $itself): array
    {
        $out = [];
        $here = KeyFacts::read($text, $lang);
        $isNew = static fn (array $kinds): bool => array_any($here, static fn (Fact $fact): bool => in_array($fact->kind, $kinds, true) && ! array_any($facts, static fn (Fact $other): bool => KeyFacts::same($fact, $other)));
        if ($isNew(self::NUMBERS)) {
            $out[] = Problem::NoNumber;
        }
        if ($isNew(self::DAYS)) {
            $out[] = Problem::NoDay;
        }
        if (PageWords::forbidden($text) !== []) {
            $out[] = Problem::Forbidden;
        }
        foreach ([['around', Said::isNot(...), Problem::LostNot, Problem::NewNot], ['sentence', Said::isIf(...), Problem::LostIf, Problem::NewIf]] as [$part, $says, $lost, $new]) {
            $isSaid = array_any($itself, static fn (array $one): bool => $says($one[$part], $one['lang']));
            if ($isSaid !== $says($text, $lang)) {
                $out[] = $isSaid ? $lost : $new;
            }
        }

        return $out;
    }

    /**
     * Whether one side stands behind the value: a clear yes, or the same value said again. "Yes, but only if …" is neither, also
     * when only its "yes" was copied; the whole line is asked.
     *
     * @param  array<string, mixed>  $one
     * @param  Value  $value
     */
    private static function says(array $one, array $value): bool
    {
        $whole = KeyFacts::answer($one['line'], $one['lang']);
        if (in_array($whole, ['no', 'not yet'], true)) {
            return false;
        }

        return $one['answer'] === 'yes' || (isset($value['money'], $value['unit']) && array_any($one['facts'], static fn (Fact $fact): bool => $fact->kind === 'amount' && self::isMoney($fact, $value['money'], $value['unit'])));
    }

    public static function isMoney(Fact $fact, int $coins, string $unit): bool
    {
        $is = is_int($fact->value) || is_float($fact->value) ? round($fact->value * 10 ** PageMoney::places($unit)) : null;

        return $is !== null && $is === (float) $coins && ($fact->unit === null || $fact->unit === $unit || Lists::all()->sameMoney($fact->unit, $unit));
    }

    private static function isTime(Fact $fact, string $time): bool
    {
        [$hour, $minute] = array_map(intval(...), explode(':', $time));
        $is = $hour * 60 + $minute;

        return in_array($fact->kind, ['time', 'number'], true) && array_any([[$fact->kind, $fact->value], ...$fact->also], static fn (array $one): bool => $one[0] === 'time' && is_numeric($one[1]) && ((int) $one[1] === $is || (int) $one[1] % 720 === $is % 720));
    }

    /** "12.500": twelve and a half, or twelve thousand five hundred. @param array<string, mixed> $one */
    private static function isThousandOrPart(array $one): bool
    {
        return preg_match('/(?<![\d.,])\p{Nd}{1,3}[.٫]\p{Nd}{3}(?!\p{Nd})/u', $one['quote']) === 1;
    }
}

<?php

declare(strict_types=1);

namespace App\Services\Madad;

use App\Exceptions\ApiError;
use App\Services\Madad\Facts\Line;
use App\Services\Madad\Facts\Refusal;
use App\Services\Madad\Facts\Span;
use App\Services\Madad\Facts\ValueGate;
use App\Services\Madad\KeyFacts\Book;
use Illuminate\Support\Carbon;

/**
 * What the person typed under "Fix", read by the same gate that reads a call: one clear value of the fact's own kind, or
 * an error that says what to type. "4,500" in place of "5,000 SAR" is in SAR: it is the same price, only another number.
 * Pure: it saves nothing.
 *
 * @phpstan-import-type FactRow from ProjectFacts
 *
 * @phpstan-type Read array{value: array<string, int|float|string|bool>|null, language: string, reader: string}
 */
final class Correction
{
    private const NUMBER = 'Type one clear number, for example 4,500.';

    private const DAY = 'Type the day with its month, for example 27 December.';

    /**
     * @param  FactRow  $fact  the one that is corrected
     * @return Read
     */
    public static function read(string $text, array $fact): array
    {
        $line = new Line('typed', $text);
        $read = ['value' => null, 'language' => $line->lang(), 'reader' => 'kf-'.Book::data()['version']];
        $isDay = $fact['kind'] === 'date' || $fact['kind'] === 'promise';
        if ($fact['value'] === null && ! $isDay) {
            return $read; // A name, a place, a condition: the words are all there is.
        }
        $old = $fact['value'] ?? [];
        // What is typed is about the fact's own topic, so a word like "included" needs no name beside it.
        $value = ValueGate::find(new Span($line, 0, mb_strlen($text, 'UTF-8')), $fact['kind'], [$text], answered: true, on: $fact['happened_at']);
        $found = $value === Refusal::Bare ? self::bareNumber($line, $old) : ($value instanceof Refusal || $value === null || $value->soft ? null : $value->toArray());
        if ($found !== null && $isDay) {
            $found = self::onItsDay($found, $fact, $old);
        }
        if ($found === null && $fact['value'] === null) {
            return $read; // "Soon" became "next week": still no day that anybody can count from.
        }
        if ($found === null) {
            throw $isDay ? new ApiError(422, 'fix_needs_day', self::DAY) : new ApiError(422, 'fix_needs_value', self::NUMBER);
        }

        return ['value' => self::sameMoney($found, $old)] + $read;
    }

    /**
     * "45" in place of "50 SAR", "40" in place of "50%": too little to be sure of in a call, and clear here when nothing
     * else was typed.
     *
     * @param  array<string, mixed>  $old
     * @return array{kind: string, value: int|float}|null
     */
    private static function bareNumber(Line $line, array $old): ?array
    {
        $facts = $line->facts();
        $only = count($facts) === 1 && $facts[0]->kind === 'number' && $facts[0]->also === [] && trim($line->text) === trim($facts[0]->text);

        return in_array($old['kind'] ?? null, ['amount', 'percent'], true) && $only && (is_int($facts[0]->value) || is_float($facts[0]->value)) ? ['kind' => $old['kind'] === 'percent' ? 'percent' : 'number', 'value' => $facts[0]->value] : null;
    }

    /**
     * A number without its money is in the money of the value it corrects, and "riyals" are the ones that value names.
     *
     * @param  array<string, mixed>  $found
     * @param  array<string, mixed>  $old
     * @return array<string, mixed>
     */
    private static function sameMoney(array $found, array $old): array
    {
        if (($old['kind'] ?? null) !== 'amount' || ! isset($old['unit'])) {
            return $found;
        }
        if ($found['kind'] === 'number') {
            return ['kind' => 'amount', 'value' => $found['value'], 'unit' => $old['unit']] + $found;
        }
        $isWord = $found['kind'] === 'amount' && in_array([$found['unit'] ?? null, $old['unit']], Book::data()['units']['same_currency'], true);

        return $isWord ? ['unit' => $old['unit']] + $found : $found;
    }

    /**
     * A day typed without its year is the first one after the moment it was talked about. A promise keeps it as a real date
     * too (`due`), or it would never be late.
     *
     * @param  array<string, mixed>  $found
     * @param  FactRow  $fact
     * @param  array<string, mixed>  $old
     * @return array<string, mixed>|null null when the words name no such day and one is needed
     */
    private static function onItsDay(array $found, array $fact, array $old): ?array
    {
        $isDate = $found['kind'] === 'date' && preg_match('/^(\d{1,2})-(\d{1,2})$/', (string) $found['value'], $part) === 1;
        if (! $isDate) {
            return $fact['kind'] === 'promise' || ($old['kind'] ?? null) === 'date' ? null : $found;
        }
        $from = ($fact['happened_at'] ?? now())->copy()->startOfDay();
        $years = isset($found['unit']) ? [(int) $found['unit']] : range($from->year, $from->year + 4);
        foreach ($years as $year) {
            if (! checkdate((int) $part[2], (int) $part[1], $year)) {
                continue;
            }
            $day = Carbon::create($year, (int) $part[2], (int) $part[1]);
            if (isset($found['unit']) || $day?->greaterThanOrEqualTo($from) === true) {
                return ['unit' => (string) $year] + $found + ($fact['kind'] === 'promise' ? ['due' => sprintf('%04d-%02d-%02d', $year, $part[2], $part[1])] : []);
            }
        }

        return null;
    }
}

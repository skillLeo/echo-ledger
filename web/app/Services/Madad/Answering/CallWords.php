<?php

declare(strict_types=1);

namespace App\Services\Madad\Answering;

use App\Services\Madad\Agreed\Body;
use App\Services\Madad\Agreed\PageMoney;
use App\Services\Madad\Facts\Line;
use App\Services\Madad\Facts\Lines;
use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\KeyFacts;
use App\Services\Madad\KeyFacts\Lists;
use App\Services\Madad\SaidDay;

/**
 * Where a price, a percent, a day or a time of a page was said in its call. Code looks for the value in the words that were heard
 * and gives them back as they stand there, with their minute: it never says what they were about, and who reads it decides.
 *
 * It says "not sure" where the two readings of a line differ or the hearing was not clear, and how far it looked when a call is
 * too long to be read to its end while somebody waits. For the owner of the page only: nothing of it is ever on the other side.
 *
 * @phpstan-import-type Value from Body
 *
 * @phpstan-type Place array{part: string, quote: string, start_ms: int, sure: bool, lang: string|null}
 * @phpstan-type Heard array{facts: list<Fact>, days: list<string>}
 */
final class CallWords
{
    /** Longer than this nobody waits for a page. */
    private const SECONDS = 3.0;

    private const DAYS = ['date', 'weekday', 'day', 'month', 'event'];

    /** @var list<array{line: Line, first: Heard, second: Heard|null}> the lines that have a value in them */
    private array $lines = [];

    /** Up to which moment of the call it looked; null: to the end. */
    public private(set) ?int $until = null;

    /**
     * @param  array<int, array<string, mixed>>  $segments  of the finished transcript
     * @param  string  $day  the day of the call, where its owner is
     */
    public function __construct(array $segments, private readonly ?string $language, private readonly string $day, private readonly ?string $country, float $seconds = self::SECONDS)
    {
        $end = microtime(true) + $seconds;
        foreach (Lines::ofCall($segments) as $line) {
            if (microtime(true) > $end) {
                $this->until = $line->startMs;
                break;
            }
            $first = $this->read($line->text, $line->language);
            $second = $line->second === null ? null : $this->read($line->second, $line->language);
            if ($first['facts'] !== [] || ($second['facts'] ?? []) !== []) {
                $this->lines[] = ['line' => $line, 'first' => $first, 'second' => $second];
            }
        }
    }

    /**
     * The last place where the first part of [$value] was said; null when it was not found. A price and its day may stand in two
     * lines, and the day of another line is no day of this one: so only one part is looked for, and `part` says which. Beside a
     * percent the amount is only counted from it: the percent is what people say, and the amount is looked for when nobody said it.
     *
     * @param  Value  $value
     * @return Place|null
     */
    public function find(array $value): ?array
    {
        if (isset($value['percent'], $value['money'])) {
            return $this->find(array_diff_key($value, ['money' => 0, 'unit' => 0])) ?? $this->find(array_diff_key($value, ['percent' => 0]));
        }
        $part = array_find(['money', 'percent', 'date', 'time'], static fn (string $part): bool => isset($value[$part]));
        if ($part === null) {
            return null;
        }
        if ($part === 'money') {
            // A number without a coin may be pages or a year. It counts only when no line says the price itself, and is never sure.
            $priced = static fn (?array $heard): ?array => $heard === null ? null : [...$heard, 'facts' => array_values(array_filter($heard['facts'], static fn (Fact $fact): bool => $fact->kind === 'amount'))];
            $place = $this->last($part, $value, array_map(static fn (array $one): array => [...$one, 'first' => $priced($one['first']), 'second' => $priced($one['second'])], $this->lines));

            return $place ?? (($bare = $this->last($part, $value, $this->lines)) === null ? null : [...$bare, 'sure' => false]);
        }

        return $this->last($part, $value, $this->lines);
    }

    /**
     * @param  Value  $value
     * @param  list<array{line: Line, first: Heard, second: Heard|null}>  $lines
     * @return Place|null
     */
    private function last(string $part, array $value, array $lines): ?array
    {
        foreach (array_reverse($lines) as ['line' => $line, 'first' => $heard, 'second' => $second]) {
            $first = self::has($heard, $part, $value);
            $other = $second === null ? null : self::has($second, $part, $value);
            if ($first || $other === true) {
                // One of two readings has it: nobody knows yet, so both the word and the minute say "not sure".
                return ['part' => $part, 'quote' => mb_strimwidth(trim($first ? $line->text : (string) $line->second), 0, 240, '…'), 'start_ms' => $line->startMs,
                    'sure' => $line->clear && $first && $other !== false && ! $this->isUnsure($line, $heard['facts'], $part, $value), 'lang' => $line->language ?? $this->language];
            }
        }

        return null;
    }

    /** @return Heard */
    private function read(string $text, ?string $language): array
    {
        $facts = trim($text) === '' ? [] : KeyFacts::read($text, $language ?? $this->language);

        return ['facts' => $facts, 'days' => $this->days($facts, $text, $language)];
    }

    /**
     * @param  Heard  $heard
     * @param  Value  $value
     */
    private static function has(array $heard, string $part, array $value): bool
    {
        return $part === 'date' ? in_array((string) $value['date'], $heard['days'], true) : array_any($heard['facts'], static fn (Fact $fact): bool => self::is($fact, $part, $value));
    }

    /** @param  Value  $value */
    private static function is(Fact $fact, string $part, array $value): bool
    {
        if ($part === 'money') {
            $coins = 10 ** PageMoney::places((string) $value['unit']);
            $is = static fn (mixed $number): bool => is_numeric($number) && abs((float) $number * $coins - $value['money']) < 0.5;

            // "Four thousand five hundred" without a coin is a price too, "4,500 dollars" is none in riyals.
            return ($fact->kind === 'amount' && Lists::all()->sameMoney($fact->unit, (string) $value['unit']) || $fact->kind === 'number') && ($is($fact->value) || array_any($fact->also, static fn (array $also): bool => $is($also[1])));
        }
        if ($part === 'percent') {
            return $fact->kind === 'percent' && (float) $fact->value === (float) $value['percent'];
        }
        [$hour, $minute] = array_map(intval(...), explode(':', (string) $value['time']));
        $said = (int) $fact->value;

        // "Half past four" may be the one before noon or after it.
        return $fact->kind === 'time' && ($said % 720) === (($hour * 60 + $minute) % 720) && ! ($fact->unit === 'am' && $hour >= 12) && ! ($fact->unit === 'pm' && $hour < 12);
    }

    /**
     * The days that a line names and that can be only one day. It is slow, so each line is asked once and the time for it counts.
     *
     * @param  list<Fact>  $facts
     * @return list<string>
     */
    private function days(array $facts, string $text, ?string $language): array
    {
        $named = array_filter($facts, static fn (Fact $fact): bool => in_array($fact->kind, self::DAYS, true));
        if ($named === []) {
            return [];
        }
        // "Thursday next week" is one day only when it is read together; two days in one line are read alone.
        $said = [SaidDay::when($text, $language ?? $this->language ?? KeyFacts::guessLang($text), $this->day, $this->country)->days()];
        foreach ($named as $fact) {
            if ($fact->kind === 'date' && $fact->twoMeanings === []) {
                $said[] = SaidDay::fact(['kind' => $fact->kind, 'value' => $fact->value, 'unit' => $fact->unit], $this->day, $this->country)->days();
            }
        }

        return array_values(array_unique(array_map(static fn (array $days): string => $days[0][0], array_filter($said, static fn (array $days): bool => count($days) === 1 && $days[0][0] === $days[0][1]))));
    }

    /**
     * @param  list<Fact>  $facts
     * @param  Value  $value
     */
    private function isUnsure(Line $line, array $facts, string $part, array $value): bool
    {
        $words = array_map(static fn (Fact $fact): string => $fact->text, array_filter($facts, static fn (Fact $fact): bool => $part === 'date' ? in_array($fact->kind, self::DAYS, true) : self::is($fact, $part, $value)));

        return array_any($words, static fn (string $words): bool => array_any($line->unsure, static fn (string $unsure): bool => $unsure !== '' && mb_stripos($words, trim($unsure, " \t.,!?؟،")) !== false));
    }
}

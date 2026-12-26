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
 * @phpstan-type Place array{quote: string, start_ms: int, sure: bool, lang: string|null}
 */
final class CallWords
{
    /** Longer than this nobody waits for a page. */
    private const SECONDS = 3.0;

    private const DAYS = ['date', 'weekday', 'day', 'month', 'event'];

    /** @var list<array{line: Line, facts: list<Fact>, second: list<Fact>|null}> the lines that have a value in them */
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
            $facts = $this->read($line->text, $line->language);
            $second = $line->second === null ? null : $this->read($line->second, $line->language);
            if ($facts !== [] || ($second ?? []) !== []) {
                $this->lines[] = ['line' => $line, 'facts' => $facts, 'second' => $second];
            }
        }
    }

    /**
     * The last place where all of [$value] was said; null when it was not found. A price and its day may stand in two lines: then
     * the price counts, because a day alone is said for many things.
     *
     * @param  Value  $value
     * @return Place|null
     */
    public function find(array $value): ?array
    {
        $part = array_find(['money', 'percent', 'date', 'time'], static fn (string $part): bool => isset($value[$part]));
        if ($part === null) {
            return null;
        }
        if ($part === 'money') {
            // A number without a coin may be pages or a year. It counts only when no line says the price itself, and is never sure.
            $priced = static fn (?array $facts): ?array => $facts === null ? null : array_values(array_filter($facts, static fn (Fact $fact): bool => $fact->kind === 'amount'));
            $place = $this->last($part, $value, array_map(static fn (array $one): array => [...$one, 'facts' => $priced($one['facts']), 'second' => $priced($one['second'])], $this->lines));

            return $place ?? (($bare = $this->last($part, $value, $this->lines)) === null ? null : [...$bare, 'sure' => false]);
        }

        return $this->last($part, $value, $this->lines);
    }

    /**
     * @param  Value  $value
     * @param  list<array{line: Line, facts: list<Fact>, second: list<Fact>|null}>  $lines
     * @return Place|null
     */
    private function last(string $part, array $value, array $lines): ?array
    {
        foreach (array_reverse($lines) as ['line' => $line, 'facts' => $facts, 'second' => $second]) {
            $first = $this->has($facts, $part, $value, $line->text, $line->language);
            $other = $second === null ? null : $this->has($second, $part, $value, (string) $line->second, $line->language);
            if ($first || $other === true) {
                // One of two readings has it: nobody knows yet, so both the word and the minute say "not sure".
                return ['quote' => mb_strimwidth(trim($first ? $line->text : (string) $line->second), 0, 240, '…'), 'start_ms' => $line->startMs,
                    'sure' => $line->clear && $first && $other !== false && ! $this->isUnsure($line, $facts, $part, $value), 'lang' => $line->language ?? $this->language];
            }
        }

        return null;
    }

    /** @return list<Fact> */
    private function read(string $text, ?string $language): array
    {
        return trim($text) === '' ? [] : KeyFacts::read($text, $language ?? $this->language);
    }

    /**
     * @param  list<Fact>  $facts
     * @param  Value  $value
     */
    private function has(array $facts, string $part, array $value, string $text, ?string $language): bool
    {
        if ($part === 'date') {
            return $this->hasDay($facts, (string) $value['date'], $text, $language);
        }

        return array_any($facts, fn (Fact $fact): bool => self::is($fact, $part, $value));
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

    /** @param  list<Fact>  $facts */
    private function hasDay(array $facts, string $day, string $text, ?string $language): bool
    {
        $named = array_filter($facts, static fn (Fact $fact): bool => in_array($fact->kind, self::DAYS, true));
        if ($named === []) {
            return false;
        }
        $isIt = static fn (array $days): bool => count($days) === 1 && $days[0] === [$day, $day];

        // "Thursday next week" is one day only when it is read together; two days in one line are read alone.
        return $isIt(SaidDay::when($text, $language ?? $this->language ?? KeyFacts::guessLang($text), $this->day, $this->country)->days())
            || array_any($named, fn (Fact $fact): bool => $fact->kind === 'date' && $fact->twoMeanings === [] && $isIt(SaidDay::fact(['kind' => $fact->kind, 'value' => $fact->value, 'unit' => $fact->unit], $this->day, $this->country)->days()));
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

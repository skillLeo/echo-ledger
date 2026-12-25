<?php

declare(strict_types=1);

namespace App\Services\Madad\Costs;

use App\Services\Madad\KeyFacts\KeyFacts;

/**
 * A made-up call, read for its costs: who spoke when, in which lines something happens that asks a model, and what the
 * person's file says before it. Two forms are read: the ordinary calls of the quality team (one JSON object with `lines`
 * and `file`), and the messages of the call record, one in each line (docs/MADAD_CONTRACT.md).
 *
 * It holds sentences. Nothing of it is ever printed.
 *
 * @phpstan-type Topic array<string, mixed>
 * @phpstan-type Line array{at: int, end: int, me: bool, text: string, number: bool, matters: bool, asks: bool, card: bool, values: array<string, mixed>}
 */
final readonly class TestCall
{
    /** What the checks take for a number (docs/MADAD_CHECKS.md, section 2). */
    private const NUMBERS = ['amount', 'percent', 'number', 'duration', 'date', 'month'];

    private const INCLUDED = ['included', 'for free', 'with it', 'شامل', 'مجانا', 'ساتھ', 'مفت'];

    /** What somebody says about a point that changes its value in the call. */
    private const NEW_VALUE = ['offer', 'agreed', 'correction'];

    /** Words somebody says in a second, with half a second around them, when a line has no end of its own. */
    private const WORDS_A_SECOND = 2;

    /**
     * @param  list<Line>  $lines
     * @param  list<Topic>  $topics  as in the call pack
     */
    private function __construct(public float $seconds, public array $lines, public array $topics) {}

    /** Null when it is no call. */
    public static function read(string $text): ?self
    {
        $whole = json_decode($text, true);

        return is_array($whole) && is_array($whole['lines'] ?? null) ? self::ordinary($whole) : self::messages($text);
    }

    /** @param  array<string, mixed>  $call */
    private static function ordinary(array $call): ?self
    {
        $topics = [];
        foreach ((array) ($call['file']['points'] ?? []) as $point) {
            $name = (string) ($point['topic'] ?? '');
            $proof = [['kind' => 'call', 'said_by' => 'them', 'quote' => (string) ($point['text'] ?? ''), 'at' => '2026-12-01T15:12:00+03:00']];
            $value = ['kind' => 'text', 'value' => $point['value'] ?? null];
            $topics[] = ['id' => (string) ($point['id'] ?? ''), 'kind' => 'price', 'names' => [KeyFacts::guessLang($name) => $name], ...match ($point['state'] ?? '') {
                'agreed' => ['deal' => ['value' => $value, 'at' => '2026-12-01T15:12:00+03:00', 'proof' => $proof]],
                'said' => ['last' => ['value' => $value, 'by' => 'them', 'at' => '2026-12-01T15:12:00+03:00']],
                'not_included' => ['apart' => ['how' => 'not_included', 'proof' => $proof]],
                default => [],
            }];
        }
        $points = array_column($topics, 'id');
        $values = [];
        foreach ((array) ($call['numbers'] ?? []) as $number) {
            if (in_array($number['act'] ?? null, self::NEW_VALUE, true) && in_array($number['for'] ?? null, $points, true)) {
                $values[$number['n']][$number['for']] = $number['said'] ?? null;
            }
        }
        $cards = array_column((array) ($call['right_moments'] ?? []), 'n');
        $said = array_values($call['lines']);
        $lines = [];
        foreach ($said as $i => $line) {
            $text = (string) ($line['text'] ?? '');
            $at = (int) ($line['at_ms'] ?? 0);
            $speaks = 500 + intdiv(count(preg_split('/\s+/u', trim($text)) ?: []) * 1000, self::WORDS_A_SECOND);
            $lines[] = self::line($at, min($at + $speaks, (int) ($said[$i + 1]['at_ms'] ?? PHP_INT_MAX)), ($line['who'] ?? '') === 'me', $text, $topics,
                in_array($line['n'] ?? null, $cards, true), $values[$line['n'] ?? ''] ?? []);
        }

        return $lines === [] ? null : new self($lines[count($lines) - 1]['end'] / 1000, $lines, $topics);
    }

    private static function messages(string $text): ?self
    {
        $lines = $cards = $values = $topics = $said = [];
        $end = 0;
        foreach (explode("\n", $text) as $row) {
            $message = json_decode($row, true);
            $data = is_array($message) ? $message['data'] ?? [] : [];
            $end = max($end, (int) ($message['at_ms'] ?? 0));
            if (is_array($data['line'] ?? null) && ($message['type'] ?? '') === 'line.settled') {
                $said[$data['line']['id'] ?? ''] = $data['line'];
            }
            $why = $data['card']['why']['line_id'] ?? $data['why']['line_id'] ?? null;
            if (is_string($why) && in_array($message['type'], ['check.card', 'say.text'], true)) {
                $cards[$why] = true;
            }
            foreach (($message['type'] ?? '') === 'agreed.changed' ? (array) ($data['items'] ?? []) : [] as $item) {
                $id = $item['topic']['id'] ?? null;
                if (is_string($id)) {
                    $topics[$id] ??= ['id' => $id, 'kind' => 'price', 'names' => (array) ($item['topic']['names'] ?? []), 'deal' => (array) ($item['deal'] ?? [])];
                    $values[(int) $message['at_ms']][$id] = $item['now'] ?? $item['deal']['value'] ?? null;
                }
            }
        }
        $topics = array_values($topics);
        foreach ($said as $id => $line) {
            $from = (int) ($line['end_ms'] ?? 0);
            // What was agreed since the line before it.
            $new = array_filter($values, static fn (int $at): bool => $at <= $from, ARRAY_FILTER_USE_KEY);
            $values = array_diff_key($values, $new);
            $lines[] = self::line((int) ($line['start_ms'] ?? 0), $from, ($line['side'] ?? '') === 'me', (string) ($line['shown']['text'] ?? ''), $topics, isset($cards[$id]), array_merge(...array_values($new)));
        }
        usort($lines, static fn (array $a, array $b): int => $a['at'] <=> $b['at']);

        return $lines === [] ? null : new self($end / 1000, $lines, $topics);
    }

    /**
     * @param  list<Topic>  $topics
     * @param  array<string, mixed>  $values
     * @return Line
     */
    private static function line(int $at, int $end, bool $me, string $text, array $topics, bool $card, array $values): array
    {
        $holds = static fn (string $word): bool => $word !== '' && mb_stripos($text, $word) !== false;
        $names = static fn (array $topic): array => array_filter((array) ($topic['names'] ?? []), 'is_string');
        $about = array_filter($topics, static fn (array $topic): bool => array_filter($names($topic), $holds) !== []);
        $number = array_filter(KeyFacts::read($text), static fn ($fact): bool => in_array($fact->kind, self::NUMBERS, true)) !== [];
        $apart = array_filter($about, static fn (array $topic): bool => isset($topic['apart'])) !== [];

        return ['at' => $at, 'end' => max($at, $end), 'me' => $me, 'text' => $text, 'number' => $number,
            // Which line the first look is asked about (docs/MADAD_CHECKS.md, section 2).
            'matters' => $number || $card || ($about !== [] && array_filter(self::INCLUDED, $holds) !== []) || (! $me && $apart),
            'asks' => ! $me && preg_match('/[?؟]/u', $text) === 1, 'card' => $card, 'values' => $values];
    }
}

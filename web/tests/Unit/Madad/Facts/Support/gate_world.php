<?php

declare(strict_types=1);

use App\Services\Madad\Facts\Found;
use App\Services\Madad\Facts\Line;
use App\Services\Madad\Facts\Passed;

/**
 * Transcript segments out of short lines: "me: …", "them: …", "?: …" when nobody knows who speaks. A line that is an
 * array carries more: start_ms, end_ms, unsure (words the engine was not sure of), uncertain, second (what the second engine heard).
 *
 * @param  list<string|array<int|string, mixed>>  $lines
 * @return list<array<string, mixed>>
 */
function gateSegments(array $lines, ?string $lang = null): array
{
    $segments = [];
    $at = 0;
    foreach ($lines as $line) {
        $more = is_array($line) ? $line : [];
        [$who, $text] = explode(': ', is_array($line) ? $line[0] : $line, 2);
        $start = $more['start_ms'] ?? $at;
        $at = max($at, $start + 4000);
        $segments[] = array_filter([
            'speaker' => ['me' => 'Me', 'them' => 'Client', '?' => 'Speaker'][$who], 'text' => $text, 'start_ms' => $start, 'end_ms' => $more['end_ms'] ?? $start + 3000, 'language' => $lang,
            'words' => array_map(fn (string $word): array => ['text' => $word, 'confidence' => 0.2], $more['unsure'] ?? []),
            'uncertain' => $more['uncertain'] ?? null, 'check' => isset($more['second']) ? ['text' => $more['second']] : null,
        ], fn (mixed $part): bool => $part !== null && $part !== []);
    }

    return $segments;
}

/** What came out, in a few words: "offered amount 300 riyal per month", and why something was thrown away. */
function gateOutcome(Passed $passed): string
{
    $facts = array_map(function (Found $fact): string {
        $value = $fact->value?->toArray() ?? [];

        return trim($fact->status.' '.($value['kind'] ?? 'words').' '.($value['value'] ?? '').(isset($value['unit']) ? " {$value['unit']}" : '').(isset($value['per']) ? " per {$value['per']}" : '')
            .(isset($value['soft']) ? ' soft' : '').(isset($value['tax']) ? " tax {$value['tax']}" : ''));
    }, $passed->facts);

    return implode(' | ', array_filter([...$facts, implode(' ', array_keys($passed->dropped))]));
}

/**
 * Lines of one page, as the reader of documents hands them over.
 *
 * @param  list<string>  $lines
 * @param  list<int|float>|null  $numbers  what a second reader saw on the page
 * @return list<Line>
 */
function gatePage(array $lines, ?array $numbers = null, int $page = 1, bool $clear = true): array
{
    return array_map(fn (string $text, int $n): Line => new Line(ref: "P{$page}:L".($n + 1), text: $text, side: 'them', page: $page, clear: $clear, written: true, numbers: $numbers), $lines, array_keys($lines));
}

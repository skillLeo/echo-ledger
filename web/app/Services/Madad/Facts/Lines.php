<?php

declare(strict_types=1);

namespace App\Services\Madad\Facts;

use App\Services\DoubleCheck;
use App\Stt\Data\Word;

/** A source as the gates read it: its lines, each with who said it, when, and how sure we are of it. */
final class Lines
{
    /**
     * The lines of a finished transcript. Who speaks comes from the label the server gave the line, never from a name.
     *
     * @param  array<int, array<string, mixed>>  $segments
     * @param  string|null  $me  the label that is the person, once they said which one: a recording with one channel
     * @return list<Line>
     */
    public static function ofCall(array $segments, ?string $me = null): array
    {
        $labels = array_unique(array_map(static fn (array $segment): string => (string) ($segment['speaker'] ?? ''), $segments));
        // Of two people the other one is the other side. Of three nobody can say who the deal is made with.
        $isPair = count($labels) === 2 && in_array($me, $labels, true);
        $lines = [];
        foreach ($segments as $index => $segment) {
            $label = (string) ($segment['speaker'] ?? '');
            $text = (string) ($segment['text'] ?? '');
            $words = array_filter((array) ($segment['words'] ?? []), 'is_array');
            $second = $segment[DoubleCheck::SECOND_READING]['text'] ?? $segment['check']['text'] ?? null; // beside a check it is the later one
            $lines[] = new Line(
                ref: 'L'.($index + 1),
                text: $text,
                side: match (true) {
                    $label === 'Me', $me !== null && $label === $me => 'me',
                    $label === 'Client', $isPair => 'them',
                    default => null,
                },
                speaker: $label === '' ? null : $label,
                language: is_string($segment['language'] ?? null) ? $segment['language'] : null,
                index: (int) $index,
                startMs: (int) ($segment['start_ms'] ?? 0),
                endMs: (int) ($segment['end_ms'] ?? 0),
                // A line that a second engine was to hear, and has not, is known from one engine only.
                clear: ! ($segment['uncertain'] ?? false) && ! isset($segment['flag']) && ! isset($segment[DoubleCheck::NOT_HEARD]) && trim($text) !== '',
                unsure: array_values(array_map(static fn (array $word): string => (string) ($word['text'] ?? ''),
                    array_filter($words, static fn (array $word): bool => Word::isUncertain($word['confidence'] ?? null)))),
                second: is_string($second) && trim($second) !== '' ? $second : null,
            );
        }

        return $lines;
    }
}

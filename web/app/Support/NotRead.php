<?php

declare(strict_types=1);

namespace App\Support;

/**
 * What the AI was not given of the calls that its text is about, as the additional field `not_read` of a report or an
 * answer, and the sentence that says it. The field is there only when something was left out: a text that says nothing
 * of it was made from everything.
 *
 * - `ms` of `of_ms`: how much was left out, of how much there was (each call from its first line to its last);
 * - `parts`: the stretches of one call, in their order (the apps and the pages name its minutes); `[]` for several;
 * - `recordings`, `recordings_read`: for several recordings, how many were searched and how many the text is made from;
 * - `older_recordings`: how many were not even searched; `memory_lines`: how many of the project's oldest memory lines
 *   were left out. Each only when there are some;
 * - `more`: true when more of it has to do with the question than one answer has room for.
 *
 * @phpstan-type Part array{from_ms: int, to_ms: int}
 * @phpstan-type Left array{ms: int, of_ms: int, parts: list<Part>, recordings?: int, recordings_read?: int, older_recordings?: int, memory_lines?: int, more?: true}
 */
final class NotRead
{
    /** More stretches than this are told as a sum: nobody reads a list of twelve. */
    private const MOST_PARTS = 4;

    /** The sentences in Roman Urdu, for an answer that is written in it. */
    private const ROMAN_URDU = [
        'Minutes :from to :to were not read.' => 'Minute :from se :to tak nahi parhe gaye.',
        'A part of minute :minute was not read.' => 'Minute :minute ka kuch hissa nahi parha gaya.',
        'Minutes :list were not read.' => 'Ye minute nahi parhe gaye: :list.',
        ':from to :to' => ':from se :to',
        'About :minutes of the :total minutes were not read.' => ':total mein se taqreeban :minutes minute nahi parhe gaye.',
        'This answer is made from :read of :count recordings, about :minutes of :total minutes.' => 'Ye jawab :count mein se :read recordings se bana hai, :total mein se taqreeban :minutes minute.',
        'This answer is made from :read of :count recordings.' => 'Ye jawab :count mein se :read recordings se bana hai.',
        'There is more about this in the recording than one answer could look at.' => 'Recording mein is bare mein aur bhi bahut kuch hai, ek jawab itna nahi dekh saka.',
        'Older recordings that were not searched: :count.' => 'Purani recordings jin mein nahi dhoonda gaya: :count.',
        'Oldest memory lines that were not read: :count.' => 'Memory ki sab se purani lines jo nahi parhi gayin: :count.',
    ];

    /**
     * The stretches of one call between the lines that were read; null when all of them were.
     *
     * @param  list<array{0: int, 1: int}>  $lines  each line's start and end in ms, in the order they were said
     * @param  list<bool>  $read  whether each line was read
     * @return Left|null
     */
    public static function ofLines(array $lines, array $read): ?array
    {
        $parts = [];
        $isOpen = false;
        foreach ($lines as $i => [$from, $to]) {
            if ($read[$i] ?? false) {
                $isOpen = false;

                continue;
            }
            if ($isOpen) {
                $last = count($parts) - 1;
                $parts[$last]['to_ms'] = max($parts[$last]['to_ms'], $to);
            } else {
                $parts[] = ['from_ms' => $from, 'to_ms' => max($from, $to)];
            }
            $isOpen = true;
        }

        return $parts === [] ? null : [
            'ms' => array_sum(array_map(static fn (array $part): int => $part['to_ms'] - $part['from_ms'], $parts)),
            'of_ms' => max(array_column($lines, 1)) - min(array_column($lines, 0)),
            'parts' => $parts,
        ];
    }

    /**
     * [$left] of one call, with the sign that more of it has to do with the question than the answer could look at.
     *
     * @param  Left|null  $left
     * @param  list<array{0: int, 1: int}>  $lines  as in ofLines()
     * @return Left
     */
    public static function withMore(?array $left, array $lines): array
    {
        return [...($left ?? ['ms' => 0, 'of_ms' => max(array_column($lines, 1)) - min(array_column($lines, 0)), 'parts' => []]), 'more' => true];
    }

    /**
     * The same for recordings of which only passages were read, by the times of the passages; null when they were all of it.
     *
     * @param  array<string, array{0: int, 1: int}>  $calls  each recording that was searched: where it begins and ends, in ms
     * @param  array<string, list<array{0: int, 1: int}>>  $passages  the passages read of a recording: where each begins and ends
     * @return Left|null
     */
    public static function ofPassages(array $calls, array $passages): ?array
    {
        $parts = [];
        $all = $left = 0;
        foreach ($calls as $id => [$begins, $ends]) {
            $all += $ends - $begins;
            $at = $begins;
            $read = $passages[$id] ?? [];
            sort($read);
            foreach ([...$read, [$ends, $ends]] as [$from, $to]) {
                if ($from > $at) {
                    $left += $from - $at;
                    $parts[] = ['from_ms' => $at, 'to_ms' => $from];
                }
                $at = max($at, $to);
            }
        }

        return $left === 0 ? null : ['ms' => $left, 'of_ms' => $all] + (count($calls) === 1 ? ['parts' => $parts]
            : ['parts' => [], 'recordings' => count($calls), 'recordings_read' => count(array_intersect_key($passages, $calls))]);
    }

    /**
     * What was left out, in words: in [$language] (`en`, `roman_urdu`), or in the reader's own when it is null.
     *
     * @param  array<string, mixed>  $left  the field `not_read`
     */
    public static function sentence(array $left, ?string $language = null): string
    {
        $say = static fn (string $text, array $values): string => $language === 'roman_urdu'
            ? strtr(self::ROMAN_URDU[$text], array_combine(array_map(static fn (string $key): string => ':'.$key, array_keys($values)), array_map('strval', $values)))
            : __($text, $values, $language);
        $minute = static fn (int $ms): int => intdiv($ms, 60_000);
        $minutes = max(1, (int) round((int) ($left['ms'] ?? 0) / 60_000));
        $total = max($minutes, (int) ceil((int) ($left['of_ms'] ?? 0) / 60_000));
        $parts = array_map(static fn (array $part): array => [$minute((int) $part['from_ms']), $minute((int) $part['to_ms'])], array_values((array) ($left['parts'] ?? [])));
        $out = [];
        if (count($parts) === 1) {
            [$from, $to] = $parts[0];
            $out[] = $from === $to ? $say('A part of minute :minute was not read.', ['minute' => $from]) : $say('Minutes :from to :to were not read.', ['from' => $from, 'to' => $to]);
        } elseif (count($parts) > self::MOST_PARTS) {
            $out[] = $say('About :minutes of the :total minutes were not read.', ['minutes' => $minutes, 'total' => $total]);
        } elseif ($parts !== []) {
            $list = array_map(static fn (array $part): string => $part[0] === $part[1] ? (string) $part[0] : $say(':from to :to', ['from' => $part[0], 'to' => $part[1]]), $parts);
            $out[] = $say('Minutes :list were not read.', ['list' => implode(($language ?? app()->getLocale()) === 'ur' ? '، ' : ', ', $list)]);
        } elseif ((int) ($left['ms'] ?? 0) > 0) {
            $read = ['read' => (int) ($left['recordings_read'] ?? 0), 'count' => (int) ($left['recordings'] ?? 0)];
            $isRead = (int) round(((int) $left['of_ms'] - (int) $left['ms']) / 60_000);
            $out[] = $isRead < 1 ? $say('This answer is made from :read of :count recordings.', $read)
                : $say('This answer is made from :read of :count recordings, about :minutes of :total minutes.', [...$read, 'minutes' => $isRead, 'total' => max($isRead, $total)]);
        }
        if ($left['more'] ?? false) {
            $out[] = $say('There is more about this in the recording than one answer could look at.', []);
        }
        if (($left['older_recordings'] ?? 0) > 0) {
            $out[] = $say('Older recordings that were not searched: :count.', ['count' => (int) $left['older_recordings']]);
        }
        if (($left['memory_lines'] ?? 0) > 0) {
            $out[] = $say('Oldest memory lines that were not read: :count.', ['count' => (int) $left['memory_lines']]);
        }

        return implode(' ', $out);
    }

    /**
     * An answer with that sentence at the end of its text, for whoever shows nothing but the text (the apps that are
     * out); as it is when nothing was left out.
     *
     * @template T of array<string, mixed>
     *
     * @param  T  $answer
     * @return T
     */
    public static function said(array $answer, ?string $language = null): array
    {
        if (is_array($answer['not_read'] ?? null)) {
            $answer['answer'] .= "\n\n".self::sentence($answer['not_read'], $language);
        }

        return $answer;
    }
}

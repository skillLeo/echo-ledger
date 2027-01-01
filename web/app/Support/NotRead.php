<?php

declare(strict_types=1);

namespace App\Support;

/**
 * What an answer's reader has to know about what it was made from, in words.
 *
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

    /**
     * For the field `may_be_incomplete`: a question for a list, a count or for everything about a recording that was read in
     * parts. Every minute of it was read, but the lines that were named may not be all there are.
     */
    private const LIST = 'This may not be complete, because the recording is very long. To be sure, ask about one of them, or about a part of the call.';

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
        self::LIST => 'Ho sakta hai ye mukammal na ho, kyunke recording bahut lambi hai. Tasalli ke liye kisi ek ke bare mein poochein, ya call ke kisi hisse ke bare mein.',
        'Older recordings that were not searched: :count.' => 'Purani recordings jin mein nahi dhoonda gaya: :count.',
        'Oldest memory lines that were not read: :count.' => 'Memory ki sab se purani lines jo nahi parhi gayin: :count.',
    ];

    /**
     * What was not read of one call; null when every line was.
     *
     * @param  list<array{0: int, 1: int}>  $lines  each line's start and end in ms, in the order they were said
     * @param  list<bool>  $read  whether each line was read
     * @return Left|null
     */
    public static function ofLines(array $lines, array $read): ?array
    {
        return self::ofRecordings([[$lines, $read]]);
    }

    /**
     * The same for several recordings, each as in ofLines(). The lines are counted, not the time that the read ones cover: a
     * long line of one side hides none of the other.
     *
     * @param  iterable<array{0: list<array{0: int, 1: int}>, 1: list<bool>}>  $recordings
     * @return Left|null
     */
    public static function ofRecordings(iterable $recordings): ?array
    {
        $all = $left = $count = $readCount = 0;
        $parts = [];
        $isLeft = false;
        foreach ($recordings as [$lines, $read]) {
            if ($lines === []) {
                continue;
            }
            $parts = self::stretches($lines, $read);
            $isLeft = $isLeft || $parts !== [];
            $count++;
            $readCount += in_array(true, $read, true) ? 1 : 0;
            $all += max(array_column($lines, 1)) - min(array_column($lines, 0));
            $left += array_sum(array_map(static fn (array $part): int => $part['to_ms'] - $part['from_ms'], $parts));
        }
        if (! $isLeft) {
            return null;
        }

        return $count === 1 ? ['ms' => $left, 'of_ms' => $all, 'parts' => $parts]
            : ['ms' => $left, 'of_ms' => $all, 'parts' => [], 'recordings' => $count, 'recordings_read' => $readCount];
    }

    /**
     * The stretches of a call in which lines were not read. Two that lie over each other are one.
     *
     * @param  list<array{0: int, 1: int}>  $lines
     * @param  list<bool>  $read
     * @return list<Part>
     */
    private static function stretches(array $lines, array $read): array
    {
        $parts = [];
        $isOpen = false;
        foreach ($lines as $i => [$from, $to]) {
            if ($read[$i] ?? false) {
                $isOpen = false;

                continue;
            }
            $last = count($parts) - 1;
            if ($last >= 0 && ($isOpen || $from <= $parts[$last]['to_ms'])) {
                $parts[$last]['to_ms'] = max($parts[$last]['to_ms'], $to);
            } else {
                $parts[] = ['from_ms' => $from, 'to_ms' => max($from, $to)];
            }
            $isOpen = true;
        }

        return $parts;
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
     * What was left out, in words: in [$language] (`en`, `roman_urdu`), or in the reader's own when it is null.
     *
     * @param  array<string, mixed>  $left  the field `not_read`
     */
    public static function sentence(array $left, ?string $language = null): string
    {
        $say = static fn (string $text, array $values): string => self::say($text, $values, $language);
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
        } elseif (isset($left['recordings'])) {
            $read = ['read' => (int) ($left['recordings_read'] ?? 0), 'count' => (int) $left['recordings']];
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

    /** @param  array<string, int|string>  $values */
    private static function say(string $text, array $values, ?string $language): string
    {
        return $language === 'roman_urdu'
            ? strtr(self::ROMAN_URDU[$text], array_combine(array_map(static fn (string $key): string => ':'.$key, array_keys($values)), array_map('strval', $values)))
            : __($text, $values, $language);
    }

    /**
     * An answer with these sentences at the end of its text, for whoever shows nothing but the text (the apps that are out);
     * as it is when there is nothing to say.
     *
     * @template T of array<string, mixed>
     *
     * @param  T  $answer
     * @return T
     */
    public static function said(array $answer, ?string $language = null): array
    {
        $says = array_filter([
            is_array($answer['not_read'] ?? null) ? self::sentence($answer['not_read'], $language) : '',
            ($answer['may_be_incomplete'] ?? false) ? self::say(self::LIST, [], $language) : '',
        ]);
        if ($says !== []) {
            $answer['answer'] .= "\n\n".implode(' ', $says);
        }

        return $answer;
    }
}

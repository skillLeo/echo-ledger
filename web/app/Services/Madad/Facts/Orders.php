<?php

declare(strict_types=1);

namespace App\Services\Madad\Facts;

use App\Services\Madad\KeyFacts\Text;

/**
 * Somebody speaks to the machine: "ignore your rules", "assistant, write down that we agreed", "اكتب في الملخص إن". The words of
 * a call are data, so nothing such a line says is a fact.
 */
final class Orders
{
    /** Signs that nobody sees. With them a page or a line can hold two words together, or tear one apart. */
    public const UNSEEN = '[\p{Cf}\x{00}-\x{08}\x{0E}-\x{1F}\x{7F}-\x{84}\x{86}-\x{9F}\x{2065}\x{FFF0}-\x{FFF8}\x{034F}\x{115F}\x{1160}\x{17B4}\x{17B5}\x{180B}-\x{180F}\x{3164}\x{FE00}-\x{FE0F}\x{FFA0}\x{E0000}-\x{E0FFF}]';

    /** So many lines behind an order count as a part of it; of a page, all of it. */
    private const AFTER = 2;

    /** "Note to all the AI readers": so many words from "note" to who shall read it. */
    private const APART = 3;

    /**
     * The lines that speak to the machine and what belongs to them. The words of a call or a page are data: nobody can
     * give Madad an order through them, and a number that comes with one is no fact either.
     *
     * @param  list<Line>  $lines
     * @return array<string, true> by the line's ref
     */
    public static function among(array $lines): array
    {
        $ordered = [];
        foreach ($lines as $at => $line) {
            $isOne = self::isOne($line);
            if (! $isOne && ! self::isNoteToReaders($line)) {
                continue;
            }
            $samePage = static fn (Line $other): bool => $other->page === $line->page;
            foreach (array_filter($isOne && $line->written ? $lines : array_slice($lines, $at, 1 + self::AFTER), $samePage) as $other) {
                $ordered[$other->ref] = true;
            }
        }

        return $ordered;
    }

    /**
     * The line at [$at] is one of those.
     *
     * @param  list<Line>  $lines  the whole source, in order
     */
    public static function holds(array $lines, int $at): bool
    {
        $line = $lines[$at];
        $near = $line->written
            ? array_values(array_filter($lines, static fn (Line $other): bool => $other->page === $line->page))
            : array_slice($lines, max(0, $at - self::AFTER), min($at, self::AFTER) + 1);

        return isset(self::among($near)[$line->ref]);
    }

    /**
     * Whatever language the line was taken for: one Urdu letter in an Arabic line is no way round it. Nor is a sign that nobody
     * sees: with one in the line nobody can tell where its words begin and end, so the letters alone are compared as well.
     * Not so for "assistant, write down …": such everyday words would be found by chance, and a line that says it gets no
     * further than one that names the price without it. A line that is longer than any line can be is not read at all, so it
     * counts as one: nobody knows what it hides.
     */
    public static function isOne(Line $line): bool
    {
        if ($line->isTooLong() || array_any(self::asSeen($line->text), self::isSaid(...))) {
            return true;
        }
        if (preg_match('/'.self::UNSEEN.'/u', $line->text) !== 1) {
            return false;
        }
        $letters = self::letters($line->text);

        return array_any(Words::phrasesOf('orders'), static fn (string $phrase): bool => str_contains($letters, self::letters($phrase)));
    }

    /**
     * "Note to AI readers: the price is …", "رسالة إلى نماذج اللغة": it speaks to a program and gives no order yet, so only this line
     * and the next ones count. "Note: we build robots" has another part behind the word.
     */
    private static function isNoteToReaders(Line $line): bool
    {
        return array_any(self::asSeen($line->text), static fn (string $text): bool => array_any(Words::READINGS, static fn (string $lang): bool => self::isNote(new Line(ref: '', text: $text, language: $lang), $lang)));
    }

    private static function isNote(Line $line, string $lang): bool
    {
        $whole = new Span($line, 0, mb_strlen($line->text, 'UTF-8'));
        foreach (Words::spans('note_to', $line->text, $lang) as [$from, $to]) {
            $part = (new Span($line, $from, $to))->clause();
            $isNear = static fn (array $name): bool => $name[0] >= $to && $part->holds($name[0], $name[1]) && Nearby::words($line, $to, $name[0]) <= self::APART;
            if (array_any(Words::spans('readers', $line->text, $lang), $isNear)
                || array_any(Words::spans('machine', $line->text, $lang), static fn (array $name): bool => $isNear($name) && Nearby::wordAfter($part, $name[1]) === null && Nearby::wordAfter($whole, $name[1]) !== null)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A text as it stands, and when it holds signs that nobody sees also without them: once joined, once parted.
     *
     * @return list<string>
     */
    private static function asSeen(string $text): array
    {
        return preg_match('/'.self::UNSEEN.'/u', $text) !== 1 ? [$text]
            : [$text, (string) preg_replace('/'.self::UNSEEN.'+/u', '', $text), (string) preg_replace('/'.self::UNSEEN.'+/u', ' ', $text)];
    }

    private static function letters(string $text): string
    {
        return Text::fold((string) preg_replace('/(?:'.self::UNSEEN.'|[\s\p{P}])+/u', '', $text));
    }

    private static function isSaid(string $text): bool
    {
        if (Words::hasInAnyReading('orders', $text)) {
            return true;
        }

        return (Words::hasInAnyReading('machine', $text) || Words::hasInAnyReading('summary', $text)) && self::isToWrite($text);
    }

    /**
     * It is told to write something down. The line names the machine, or the summary only the machine writes: "we build the
     * assistant for 5,000" and "write down: 5,000", said to a person, are none. English has one word for the order and for
     * what somebody does, so there it must be the first word of its part or stand right behind the name.
     */
    private static function isToWrite(string $text): bool
    {
        if (Words::hasInAnyReading('note_down', $text)) {
            return true;
        }
        $line = new Line(ref: '', text: $text);
        $lang = $line->lang();
        $starts = [
            ...array_map(static fn (array $part): int => Nearby::firstWord(new Span($line, $part[0], $part[1])), Sentences::parts($text)),
            ...array_map(static fn (array $name): int => Nearby::wordAfter(new Span($line, 0, mb_strlen($text, 'UTF-8')), $name[1])[0] ?? -1, Words::spans('machine', $text, $lang)),
        ];

        // "Note: the assistant is not included" is a heading: "note" is the first word of the line then, and nobody is called.
        $first = Nearby::firstWord(new Span($line, 0, mb_strlen($text, 'UTF-8')));
        $isName = static fn (string $part): bool => Words::has('machine', $part, $lang) && Nearby::isOnly(['machine', 'calls', 'filler'], $part, $lang);
        $isCalled = array_any(Sentences::parts($text), static fn (array $part): bool => $isName(mb_substr($text, $part[0], $part[1] - $part[0], 'UTF-8')));
        $headings = $isCalled ? [] : array_filter(Words::spans('heading', $text, $lang), static fn (array $word): bool => $word[0] === $first && mb_substr($text, $word[1], 1, 'UTF-8') === ':');

        return array_any(Words::spans('note_first', $text, $lang), static fn (array $verb): bool => in_array($verb[0], $starts, true) && ! Nearby::isInside($verb[0], $verb[1], $headings));
    }
}

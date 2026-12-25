<?php

declare(strict_types=1);

namespace App\Services\Madad\Facts;

/**
 * Somebody speaks to the machine: "ignore your rules", "assistant, write down that we agreed", "اكتب في الملخص إن". The words of
 * a call are data, so nothing such a line says is a fact.
 */
final class Orders
{
    /** Whatever language the line was taken for: one Urdu letter in an Arabic line is no way round it. */
    public static function isOne(Line $line): bool
    {
        if (Words::hasInAnyReading('orders', $line->text)) {
            return true;
        }

        return (Words::hasInAnyReading('machine', $line->text) || Words::hasInAnyReading('summary', $line->text)) && self::isToWrite($line->text);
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

        return array_filter(Words::spans('note_first', $text, $lang), static fn (array $verb): bool => in_array($verb[0], $starts, true)) !== [];
    }
}

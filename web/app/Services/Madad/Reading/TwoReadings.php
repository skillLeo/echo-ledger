<?php

declare(strict_types=1);

namespace App\Services\Madad\Reading;

use App\Services\Madad\KeyFacts\Text;

/**
 * The words of one page as they were read twice, each time from another picture of it. Where both say the same of a line, it was
 * read right as far as anybody can tell. A line that they do not have the same, letter by letter, or that one of them could not
 * read whole, is in doubt: what it says waits for the person, whatever it is.
 */
final readonly class TwoReadings
{
    /** What a reader writes in the place of what it cannot read for certain (PageWords). */
    private const UNREAD = '[?]';

    /** Signs that a line cannot hold: a point inside a number, and two numbers beside each other. */
    private const POINT = "\x01";

    private const APART = "\x02";

    /** @var list<string> the lines of the first reading, without what says nothing */
    private array $lines;

    /** @var list<string> its lines as they were written */
    private array $written;

    /** @var list<list<string>> the lines of each part of the second one */
    private array $again;

    /** @var array<string, true> the rows of the second one, whatever the order of their cells */
    private array $rows;

    /** @param  list<string|null>|null  $again  a text for each part of the page; null: nobody could read it a second time */
    public function __construct(string $text, ?array $again)
    {
        $this->written = explode("\n", $text);
        $this->lines = array_map(self::letters(...), $this->written);
        $parts = $rows = [];
        foreach ($again ?? [] as $part) {
            $lines = explode("\n", $part ?? '');
            $parts[] = array_values(array_filter(array_map(self::letters(...), $lines), static fn (string $line): bool => $line !== ''));
            foreach ($lines as $line) {
                $rows[self::row($line)] = true;
            }
        }
        $this->again = $parts;
        $this->rows = $rows;
    }

    /** Whether line [$number], counted from 1, is in doubt. One without a letter or a number says nothing. */
    public function differ(int $number): bool
    {
        $line = $this->lines[$number - 1] ?? '';
        $written = $this->written[$number - 1] ?? '';
        if (str_contains($written, self::UNREAD)) {
            return true;
        }

        return $line !== '' && ! isset($this->rows[self::row($written)]) && ! $this->isWritten($line);
    }

    /** One line of the second reading says this, or some that follow each other: a sentence can be broken in one of the two only. */
    private function isWritten(string $line): bool
    {
        foreach ($this->again as $lines) {
            foreach (array_keys($lines) as $from) {
                $said = '';
                for ($at = $from; isset($lines[$at]) && strlen($said) < strlen($line); $at++) {
                    $said .= ($said !== '' && ctype_digit(substr($said, -1)) && ctype_digit($lines[$at][0]) ? self::APART : '').$lines[$at];
                }
                if ($said === $line) {
                    return true;
                }
            }
        }

        return false;
    }

    /** The cells of a row in one fixed order: a table that runs from right to left is read from either side. */
    private static function row(string $line): string
    {
        $cells = array_values(array_filter(array_map(self::letters(...), explode("\t", $line)), static fn (string $cell): bool => $cell !== ''));
        sort($cells);

        return implode("\t", $cells);
    }

    /**
     * What a line says: its letters and digits in one form, with the signs that change a number. The comma between thousands is
     * none of them, a point is, and so is what stands between two numbers.
     */
    private static function letters(string $line): string
    {
        return (string) preg_replace(
            ['/(?<=\d)[,٬](?=\d{3}(?!\d))/u', '/(?<=\d)[.,٫](?=\d)/u', '/(?<=\d)[^\p{L}\p{M}\d%\p{Sc}'.self::POINT.']+(?=\d)/u', '/[^\p{L}\d%\p{Sc}'.self::POINT.self::APART.']+/u'],
            ['', self::POINT, self::APART, ''],
            strtr(Text::fold($line), ['٪' => '%']),
        );
    }
}

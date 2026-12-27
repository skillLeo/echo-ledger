<?php

declare(strict_types=1);

namespace App\Services\Madad\Reading;

use App\Services\Madad\Facts\Line;
use App\Services\Madad\KeyFacts\Fact;

/**
 * Whether the heads of a table still say what the numbers of its next row are. A title, or the heads of another table right under
 * this one, look like any other row: "Work | Days (8 hours each)" under "Item | Price SAR". From the first row on that does not fit
 * its columns, whose heads the numbers have is for the person to look at. No word says that a row fits, only what its cells are.
 */
final class UnderHeads
{
    /** A longer cell is a story, not a value. */
    private const VALUE_LENGTH = 40;

    private const NUMBER = 'number';

    private bool $isBroken = false;

    /** @var array<array-key, string|null> by column: what its head makes of a number ("Price SAR": amount) */
    private readonly array $gives;

    /** @var array<array-key, true> the columns in which a number stood that says nothing of itself */
    private array $numbers = [];

    /** @param  array<array-key, string>  $heads  by column */
    public function __construct(array $heads)
    {
        $this->gives = array_map(self::gives(...), $heads);
    }

    /** Something stood between the heads and the next row. */
    public function break(): void
    {
        $this->isBroken = true;
    }

    /**
     * Goes on to the next row, and says whether its numbers may belong under other heads.
     *
     * @param  array<array-key, string>  $cells  by column
     */
    public function isLoose(array $cells): bool
    {
        if ($this->isBroken) {
            return true;
        }
        $isLoose = $hasValue = false;
        $others = [];
        foreach ($cells as $column => $cell) {
            if (preg_match('/[\p{L}\p{N}]/u', $cell) !== 1) {
                continue;
            }
            $gives = $this->gives[$column] ?? null;
            if (self::isNumber($cell)) {
                $this->numbers[$column] = $hasValue = true;
            } elseif ($gives === null && ! isset($this->numbers[$column])) {
                $others[] = $cell;
            } else {
                $kind = self::kind($cell);
                $hasValue = $hasValue || $kind !== null;
                if (! in_array($kind, [self::NUMBER, $gives ?? 'amount'], true)) {
                    // Words, or days, where the column has prices. Its own number may be none of this column either.
                    $this->isBroken = true;
                    $isLoose = $isLoose || preg_match('/\p{Nd}/u', $cell) === 1;
                }
            }
        }
        // Words in every cell can be heads. The value of a row stands mostly behind its name.
        $this->isBroken = $this->isBroken || (! $hasValue && ! array_any(array_reverse($others), static fn (string $cell): bool => self::kind($cell) !== null));

        return $isLoose;
    }

    /**
     * Whether the row under these heads lets them be heads: under one with a year ("Price 2027") stands a value. "From 1950" over
     * "from 3500" is a price over a price.
     *
     * @param  array<array-key, string>  $heads
     * @param  array<array-key, string>  $cells
     */
    public static function fit(array $heads, array $cells): bool
    {
        return array_all($heads, static fn (string $head, int|string $column): bool => preg_match('/\p{Nd}/u', $head) !== 1
            || preg_match('/[\p{L}\p{N}]/u', $cells[$column] ?? '') !== 1 || self::kind($cells[$column]) !== null);
    }

    /** "750", "1,500", "15/01/2027": a number that says nothing of itself. */
    private static function isNumber(string $cell): bool
    {
        return mb_strlen(trim($cell)) <= self::VALUE_LENGTH && preg_match('/\p{Nd}/u', $cell) === 1 && preg_match('/[\p{L}%٪\p{Sc}]/u', $cell) !== 1;
    }

    /**
     * What a cell is when all of it is one value: "750", "750 SAR a month", "14 days". Null when it has other words too, or no number.
     */
    private static function kind(string $cell): ?string
    {
        static $known = [];
        $cell = trim($cell);
        if (mb_strlen($cell) > self::VALUE_LENGTH || preg_match('/\p{Nd}/u', $cell) !== 1) {
            return null;
        }
        if (self::isNumber($cell)) {
            return self::NUMBER;
        }
        // "500 SAR" and "90 SAR" are the same kind: a list of prices is long, and has few forms.
        $form = (string) preg_replace('/\p{Nd}+/u', '0', $cell);
        if (isset($known[$form])) {
            return $known[$form];
        }
        $kind = self::whole($cell);
        if ($kind !== null) {
            $known = count($known) > 500 ? [] : $known;
            $known[$form] = $kind;
        }

        return $kind;
    }

    private static function whole(string $cell): ?string
    {
        $facts = (new Line(ref: '', text: $cell, written: true))->facts();
        $rest = mb_str_split($cell);
        foreach ($facts as $fact) {
            for ($at = $fact->start; $at < $fact->end; $at++) {
                $rest[$at] = ' ';
            }
        }
        $kinds = array_values(array_filter(array_map(static fn (Fact $fact): string => $fact->kind, $facts), static fn (string $kind): bool => $kind !== 'per'));

        return preg_match('/[\p{L}\p{Nd}]/u', implode('', $rest)) === 1 ? null : array_find($kinds, static fn (string $kind): bool => $kind !== self::NUMBER) ?? $kinds[0] ?? null;
    }

    /** What stands under the head gets its kind from it: "Price SAR: 14" is an amount, "Price: 14" only a number. */
    private static function gives(string $head): ?string
    {
        static $known = [];
        $head = rtrim(trim($head), ':');
        if ($head === '' || mb_strlen($head) > self::VALUE_LENGTH) {
            return null;
        }
        if (count($known) > 500) {
            $known = [];
        }
        if (! array_key_exists($head, $known)) {
            $end = mb_strlen($head) + 4;
            $fact = array_find((new Line(ref: '', text: "{$head}: 14", written: true))->facts(), static fn (Fact $fact): bool => $fact->end === $end);
            $known[$head] = $fact === null || $fact->kind === self::NUMBER ? null : $fact->kind;
        }

        return $known[$head];
    }
}

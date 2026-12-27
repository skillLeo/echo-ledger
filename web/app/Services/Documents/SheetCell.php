<?php

declare(strict_types=1);

namespace App\Services\Documents;

use App\Services\Madad\KeyFacts\Text;

/** One cell of an Excel file that is not empty, as SheetText read it. */
final class SheetCell
{
    public const NUMBER = 'number';

    public const TEXT = 'text';

    /** A day (2027-03-15, 2027-03 where the cell shows no day), a time (16:30), or both. */
    public const DATE = 'date';

    /** TRUE, FALSE, an error of Excel, or a formula nobody has worked out (`?`). */
    public const OTHER = 'other';

    /**
     * @param  string  $at  its place in the sheet: B4
     * @param  string  $text  in one line, as a person sees it: "5,000 SAR", "15%"
     * @param  int|float|string|null  $value  of a number: as it is shown (15 for 15%), a code that begins with 0 as its digits
     * @param  bool  $exact  false when the sheet can show something else than what stands in the cell
     * @param  bool  $hidden  nobody sees it when the file is opened: its sheet, row or column is hidden, or its colour is the paper's
     */
    public function __construct(
        public readonly string $sheet,
        public readonly string $at,
        public readonly string $kind,
        public readonly string $text,
        public readonly int|float|string|null $value = null,
        public readonly bool $exact = true,
        public readonly bool $hidden = false,
    ) {}

    /** Its place in the file, as Excel writes it: Prices!B4, 'Price list'!B4. */
    public function place(): string
    {
        $plain = preg_match('/^[\p{L}_][\p{L}\p{M}\p{N}_]*$/u', $this->sheet) === 1 && preg_match('/^(?:[a-z]{1,3}\d+|r\d*c\d*|r|c)$/i', $this->sheet) !== 1;

        return ($plain ? $this->sheet : "'".str_replace("'", "''", $this->sheet)."'").'!'.$this->at;
    }

    /**
     * Whether the cell shows this value to a person: a number with its sign, a code by its digits, a day as 2027-03-15.
     * Else a fact with it is for the person to check, never taken in silence.
     */
    public function confirms(int|float|string $value): bool
    {
        if (! $this->exact || $this->hidden || $this->kind === self::OTHER) {
            return false;
        }
        if ($this->kind === self::DATE) {
            return $value === $this->text || $value === explode(' ', $this->text)[0];
        }
        $key = Text::key(is_string($value) && ctype_digit($value) ? PageText::value($value) : $value);
        $numbers = $this->kind === self::NUMBER ? [$this->value ?? ''] : PageText::numbers($this->text);

        return in_array($key, array_map(Text::key(...), $numbers), true);
    }
}

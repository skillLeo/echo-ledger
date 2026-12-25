<?php

declare(strict_types=1);

namespace App\Services\Documents;

/** What SheetText found in an Excel file: a state (PopplerTool's or SheetText's), and its cells when that is `ok`. */
final class SheetFile
{
    /** @var array<string, SheetCell> by sheet (in small letters) and place */
    private readonly array $byPlace;

    /** @param list<SheetCell> $cells sheet by sheet, row by row */
    public function __construct(public readonly string $state, public readonly array $cells = [])
    {
        $byPlace = [];
        foreach ($cells as $cell) {
            $byPlace[mb_strtolower($cell->sheet).'!'.$cell->at] = $cell;
        }
        $this->byPlace = $byPlace;
    }

    public function ok(): bool
    {
        return $this->state === PopplerTool::OK;
    }

    /** The cell at a place: Prices!B4, 'Price list'!$B$4. */
    public function cell(string $place): ?SheetCell
    {
        $cut = strrpos($place, '!');
        if ($cut === false) {
            return null;
        }
        $sheet = trim(substr($place, 0, $cut));
        if (strlen($sheet) > 1 && $sheet[0] === "'" && $sheet[-1] === "'") {
            $sheet = str_replace("''", "'", substr($sheet, 1, -1));
        }

        return $this->byPlace[mb_strtolower($sheet).'!'.strtoupper(str_replace('$', '', trim(substr($place, $cut + 1))))] ?? null;
    }

    /** @return list<SheetCell> the cells a person does not see when they open the file */
    public function hidden(): array
    {
        return array_values(array_filter($this->cells, fn (SheetCell $cell): bool => $cell->hidden));
    }

    /**
     * What a person sees, as a file's text is stored: each sheet starts with its mark, a row is a line, each cell with its
     * place before it. Hidden cells are not in it.
     */
    public function text(): string
    {
        $out = [];
        [$sheet, $row] = [null, null];
        foreach ($this->cells as $cell) {
            if ($cell->hidden) {
                continue;
            }
            if ($cell->sheet !== $sheet) {
                $out[] = ($out === [] ? '' : "\n\n").'=== Sheet '.SheetText::line($cell->sheet).' ===';
                [$sheet, $row] = [$cell->sheet, null];
            }
            $at = ltrim($cell->at, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ');
            $out[] = ($at === $row ? "\t" : "\n").$cell->at.': '.$cell->text;
            $row = $at;
        }

        return implode('', $out);
    }
}

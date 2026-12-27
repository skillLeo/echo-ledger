<?php

declare(strict_types=1);

namespace App\Services\Madad\Signing;

use App\Services\Madad\Agreed\Body;
use App\Services\Madad\Agreed\PageLook;
use App\Services\Madad\Agreed\PageMarks;

/**
 * Who an agreement is between. It is a line of its text as every other one, so it is signed too; it is only shown before the others,
 * as on paper (pictures 58, 61 and 67). A page without this line stays as it is. Nobody changes it in a later version (Body).
 *
 * @phpstan-import-type Shown from PageLook
 * @phpstan-import-type Row from PageMarks
 */
final class Between
{
    public const LINE = Body::BETWEEN;

    /** The name of its group. It has no title: the line says itself what it is. */
    public const GROUP = 'between';

    /**
     * @template TLine of Shown|Row
     *
     * @param  list<array{group: string, title: string, lines: list<TLine>}>  $groups  of PageLook or of PageMarks
     * @return list<array{group: string, title: string, lines: list<TLine>}>
     */
    public static function first(array $groups): array
    {
        $first = [];
        $others = [];
        foreach ($groups as $group) {
            $isIt = static fn (array $line): bool => ($line['line']['id'] ?? $line['id'] ?? null) === self::LINE;
            array_push($first, ...array_values(array_filter($group['lines'], $isIt)));
            $lines = array_values(array_filter($group['lines'], static fn (array $line): bool => ! $isIt($line)));
            if ($lines !== []) {
                $others[] = ['lines' => $lines] + $group;
            }
        }

        return $first === [] ? $groups : [['group' => self::GROUP, 'title' => '', 'lines' => $first], ...$others];
    }
}

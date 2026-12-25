<?php

declare(strict_types=1);

namespace App\Services\Deletions;

use Closure;
use Illuminate\Database\Eloquent\Model;

/**
 * What a line of the list asks of a restored copy: whether the row it names is as it was before ([$due]), and the app's own
 * way to do it again ([$do]).
 */
final readonly class DeletedStep
{
    /**
     * @param  string  $label  what it does, as the command counts it: "recordings", "links switched off"
     * @param  Closure  $due  given the row and the line: whether the row is as it was before
     * @param  Closure  $do  given the row and the line: does it again
     */
    public function __construct(public string $label, private Closure $due, private Closure $do) {}

    public function isDue(Model $row, DeletionLine $line): bool
    {
        return ($this->due)($row, $line);
    }

    public function run(Model $row, DeletionLine $line): void
    {
        ($this->do)($row, $line);
    }
}

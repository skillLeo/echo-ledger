<?php

declare(strict_types=1);

namespace App\Services\Deletions;

/** One line of the list that asks something of this database (AfterRestore::due()). */
final readonly class DueDeletion
{
    public function __construct(public DeletedKind $kind, public DeletionLine $line, public DeletedStep $step) {}
}

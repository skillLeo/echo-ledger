<?php

declare(strict_types=1);

namespace App\Services\Madad\Agreed;

/** A page to confirm: everybody presses "Yes, this is right". An agreement: the owner signs first, then everybody else. */
enum Kind: string
{
    case Confirm = 'confirm';
    case Agreement = 'agreement';
}

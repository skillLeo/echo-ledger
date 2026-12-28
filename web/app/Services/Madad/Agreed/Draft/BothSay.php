<?php

declare(strict_types=1);

namespace App\Services\Madad\Agreed\Draft;

/** What becomes of a line in two languages: it stays, it is written once more, or its owner looks at both before it can be sent. */
enum BothSay: string
{
    case Same = 'the same';
    case Again = 'write it again';
    case Owner = 'the owner looks';
}

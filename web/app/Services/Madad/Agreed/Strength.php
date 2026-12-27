<?php

declare(strict_types=1);

namespace App\Services\Madad\Agreed;

/** How sure something that was agreed is, the weakest first. */
enum Strength: string
{
    case Said = 'said';
    case BothInCall = 'both said yes in the call';
    case Confirmed = 'confirmed';
    case Signed = 'signed';

    /** Whether something new may take the place of this. If not, it waits as an open change until everybody says yes to it. */
    public function canBeReplacedBy(self $new): bool
    {
        return array_search($new, self::cases(), true) >= array_search($this, self::cases(), true);
    }
}

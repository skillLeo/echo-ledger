<?php

declare(strict_types=1);

namespace App\Services\Madad\Agreed;

/** Where a page stands. It is counted from the events (Page::state), never written by hand. */
enum State: string
{
    case Draft = 'draft';
    case Sent = 'sent';
    case Opened = 'opened';
    case Changes = 'changes';
    case No = 'no';
    case Agreed = 'agreed';
    case Signed = 'signed';
    case TakenBack = 'taken back';
    case Closed = 'closed';

    /** Everybody said yes, or signed. */
    public function isAgreed(): bool
    {
        return $this === self::Agreed || $this === self::Signed;
    }

    /** It is with the others, and the last word is not said. */
    public function isOut(): bool
    {
        return in_array($this, [self::Sent, self::Opened, self::Changes, self::No], true);
    }
}

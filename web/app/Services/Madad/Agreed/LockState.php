<?php

declare(strict_types=1);

namespace App\Services\Madad\Agreed;

/** What the lock of a page's link says. Ask: for the last four digits. Wait: too many were wrong. Stopped: the owner sends a new link. */
enum LockState: string
{
    case Open = 'open';
    case Ask = 'ask';
    case Wait = 'wait';
    case Stopped = 'stopped';
}

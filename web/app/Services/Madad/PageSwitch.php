<?php

declare(strict_types=1);

namespace App\Services\Madad;

use App\Models\User;
use App\Services\InterfaceFlags;

/**
 * Whether somebody has the pages after a call: the switch `md_page` (Admin → Interface flags). As long as the list of
 * switches does not name it, it is off for everybody. Asked for the page's owner, because its reader has no account.
 */
class PageSwitch
{
    public const FLAG = 'md_page';

    public function __construct(private readonly InterfaceFlags $flags) {}

    public function isOn(User $owner, int $workspaceId): bool
    {
        return $this->flags->active(self::FLAG, $owner, $workspaceId);
    }
}

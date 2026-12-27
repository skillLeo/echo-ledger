<?php

declare(strict_types=1);

namespace App\Services\Madad\Signing;

use App\Models\User;
use App\Services\InterfaceFlags;
use App\Services\Madad\PageSwitch;

/**
 * Whether somebody has agreements to sign: the switch `md_sign` (Admin → Interface flags), and `md_page`, on which they stand. It
 * stays off until a lawyer has read the sentences. Asked for the owner of the page, because its reader has no account.
 */
final class SignSwitch
{
    public const FLAG = InterfaceFlags::MD_SIGN;

    public function __construct(private readonly PageSwitch $pages, private readonly InterfaceFlags $flags) {}

    public function isOn(User $owner, int $workspaceId): bool
    {
        return $this->pages->isOn($owner, $workspaceId) && $this->flags->active(self::FLAG, $owner, $workspaceId);
    }
}

<?php

declare(strict_types=1);

namespace App\Services\Madad\Papers;

use App\Models\InterfaceFlag;
use App\Services\InterfaceFlags;
use App\Services\Madad\PageSwitch;

/**
 * Whether the page that checks a file is there. Nobody is signed in on it and it belongs to no person, so it is open as soon as
 * the pages after a call (`md_page`) are on for anybody at all, and shut with the doors of Madad.
 */
class CheckSwitch
{
    public function __construct(private readonly InterfaceFlags $flags) {}

    public function isOn(): bool
    {
        return config('madad.open') === true && self::isForAnybody($this->flags->rules()[PageSwitch::FLAG] ?? null);
    }

    public static function isForAnybody(?InterfaceFlag $rule): bool
    {
        return $rule !== null
            && (InterfaceFlags::availabilityOf($rule) !== 'off' || $rule->percent > 0 || ($rule->user_ids ?? []) !== [] || ($rule->workspace_ids ?? []) !== []);
    }
}

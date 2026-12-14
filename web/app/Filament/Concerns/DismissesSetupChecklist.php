<?php

declare(strict_types=1);

namespace App\Filament\Concerns;

use App\Filament\Auth\EditProfile;
use App\Filament\Support\NavFrame;
use App\Services\OnboardingChecklist;

/**
 * Dismiss on Setup & health's list of open setup steps (DES-07): the same as on Home's checklist card, which goes away
 * with it, as do the dots on Settings and Setup & health. Only while the list shows (a super admin with steps open).
 */
trait DismissesSetupChecklist
{
    public function dismissSetupChecklist(): void
    {
        if (NavFrame::needsSetup()) {
            app(OnboardingChecklist::class)->dismiss();
            NavFrame::forgetSetup();
        }
        // This page again, now without the list and the dots (the rail is drawn with the page, not with this update).
        $this->redirect($this instanceof EditProfile ? EditProfile::settingsUrl($this->subpage ?: null) : static::getUrl());
    }
}

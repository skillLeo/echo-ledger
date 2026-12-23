<?php

declare(strict_types=1);

namespace App\Filament\Resources\CaptureSessions\Widgets;

use App\Filament\Auth\EditProfile;
use App\Filament\Support\ConsoleV2;
use App\Services\Entitlements\Entitlements;
use App\Services\Entitlements\Trials;
use App\Services\Workspaces\CurrentWorkspace;
use Filament\Widgets\Widget;

/**
 * "12 days left in your free Pro trial · See plans" above the new Library while the workspace is on its free trial, as
 * the apps' Library shows it (LibraryTop). A notice about something still true: × closes it until the count changes.
 */
class TrialLineWidget extends Widget
{
    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = 'full';

    protected string $view = 'filament.widgets.trial-line';

    public static function canView(): bool
    {
        return ConsoleV2::library() && self::daysLeft() !== null;
    }

    /** The trial's days left (at least 1 while it runs, as `plan.trial.days_left`), or null when there is no trial. */
    public static function daysLeft(): ?int
    {
        $workspace = (int) CurrentWorkspace::id();
        $end = $workspace > 0 ? app(Entitlements::class)->trialEndsAt($workspace) : null;

        return $end === null ? null : Trials::daysLeft($end);
    }

    /** @return array{days: int|null, label: string, url: string} */
    protected function getViewData(): array
    {
        $days = self::daysLeft();

        return [
            'days' => $days,
            'label' => trans_choice(':count day left in your free Pro trial|:count days left in your free Pro trial', (int) $days, ['count' => (int) $days]),
            'url' => EditProfile::settingsUrl('plan'),
        ];
    }
}

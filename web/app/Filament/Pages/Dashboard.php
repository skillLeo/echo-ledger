<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Filament\Resources\CaptureSessions\Widgets\PlanLimitWidget;
use App\Filament\Support\ConsoleV2;
use App\Filament\Widgets\V2RecentRecordingsWidget;
use BackedEnum;
use Filament\Pages\Dashboard as FilamentDashboard;
use Filament\Support\Components\Attributes\Unexposed;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;

/**
 * Filament's dashboard with the solid icon when active, like every other page in the sidebar. Since v1.6 (P4) it is
 * Home, as in the computer app: what needs you, your devices and your numbers.
 */
class Dashboard extends FilamentDashboard
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedHome;

    protected static string|BackedEnum|null $activeNavigationIcon = Heroicon::Home;

    protected static ?string $navigationLabel = 'Home';

    public function getTitle(): string|Htmlable
    {
        return __('Home');
    }

    /**
     * The widgets Home draws. The new design's Recent recordings is left out where it cannot show, so the classic Home
     * keeps its widgets' keys (their places in this list) as they were (ClassicGoldenTest).
     */
    #[Unexposed]
    public function getWidgets(): array
    {
        return array_values(array_filter(parent::getWidgets(), fn (mixed $widget): bool => $widget !== V2RecentRecordingsWidget::class || V2RecentRecordingsWidget::canView()));
    }

    /**
     * While the month's minutes are used up, the new Home says so above its widgets, with Plan & billing, as the Library
     * does (not only "120 min of 120 min" in red). In the header's row of its own: in the widgets' grid the notices'
     * side-by-side row would take the whole grid with it. The classic Home stays as it was.
     */
    protected function getHeaderWidgets(): array
    {
        return ConsoleV2::library() && PlanLimitWidget::reached() === 'minutes' ? [PlanLimitWidget::class] : [];
    }
}

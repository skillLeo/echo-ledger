<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Enums\SessionStatus;
use App\Enums\SourceDevice;
use App\Models\CaptureSession;
use App\Services\Workspaces\ConsoleAccess;
use App\Services\Workspaces\CurrentWorkspace;
use App\Services\Workspaces\PlanLimits;
use Filament\Support\Components\Attributes\Unexposed;
use Filament\Support\Icons\Heroicon;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Contracts\View\View;

/** Counts by source device (icon + label), transcribed minutes in the last 30 days and this month's usage. */
class SourceStatsOverview extends StatsOverviewWidget
{
    protected static ?int $sort = -2;

    /** Since v1.5 the dashboard of the whole console; members and viewers see their library instead. */
    public static function canView(): bool
    {
        return ConsoleAccess::full();
    }

    protected ?string $pollingInterval = null;

    /** While it loads: its cards (one per source, Transcribed with no line under it, This month) at their final size, not a spinner. */
    protected ?string $placeholderHeight = 'auto';

    #[Unexposed]
    public function getLoadingPlaceholder(): View
    {
        return view('filament.widgets.stats-skeleton', ['cards' => [...array_fill(0, count(SourceDevice::cases()), true), false, true], 'heading' => false]);
    }

    protected function getStats(): array
    {
        $base = CaptureSession::query()->where('workspace_id', CurrentWorkspace::id())->where('user_id', CurrentWorkspace::userId());
        $counts = (clone $base)->toBase()->selectRaw('source_device, count(*) as c')->groupBy('source_device')->pluck('c', 'source_device');

        $stats = [];
        foreach (SourceDevice::cases() as $device) {
            // Since v2.0 in the console's language (English is unchanged).
            $count = (int) ($counts[$device->value] ?? 0);
            $stats[] = Stat::make(__($device->getLabel()), $count)
                ->icon($device->getIcon())
                ->description(trans_choice('recording|recordings', $count))
                ->color($device->getColor());
        }

        $ms = (int) (clone $base)->where('status', SessionStatus::Completed->value)
            ->where('started_at', '>=', now()->subDays(30))->sum('duration_ms');
        $stats[] = Stat::make(__('Transcribed (30 days)'), __(':n min', ['n' => number_format($ms / 60000, 0)]))
            ->icon(Heroicon::OutlinedClock)
            ->color('primary');

        $workspace = (int) CurrentWorkspace::id();
        $limits = app(PlanLimits::class);
        $stats[] = self::monthStat($limits->minutesUsed($workspace), $limits->limit($workspace, 'monthly_minutes', CurrentWorkspace::userId()),
            $limits->minutesReached($workspace, CurrentWorkspace::userId()));

        return $stats;
    }

    /**
     * This month's minutes against the plan's (as Plan & billing and the apps count them), danger once they are used
     * up; no limit only on a plan without one. Never what the minutes cost the server: Admin › Usage shows that.
     */
    public static function monthStat(float $used, int|float|null $limit, bool $reached): Stat
    {
        return Stat::make(__('This month'), __(':n min', ['n' => number_format($used, 0)]))
            ->description($limit === null ? __('No monthly limit') : __('of :limits', ['limits' => __(':n min', ['n' => number_format((float) $limit, 0)])]))
            // Minutes of a month, not money: a calendar (Transcribed has the clock).
            ->icon(Heroicon::OutlinedCalendarDays)
            ->color($reached ? 'danger' : 'gray');
    }
}

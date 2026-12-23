<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Enums\SessionStatus;
use App\Enums\SourceDevice;
use App\Filament\Support\ConsoleV2;
use App\Models\CaptureSession;
use App\Services\Usage\UsageSummary;
use App\Services\Workspaces\ConsoleAccess;
use App\Services\Workspaces\CurrentWorkspace;
use Filament\Support\Components\Attributes\Unexposed;
use Filament\Support\Icons\Heroicon;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Contracts\View\View;
use Illuminate\Support\HtmlString;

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
            $stats[] = Stat::make(__($device->getLabel()), (int) ($counts[$device->value] ?? 0))
                ->icon($device->getIcon())
                ->description(__('recordings'))
                ->color($device->getColor());
        }

        $ms = (int) (clone $base)->where('status', SessionStatus::Completed->value)
            ->where('started_at', '>=', now()->subDays(30))->sum('duration_ms');
        $stats[] = Stat::make(__('Transcribed (30 days)'), __(':n min', ['n' => number_format($ms / 60000, 0)]))
            ->icon(Heroicon::OutlinedClock)
            ->color('primary');

        $stats[] = self::monthStat(app(UsageSummary::class)->toArray((int) CurrentWorkspace::id()));

        return $stats;
    }

    /**
     * Billable usage this calendar month against the monthly limit (A5.2): warning colour from the warn threshold,
     * danger once the limit is reached.
     *
     * @param  array<string, mixed>  $usage  the documented `usage` block (docs/API.md)
     */
    public static function monthStat(array $usage): Stat
    {
        $minutes = (float) ($usage['minutes'] ?? 0);
        $cost = (float) ($usage['cost_usd'] ?? 0);
        $limits = [];
        if (is_numeric($usage['limit_minutes'] ?? null)) {
            $limits[] = __(':n min', ['n' => number_format((float) $usage['limit_minutes'], 0)]);
        }
        if (is_numeric($usage['limit_usd'] ?? null)) {
            $limits[] = '$'.number_format((float) $usage['limit_usd'], 2);
        }

        // W-204: each "·" is tied to what follows it (a no-break space), so a narrow card breaks before the dot, never
        // after it.
        $dot = " ·\u{00A0}";
        $value = __(':n min', ['n' => number_format($minutes, 1)]).$dot.'$'.number_format($cost, 2);
        // Since v2.0, right to left: the amount keeps its sign before it (one isolated run).
        if (ConsoleV2::rtl()) {
            $value = new HtmlString(e(__(':n min', ['n' => number_format($minutes, 1)])).$dot.'<bdi>'.e('$'.number_format($cost, 2)).'</bdi>');
        }

        return Stat::make(__('This month'), $value)
            ->description($limits === [] ? __('No monthly limit') : __('of :limits', ['limits' => implode($dot, $limits)]))
            ->icon(Heroicon::OutlinedBanknotes)
            ->color(match (true) {
                (bool) ($usage['limit_reached'] ?? false) => 'danger',
                (bool) ($usage['warn'] ?? false) => 'warning',
                default => 'gray',
            });
    }
}

<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Filament\Admin\Pages\ServerUsage;
use App\Filament\Admin\Pages\Settings;
use App\Filament\Support\ConsoleDates;
use App\Models\User;
use App\Services\SettingsRepository;
use App\Services\Usage\UsageBreakdown;
use App\Services\Usage\UsageReport;
use App\Services\Usage\UsageSummary;
use App\Services\Workspaces\ConsoleAccess;
use App\Services\Workspaces\CurrentWorkspace;
use App\Services\Workspaces\PlanLimits;
use App\Services\Workspaces\Workspaces;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Pages\Page;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\StreamedResponse;
use UnitEnum;

/**
 * Usage dashboard (B20): one month from the usage ledger (minutes, streaming and final, cost, devices, clients), the
 * plan meters, and for the server admin the A5 monthly cap of the whole server. Since v1.5 owners and admins see the
 * workspace's numbers per person (never content), a member only their own, a viewer none of it. Since v1.8.1 (W-001)
 * every engine together: which provider did what is in the admin panel (Server usage) only.
 */
class Usage extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChartBar;

    protected static string|BackedEnum|null $activeNavigationIcon = Heroicon::ChartBar;

    protected static string|UnitEnum|null $navigationGroup = 'System';

    protected static ?int $navigationSort = 4;

    protected static ?string $title = 'Usage';

    /** In the console's language (W-209). */
    public function getTitle(): string
    {
        return __('Usage');
    }

    /** @var array{month: string} */
    public array $filters = ['month' => ''];

    public static function canAccess(): bool
    {
        $user = auth()->user();
        if (! $user instanceof User) {
            return false;
        }

        return $user->is_super_admin || (ConsoleAccess::open() && app(Workspaces::class)->roleOf($user, (int) CurrentWorkspace::id())?->records() === true);
    }

    public function mount(UsageReport $report): void
    {
        $this->filters['month'] = (string) array_key_first($report->months());
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('month')->label(__('Month'))->hiddenLabel()->options(fn (): array => self::monthOptions())
                ->selectablePlaceholder(false)->live()->extraAttributes(['style' => 'max-width: 16rem']),
            View::make('filament.pages.usage')->viewData(fn (): array => $this->viewData()),
        ])->statePath('filters');
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('exportCsv')->label(__('Download CSV'))->icon(Heroicon::OutlinedArrowDownTray)->color('gray')
                ->action(function (): StreamedResponse {
                    [$from, $to] = $this->range();
                    // Per use, never per provider (since v1.8.1, W-001): the provider breakdown is the admin panel's.
                    $rows = app(UsageBreakdown::class)->csv($from, $to, (int) CurrentWorkspace::id(), $this->ownOnly(), byProvider: false);

                    return self::csvResponse($rows, 'usage-'.$from->format('Y-m').'.csv');
                }),
            Action::make('serverUsage')->label(__('Whole server'))->icon(Heroicon::OutlinedServerStack)->color('gray')
                ->visible(fn (): bool => ServerUsage::canAccess())->url(fn (): string => ServerUsage::getUrl(panel: 'admin')),
        ];
    }

    /** @param  list<list<string|int|float>>  $rows */
    public static function csvResponse(array $rows, string $name): StreamedResponse
    {
        return response()->streamDownload(function () use ($rows): void {
            $out = fopen('php://output', 'wb');
            foreach ($rows as $row) {
                fputcsv($out, $row, escape: '');
            }
            fclose($out);
        }, $name, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** The person whose numbers alone this viewer sees, or null for the whole workspace. */
    private function ownOnly(): ?int
    {
        $user = auth()->user();
        if (! $user instanceof User) {
            return 0;
        }

        return app(Workspaces::class)->roleOf($user, (int) CurrentWorkspace::id())?->manages() === true ? null : $user->id;
    }

    /** @return array{0: Carbon, 1: Carbon} the chosen month's bounds in the console's time zone */
    private function range(): array
    {
        $months = app(UsageReport::class)->months();
        $month = array_key_exists($this->filters['month'], $months) ? $this->filters['month'] : (string) array_key_first($months);
        $from = Carbon::createFromFormat('Y-m-d H:i:s', $month.'-01 00:00:00', app(SettingsRepository::class)->displayTimezone());

        return [$from, $from->copy()->addMonthNoOverflow()];
    }

    /** @return array<string, mixed> */
    private function viewData(): array
    {
        $workspaceId = (int) CurrentWorkspace::id();
        $months = app(UsageReport::class)->months();
        $month = array_key_exists($this->filters['month'], $months) ? $this->filters['month'] : (string) array_key_first($months);
        $user = auth()->user();
        $server = $user instanceof User && $user->is_super_admin ? app(UsageSummary::class)->toArray() : null;
        $own = $this->ownOnly();
        [$from, $to] = $this->range();
        // The costs as the ledger stored them, like the tile and Totals (UsageReport): one cost source on the page.
        $breakdown = app(UsageBreakdown::class)->stored();

        // The months' names in the console's language (W-212): "November 2026", "نومبر 2026".
        $report = app(UsageReport::class)->forMonth($workspaceId, $month, $own);
        $report['label'] = ConsoleDates::month($report['month']);

        return [
            'report' => $report,
            'plan' => app(PlanLimits::class)->summary($workspaceId),
            'server' => $server,
            'isCurrentMonth' => $month === array_key_first($months),
            'settingsUrl' => $server !== null ? Settings::getUrl(panel: 'admin') : null,
            'ownOnly' => $own !== null,
            // Owners and admins: the workspace per person. Everyone with this page: their trend.
            'people' => $own === null ? $breakdown->report($from, $to, $workspaceId)['people'] : null,
            'trend' => array_map(fn (array $m): array => array_replace($m, ['label' => ConsoleDates::shortMonth($m['month'])]), $breakdown->trend($workspaceId, $own)),
        ];
    }

    /** @return array<string, string> `Y-m` => the month's name in the console's language, newest first */
    private static function monthOptions(): array
    {
        $months = array_keys(app(UsageReport::class)->months());

        return array_combine($months, array_map(fn (string $month): string => ConsoleDates::month($month), $months));
    }
}

<?php

declare(strict_types=1);

namespace App\Filament\Pages\LiveAssist;

use App\Filament\Concerns\LiveAssistOnly;
use App\Filament\Support\ConsoleDates;
use App\Filament\Support\ConsoleV2;
use App\Filament\Support\Notice as Notification;
use App\Filament\Support\Shell;
use App\Models\AssistPrep;
use App\Models\AssistSession;
use App\Services\Assist\AssistPlans;
use App\Services\Assist\AssistRecords;
use App\Services\SettingsRepository;
use App\Services\Workspaces\CurrentWorkspace;
use App\Support\AssistName;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use UnitEnum;

/**
 * Call Assistant sessions (v1.9 L8): every call with Call Assistant and every Practice, newest first, with how long it ran
 * and its report; what is left of this month's Call Assistant and Practice time on top. A row opens its report.
 */
class AssistSessions extends Page implements HasTable
{
    use InteractsWithTable;
    use LiveAssistOnly;

    /**
     * Since docs/PLAN_NAV_3_LEVELS.md (Live's panel), with the three levels only: the Show filter in the address, as a list
     * page keeps it, so the panel's Past reports (calls) and Practice are links of their own and Back keeps them. Without
     * them the page's address stays as it was. (The page's own tabs repeating the panel went in the launch polish.)
     *
     * @return array<string, array{as: string}>
     */
    protected function queryString(): array
    {
        return ConsoleV2::frame() ? ['tableFilters' => ['as' => 'filters']] : [];
    }

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentText;

    protected static string|BackedEnum|null $activeNavigationIcon = Heroicon::DocumentText;

    protected static string|UnitEnum|null $navigationGroup = 'Call Assistant';

    protected static ?string $navigationLabel = 'Sessions';

    protected static ?int $navigationSort = 2;

    protected static ?string $title = 'Call Assistant sessions';

    protected static ?string $slug = 'live-assist/sessions';

    public const REPORT_LABELS = ['ready' => 'Ready', 'queued' => 'Being made', 'failed' => 'Could not be made', 'none' => '—'];

    /** In the console's language (the new frame in Urdu); English reads as before. */
    public function getTitle(): string
    {
        return AssistName::t('Call Assistant sessions');
    }

    public static function getNavigationLabel(): string
    {
        return __('Sessions');
    }

    public function getSubheading(): string
    {
        $plans = app(AssistPlans::class);
        $workspace = (int) CurrentWorkspace::id();
        $plan = $plans->for($workspace, self::personId());
        // The super admin has no time limit; a plan without live modes still has no live calls, for them too.
        $noLimit = $plans->hasNoLimit(self::personId());
        $live = match (true) {
            $plan['live_modes'] === [] => AssistName::t('Call Assistant in calls is not in your plan'),
            $noLimit => AssistName::t('Call Assistant: No time limit'),
            default => AssistName::t('Call Assistant: :time left', ['time' => self::left($plans->left($workspace, self::personId(), false)['seconds_left'])]),
        };

        return $noLimit ? __('This month · :live · Practice: No time limit', ['live' => $live])
            : __('This month · :live · Practice: :time left', ['live' => $live, 'time' => self::left($plans->left($workspace, self::personId(), true)['seconds_left'])]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    public function table(Table $table): Table
    {
        $tz = app(SettingsRepository::class)->consoleTimezone();

        return $table
            ->pluralModelLabel(fn (): string => (string) $this->getTitle()) // what a screen reader calls the list
            ->query(fn (): Builder => AssistSession::query()->where('workspace_id', CurrentWorkspace::id())->where('user_id', self::personId())->with('prep'))
            ->defaultSort('started_at', 'desc')
            ->recordUrl(fn (AssistSession $s): string => AssistReportPage::getUrl(['session' => $s->id]))
            ->columns([
                // In the console's language and clock, as the report's top line.
                TextColumn::make('started_at')->label(__('Started'))->dateTime('M j, Y · g:i A', $tz)->sortable()
                    ->formatStateUsing(fn (mixed $state): ?string => blank($state) ? null : ConsoleDates::dateTime(Carbon::parse($state)->setTimezone($tz), Shell::timeFormat()))
                    ->description(fn (AssistSession $s): string => $s->prep instanceof AssistPrep && $s->prep->title !== null ? $s->prep->title : ''),
                TextColumn::make('practice')->label(__('Kind'))->badge()
                    ->state(fn (AssistSession $s): string => $s->practice ? __('Practice') : __('Call'))
                    ->color(fn (AssistSession $s): string => $s->practice ? 'info' : 'gray'),
                TextColumn::make('platform')->label(__('Device'))->formatStateUsing(fn (string $state): string => ['desktop' => __('Computer'), 'android' => __('Phone'), 'ios' => __('iPhone'), 'web' => __('Web')][$state] ?? $state),
                TextColumn::make('seconds_used')->label(__('Length'))->state(fn (AssistSession $s): string => AssistRecords::duration($s->seconds())),
                // A report of none is a plain dash, not a pill.
                TextColumn::make('report_status')->label(__('Report'))->badge(fn (string $state): bool => $state !== '—')
                    ->state(fn (AssistSession $s): string => $s->ended() ? (isset(self::REPORT_LABELS[$s->report_status]) ? __(self::REPORT_LABELS[$s->report_status]) : '—') : __('On now'))
                    ->color(fn (AssistSession $s): string => ! $s->ended() ? 'warning' : ($s->report_status === 'ready' ? 'success' : 'gray')),
            ])
            // The filter button's badge shows once a filter is on, not as a 0 (see the theme); its name says the count too.
            ->filtersTriggerAction(fn (Action $action, Table $table): Action => $action
                ->extraAttributes(fn (): array => ['data-active-filters' => (string) $table->getActiveFiltersCount()])
                ->label(fn (): string => __('Filters, :count active', ['count' => $table->getActiveFiltersCount()])))
            ->filters([
                SelectFilter::make('kind')->label(__('Show'))->options(['call' => __('Calls'), 'practice' => __('Practice')])->placeholder(__('All'))
                    ->query(fn (Builder $q, array $data): Builder => match ($data['value'] ?? null) {
                        'call' => $q->where('practice', false), 'practice' => $q->where('practice', true), default => $q,
                    }),
            ])
            ->recordActions([
                Action::make('delete')->label(__('Delete'))->icon(Heroicon::OutlinedTrash)->color('danger')
                    ->visible(fn (): bool => self::canChange())
                    ->requiresConfirmation()->modalHeading(__('Delete this session?'))
                    ->modalDescription(__('Its words, suggestions and report go now. The time it used still counts this month.'))
                    ->action(function (AssistSession $s): void {
                        AssistRecords::eraseSession($s);
                        Notification::make()->title(__('Session deleted'))->success()->send();
                    }),
            ])
            ->emptyStateIcon(Heroicon::OutlinedDocumentText)
            ->emptyStateHeading(__('No sessions yet'))
            ->emptyStateDescription(AssistName::t('Start Call Assistant in a call, or Practice, from the desktop or phone app. Its report shows here.'));
    }

    /** The time left in whole minutes, a part that is 0 left out as in a session's length: 5 h, 4 h 30 min, 45 min. */
    private static function left(int $seconds): string
    {
        return $seconds < 60 ? __(':n min', ['n' => 0]) : AssistRecords::duration($seconds - $seconds % 60);
    }
}

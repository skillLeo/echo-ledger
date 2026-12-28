<?php

declare(strict_types=1);

namespace App\Filament\Admin\Pages;

use App\Filament\Admin\Resources\Customers\Pages\ViewCustomer;
use App\Models\User;
use App\Services\Staff\StaffAccess;
use App\Services\Storage\StorageAccount;
use App\Services\Storage\StorageAlertSettings;
use App\Services\Storage\StorageReport;
use App\Services\Workspaces\TestWorkspaces;
use App\Support\Formats;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontFamily;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * Admin panel → Storage (STO-B, docs/PLAN_STORAGE.md §6 Reports): how many people are above each level, who they are
 * (sizes only), and every account's storage against the server's real disk, red from the admin's alert percent.
 */
class StorageReports extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCircleStack;

    protected static string|BackedEnum|null $activeNavigationIcon = Heroicon::CircleStack;

    protected static string|UnitEnum|null $navigationGroup = 'Usage';

    protected static ?int $navigationSort = 3;

    protected static ?string $title = 'Storage';

    protected static ?string $slug = 'storage-report';

    /** Each level and those above it, as the filter shows them. */
    private const AT_LEAST = ['notice' => ['notice', 'warning', 'urgent', 'full'], 'warning' => ['warning', 'urgent', 'full'], 'urgent' => ['urgent', 'full'], 'full' => ['full']];

    public static function canAccess(): bool
    {
        return StaffAccess::can('customers.view') || StaffAccess::can('usage.view');
    }

    /**
     * The same person keeps the same id on this server, and nobody can tell who it is without the server's key: for staff
     * who see usage but not customers.
     */
    public static function anonymousId(int $userId): string
    {
        return 'Person '.substr(hash_hmac('sha256', 'storage-report:'.$userId, (string) config('app.key')), 0, 8);
    }

    public function getSubheading(): ?string
    {
        return 'People whose storage is filling up, and the server\'s disk. Sizes only, never anyone\'s recordings.';
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            View::make('filament.admin.storage-report')->viewData(fn (): array => $this->summary()),
            EmbeddedTable::make(),
        ]);
    }

    /** @return array<string, mixed> */
    private function summary(): array
    {
        $report = app(StorageReport::class);
        $percents = app(StorageAlertSettings::class)->percents();

        return [
            'counts' => $report->levelCounts(),
            'percents' => $percents,
            'disk' => $report->disk(),
            'alertAt' => app(StorageAlertSettings::class)->diskPercent(),
        ];
    }

    public function table(Table $table): Table
    {
        $account = app(StorageAccount::class);
        $percents = app(StorageAlertSettings::class)->percents();
        $names = StaffAccess::can('customers.view');

        return $table
            ->query(fn (): Builder => TestWorkspaces::leaveOutPeople(User::query(), 'users.id')->whereNotNull('alert_level'))
            ->defaultSort('used_bytes', 'desc')
            ->columns([
                // Names and emails only for staff who may see customers; with usage.view alone, an id that names nobody.
                TextColumn::make('name')->searchable()->weight('semibold')->description(fn (User $record): string => $record->email)->visible($names),
                TextColumn::make('email')->searchable()->toggleable(isToggledHiddenByDefault: true)->visible($names),
                TextColumn::make('person')->label('Person')->state(fn (User $record): string => self::anonymousId($record->id))->fontFamily(FontFamily::Mono)->visible(! $names),
                TextColumn::make('used_bytes')->label('Used')->sortable()->formatStateUsing(fn ($state): string => Formats::size((int) $state)),
                TextColumn::make('total')->label('Of')->state(fn (User $record): string => ($t = $account->totalBytes($record->id)) === null ? 'Unlimited' : Formats::size($t)),
                TextColumn::make('percent')->label('Full')->state(fn (User $record): string => ($p = StorageAccount::percent((int) $record->used_bytes, $account->totalBytes($record->id))) === null ? '—' : $p.'%'),
                TextColumn::make('alert_level')->label('Level')->badge()
                    ->formatStateUsing(fn (string $state): string => StorageAlertsSettings::LEVEL_NAMES[$state] ?? $state)
                    ->color(fn (string $state): string => match ($state) {
                        'full', 'urgent' => 'danger', 'warning' => 'warning', default => 'info'
                    }),
                TextColumn::make('storage_counted_at')->label('Counted')->since()->placeholder('—'),
            ])
            ->filters([
                SelectFilter::make('level')->label('At least')
                    ->options(['notice' => "{$percents['notice']}%", 'warning' => "{$percents['warning']}%", 'urgent' => "{$percents['urgent']}%", 'full' => 'Full'])
                    ->query(fn (Builder $query, array $data): Builder => blank($data['value'] ?? null) ? $query : $query->whereIn('alert_level', self::AT_LEAST[$data['value']] ?? [])),
            ])
            ->recordUrl(fn (User $record): ?string => $names ? ViewCustomer::getUrl(['record' => $record]) : null)
            ->emptyStateIcon(Heroicon::OutlinedCircleStack)
            ->emptyStateHeading('Nobody is near full')
            ->emptyStateDescription('People show here from '.$percents['notice'].'% of their storage.');
    }
}

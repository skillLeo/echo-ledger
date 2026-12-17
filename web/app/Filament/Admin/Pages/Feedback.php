<?php

declare(strict_types=1);

namespace App\Filament\Admin\Pages;

use App\Filament\Support\Notice as Notification;
use App\Models\AppFeedback;
use App\Services\Staff\StaffAccess;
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
use UnitEnum;

/**
 * Feedback (PR-H09): what people wrote with Send feedback in the apps and the console, newest first, with who sent it,
 * from which platform and app version, and the kind they picked. Staff mark it read (or unread) and delete it; the
 * menu's badge counts the unread. The words are shown in their own direction (an Urdu note inside an English row).
 */
class Feedback extends Page implements HasTable
{
    use InteractsWithTable;

    /** Read or not, as the filter names it. */
    public const STATES = ['unread' => 'Unread', 'read' => 'Read'];

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChatBubbleBottomCenterText;

    protected static string|BackedEnum|null $activeNavigationIcon = Heroicon::ChatBubbleBottomCenterText;

    protected static string|UnitEnum|null $navigationGroup = 'Diagnostics';

    protected static ?int $navigationSort = 4;

    protected static ?string $title = 'Feedback';

    protected static ?string $slug = 'feedback';

    public static function canAccess(): bool
    {
        return StaffAccess::can('devices.reports');
    }

    public static function getNavigationBadge(): ?string
    {
        $count = AppFeedback::query()->whereNull('read_at')->count();

        return $count > 0 ? (string) $count : null;
    }

    public function getSubheading(): ?string
    {
        return 'What people wrote with Send feedback in the apps and the console. It is deleted with its person.';
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => AppFeedback::query()->with('user'))
            ->defaultSort('created_at', 'desc')
            ->stackedOnMobile()
            ->emptyStateIcon(Heroicon::OutlinedChatBubbleBottomCenterText)
            ->emptyStateHeading('No feedback yet')
            ->emptyStateDescription('When someone uses Send feedback in the apps or the console, it shows here.')
            ->columns([
                TextColumn::make('created_at')->label('Sent')->since()->dateTimeTooltip()->sortable()
                    ->weight(fn (AppFeedback $record) => $record->read_at === null ? 'semibold' : null),
                TextColumn::make('user.email')->label('Person')->searchable()
                    ->description(fn (AppFeedback $record): string => $record->user->name),
                TextColumn::make('platform')->label('From')
                    ->formatStateUsing(fn (string $state): string => AppFeedback::PLATFORMS[$state] ?? $state)
                    ->description(fn (AppFeedback $record): ?string => $record->app_version),
                TextColumn::make('kind')->label('Kind')->badge()
                    ->formatStateUsing(fn (string $state): string => AppFeedback::KINDS[$state] ?? $state)
                    ->color(fn (string $state): string => match ($state) {
                        'problem' => 'warning', 'idea' => 'info', default => 'gray',
                    }),
                TextColumn::make('message')->label('Message')->wrap()
                    ->formatStateUsing(fn (string $state) => ReportedAnswers::isolated($state)),
                TextColumn::make('read_at')->label('Read')->placeholder('Not yet')->since(),
            ])
            ->filtersTriggerAction(fn (Action $action, Table $table): Action => $action
                ->extraAttributes(fn (): array => ['data-active-filters' => (string) $table->getActiveFiltersCount()])
                ->label(fn (): string => 'Filters ('.$table->getActiveFiltersCount().' active)'))
            ->filters([
                SelectFilter::make('kind')->label('Kind')->options(AppFeedback::KINDS),
                SelectFilter::make('state')->label('Status')->options(self::STATES)
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        'unread' => $query->whereNull('read_at'),
                        'read' => $query->whereNotNull('read_at'),
                        default => $query,
                    }),
            ])
            ->recordActions([
                Action::make('read')->label('Mark read')->icon(Heroicon::OutlinedCheck)->color('success')
                    ->authorize(fn (): bool => StaffAccess::can('devices.reports'))
                    ->visible(fn (AppFeedback $record): bool => $record->read_at === null)
                    ->action(function (AppFeedback $record): void {
                        $record->forceFill(['read_at' => now()])->save();
                        Notification::make()->title('Marked read')->success()->send();
                    }),
                Action::make('unread')->label('Mark unread')->icon(Heroicon::OutlinedArrowUturnLeft)->color('gray')
                    ->authorize(fn (): bool => StaffAccess::can('devices.reports'))
                    ->visible(fn (AppFeedback $record): bool => $record->read_at !== null)
                    ->action(function (AppFeedback $record): void {
                        $record->forceFill(['read_at' => null])->save();
                        Notification::make()->title('Marked unread')->success()->send();
                    }),
                Action::make('delete')->label('Delete')->icon(Heroicon::OutlinedTrash)->color('danger')
                    ->authorize(fn (): bool => StaffAccess::can('devices.reports'))
                    ->requiresConfirmation()
                    ->modalHeading('Delete this feedback?')
                    ->modalDescription('It is gone for good. The person is not told.')
                    ->modalSubmitActionLabel('Delete')
                    ->action(function (AppFeedback $record): void {
                        $record->delete();
                        Notification::make()->title('Deleted')->success()->send();
                    }),
            ]);
    }
}

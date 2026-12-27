<?php

declare(strict_types=1);

namespace App\Filament\Admin\Pages;

use App\Filament\Support\Notice as Notification;
use App\Models\AiFeedback;
use App\Models\User;
use App\Services\Staff\StaffAccess;
use App\Services\Workspaces\TestWorkspaces;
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
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use UnitEnum;

/**
 * Reported answers (PR-H08): AI answers people reported from Ask, Call Assistant or a practice interview, with what they
 * said was wrong, their note and the answer's text they sent, newest first. Staff read them and mark them reviewed.
 * Only what the person chose to send: never the recording or the conversation around it. Each report goes 90 days
 * after it was sent, and with its person.
 */
class ReportedAnswers extends Page implements HasTable
{
    use InteractsWithTable;

    /** Reviewed or not, as the filter names it. */
    public const STATES = ['waiting' => 'Not reviewed', 'reviewed' => 'Reviewed'];

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedFlag;

    protected static string|BackedEnum|null $activeNavigationIcon = Heroicon::Flag;

    protected static string|UnitEnum|null $navigationGroup = 'Diagnostics';

    protected static ?int $navigationSort = 3;

    protected static ?string $title = 'Reported answers';

    protected static ?string $slug = 'reported-answers';

    /** Text a person wrote, escaped, in its own direction block. */
    public static function isolated(string $text): HtmlString
    {
        return new HtmlString('<bdi dir="auto">'.e($text).'</bdi>');
    }

    public static function canAccess(): bool
    {
        return StaffAccess::can('devices.reports');
    }

    public static function getNavigationBadge(): ?string
    {
        $count = AiFeedback::query()->reports()->whereNull('reviewed_at')->count();

        return $count > 0 ? (string) $count : null;
    }

    public function getSubheading(): ?string
    {
        $since = now()->subDays(30);
        $up = TestWorkspaces::leaveOutPeople(AiFeedback::query(), 'user_id')->where('rating', 'up')->where('created_at', '>=', $since)->count();
        $down = TestWorkspaces::leaveOutPeople(AiFeedback::query(), 'user_id')->where('rating', 'down')->where('created_at', '>=', $since)->count();

        return "AI answers people reported from Ask, Call Assistant and practice, with the answer they sent. Each report is deleted 90 days after it arrives. Last 30 days: {$up} thumbs up, {$down} thumbs down.";
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => AiFeedback::query()->reports()->with(['user', 'reviewer']))
            ->defaultSort('created_at', 'desc')
            ->stackedOnMobile()
            ->emptyStateIcon(Heroicon::OutlinedFlag)
            ->emptyStateHeading('No reported answers')
            ->emptyStateDescription('When someone taps Report this answer in Ask, Call Assistant or practice, it shows here.')
            ->columns([
                TextColumn::make('created_at')->label('Reported')->since()->dateTimeTooltip()->sortable(),
                TextColumn::make('user.email')->label('Person')->searchable()
                    ->description(fn (AiFeedback $record): string => $record->user->name),
                TextColumn::make('surface')->label('Where')
                    ->formatStateUsing(fn (string $state): string => AiFeedback::SURFACES[$state] ?? $state)
                    ->description(fn (AiFeedback $record): string => AiFeedback::CLIENTS[$record->client] ?? $record->client),
                TextColumn::make('reason')->label('Reason')->badge()
                    ->formatStateUsing(fn (string $state): string => AiFeedback::REASONS[$state] ?? $state)
                    ->color(fn (string $state): string => match ($state) {
                        'harmful', 'offensive' => 'danger', 'wrong' => 'warning', default => 'gray',
                    }),
                // The person's words in their own direction (an Urdu note reads right to left inside the English row).
                TextColumn::make('answer_excerpt')->label('Answer')->placeholder('Not sent')->wrap()
                    ->formatStateUsing(fn (string $state): HtmlString => self::isolated(Str::limit($state, 140)))
                    ->description(fn (AiFeedback $record): ?HtmlString => filled($record->note)
                        ? new HtmlString('Note: '.self::isolated((string) $record->note)->toHtml()) : null),
                TextColumn::make('reviewed_at')->label('Reviewed')->placeholder('Not yet')->since()
                    ->description(fn (AiFeedback $record): ?string => $record->reviewer !== null ? 'by '.$record->reviewer->name : null),
            ])
            ->filtersTriggerAction(fn (Action $action, Table $table): Action => $action
                ->extraAttributes(fn (): array => ['data-active-filters' => (string) $table->getActiveFiltersCount()])
                ->label(fn (): string => 'Filters, '.$table->getActiveFiltersCount().' active'))
            ->filters([
                SelectFilter::make('reason')->label('Reason')->options(AiFeedback::REASONS),
                SelectFilter::make('state')->label('Status')->options(self::STATES)
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        'waiting' => $query->whereNull('reviewed_at'),
                        'reviewed' => $query->whereNotNull('reviewed_at'),
                        default => $query,
                    }),
            ])
            ->recordActions([
                Action::make('open')->label('Read')->icon(Heroicon::OutlinedEye)->color('gray')
                    ->modalHeading(fn (AiFeedback $record): string => 'Reported as '.mb_strtolower(AiFeedback::REASONS[(string) $record->reason] ?? 'other'))
                    ->modalContent(fn (AiFeedback $record) => view('filament.admin.reported-answer', ['report' => $record]))
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Close'),
                Action::make('review')->label('Mark reviewed')->icon(Heroicon::OutlinedCheck)->color('success')
                    ->authorize(fn (): bool => StaffAccess::can('devices.reports'))
                    ->visible(fn (AiFeedback $record): bool => $record->reviewed_at === null)
                    ->action(function (AiFeedback $record): void {
                        /** @var User $staff */
                        $staff = auth()->user();
                        $record->forceFill(['reviewed_at' => now(), 'reviewed_by' => $staff->id])->save();
                        Notification::make()->title('Marked reviewed')->success()->send();
                    }),
                Action::make('unreview')->label('Not reviewed')->icon(Heroicon::OutlinedArrowUturnLeft)->color('gray')
                    ->authorize(fn (): bool => StaffAccess::can('devices.reports'))
                    ->visible(fn (AiFeedback $record): bool => $record->reviewed_at !== null)
                    ->action(function (AiFeedback $record): void {
                        $record->forceFill(['reviewed_at' => null, 'reviewed_by' => null])->save();
                        Notification::make()->title('Marked not reviewed')->success()->send();
                    }),
            ]);
    }
}

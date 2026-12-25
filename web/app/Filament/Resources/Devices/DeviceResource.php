<?php

declare(strict_types=1);

namespace App\Filament\Resources\Devices;

use App\Enums\SourceDevice;
use App\Filament\Concerns\FullConsoleOnly;
use App\Filament\Resources\Devices\Pages\ListDevices;
use App\Filament\Support\ConfirmItsYou;
use App\Filament\Support\ConsoleV2;
use App\Filament\Support\V2Tables;
use App\Models\Device;
use App\Models\User;
use App\Services\SettingsRepository;
use App\Services\Workspaces\CurrentWorkspace;
use App\Services\Workspaces\Workspaces;
use App\Support\Brand;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Js;
use UnitEnum;

/**
 * Paired phones and desktops. Since v1.6: readable names, a status (Active, Signed out by you, Revoked by admin,
 * Expired), Rename, Sign out (the row stays, its tokens stop at once) and Remove from list.
 */
class DeviceResource extends Resource
{
    use FullConsoleOnly;

    protected static ?string $model = Device::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDevicePhoneMobile;

    protected static string|BackedEnum|null $activeNavigationIcon = Heroicon::DevicePhoneMobile;

    protected static string|UnitEnum|null $navigationGroup = 'System';

    protected static ?int $navigationSort = 1;

    public static function canCreate(): bool
    {
        return false; // devices pair themselves with a one-time code
    }

    public static function getEloquentQuery(): Builder
    {
        // Owners and admins see every device of the workspace (to revoke one); members and viewers their own.
        $user = auth()->user();
        $manages = $user instanceof User && app(Workspaces::class)->roleOf($user, (int) CurrentWorkspace::id())?->manages() === true;

        return parent::getEloquentQuery()->where('workspace_id', CurrentWorkspace::id())
            ->when(! $manages, fn (Builder $q) => $q->where('user_id', (int) CurrentWorkspace::userId()))->withCount('captureSessions');
    }

    public static function table(Table $table): Table
    {
        // W-201: the table fits the page at 1024 px in both designs. App and Signed in are wide-only columns, and the
        // row's actions are in one ⋮ menu (Remove from list last). The new frame dates Signed in by its one date rule, in
        // the console's language (only the new frame has another).
        $v2 = ConsoleV2::shell();
        // A column that made the table too wide: under Columns in the new frame; in classic only on a wide window (from
        // 1280 px), since classic has no Columns menu (Filament draws its labels with x-html, which classic pages never contain).
        $wide = fn (Column $column): Column => $v2 ? V2Tables::inColumns($column) : $column->visibleFrom('xl');

        return $table
            ->modelLabel(__('device'))->pluralModelLabel(__('devices'))
            ->defaultSort('last_seen_at', 'desc')
            ->columns([
                // Since v1.6 the readable name ("Galaxy S25 Ultra", "Windows 11 PC"), or the one the person chose.
                TextColumn::make('name')->label(__('Name'))->weight('semibold')->searchable()
                    ->formatStateUsing(fn (Device $record): string => $record->readableName()),
                TextColumn::make('status')->label(__('Status'))->badge()
                    ->state(fn (Device $record): string => Device::STATUS_LABELS[$record->status()])
                    ->formatStateUsing(fn (string $state): string => __($state))
                    ->color(fn (Device $record): string => match ($record->status()) {
                        Device::ACTIVE => 'success', Device::EXPIRED => 'gray', default => 'warning',
                    })
                    ->description(fn (Device $record): ?string => $record->signed_out_at?->diffForHumans()),
                TextColumn::make('source_device')->label(__('Type'))->badge()
                    ->state(fn (Device $record) => $record->sourceDevice())
                    ->formatStateUsing(fn (SourceDevice $state): string => __((string) $state->getLabel())),
                // Classic shows App only from 1280 px (xl): below that the version is the platform's second line (W-201).
                TextColumn::make('platform')->label(__('Platform'))
                    ->when(! $v2, fn (TextColumn $column): TextColumn => $column->description(fn (Device $record): ?HtmlString => $record->app_version
                        ? new HtmlString('<span class="xl:hidden">'.e('App '.$record->app_version).'</span>') : null)),
                TextColumn::make('app_version')->label(__('App'))->placeholder('—')->tap($wide),
                TextColumn::make('capture_sessions_count')->label(__('Recordings'))->badge()->color('gray'),
                TextColumn::make('last_seen_at')->label(__('Last seen'))->since()->placeholder(__('never')),
                TextColumn::make('created_at')->label(__('Signed in'))->date()
                    ->when($v2, fn (TextColumn $column): TextColumn => V2Tables::date($column, app(SettingsRepository::class)->consoleTimezone(), withTime: false))
                    ->tap($wide),
            ])
            ->filters([
                // Since v1.6 signed-out devices stay listed until they are removed: shown with this filter.
                SelectFilter::make('shown')->label(__('Show'))
                    ->options(['signed_in' => __('Signed in'), 'signed_out' => __('Signed out'), 'all' => __('All')])
                    ->default('signed_in')->selectablePlaceholder(false)
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? 'signed_in') {
                        'signed_out' => $query->whereNotNull('signed_out_at'),
                        'all' => $query,
                        default => $query->whereNull('signed_out_at'),
                    }),
            ])
            ->recordActions(self::rowActions())
            ->emptyStateIcon(Heroicon::OutlinedDevicePhoneMobile)
            ->emptyStateHeading(__('No devices signed in'))
            ->emptyStateDescription(__('Use "Sign in a device" to connect the :app phone or desktop app.', ['app' => Brand::name()]))
            // One main button (C10 item 3): the Devices page's own Sign in a device.
            ->emptyStateActions([Action::make('pairFirst')->label(ConsoleV2::shell() ? __('Sign in a device') : 'Sign in a device')->icon(Heroicon::OutlinedQrCode)
                ->visible(fn (mixed $livewire): bool => $livewire instanceof ListDevices)
                // The action's name on its own: words people read never say pair (ConsoleWordingTest).
                ->alpineClickHandler('$wire.mountAction('.Js::from('pair').')')]);
    }

    /**
     * Rename, Sign in again, Sign out and Remove from list, in one ⋮ menu in both designs (W-201).
     *
     * @return list<Action|ActionGroup>
     */
    private static function rowActions(): array
    {
        $actions = [
            Action::make('rename')->label(__('Rename'))
                ->authorize(fn (Device $record): bool => Gate::allows('update', $record))
                ->icon(Heroicon::OutlinedPencilSquare)
                ->color('gray')
                ->fillForm(fn (Device $record): array => ['name' => $record->readableName()])
                ->schema([TextInput::make('name')->required()->maxLength(60)])
                ->action(fn (Device $record, array $data) => $record->forceFill(['name' => trim((string) $data['name']), 'name_chosen' => true])->save()),
            // Since v1.6: the person's own device that is signed out, revoked or expired comes back on its row.
            Action::make('signInAgain')->label(__('Sign in again'))->icon(Heroicon::OutlinedQrCode)->color('gray')
                ->visible(fn (Device $record): bool => $record->user_id === (int) auth()->id() && $record->status() !== Device::ACTIVE)
                ->modalHeading(fn (Device $record): string => __('Sign in :name again', ['name' => $record->readableName()]))
                ->modalDescription(fn (): string => ConfirmItsYou::done() ? __('Open the :app app on that device and scan the QR code, or type the code. It works once, on that device only, and expires in 10 minutes.', ['app' => Brand::name()]) : ConfirmItsYou::line())
                // The app keeps a lasting token: "Confirm it's you" first (ConfirmItsYou), then the code.
                ->beforeFormFilled(fn () => ConfirmItsYou::sendCode())
                ->fillForm(fn (Device $record, ListDevices $livewire): array => $livewire->signInAgainForm($record))
                ->schema(ListDevices::pairingSchema())
                ->modalSubmitAction(fn (Action $action) => ConfirmItsYou::done() ? false : $action->label(__('Continue')))
                ->modalCancelActionLabel(fn (): string => ConfirmItsYou::done() ? __('Done') : __('Cancel'))->modalWidth('md')
                // After the proof the same window shows the code: filled in, and kept open.
                ->action(function (Device $record, ListDevices $livewire, array $data, Schema $schema, Action $action): void {
                    ConfirmItsYou::confirm($data, $schema);
                    $schema->fill($livewire->signInAgainForm($record));
                    $action->halt();
                }),
            Action::make('signOut')->label(__('Sign out'))->icon(Heroicon::OutlinedArrowRightStartOnRectangle)->color('danger')
                ->authorize(fn (Device $record): bool => Gate::allows('delete', $record))
                ->visible(fn (Device $record): bool => $record->signed_out_at === null)
                ->requiresConfirmation()
                ->modalHeading(__('Sign out this device'))
                ->modalDescription(__('It stops working at once and asks to sign in again. Its past recordings stay in the library.'))
                ->action(fn (Device $record) => $record->signOut($record->user_id === (int) auth()->id() ? 'self' : 'admin', (int) auth()->id())),
            DeleteAction::make()->label(__('Remove from list'))
                ->modalHeading(__('Remove from the list'))
                ->modalDescription(__('The device is signed out (if it is not yet) and leaves this list. Its past recordings stay in the library.')),
        ];

        return V2Tables::actions($actions);
    }

    public static function getPages(): array
    {
        return ['index' => ListDevices::route('/')];
    }
}

<?php

declare(strict_types=1);

namespace App\Filament\Admin\Pages;

use App\Filament\Support\ConfirmItsYou;
use App\Filament\Support\Notice as Notification;
use App\Models\Plan;
use App\Models\StorageAddon;
use App\Services\AuditLog;
use App\Services\Staff\StaffAccess;
use App\Services\Storage\StorageAddons;
use App\Services\Workspaces\TestWorkspaces;
use App\Support\Formats;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Pages\Page;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * Admin panel → Storage add-ons (STO-D, docs/PLAN_STORAGE.md §5, §6): the packs people buy without changing plan. Each
 * has a name, a size, a monthly price and an optional yearly one, a currency, the plans that may buy it (none chosen:
 * every plan that takes add-ons, Plans → Allow storage add-ons), on or off, and its place in the list. A pack is
 * switched off, never deleted: what people bought keeps it. Staff who see plans see this page; making and changing a
 * pack needs "Make and change plans", and "Confirm it's you" as for plans and promo codes. Requests for a pack are
 * answered in Upgrade requests.
 */
class StorageAddonsPage extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCircleStack;

    protected static string|BackedEnum|null $activeNavigationIcon = Heroicon::CircleStack;

    protected static string|UnitEnum|null $navigationGroup = 'Plans';

    protected static ?int $navigationSort = 4;

    protected static ?string $title = 'Storage add-ons';

    protected static ?string $slug = 'storage-addons';

    public static function canAccess(): bool
    {
        return StaffAccess::can('plans.view');
    }

    public function getSubheading(): ?string
    {
        return 'Extra storage people buy without changing plan. They pay by bank transfer as for a plan, and you approve it in Upgrade requests.';
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('create')->label('New storage add-on')->icon(Heroicon::OutlinedPlus)
                ->authorize(fn (): bool => StaffAccess::can('plans.manage'))
                ->schema(fn (): array => [...self::form(), ConfirmItsYou::field()])
                ->fillForm(fn (): array => ['currency' => 'PKR', 'active' => true, 'sort_order' => 50, 'plan_keys' => []])
                ->action(function (array $data, Schema $schema): void {
                    ConfirmItsYou::confirm($data, $schema);
                    $pack = StorageAddon::query()->create([...self::values($data), 'created_by' => auth()->id()]);
                    app(AuditLog::class)->record('storage_addon_created', (int) auth()->id(), $pack, "Storage add-on {$pack->name} made: ".StorageAddons::label($pack->bytes).' for '.$pack->priceText(),
                        ['bytes' => $pack->bytes, 'price' => $pack->price, 'yearly_price' => $pack->yearly_price, 'currency' => $pack->currency, 'plan_keys' => $pack->plan_keys]);
                    Notification::make()->title(e("{$pack->name} is ready"))->success()->send();
                }),
        ];
    }

    public function table(Table $table): Table
    {
        $plans = fn (): array => Plan::query()->orderBy('sort_order')->orderBy('id')->pluck('name', 'key')->all();

        return $table
            ->query(fn () => StorageAddon::query()->withCount(['sold' => fn (Builder $q) => TestWorkspaces::leaveOutPeople($q, 'user_id')->where('starts_at', '<=', now())->where(fn (Builder $q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()))]))
            ->defaultSort(fn (Builder $query): Builder => $query->orderBy('sort_order')->orderBy('bytes')->orderBy('id'))
            ->columns([
                TextColumn::make('name')->weight('bold')->searchable(),
                TextColumn::make('bytes')->label('Storage')->formatStateUsing(fn (int $state): string => Formats::size($state)),
                TextColumn::make('price')->label('A month')->state(fn (StorageAddon $p): string => StorageAddon::money($p->price, $p->currency)),
                TextColumn::make('yearly_price')->label('A year')->placeholder('—')
                    ->state(fn (StorageAddon $p): ?string => $p->yearly_price !== null ? StorageAddon::money($p->yearly_price, $p->currency) : null),
                TextColumn::make('plan_keys')->label('Plans')->badge()->separator(',')
                    ->state(fn (StorageAddon $p): array => $p->plan_keys ?? [])
                    ->formatStateUsing(fn (string $state): string => $plans()[$state] ?? $state)
                    ->placeholder('Every plan with add-ons'),
                TextColumn::make('sold_count')->label('Running')->numeric(),
                TextColumn::make('active')->label('State')->badge()
                    ->state(fn (StorageAddon $p): string => $p->active ? 'On' : 'Off')
                    ->color(fn (string $state): string => $state === 'On' ? 'success' : 'gray'),
            ])
            ->filters([TernaryFilter::make('active')->label('On')])
            ->recordActions([
                Action::make('edit')->label('Edit')->icon(Heroicon::OutlinedPencilSquare)->color('gray')
                    ->authorize(fn (): bool => StaffAccess::can('plans.manage'))
                    ->modalDescription('A new size or price counts for new requests. Requests already made, and storage already bought, keep theirs.')
                    ->fillForm(fn (StorageAddon $record): array => [...$record->only(['name', 'price', 'yearly_price', 'currency', 'active', 'sort_order']),
                        'gb' => round($record->bytes / StorageAddons::GB, 2), 'plan_keys' => $record->plan_keys ?? []])
                    ->schema(fn (): array => [...self::form(), ConfirmItsYou::field()])
                    ->action(function (StorageAddon $record, array $data, Schema $schema): void {
                        ConfirmItsYou::confirm($data, $schema);
                        $values = self::values($data);
                        $before = $record->only(array_keys($values));
                        $record->update($values);
                        $changes = [];
                        foreach ($record->only(array_keys($values)) as $field => $new) {
                            if (json_encode($before[$field] ?? null) !== json_encode($new)) {
                                $changes[$field] = ['from' => $before[$field] ?? null, 'to' => $new];
                            }
                        }
                        app(AuditLog::class)->record('storage_addon_changed', (int) auth()->id(), $record, "Storage add-on {$record->name} changed".($changes !== [] ? ': '.implode(', ', array_keys($changes)) : ''), ['changes' => $changes]);
                        Notification::make()->title(e("{$record->name} saved"))->success()->send();
                    }),
                Action::make('toggle')->label(fn (StorageAddon $record): string => $record->active ? 'Switch off' : 'Switch on')
                    ->icon(fn (StorageAddon $record) => $record->active ? Heroicon::OutlinedPause : Heroicon::OutlinedPlay)
                    ->color(fn (StorageAddon $record): string => $record->active ? 'danger' : 'gray')
                    ->authorize(fn (): bool => StaffAccess::can('plans.manage'))
                    ->requiresConfirmation()
                    ->modalDescription(fn (StorageAddon $record): string => $record->active
                        ? 'Nobody can ask for it from now on. Requests already made and storage already bought keep it.' : 'People on its plans can ask for it again.')
                    ->schema([ConfirmItsYou::field()])
                    ->action(function (StorageAddon $record, array $data, Schema $schema): void {
                        ConfirmItsYou::confirm($data, $schema);
                        $record->update(['active' => ! $record->active]);
                        app(AuditLog::class)->record('storage_addon_changed', (int) auth()->id(), $record, "Storage add-on {$record->name} switched ".($record->active ? 'on' : 'off'));
                        Notification::make()->title(e($record->name.($record->active ? ' is on' : ' is off')))->success()->send();
                    }),
            ])
            ->emptyStateIcon(Heroicon::OutlinedCircleStack)
            ->emptyStateHeading('No storage add-ons yet')
            ->emptyStateDescription('Make one with New storage add-on. People see it under Settings › Storage › Get more storage.');
    }

    /** @return list<Component|Field> */
    private static function form(): array
    {
        return [
            Grid::make(2)->schema([
                TextInput::make('name')->label('Name')->required()->maxLength(80)->placeholder('+5 GB'),
                TextInput::make('gb')->label('Storage (GB)')->required()->numeric()->minValue(0.5)->maxValue(100000)->step(0.5),
                TextInput::make('price')->label('Price a month')->required()->integer()->minValue(1)->maxValue(100000000)
                    ->helperText('Whole units of the currency, e.g. 500 for Rs 500.'),
                TextInput::make('yearly_price')->label('Price a year (optional)')->integer()->minValue(1)->maxValue(100000000)->placeholder('Only by the month'),
                Select::make('currency')->label('Currency')->required()->selectablePlaceholder(false)
                    ->options(array_combine(array_keys(Plan::CURRENCIES), array_keys(Plan::CURRENCIES))),
                TextInput::make('sort_order')->label('Order')->integer()->minValue(0)->maxValue(1000),
                Select::make('plan_keys')->label('Plans that may buy it')->multiple()->columnSpanFull()
                    ->options(fn (): array => Plan::query()->whereNull('archived_at')->where('addons_allowed', true)->orderBy('sort_order')->orderBy('id')->pluck('name', 'key')->all())
                    ->helperText('None chosen: every plan that allows storage add-ons. Plans → Edit → Allow storage add-ons switches a plan on or off.'),
                Toggle::make('active')->label('On')->inline(false),
            ]),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function values(array $data): array
    {
        $plans = array_values(array_filter(array_map('strval', (array) ($data['plan_keys'] ?? [])), fn (string $key): bool => $key !== ''));

        return [
            'name' => trim((string) $data['name']),
            'bytes' => (int) round((float) $data['gb'] * StorageAddons::GB),
            'price' => max(0, (int) $data['price']),
            'yearly_price' => filled($data['yearly_price'] ?? null) ? max(0, (int) $data['yearly_price']) : null,
            'currency' => isset(Plan::CURRENCIES[(string) ($data['currency'] ?? '')]) ? (string) $data['currency'] : 'PKR',
            'plan_keys' => $plans !== [] ? $plans : null,
            'active' => (bool) ($data['active'] ?? true),
            'sort_order' => filled($data['sort_order'] ?? null) ? max(0, min(1000, (int) $data['sort_order'])) : 50,
        ];
    }
}

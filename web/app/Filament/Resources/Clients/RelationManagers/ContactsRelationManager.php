<?php

declare(strict_types=1);

namespace App\Filament\Resources\Clients\RelationManagers;

use App\Filament\Support\HintLine;
use App\Filament\Support\PhoneText;
use App\Services\NumberChecks;
use App\Stt\LanguageChoice;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;

/**
 * The people at a client (since v1.2): a recording whose caller has one of these names or phone numbers is filed under
 * the client, and gets the contact's language when it has none.
 */
class ContactsRelationManager extends RelationManager
{
    protected static string $relationship = 'contacts';

    protected static ?string $title = 'Contacts';

    /** In the console's language, on the tab and above the list. */
    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('Contacts');
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->label(__('Name'))->required()->maxLength(120)
                ->live(onBlur: true, condition: fn (): bool => NumberChecks::on())
                ->helperText(fn (?string $state): string => HintLine::for($state, isPerson: true) ?? __('As it shows on calls: the WhatsApp name or the name in your phone.')),
            TextInput::make('phone')->label(__('Phone'))->tel()->maxLength(40)->helperText(PhoneText::unbroken(__('Any format: +92 300 1234567 and 0300-1234567 match.'))),
            TextInput::make('email')->label(__('Email'))->email()->maxLength(190)->helperText(__('Matches calendar invitations.')),
            Select::make('language')->label(__('Language'))->options(LanguageChoice::selectOptions())->placeholder(__("The project's language"))
                ->dehydrateStateUsing(fn (?string $state): ?string => LanguageChoice::normalize($state)),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->modelLabel(__('contact'))->pluralModelLabel(__('contacts'))
            ->recordTitleAttribute('name')
            ->defaultSort('name')
            ->columns([
                TextColumn::make('name')->label(__('Name'))->searchable()->weight('medium'),
                TextColumn::make('phone')->label(__('Phone'))->searchable()->placeholder('—')
                    ->formatStateUsing(fn (string $state): Htmlable => PhoneText::html($state)),
                TextColumn::make('email')->label(__('Email'))->searchable()->placeholder('—'),
                TextColumn::make('language')->label(__('Language'))->formatStateUsing(fn (?string $state): string => $state === null ? '—' : __(LanguageChoice::label($state)))->placeholder('—'),
            ])
            ->headerActions([CreateAction::make()->label(__('Add contact'))->modalHeading(__('Add contact'))])
            ->recordActions([EditAction::make(), DeleteAction::make()])
            ->toolbarActions([BulkActionGroup::make([DeleteBulkAction::make()->modalHeading(__('Delete selected contacts'))])]);
    }
}

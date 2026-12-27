<?php

declare(strict_types=1);

namespace App\Filament\Resources\Clients\RelationManagers;

use App\Filament\Support\HintLine;
use App\Filament\Support\Notice as Notification;
use App\Models\Client;
use App\Services\NumberChecks;
use App\Stt\KeytermPolicy;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rules\Unique;

/** Per-client vocabulary (names, products, jargon). Sanitized with the same policy the providers use. */
class KeytermsRelationManager extends RelationManager
{
    protected static string $relationship = 'keyterms';

    protected static ?string $title = 'Keyterms';

    /** In the console's language, on the tab and above the list. */
    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('Keyterms');
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('term')->label(__('Keyterm'))->required()->maxLength(KeytermPolicy::MAX_CHARS)
                ->unique(ignoreRecord: true, modifyRuleUsing: fn (Unique $rule) => $rule->where('client_id', $this->getOwnerRecord()->getKey()))
                ->rule(fn () => function (string $attribute, mixed $value, \Closure $fail): void {
                    if (($message = KeytermPolicy::validate((string) $value)) !== null) {
                        $fail(__($message));
                    }
                })
                ->dehydrateStateUsing(fn (?string $state): string => KeytermPolicy::sanitize([$state])[0] ?? '')
                ->live(onBlur: true, condition: fn (): bool => NumberChecks::on())
                ->helperText(fn (?string $state): string => HintLine::for($state) ?? __('Names, products, places or jargon (≤ 50 chars, ≤ 5 words). Live captions use the first 50–100.')),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->modelLabel(__('keyterm'))->pluralModelLabel(__('keyterms'))
            ->recordTitleAttribute('term')
            ->defaultSort('id')
            ->columns([
                TextColumn::make('term')->label(__('Keyterm'))->searchable()->weight('medium'),
                TextColumn::make('created_at')->since()->label(__('Added')),
            ])
            ->headerActions([
                CreateAction::make()->label(__('Add keyterm'))->modalHeading(__('Add keyterm')),
                Action::make('bulkAdd')
                    ->label(__('Paste list'))
                    ->schema([Textarea::make('terms')->label(__('Keyterms'))->rows(8)->required()->helperText(__('One keyterm per line or comma-separated.'))])
                    ->action(function (array $data): void {
                        /** @var Client $client */
                        $client = $this->getOwnerRecord();
                        $existing = array_map('mb_strtolower', $client->keytermList());
                        $added = [];
                        foreach (KeytermPolicy::sanitize(preg_split('/[\r\n,]+/', (string) $data['terms']) ?: []) as $term) {
                            if (KeytermPolicy::validate($term) !== null || in_array(mb_strtolower($term), $existing, true)) {
                                continue;
                            }
                            $client->keyterms()->create(['term' => $term]);
                            $existing[] = mb_strtolower($term);
                            $added[] = $term;
                        }
                        Notification::make()->title(trans_choice('Added :count keyterm|Added :count keyterms', count($added)))->body(HintLine::forMany($added))->success()->send();
                    }),
            ])
            ->recordActions([EditAction::make(), DeleteAction::make()])
            ->toolbarActions([BulkActionGroup::make([DeleteBulkAction::make()->modalHeading(__('Delete selected keyterms'))])]);
    }
}

<?php

declare(strict_types=1);

namespace App\Filament\Pages\LiveAssist;

use App\Filament\Concerns\LiveAssistOnly;
use App\Filament\Support\ConsoleDates;
use App\Filament\Support\HintLine;
use App\Filament\Support\Notice as Notification;
use App\Filament\Support\Shell;
use App\Models\AssistPrep;
use App\Models\Client;
use App\Models\ClientFile;
use App\Models\User;
use App\Services\Assist\AssistDefaults;
use App\Services\Assist\AssistRecords;
use App\Services\NumberChecks;
use App\Services\SettingsRepository;
use App\Services\Workspaces\CurrentWorkspace;
use App\Support\AssistName;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Pages\Page;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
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
 * Call Assistant preps (v1.9 L8, docs/API_ASSIST.md "Preps"): make one for a meeting (its type, who, the goals, what to
 * discuss, a project and its documents, the mode, the hint level and language help), schedule it, change or cancel
 * it. A prep is started from the desktop or phone app ("Start now", or armed before its time); the console holds the
 * same preps as the apps. Since V23-30 a prep opens on its Get ready page (AssistPrepPage): the boxes, Get ready and
 * what it understood; the old brief fields are under More options.
 */
class AssistPreps extends Page implements HasTable
{
    use InteractsWithTable;
    use LiveAssistOnly;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    protected static string|BackedEnum|null $activeNavigationIcon = Heroicon::ClipboardDocumentList;

    protected static string|UnitEnum|null $navigationGroup = 'Call Assistant';

    protected static ?string $navigationLabel = 'Preps';

    protected static ?int $navigationSort = 1;

    protected static ?string $title = 'Call Assistant preps';

    protected static ?string $slug = 'live-assist/preps';

    public const STATUS_LABELS = ['draft' => 'Draft', 'scheduled' => 'Scheduled', 'armed' => 'Waiting for the meeting', 'done' => 'Started', 'cancelled' => 'Cancelled'];

    /** In the console's language (the new frame in Urdu); English reads as before. */
    public function getTitle(): string
    {
        return AssistName::t('Call Assistant preps');
    }

    public static function getNavigationLabel(): string
    {
        return __('Preps');
    }

    public function getSubheading(): string
    {
        return __('Get ready for a meeting here, then start it from the desktop or phone app.');
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('create')->label(__('New prep'))->icon(Heroicon::OutlinedPlus)
                ->visible(fn (): bool => self::canChange())
                ->modalHeading(__('New prep'))->modalWidth('3xl')
                ->fillForm(fn (): array => ['meeting_type' => 'general', ...AssistDefaults::for(self::person(), 'general')])
                ->schema(fn (): array => self::form())
                ->modalSubmitActionLabel(__('Save prep'))
                ->action(function (array $data): void {
                    $prep = new AssistPrep(['workspace_id' => (int) CurrentWorkspace::id(), 'user_id' => self::personId()]);
                    self::save($prep, $data);
                    Notification::make()->title(__('Prep saved'))->body(__('Now tell the assistant what you know, then press Get ready.'))->success()->send();
                    // Straight on to what the person does next: the boxes and Get ready.
                    $this->redirect(AssistPrepPage::getUrl(['prep' => $prep->id]));
                }),
        ];
    }

    public function table(Table $table): Table
    {
        $tz = app(SettingsRepository::class)->consoleTimezone();

        return $table
            ->pluralModelLabel(fn (): string => (string) $this->getTitle()) // what a screen reader calls the list
            ->query(fn (): Builder => AssistPrep::query()->where('workspace_id', CurrentWorkspace::id())->where('user_id', self::personId())->with(['project', 'documents']))
            ->defaultSort('updated_at', 'desc')
            ->recordUrl(fn (AssistPrep $p): string => AssistPrepPage::getUrl(['prep' => $p->id]))
            ->columns([
                TextColumn::make('title')->label(__('Meeting'))->weight('semibold')->placeholder(__('Untitled'))->wrap()
                    ->description(fn (AssistPrep $p): string => $p->counterpart !== null
                        ? __(':type · with :name', ['type' => __(AssistRecords::MEETING_TYPES[$p->meeting_type]), 'name' => $p->counterpart])
                        : __(AssistRecords::MEETING_TYPES[$p->meeting_type])),
                TextColumn::make('project.name')->label(__('Project'))->placeholder('—'),
                // The meeting wraps, and Hints and Documents show in a wide window only (the panel takes its room up to
                // 2xl), so Get ready always has its room.
                TextColumn::make('hint_level')->label(__('Hints'))->visibleFrom('2xl')
                    ->formatStateUsing(fn (string $state): string => isset(AssistRecords::HINT_LEVELS[$state]) ? __(AssistRecords::HINT_LEVELS[$state]) : $state),
                TextColumn::make('documents_count')->label(__('Documents'))->visibleFrom('2xl')->state(fn (AssistPrep $p): int => $p->documents->count())->badge()->color('gray'),
                // In the console's language and clock (17 دسمبر 2026 · 4:00 شام in Urdu, 16:00 on a 24-hour clock).
                TextColumn::make('scheduled_at')->label(__('When'))->dateTime('M j, Y · g:i A', $tz)->placeholder(__('Not scheduled'))->sortable()
                    ->formatStateUsing(fn (mixed $state): ?string => blank($state) ? null : ConsoleDates::dateTime(Carbon::parse($state)->setTimezone($tz), Shell::timeFormat())),
                TextColumn::make('status')->label(__('Status'))->badge()
                    ->state(fn (AssistPrep $p): string => isset(self::STATUS_LABELS[$p->currentStatus()]) ? __(self::STATUS_LABELS[$p->currentStatus()]) : $p->currentStatus())
                    ->color(fn (AssistPrep $p): string => match ($p->currentStatus()) {
                        'scheduled', 'armed' => 'info', 'done' => 'success', 'cancelled' => 'gray', default => 'warning',
                    }),
            ])
            ->filters([
                SelectFilter::make('shown')->label(__('Show'))->options(['open' => __('To come'), 'all' => __('All')])->default('open')->selectablePlaceholder(false)
                    ->query(fn (Builder $q, array $data): Builder => ($data['value'] ?? 'open') === 'open' ? $q->whereIn('status', ['draft', 'scheduled', 'armed']) : $q),
            ])
            ->recordActions([
                Action::make('getReady')->label(__('Get ready'))->icon(Heroicon::OutlinedClipboardDocumentCheck)
                    ->url(fn (AssistPrep $p): string => AssistPrepPage::getUrl(['prep' => $p->id])),
                Action::make('edit')->label(__('Edit'))->icon(Heroicon::OutlinedPencilSquare)->color('gray')
                    ->visible(fn (AssistPrep $p): bool => self::canChange() && ! in_array($p->currentStatus(), ['done', 'cancelled'], true))
                    ->modalHeading(__('Edit prep'))->modalWidth('3xl')
                    ->fillForm(fn (AssistPrep $p): array => self::formData($p))
                    ->schema(fn (): array => self::form())
                    ->modalSubmitActionLabel(__('Save prep'))
                    ->action(function (AssistPrep $p, array $data): void {
                        self::save($p, $data);
                        Notification::make()->title(__('Prep saved'))->success()->send();
                    }),
                Action::make('cancel')->label(__('Cancel'))->icon(Heroicon::OutlinedXCircle)->color('gray')
                    ->visible(fn (AssistPrep $p): bool => self::canChange() && in_array($p->currentStatus(), ['scheduled', 'armed'], true))
                    ->requiresConfirmation()->modalHeading(__('Cancel this prep?'))->modalDescription(__('It is kept, and the apps no longer wait for its meeting.'))
                    ->modalSubmitActionLabel(__('Cancel prep'))->modalCancelActionLabel(__('Keep it'))
                    ->action(fn (AssistPrep $p) => $p->forceFill(['status' => 'cancelled', 'armed_until' => null])->save()),
                Action::make('delete')->label(__('Delete'))->icon(Heroicon::OutlinedTrash)->color('danger')
                    ->visible(fn (): bool => self::canChange())
                    ->requiresConfirmation()->modalHeading(__('Delete this prep?'))
                    ->modalDescription(__('Its notes and documents go now. Sessions started from it keep their reports.'))
                    ->action(function (AssistPrep $p): void {
                        AssistRecords::erasePrep($p);
                        Notification::make()->title(__('Prep deleted'))->success()->send();
                    }),
            ])
            ->emptyStateIcon(Heroicon::OutlinedClipboardDocumentList)
            ->emptyStateHeading(__('No preps yet'))
            ->emptyStateDescription(AssistName::t('A prep tells Call Assistant about a meeting: who it is with, your goals and what to discuss.'))
            // One main button (C10 item 3): the page's own New prep.
            ->emptyStateActions([Action::make('createFirst')->label(__('New prep'))->icon(Heroicon::OutlinedPlus)
                ->visible(fn (): bool => self::canChange())
                ->alpineClickHandler("\$wire.mountAction('create')")]);
    }

    /**
     * The prep's details: what kind of call, its title, who and when; the old brief fields (Call Assistant reads them as
     * they are) under More options, folded.
     *
     * @return list<Component|Field>
     */
    public static function form(): array
    {
        $text = fn (string $name, string $label, string $placeholder = ''): Textarea => Textarea::make($name)->label($label)->rows(3)->maxLength(AssistPrep::MAX_TEXT)->placeholder($placeholder);

        return [
            Grid::make(2)->schema([
                Select::make('meeting_type')->label(__('Meeting type'))->options(self::words(AssistRecords::MEETING_CHOICES))->required()->selectablePlaceholder(false)->live()
                    // A new meeting type brings its defaults (Call Assistant → Settings).
                    ->afterStateUpdated(function (Set $set, ?string $state): void {
                        foreach (AssistDefaults::for(self::person(), (string) $state) as $field => $value) {
                            $set($field, $value);
                        }
                    }),
                TextInput::make('title')->label(__('Title'))->placeholder(__('Interview at Acme'))->maxLength(200),
                TextInput::make('counterpart')->label(__('assist_context.with_person'))->placeholder(__('Sara Khan'))->maxLength(200)
                    ->live(onBlur: true, condition: fn (): bool => NumberChecks::on())->helperText(fn (?string $state): ?string => HintLine::for($state)),
                DateTimePicker::make('scheduled_at')->label(__('When'))->seconds(false)->timezone(app(SettingsRepository::class)->consoleTimezone())
                    ->helperText(__('Leave empty to start it whenever you like.')),
            ]),
            Section::make(__('More options'))->compact()->collapsible()->collapsed()->schema([
                Grid::make(2)->schema([
                    TextInput::make('company')->label(__('Company'))->maxLength(200)
                        ->live(onBlur: true, condition: fn (): bool => NumberChecks::on())->helperText(fn (?string $state): ?string => HintLine::for($state)),
                    Select::make('client_id')->label(__('Project'))->placeholder(__('None'))->searchable()->live()
                        ->options(fn (): array => self::projects()->pluck('name', 'id')->all())
                        ->afterStateUpdated(fn (Set $set) => $set('file_ids', [])),
                ]),
                Select::make('file_ids')->label(__('Documents'))->multiple()->maxItems(20)
                    ->helperText(AssistName::t('Files of the project that Call Assistant reads, such as a job description or a brief.'))
                    ->options(fn (Get $get): array => filled($get('client_id')) ? self::files((string) $get('client_id'))->pluck('name', 'id')->all() : [])
                    ->disabled(fn (Get $get): bool => blank($get('client_id'))),
                $text('goals', __('My goals'), __('Get the offer; agree the start date')),
                Grid::make(2)->schema([$text('done', __('Done so far')), $text('not_done', __('Not done yet'))]),
                $text('to_discuss', __('To discuss')),
                $text('instructions', AssistName::t('Instructions for Call Assistant'), __('Keep answers short; mention my Laravel work')),
                // The mode stays as the prep has it (or its meeting type's default); the prep page's Quality sets it.
                Hidden::make('mode'),
                Grid::make(2)->schema([
                    Select::make('hint_level')->label(__('Hints'))->options(self::words(AssistRecords::HINT_LEVELS))->required()->selectablePlaceholder(false),
                    Select::make('language_help')->label(__('Language help'))->options(self::words(AssistRecords::LANGUAGE_HELP))->required()->selectablePlaceholder(false),
                ]),
            ]),
        ];
    }

    /** @return array<string, mixed> [$prep] as the form shows it */
    public static function formData(AssistPrep $prep): array
    {
        return [
            ...$prep->only(['meeting_type', 'counterpart', 'company', 'goals', 'done', 'not_done', 'to_discuss', 'instructions', 'hint_level', 'mode', 'language_help']),
            'title' => $prep->title, 'client_id' => $prep->client_id, 'file_ids' => $prep->documents->pluck('id')->all(),
            'scheduled_at' => $prep->scheduled_at?->copy()->setTimezone(app(SettingsRepository::class)->consoleTimezone())->format('Y-m-d H:i:s'),
        ];
    }

    /**
     * Saves [$prep] from the form: only the person's own project and its files, whatever the browser sent.
     *
     * @param  array<string, mixed>  $data
     */
    public static function save(AssistPrep $prep, array $data): void
    {
        foreach (['meeting_type' => AssistRecords::MEETING_CHOICES, 'mode' => AssistRecords::MODES, 'hint_level' => AssistRecords::HINT_LEVELS, 'language_help' => AssistRecords::LANGUAGE_HELP] as $field => $allowed) {
            // An existing prep's mode is the prep page's Quality alone: a new meeting type in Edit or Details brings
            // its defaults to the form, never a new mode.
            if ($field === 'mode' && $prep->exists) {
                continue;
            }
            if (array_key_exists((string) ($data[$field] ?? ''), $allowed)) {
                $prep->setAttribute($field, $data[$field]);
            }
        }
        foreach (AssistPrep::TEXT_FIELDS as $field) {
            $value = is_string($data[$field] ?? null) ? trim(mb_substr($data[$field], 0, AssistPrep::MAX_TEXT)) : '';
            $prep->setAttribute($field, $value === '' ? null : $value);
        }
        $project = filled($data['client_id'] ?? null) ? self::projects()->find($data['client_id']) : null;
        $prep->client_id = $project?->id;
        $prep->scheduled_at = filled($data['scheduled_at'] ?? null) ? Carbon::parse((string) $data['scheduled_at'], 'UTC')->utc() : null;
        // A draft or a scheduled prep follows its time; an armed one stays armed until it starts or is cancelled.
        if (in_array($prep->status, [null, '', 'draft', 'scheduled'], true)) {
            $prep->status = $prep->scheduled_at !== null ? 'scheduled' : 'draft';
        }
        $prep->save();

        $files = $project instanceof Client ? self::files($project->id)->whereIn('id', (array) ($data['file_ids'] ?? []))->get() : collect();
        // About four characters a token, as the device API counts a document.
        $prep->documents()->sync($files->mapWithKeys(fn (ClientFile $f): array => [$f->id => ['tokens' => (int) ceil(mb_strlen((string) $f->text) / 4)]])->all());
    }

    /**
     * A draft prep of [$meetingType] for the Assistant page's choices (the apps' Get ready opens with one click): the
     * person's newest empty draft of that type when there is one, so choosing again never piles up empty drafts; else
     * a new one with the type's defaults. Null where the person may not change preps.
     */
    public static function draftFor(string $meetingType): ?AssistPrep
    {
        if (! self::canAccess() || ! self::canChange() || ! array_key_exists($meetingType, AssistRecords::MEETING_CHOICES)) {
            return null;
        }
        $empty = AssistPrep::query()->where('workspace_id', CurrentWorkspace::id())->where('user_id', self::personId())
            ->where('status', 'draft')->where('meeting_type', $meetingType)->whereNull('scheduled_at')->withCount(['documents', 'items'])
            ->latest('updated_at')->limit(20)->get()->first(fn (AssistPrep $p): bool => ! self::hasContent($p));
        if ($empty instanceof AssistPrep) {
            return $empty;
        }
        $prep = new AssistPrep(['workspace_id' => (int) CurrentWorkspace::id(), 'user_id' => self::personId()]);
        self::save($prep, ['meeting_type' => $meetingType, ...AssistDefaults::for(self::person(), $meetingType)]);

        return $prep;
    }

    /**
     * Whether a prep holds anything the person gave it (the apps' hasContent): a typed field, a document, a note or a
     * file, or a preparation made. Reads documents_count and items_count when the query counted them.
     */
    public static function hasContent(AssistPrep $prep): bool
    {
        foreach (AssistPrep::TEXT_FIELDS as $field) {
            if (trim((string) $prep->getAttribute($field)) !== '') {
                return true;
            }
        }
        $documents = $prep->getAttribute('documents_count') ?? $prep->documents()->count();
        $items = $prep->getAttribute('items_count') ?? $prep->items()->count();

        return (int) $documents > 0 || (int) $items > 0 || ($prep->prep_status ?? 'none') !== 'none';
    }

    /** @return Builder<Client> the person's own projects in this workspace (projects are private, v1.5) */
    private static function projects(): Builder
    {
        return Client::query()->where('workspace_id', CurrentWorkspace::id())->where('user_id', self::personId())->orderBy('name');
    }

    /** @return Builder<ClientFile> the ready files of one of the person's own projects */
    private static function files(string $projectId): Builder
    {
        return ClientFile::query()->where('workspace_id', CurrentWorkspace::id())->where('status', 'ready')
            ->whereIn('client_id', self::projects()->whereKey($projectId)->select('id'))->orderBy('name');
    }

    /**
     * A list's labels in the console's language; its keys stay as they are.
     *
     * @param  array<string, string>  $labels
     * @return array<string, string>
     */
    private static function words(array $labels): array
    {
        return array_map(fn (string $label): string => __($label), $labels);
    }

    private static function person(): ?User
    {
        $user = auth()->user();

        return $user instanceof User ? $user : null;
    }
}

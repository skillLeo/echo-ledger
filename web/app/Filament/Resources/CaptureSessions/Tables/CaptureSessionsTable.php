<?php

declare(strict_types=1);

namespace App\Filament\Resources\CaptureSessions\Tables;

use App\Enums\SessionStatus;
use App\Enums\SourceApp;
use App\Enums\SourceDevice;
use App\Enums\SttProviderKey;
use App\Enums\TranscriptErrorCode;
use App\Enums\TranscriptStatus;
use App\Exceptions\ApiError;
use App\Filament\Auth\EditProfile;
use App\Filament\Resources\CaptureSessions\CaptureSessionResource;
use App\Filament\Resources\CaptureSessions\Pages\ListCaptureSessions;
use App\Filament\Resources\Devices\DeviceResource;
use App\Filament\Support\ConsoleDates;
use App\Filament\Support\ConsoleV2;
use App\Filament\Support\FailedUpload;
use App\Filament\Support\LibraryView;
use App\Filament\Support\Notice as Notification;
use App\Filament\Support\NoticeTargets;
use App\Filament\Support\ProjectArchive;
use App\Filament\Support\Refusal;
use App\Filament\Support\Shell;
use App\Filament\Support\V2CopyForAi;
use App\Filament\Support\V2Glyph;
use App\Filament\Support\WhatsAppActions;
use App\Http\Resources\LibraryItemResource;
use App\Models\CaptureSession;
use App\Models\Transcript;
use App\Models\User;
use App\Services\FinalTranscriptCoordinator;
use App\Services\Library\LibraryFacets;
use App\Services\LibraryOrganiser;
use App\Services\RetentionPolicy;
use App\Services\SessionMarkers;
use App\Services\SettingsRepository;
use App\Services\Titles\TitleSql;
use App\Services\TranscribeLater;
use App\Services\Usage\UsageLedger;
use App\Services\Views\TranscriptViews;
use App\Services\Workspaces\ConsoleAccess;
use App\Services\Workspaces\CurrentWorkspace;
use App\Services\Workspaces\Workspaces;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Enums\Size;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\Layout\Split;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ViewColumn;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Queue\CallQueuedClosure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Js;
use Illuminate\Support\Str;
use Livewire\Component;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

final class CaptureSessionsTable
{
    /** How often the list and a recording page refresh while something is uploading or being transcribed. */
    public const LIVE_POLL = '5s';

    /** An upload or transcript untouched for this long is not live any more: an abandoned upload must not poll for ever. */
    public const LIVE_HOURS = 6;

    public static function configure(Table $table): Table
    {
        return $table
            // Since v1.5 (Phase 1C): Group by and Sort by from the Library's toolbar menus, remembered per person and view.
            ->defaultSort(fn (Builder $query, HasTable $livewire): Builder => LibraryView::applySort(
                $query,
                property_exists($livewire, 'librarySort') ? (string) $livewire->librarySort : LibraryView::DEFAULT_SORT,
                CurrentWorkspace::userId(),
            ))
            ->groups(LibraryView::groups())
            ->groupingSettingsHidden()
            ->groupingDirectionSettingHidden()
            // The new Library's rows also show the unread dot: whether this person opened each one (U9).
            // Since v2.1 also whether an upload of each failed: the row's state is its one Status (LibraryFilters::state).
            ->modifyQueryUsing(fn (Builder $query): Builder => self::withRowData($query))
            // The phone's list: one row per recording (tile, title, time, a second line, a status only when needed).
            // Since v1.6 (P4.4) the Library's List/Table switch shows a table instead, its columns chosen in Columns.
            // Since v2.0 (ui_v2.library) the rows of the apps' Library: filament.v2.library-row.
            ->columns(self::isTable($table) ? self::tableColumns() : (ConsoleV2::library() ? self::v2Columns() : [
                Split::make([
                    ViewColumn::make('title')->label('Title')->view('filament.library.row')
                        ->searchable(query: fn (Builder $query, string $search): Builder => self::searchTitleOrClient($query, $search)),
                    // Plan 6: the pin (the console's own glyph; Heroicons has none), never the star important uses.
                    IconColumn::make('pinned')->label('Pinned')->boolean()->trueIcon(V2Glyph::html('pin'))->falseIcon(V2Glyph::html('pin'))
                        ->trueColor('warning')->falseColor('gray')->grow(false)
                        ->tooltip(fn (CaptureSession $record): string => $record->pinned ? __('Unpin') : __('Pin to the top'))
                        ->extraAttributes(fn (CaptureSession $record): array => ['class' => $record->pinned ? 'el-pin el-on' : 'el-pin'])
                        ->action(fn (CaptureSession $record) => app(LibraryOrganiser::class)->update($record, ['pinned' => ! $record->pinned])),
                ])->extraAttributes(['class' => 'el-split']),
                // What the row already folds into its lines (the tile names the app and device, the status shows
                // only when it needs the person), kept as columns for the state they carry.
                TextColumn::make('source_device')->label('Source')->hidden(),
                TextColumn::make('source_app')->label('App')->hidden(),
                TextColumn::make('client.name')->label('Project')->hidden(),
                TextColumn::make('labels.label')->label('Labels')->hidden(),
                TextColumn::make('device.name')->label('Device')->state(fn (CaptureSession $r): string => self::deviceLabel($r))->hidden(),
                TextColumn::make('status')->hidden(),
                TextColumn::make('finalTranscript.status')->label('Transcript')->hidden(),
            ]))
            ->columnManagerTriggerAction(fn (Action $action): Action => $action->label(__('Columns'))->icon(Heroicon::OutlinedViewColumns))
            ->recordClasses(fn (CaptureSession $record, HasTable $livewire): ?string => property_exists($livewire, 'selected') && $livewire->selected === $record->id ? 'el-current' : null)
            // Since 2.0.0-p (ui_v2.library) the filter panel holds every filter (filament.v2.library-filters).
            ->filters(ConsoleV2::library() ? [] : [
                // The filters in the console's language (since W-213; English reads exactly as before).
                SelectFilter::make('source_device')->label(__('Source device'))->options(self::choices(SourceDevice::class))->multiple(),
                SelectFilter::make('source_app')->label(__('Source app'))->options(self::choices(SourceApp::class))->multiple(),
                SelectFilter::make('client')->label(__('Project'))
                    ->relationship('client', 'name', fn (Builder $query): Builder => $query->where('workspace_id', CurrentWorkspace::id())->where('user_id', CurrentWorkspace::userId()))
                    ->searchable()->preload(),
                SelectFilter::make('status')->label(__('Status'))->options(self::choices(SessionStatus::class)),
                SelectFilter::make('tag')->label(__('Bookmark tag'))
                    ->options(fn (): array => array_combine(app(SettingsRepository::class)->markerTags(), array_map(fn (string $tag): string => in_array($tag, SessionMarkers::DEFAULT_TAGS, true) ? __($tag) : $tag, app(SettingsRepository::class)->markerTags())))
                    ->query(fn (Builder $query, array $data): Builder => blank($data['value'] ?? null) ? $query
                        : $query->whereHas('markers', fn (Builder $m): Builder => $m->where('tag', $data['value']))),
                SelectFilter::make('label')->label(__('Label'))
                    ->options(fn (): array => collect(app(LibraryOrganiser::class)->labels((int) CurrentWorkspace::id()))->pluck('label', 'label')->all())
                    ->query(fn (Builder $query, array $data): Builder => blank($data['value'] ?? null) ? $query
                        : $query->whereHas('labels', fn (Builder $l): Builder => $l->where('label', $data['value']))),
                Filter::make('bookmarked')->label(__('Has bookmarks'))->toggle()
                    ->query(fn (Builder $query): Builder => $query->whereHas('markers')),
                Filter::make('started_at')
                    // "From" alone is a call's sender in Urdu (ماخذ): the date's own word, English "From" as before.
                    ->schema([DatePicker::make('from')->label(trans()->has('From (date)') ? __('From (date)') : 'From'), DatePicker::make('until')->label(__('Until'))])
                    ->query(fn (Builder $query, array $data): Builder => self::filterByDisplayDay($query, $data['from'] ?? null, $data['until'] ?? null)),
            ])
            // The trigger shows the active-filter count as a badge once a filter is on; its accessible name must
            // contain that visible number (WCAG 2.5.3), so the label carries it too. It sits inside the search pill.
            ->filtersTriggerAction(fn (Action $action, Table $table): Action => $action
                ->icon(Heroicon::OutlinedAdjustmentsHorizontal)
                ->extraAttributes(fn (): array => ['data-active-filters' => (string) $table->getActiveFiltersCount()])
                ->label(fn (): string => __('Filters, :count active', ['count' => $table->getActiveFiltersCount()])))
            // Live status: the list refreshes every few seconds while it shows a recording that is uploading or being
            // transcribed, and stops by itself once none is.
            // The new Library polls through its own quiet check instead (ListCaptureSessions::v2Poll): the list is drawn
            // again only when one of its moving rows moved.
            ->poll(fn (HasTable $livewire): ?string => ! ConsoleV2::library() && self::showsPending($livewire->getTableRecords()) ? self::LIVE_POLL : null)
            // Since v1.5 members and viewers only open their recordings here (a read-only console).
            ->recordActions(ConsoleAccess::readOnly() ? [ViewAction::make()->label(__('Open'))] : [
                // Since v1.6 (P5.3): in Failed uploads, Retry where something here can fix it, and Delete.
                ...self::failedActions(),
                // UX-22: the new Library's ⋯ opens the row's one menu, the same as a right-click and Shift+F10
                // (filament.v2.context-menu-script; WhatsApp is under its Share ›). Its Delete stays for a phone's left
                // swipe (filament.v2.library-swipe), which asks first, and is not drawn. Under row_menu_v2 the row's own
                // arrow under the time (filament.v2.library-row) takes the ⋯'s place.
                ...(ConsoleV2::library() ? [...(ConsoleV2::rowMenu() ? [] : [self::rowMenuAction()]), self::rowDeleteAction()->extraAttributes(['hidden' => true])] : [
                    ActionGroup::make([
                        ViewAction::make()->label(__('Open')),
                        self::renameAction(),
                        // Since v1.6 (P5.5): the text of the view it opens in, the text and the voice, or a 7-day link.
                        WhatsAppActions::send(),
                        self::rowDeleteAction(),
                    ])->label(__('More'))->tooltip(__('More'))->color('gray'),
                ]),
            ])
            // Since v1.6 (P5.2) the selection bar holds them: "8 selected · Move · Label · Export · Delete · More · Clear".
            ->toolbarActions(ConsoleAccess::readOnly() ? [] : self::bulkBar())
            // Since U9b: the new Library grows with Load more (ListCaptureSessions::paginateTableQuery): no page size to pick.
            ->when(ConsoleV2::library(), fn (Table $table): Table => $table->paginated([ListCaptureSessions::V2_CHUNK]))
            // Since v1.6 (P5.2): an empty state for each way the list can be empty, with one clear next step.
            ->emptyStateIcon(fn (HasTable $livewire, Table $table): string => self::emptyState($livewire, $table)['icon'])
            ->emptyStateHeading(fn (HasTable $livewire, Table $table): string => self::emptyState($livewire, $table)['heading'])
            ->emptyStateDescription(fn (HasTable $livewire, Table $table): string => self::emptyState($livewire, $table)['description'])
            ->emptyStateActions([
                Action::make('clearSearchAndFilters')->label(fn (HasTable $livewire): string => ConsoleV2::library() && ! $livewire->hasTableSearch() ? __('Clear filters') : __('Clear search and filters'))->color('gray')
                    ->visible(fn (HasTable $livewire, Table $table): bool => self::emptyState($livewire, $table)['kind'] === 'search')
                    // Only the sessions list page shows this table, and its page has the filter form.
                    ->action(function (ListRecords $livewire): void {
                        $livewire->resetTableSearch();
                        $livewire->removeTableFilters();
                        // Since 2.0.0-p: the new Library's own filters too.
                        if (method_exists($livewire, 'clearFilters')) {
                            $livewire->clearFilters();
                        }
                    }),
                Action::make('showAll')->label(__('Show all recordings'))->color('gray')
                    ->visible(fn (HasTable $livewire, Table $table): bool => self::emptyState($livewire, $table)['kind'] === 'view')
                    ->action(function (HasTable $livewire): void {
                        if (method_exists($livewire, 'showAllRecordings')) {
                            $livewire->showAllRecordings();
                        }
                    }),
                Action::make('uploadFirst')->label(__('Upload a voice note'))->icon(Heroicon::OutlinedArrowUpTray)
                    ->visible(fn (HasTable $livewire, Table $table): bool => self::emptyState($livewire, $table)['kind'] === 'empty' && ! ConsoleAccess::readOnly())
                    ->alpineClickHandler("\$dispatch('el-upload-pick')"),
                Action::make('pairDevice')->label(__('Sign in a device'))->icon(Heroicon::OutlinedQrCode)->color('gray')
                    ->visible(fn (HasTable $livewire, Table $table): bool => self::emptyState($livewire, $table)['kind'] === 'empty')
                    // Members and viewers can't open the Devices list: their own Devices page in Settings signs one in.
                    ->url(fn (): string => DeviceResource::canAccess() ? DeviceResource::getUrl('index') : EditProfile::settingsUrl('devices', 'devices.pair')),
            ]);
    }

    /**
     * What a Library row reads, loaded with the rows: the Library's own list and a project's Recordings tab (which
     * draws the same rows) load the same, so the two never differ.
     *
     * @param  Builder<CaptureSession>  $query
     * @return Builder<CaptureSession>
     */
    public static function withRowData(Builder $query): Builder
    {
        return ConsoleV2::library()
            ? RetentionPolicy::withTranscribing(LibraryItemResource::withUploadFailed($query->with(['labels', 'finalTranscript' => fn ($final) => self::rowTranscriptColumns($final), 'client', 'device',
                'opens' => fn ($opens) => $opens->where('user_id', (int) auth()->id())])->withExists('recordings')))
            : $query->with('labels');
    }

    /**
     * The v2.0 Library's list (ui_v2.library): one row per recording as the apps draw it, the source's icon, the
     * title, one status at most, the second line, and the time above the length.
     *
     * @return list<Split>
     */
    public static function v2Columns(): array
    {
        return [
            Split::make([
                // Since 2.0.0-p every word somewhere among the title, the transcripts (and screen moments) and the project path.
                ViewColumn::make('title')->label(__('Title'))->view('filament.v2.library-row')
                    ->searchable(query: fn (Builder $query, string $search): Builder => self::searchTitlesAndTranscripts($query, $search)),
            ]),
        ];
    }

    /**
     * An enum's cases as a filter's choices, each named in the console's language (the values stay the cases').
     *
     * @param  class-string<SourceDevice|SourceApp|SessionStatus>  $enum
     * @return array<string, string>
     */
    private static function choices(string $enum): array
    {
        return collect($enum::cases())->mapWithKeys(fn (SourceDevice|SourceApp|SessionStatus $case): array => [$case->value => __((string) $case->getLabel())])->all();
    }

    /** Whether the Library shows its table rather than its list (the page's List/Table switch). */
    public static function isTable(Table $table): bool
    {
        $livewire = $table->getLivewire();

        return property_exists($livewire, 'libraryLayout') && $livewire->libraryLayout === 'table';
    }

    /**
     * The Library as a table (since v1.6, P4.4): title, app, project, length, date and status, with the device and
     * the labels in Columns. A plain click opens the drawer as in the list.
     *
     * @return list<TextColumn>
     */
    public static function tableColumns(): array
    {
        $zone = fn (): string => app(SettingsRepository::class)->consoleTimezone();

        return [
            TextColumn::make('title')->label(__('Title'))->weight('medium')
                ->state(fn (CaptureSession $r): string => $r->displayTitle())
                ->extraAttributes(fn (CaptureSession $r): array => ['data-recording' => $r->id, 'draggable' => ConsoleAccess::readOnly() ? 'false' : 'true', 'class' => 'el-table-title'])
                ->searchable(query: fn (Builder $query, string $search): Builder => self::searchTitleOrClient($query, $search)),
            // The app's and the device's names in the console's language under the new Library (English as before).
            TextColumn::make('source_app')->label(__('App'))->toggleable()
                ->formatStateUsing(fn (?SourceApp $state): string => ConsoleV2::library() ? __((string) $state?->getLabel()) : (string) $state?->getLabel()),
            // Since the new Library (docs/PLAN_NAV_3_LEVELS.md section 0) nothing is called the Inbox: a recording has no project.
            TextColumn::make('client.name')->label(__('Project'))->placeholder(ConsoleV2::library() ? __('No project') : __('Inbox'))->toggleable(),
            TextColumn::make('device.name')->label(__('Device'))->state(fn (CaptureSession $r): string => ConsoleV2::library() ? __(self::deviceLabel($r)) : self::deviceLabel($r))->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('duration_ms')->label(__('Length'))->formatStateUsing(fn (?int $state): string => self::duration($state))->toggleable(),
            TextColumn::make('started_at')->label(__('Date'))->toggleable()
                // Since v2.0 in the console's language (English reads exactly as before).
                ->formatStateUsing(fn (CaptureSession $r): string => ConsoleV2::library()
                    ? ConsoleDates::format($r->started_at->copy()->setTimezone($zone()), 'j M Y · '.Shell::timeFormat(), 'j M Y · '.Shell::timeFormat())
                    : $r->started_at->copy()->setTimezone($zone())->format('M j, Y · '.Shell::timeFormat())),
            // A status only when it needs the person, as in the list: never "Completed". An empty cell is no link (a
            // link needs words, and Tab must not stop on nothing); a status that shows opens the recording as the row.
            TextColumn::make('status')->label(__('Status'))->badge()->toggleable()
                ->state(fn (CaptureSession $r): ?SessionStatus => $r->status === SessionStatus::Completed ? null : $r->status)
                ->disabledClick(fn (CaptureSession $record): bool => $record->status === SessionStatus::Completed)
                ->formatStateUsing(fn (?SessionStatus $state): string => ConsoleV2::library() ? __((string) $state?->getLabel()) : (string) $state?->getLabel()),
            TextColumn::make('labels.label')->label(__('Labels'))->badge()->color('gray')->toggleable(isToggledHiddenByDefault: true),
        ];
    }

    /**
     * The Failed uploads view's buttons on each row (since v1.6, P5.3): Retry transcribes the recording again (its audio
     * is on the server) or opens the file picker for an upload from this browser; Delete puts it in Recently deleted.
     *
     * @return list<Action>
     */
    public static function failedActions(): array
    {
        // Since 2.0.0-p also in Needs you, where failures are listed with the calls waiting for a decision.
        $failedView = fn (HasTable $livewire): bool => property_exists($livewire, 'activeTab') && in_array((string) $livewire->activeTab, ['failed', 'needs_you'], true);
        // The new Library's row has its one Try again in every view (filament.v2.library-row): none beside Delete here.
        $retryHere = fn (HasTable $livewire): bool => $failedView($livewire) && ! ConsoleV2::library();
        $retry = fn (CaptureSession $record): ?string => FailedUpload::for($record)['retry'] ?? null;
        // In the console's language (since W-213 in the classic Library too; English reads exactly as before).
        $t = fn (string $words, array $replace = []): string => __($words, $replace);

        return [
            Action::make('retryFailed')->label(fn (): string => $t('Retry'))->icon(Heroicon::OutlinedArrowPath)->button()->size(Size::Small)
                ->visible(fn (CaptureSession $record, HasTable $livewire): bool => $retryHere($livewire) && $retry($record) === FailedUpload::RETRY_TRANSCRIBE)
                ->rateLimit(10)
                ->action(function (CaptureSession $record, FinalTranscriptCoordinator $coordinator) use ($t): void {
                    if ($record->primaryRecording()->first()?->isReady() !== true) {
                        Notification::make()->title($t('The audio is not on the server yet'))->warning()->send();

                        return;
                    }
                    $coordinator->start($record, $record->finalTranscript()->first());
                    Notification::make()->title($t('Transcription queued'))->body($t('It leaves Failed uploads while it is transcribed.'))
                        ->url(CaptureSessionResource::getUrl('view', ['record' => $record]))->success()->send();
                }),
            Action::make('retryUpload')->label(fn (): string => $t('Retry'))->icon(Heroicon::OutlinedArrowUpTray)->button()->size(Size::Small)
                ->visible(fn (CaptureSession $record, HasTable $livewire): bool => $retryHere($livewire) && $retry($record) === FailedUpload::RETRY_UPLOAD)
                ->tooltip(fn (): string => $t('Choose the same file again'))
                ->alpineClickHandler("\$dispatch('el-upload-pick')"),
            DeleteAction::make('deleteFailed')->label(fn (): string => $t('Delete'))->button()->size(Size::Small)->color('gray')
                ->visible(fn (HasTable $livewire): bool => $failedView($livewire))
                ->modalDescription(fn (): string => $t('Deletes the recording and transcript on every device. You can restore it from Trash for :time.', ['time' => CaptureSession::binWords()])),
        ];
    }

    /**
     * Why the list is empty and what to say (since v1.6, P5.2): a search or filter that matches nothing, a smart view or
     * folder that holds nothing, or a Library with nothing in it yet.
     *
     * @return array{kind: string, icon: string, heading: string, description: string}
     */
    public static function emptyState(HasTable $livewire, Table $table): array
    {
        // Since 2.0.0-p the new Library's own filters (the panel's) count as filters too: "Clear filters".
        $filtered = $table->isFiltered() || (method_exists($livewire, 'activeFilterCount') && $livewire->activeFilterCount() > 0);
        if ($livewire->hasTableSearch() || $filtered) {
            // Since 2.0.0-p, with only filters on, the words speak of filters only.
            return ['kind' => 'search', 'icon' => 'heroicon-o-magnifying-glass', 'heading' => $livewire->hasTableSearch() ? __('No recordings match your search') : __('No recordings match these filters'),
                'description' => $livewire->hasTableSearch() || ! ConsoleV2::library() ? __('Try other words, or clear the search and filters.') : __('Try other filters, or clear them.')];
        }
        $view = property_exists($livewire, 'activeTab') ? (string) ($livewire->activeTab ?: 'all') : 'all';
        $folder = property_exists($livewire, 'folder') && is_string($livewire->folder) ? $livewire->folder : null;
        if ($view !== 'all') {
            return ['kind' => 'view', ...match ($view) {
                'today' => ['icon' => 'heroicon-o-calendar', 'heading' => __('Nothing recorded today'), 'description' => __('Calls and voice notes from today show here as soon as they are uploaded.')],
                'this_week' => ['icon' => 'heroicon-o-calendar-days', 'heading' => __('Nothing recorded this week'), 'description' => __('This week starts on Monday.')],
                'waiting' => ['icon' => 'heroicon-o-clock', 'heading' => __('No calls waiting for a decision'), 'description' => __('When the phone or computer asks whether to keep a call, it waits here until you decide.')],
                'bookmarked' => ['icon' => 'heroicon-o-bookmark', 'heading' => __('No bookmarks yet'), 'description' => __('Add a bookmark while recording, or on a recording\'s page, to find a moment again.')],
                'failed' => ['icon' => 'heroicon-o-check-circle', 'heading' => __('No failed uploads'), 'description' => __('Every recording reached the server and was transcribed.')],
                'pinned' => ['icon' => 'el-pin', 'heading' => __('Nothing pinned'), 'description' => __('Pin a recording to keep it here and at the top of the list.')],
                default => ['icon' => 'heroicon-o-funnel', 'heading' => __('Nothing to show here'), 'description' => __('Choose All recordings to see everything.')],
            }];
        }
        if ($folder !== null) {
            $name = __(ListCaptureSessions::FOLDER_LABELS[$folder] ?? 'this folder');

            return ['kind' => 'view', 'icon' => 'heroicon-o-folder-open', 'heading' => $folder === 'inbox' ? __('The Inbox is empty') : __('No recordings in :name', ['name' => $name]),
                'description' => $folder === 'inbox' ? __('Every recording is filed in a project.') : __('Recordings from :name show here once there are some.', ['name' => $name])];
        }

        return ['kind' => 'empty', 'icon' => 'heroicon-o-microphone', 'heading' => __('No recordings yet'),
            'description' => __('Calls, meetings and voice notes you capture will appear here. Sign in a phone or computer under Devices, or upload a voice note.')];
    }

    /**
     * The selection bar's actions (since v1.6, P5.2), in the order it shows them: Move, Label (add or remove), Export,
     * Delete, and More (pin, unpin, keep forever, stop keeping). The table shows them only while something is selected.
     *
     * @return list<BulkAction|BulkActionGroup>
     */
    public static function bulkBar(): array
    {
        if (ConsoleV2::library()) {
            return self::v2BulkBar();
        }
        $actions = collect(self::bulkActions())->keyBy(fn (BulkAction $action): string => (string) $action->getName());
        $small = fn (BulkAction $action): BulkAction => $action->button()->size(Size::Small);

        return [
            $small($actions['move'])->label(__('Move'))->color('gray'),
            BulkActionGroup::make([$actions['label'], $actions['unlabel']])->label(__('Label'))->icon(Heroicon::OutlinedTag)
                ->button()->size(Size::Small)->color('gray'),
            $small($actions['export'])->label(__('Export'))->color('gray'),
            $small(DeleteBulkAction::make()->authorizeIndividualRecords('delete'))->label(__('Delete')),
            BulkActionGroup::make([$actions['pin'], $actions['unpin'], $actions['keep'], $actions['unkeep']])->label(__('More'))
                ->icon(Heroicon::OutlinedEllipsisHorizontal)->button()->size(Size::Small)->color('gray'),
        ];
    }

    /**
     * The v2.0 selection bar (docs/PLAN_V2_PARITY.md section 3): four main actions as icon buttons (Move to project,
     * Label, Export, Delete), then ⋮ with every other one in groups: Organise, Export, Danger (Delete last, red).
     * Delete moves to Recently deleted at once and offers Undo, as the apps do (it keeps them for trash.keep_hours).
     *
     * @return list<BulkAction|BulkActionGroup>
     */
    public static function v2BulkBar(): array
    {
        $actions = collect(self::bulkActions())->keyBy(fn (BulkAction $action): string => (string) $action->getName());
        // The ⋮ menu's own copies (an action is drawn once, and the bar's are icon buttons).
        $menu = collect(self::bulkActions())->keyBy(fn (BulkAction $action): string => (string) $action->getName())
            ->map(fn (BulkAction $action): BulkAction => $action->name($action->getName().'InMenu'));
        // One row of selection actions (U9 round 2): the selection bar's (filament.v2.bulk-bar); the copies Filament also
        // draws in the table's toolbar are hidden.
        $inBar = ['x-bind:hidden' => "\$el.closest('.v2-sel-actions') === null"];
        $icon = fn (BulkAction|BulkActionGroup $action, string $label): BulkAction|BulkActionGroup => $action->label(__($label))->tooltip(__($label))->iconButton()->color('gray')
            ->extraAttributes($inBar, merge: true);
        $heading = fn (string $name, string $label): BulkAction => BulkAction::make($name)->label(__($label))->view('filament.v2.menu-heading');
        // PIN-01: an on/off pair says and draws what a press does (Unpin with the pin slashed…), each shown only where it
        // fits by the apps' rule: on unless every selected one is, off unless none is, both when mixed.
        $toggle = fn (BulkAction $action, string $label, string $glyph): BulkAction => $action->label(__($label))->icon(V2Glyph::html($glyph))
            ->extraAttributes(['x-show' => "window.elV2Selection && window.elV2Selection.shows('".str_replace('InMenu', '', (string) $action->getName())."', selectedRecords, isTrackingDeselectedRecords)"]);

        return [
            $icon($actions['move'], 'Move to project'),
            $icon(BulkActionGroup::make([$actions['label'], $actions['unlabel']])->icon(Heroicon::OutlinedTag), 'Label'),
            $icon(BulkActionGroup::make(self::exportFormatActions('export'))->icon(Heroicon::OutlinedArrowDownTray), 'Export'),
            $icon(self::trashBulkAction('trash'), 'Delete')->color('danger')->extraAttributes(['data-selection-delete' => true], merge: true),
            // ⋮ as the desktop and the phone: Organise, Export (one Export ▸ sub-menu, then Copy for AI), and Delete last, red.
            BulkActionGroup::make([
                BulkActionGroup::make([$heading('organiseHeading', 'Organise'),
                    $toggle($menu['pin'], 'Pin', 'pin'), $toggle($menu['unpin'], 'Unpin', 'pin-off'),
                    $toggle($menu['important'], 'Mark as important', 'star'), $toggle($menu['unimportant'], 'Not important', 'star-off'),
                    $toggle($menu['keep'], 'Keep forever', 'infinity'), $toggle($menu['unkeep'], 'Delete with plan', 'infinity-off'),
                    $menu['move'], $menu['label'], $menu['unlabel'], self::transcribeBulkAction('transcribeInMenu')])
                    ->dropdown(false),
                BulkActionGroup::make([$heading('exportHeading', 'Export'),
                    BulkActionGroup::make(self::exportFormatActions('exportInMenu'))->label(__('Export'))->icon(Heroicon::OutlinedArrowDownTray)
                        ->grouped()->dropdownPlacement(ConsoleV2::rtl() ? 'left-start' : 'right-start')->extraAttributes(['data-export-submenu' => true]),
                    self::copyForAiBulkAction('copyForAiInMenu')])->dropdown(false),
                BulkActionGroup::make([$heading('dangerHeading', 'Danger'), self::trashBulkAction('trashFromMenu')->label(__('Delete'))->color('danger')])->dropdown(false),
            ])->label(__('More'))->tooltip(__('More'))->icon(Heroicon::OutlinedEllipsisVertical)->iconButton()->color('gray')
                ->extraAttributes(['data-selection-more' => true, ...$inBar]),
        ];
    }

    /** The v2.0 Export sub-menu's formats (parity plan 3), in its order. */
    public const V2_EXPORT_FORMATS = [
        'docx' => 'Word (.docx)', 'txt' => 'Text (.txt)', 'md' => 'Markdown (.md)', 'srt' => 'Subtitles (.srt)', 'vtt' => 'Subtitles (.vtt)',
        'html' => 'Web page (.html)', 'json' => 'JSON',
    ];

    /**
     * A format's name in the console's language with its extension kept left to right, so Urdu reads "ورڈ (.docx)"
     * rather than "(docx.)". lang/ur.json keeps the extension in a left-to-right isolate (U+2066 … U+2069) for the
     * places that show it as text (the row menu, the Export window's title); here the <bdi> takes the isolate's place.
     */
    public static function formatLabel(string $label): Htmlable|string
    {
        $words = __($label);
        if (preg_match('/^(.*?)\s*\x{2066}?(\(\.[a-z0-9]+\))\x{2069}?$/u', $words, $m) !== 1) {
            return $words;
        }

        return new HtmlString(e($m[1]).' <bdi dir="ltr">'.e($m[2]).'</bdi>');
    }

    /**
     * One action per format of the v2.0 Export sub-menu: each asks only which view (Show as) and downloads one zip.
     *
     * @return list<BulkAction>
     */
    public static function exportFormatActions(string $prefix): array
    {
        $out = [];
        foreach (self::V2_EXPORT_FORMATS as $format => $label) {
            $out[] = BulkAction::make($prefix.ucfirst($format))->label(self::formatLabel($label))
                ->modalHeading(__('Export as :format', ['format' => __($label)]))->modalSubmitActionLabel(__('Export'))
                ->schema([
                    Select::make('view')->label(__('Show as'))->placeholder(__('Original words'))->options(self::exportViewOptions())
                        ->default(TranscriptViews::SHOWN)
                        ->helperText(__('A recording whose view is not made yet keeps its original words.')),
                ])
                ->action(fn (Collection $records, array $data): ?StreamedResponse => self::exportDownload($records, $format, $data['view'] ?? null));
        }

        return $out;
    }

    /**
     * Since U19: an export of several recordings starts "As shown": each recording in the view the Library shows it in
     * (Roman Urdu for an Urdu call once made, else its original words), decided per recording; or one view for all.
     *
     * @return array<string, string>
     */
    public static function exportViewOptions(): array
    {
        $person = auth()->user();

        return [TranscriptViews::SHOWN => __('As shown (each recording\'s own view)')]
            + array_map(fn (string $view): string => __($view), TranscriptViews::choicesFor($person instanceof User ? $person : null, CurrentWorkspace::id()));
    }

    /** Where the v2.0 selection's last Delete waits for its Undo (one batch, one person). */
    public static function undoKey(string $token): string
    {
        return 'el-library-undo:'.auth()->id().':'.$token;
    }

    /**
     * The recordings of a selection the signed-in person may change: their own in this workspace, the scope the API's
     * bulk path keeps to (LibraryOrganiser::bulk); none from a read-only console. Read from the database, not trusted from
     * the selection.
     *
     * @param  Collection<int, CaptureSession>  $records
     * @return Collection<int, CaptureSession>
     */
    public static function changeable(Collection $records): Collection
    {
        if (ConsoleAccess::readOnly() || $records->isEmpty()) {
            return new Collection;
        }
        $own = CaptureSession::query()->where('workspace_id', CurrentWorkspace::id())->ofPerson()
            ->whereIn('id', $records->modelKeys())->pluck('id')->map(fn ($id): string => (string) $id)->all();

        return $records->filter(fn (CaptureSession $r): bool => in_array((string) $r->getKey(), $own, true))->values();
    }

    /**
     * The recordings of a selection the signed-in person may open: what the Library lists for them
     * (CaptureSessionResource's query), read from the database.
     *
     * @param  Collection<int, CaptureSession>  $records
     * @return Collection<int, CaptureSession>
     */
    public static function viewable(Collection $records): Collection
    {
        if ($records->isEmpty()) {
            return new Collection;
        }
        $open = CaptureSessionResource::getEloquentQuery()->whereIn('id', $records->modelKeys())->pluck('id')->map(fn ($id): string => (string) $id)->all();

        return $records->filter(fn (CaptureSession $r): bool => in_array((string) $r->getKey(), $open, true))->values();
    }

    /** Transcribe… takes at most this many recordings at a time, as the apps do. */
    public const MAX_TRANSCRIBE = 50;

    /**
     * Transcribe… for the v2.0 selection (U9, parity plan 3): the minutes it will use and the minutes left this month
     * first, then each recording that can be transcribed starts: an audio-only one through TranscribeLater, as the apps'
     * Transcribe (contract 2.0.0-j), and one with a failed transcript (or none) as the recording page's Transcribe again.
     * Nothing starts when the month can't cover them all, or when TranscribeLater refuses (a key, the budget, busy).
     */
    public static function transcribeBulkAction(string $name): BulkAction
    {
        return BulkAction::make($name)->label(__('Transcribe…'))->icon(Heroicon::OutlinedDocumentText)
            // As the recording page's Transcribe again: never from a read-only console, only the person's own recordings.
            ->visible(fn (): bool => ! ConsoleAccess::readOnly())
            ->modalHeading(fn (Collection $records): string => $records->count() === 1 ? __('Transcribe this recording?')
                : __('Transcribe :count recordings?', ['count' => $records->count()]))
            ->modalDescription(fn (Collection $records): string => self::transcribePlan($records)['words'])
            ->modalSubmitActionLabel(__('Transcribe'))
            ->modalSubmitAction(fn (Action $action, Collection $records): Action => $action->disabled(! self::transcribePlan($records)['can']))
            ->action(fn (Collection $records) => self::transcribeNow($records))
            ->deselectRecordsAfterCompletion();
    }

    /**
     * Transcribe… for [$records] once asked (the selection bar's, a row menu's, Audio only's Transcribe all…): all the
     * audio-only ones or none, then each of the others on its own, and one notice for what started.
     *
     * @param  Collection<int, CaptureSession>  $records
     */
    public static function transcribeNow(Collection $records): void
    {
        abort_if(ConsoleAccess::readOnly(), 403);
        $plan = self::transcribePlan($records);
        if (! $plan['can']) {
            // The month can't cover them: the same sentence as when the server refuses a start for it.
            $over = $plan['ready'] !== [] && $plan['left'] !== null && $plan['minutes'] > $plan['left'];
            Notification::make()->title($over ? self::budgetWords($plan['minutes'], $plan['left']) : $plan['words'])->danger()->send();

            return;
        }
        // The audio-only ones first, all or none (its key and budget checks): when it refuses, nothing starts.
        $later = ['started' => [], 'skipped' => []];
        if ($plan['later'] !== []) {
            $person = auth()->user();
            try {
                $later = app(TranscribeLater::class)->startManyFor($person instanceof User ? $person : throw new ApiError(403, 'not_allowed', 'Sign in again.'),
                    (int) CurrentWorkspace::id(), array_map(fn (CaptureSession $r): string => (string) $r->getKey(), $plan['later']));
            } catch (Throwable $e) {
                if (! $e instanceof ApiError) {
                    report($e);
                }
                self::transcribeRefused($e, count($plan['ready']))->send();

                return;
            }
        }
        // Each one on its own: one that can't start doesn't stop the others, and is counted. The starts go on the
        // queue (never the upload's fast path, which would run up to 50 of them inside this one web request).
        $started = 0;
        $failed = 0;
        foreach ($plan['restart'] as $record) {
            try {
                self::engineFor($record);
                $id = (string) $record->getKey();
                app(Dispatcher::class)->dispatch(CallQueuedClosure::create(function () use ($id): void {
                    $session = CaptureSession::query()->with(['finalTranscript', 'client'])->find($id);
                    if ($session !== null && in_array($session->finalTranscript?->status, [null, TranscriptStatus::Failed], true)) {
                        app(FinalTranscriptCoordinator::class)->start($session, $session->finalTranscript);
                    }
                }));
                $started++;
            } catch (Throwable $e) {
                report($e);
                $failed++;
            }
        }
        // TranscribeLater's not_started could not start; the rest it left out (started a moment ago, not theirs) is skipped.
        $notStarted = count(array_filter($later['skipped'], fn (array $s): bool => $s['code'] === 'not_started'));
        $started += count($later['started']);
        $failed += $notStarted;
        $skipped = $records->count() - count($plan['ready']) + count($later['skipped']) - $notStarted;
        $rest = ($failed > 0 ? ' · '.trans_choice(':count could not start|:count could not start', $failed, ['count' => $failed]) : '')
            .($skipped > 0 ? ' · '.trans_choice(':count skipped (already transcribed or no audio)|:count skipped (already transcribed or no audio)', $skipped, ['count' => $skipped]) : '');
        $notice = Notification::make()->title(($started > 0
            ? trans_choice('Transcribing 1 recording|Transcribing :count recordings', $started, ['count' => $started])
            : __('Nothing to transcribe')).$rest);
        ($failed > 0 ? $notice->warning() : $notice->success())->send();
    }

    /**
     * What Transcribe… would do with a selection: the recordings that can be transcribed (`later`: audio only, started by
     * TranscribeLater; `restart`: the others, `ready` both), their minutes, the minutes left this month (null: no limit;
     * TranscribeLater's), whether it may start, and the words the window says (the desktop's).
     *
     * @param  Collection<int, CaptureSession>  $records
     * @return array{ready: list<CaptureSession>, later: list<CaptureSession>, restart: list<CaptureSession>, minutes: int, left: int|null, can: bool, words: string}
     */
    public static function transcribePlan(Collection $records): array
    {
        // Too many is said before anything is loaded.
        if ($records->count() > self::MAX_TRANSCRIBE) {
            return ['ready' => [], 'later' => [], 'restart' => [], 'minutes' => 0, 'left' => null, 'can' => false,
                'words' => __('Up to :max at a time: pick fewer recordings.', ['max' => self::MAX_TRANSCRIBE])];
        }
        $records->loadMissing(['primaryRecording', 'finalTranscript', 'client']);
        // Only what the person may change starts; the rest is skipped like a transcribed one.
        $mine = self::changeable($records);
        $person = auth()->user();
        $workspace = (int) CurrentWorkspace::id();
        // One check for both kinds, as TranscribeLater checks the audio-only ones: someone who may not change their own
        // content here (a viewer, even with the whole console) starts nothing, a failed transcript included.
        try {
            $person instanceof User ? app(Workspaces::class)->assertMay($person, $workspace, 'ownContent') : throw new ApiError(403, 'not_allowed', 'Sign in again.');
        } catch (ApiError) {
            $mine = $mine->take(0);
        }
        $service = app(TranscribeLater::class);
        // An audio-only recording: TranscribeLater's estimate says which it will start and their minutes (plan minutes,
        // none on the person's own key or an on-device engine).
        $audioOnly = $mine->filter(fn (CaptureSession $r): bool => $r->status === SessionStatus::AudioOnly);
        $estimate = ['minutes' => 0, 'items' => []];
        if ($audioOnly->isNotEmpty() && $person instanceof User) {
            try {
                $estimate = $service->estimateManyFor($person, $workspace, $audioOnly->map(fn (CaptureSession $r): string => (string) $r->getKey())->values()->all());
            } catch (ApiError) {
                // A viewer: none of them starts, as the start would refuse them too.
            }
        }
        $listed = array_map(fn (array $item): string => (string) $item['id'], $estimate['items']);
        // A failed transcript (or none, on a recording that is not audio only) is not TranscribeLater's, which starts only
        // audio-only recordings: it is started again as the recording page's Transcribe again does.
        $later = array_values(array_filter($audioOnly->all(), fn (CaptureSession $r): bool => in_array((string) $r->getKey(), $listed, true)));
        $restart = $mine->filter(fn (CaptureSession $r): bool => $r->status !== SessionStatus::AudioOnly && $r->primaryRecording?->isReady() === true
            && ! $r->hasNoAudio() && in_array($r->finalTranscript?->status, [null, TranscriptStatus::Failed], true))->values()->all();
        $ready = $mine->filter(fn (CaptureSession $r): bool => in_array($r, $later, true) || in_array($r, $restart, true))->values()->all();
        // Of a restart, only what the job would charge counts against the month (not a recording that goes to the
        // person's own key, nor an engine that costs nothing), as the usage ledger bills it: the length × the
        // recording's channels, rounded up.
        $billed = fn (CaptureSession $r): int => max(1, (int) ceil(((int) $r->duration_ms) * max(1, (int) ($r->primaryRecording->channels ?? 1)) / 60000));
        $charged = array_values(array_filter($restart, fn (CaptureSession $r): bool => self::charges($r)));
        $minutes = (int) $estimate['minutes'] + array_sum(array_map($billed, $charged));
        $length = array_sum(array_map(fn (CaptureSession $r): int => max(1, (int) ceil(((int) $r->duration_ms) / 60000)), $ready));
        $left = $person instanceof User ? $service->minutesLeft($workspace, (int) $person->id) : null;
        $count = fn (int $n): string => trans_choice('1 minute|:count minutes', $n, ['count' => $n]);
        $over = $left !== null && $minutes > $left;
        $none = $ready === [];
        $words = $none ? __('Nothing here can be transcribed: each one is already transcribed or has no audio.')
            : (($left === null || $minutes === 0) ? __('About :minutes.', ['minutes' => $count($left === null ? $minutes : $length)])
                : __('About :minutes of the :left left this month.', ['minutes' => $count($minutes), 'left' => $count($left)]))
                .($over ? ' '.__('That is more than is left, so nothing will start. Pick fewer recordings.') : '');

        return ['ready' => $ready, 'later' => $later, 'restart' => $restart, 'minutes' => $minutes, 'left' => $left, 'can' => ! $over && ! $none, 'words' => $words];
    }

    /**
     * The notice when TranscribeLater refuses Transcribe… and nothing starts: the console's words for its code, never the
     * server's own message. A missing key leads to Settings › Transcription key; [$count] is what would have started.
     */
    public static function transcribeRefused(Throwable $e, int $count): Notification
    {
        $code = $e instanceof ApiError ? $e->apiCode() : null;
        $extra = $e instanceof ApiError ? $e->extra() : [];
        $words = match (true) {
            $code === TranscriptErrorCode::NeedsTranscriptionKey->value => __('This plan transcribes with your own Groq key. Add it in Settings › Transcription key.'),
            $code === 'budget_exceeded' && isset($extra['minutes_needed'], $extra['minutes_left']) => self::budgetWords((int) $extra['minutes_needed'], (int) $extra['minutes_left']),
            in_array($code, ['rate_limited', 'server_busy'], true) => __('Another transcription is being started. Try again in a moment.'),
            default => __('Nothing to transcribe').' · '.trans_choice(':count could not start|:count could not start', $count, ['count' => $count]),
        };
        $url = $code === TranscriptErrorCode::NeedsTranscriptionKey->value ? EditProfile::settingsUrl('transcription-key') : NoticeTargets::forError($e);

        return Notification::make()->title($words)->url($url)->danger();
    }

    /** The desktop's sentence for minutes the month can't cover (budget_sentence, desktop/src-tauri/src/net/api.rs). */
    private static function budgetWords(int $needed, int $left): string
    {
        $needs = trans_choice('1 minute|:count minutes', $needed, ['count' => $needed]);

        return match ($left) {
            0 => __('This needs :minutes and no minutes are left this month.', ['minutes' => $needs]),
            1 => __('This needs :minutes, and 1 minute is left this month.', ['minutes' => $needs]),
            default => __('This needs :minutes, and :left minutes are left this month.', ['minutes' => $needs, 'left' => $left]),
        };
    }

    /** The engine a start would pick for [$record], as FinalTranscriptCoordinator::start picks it. */
    private static function engineFor(CaptureSession $record): SttProviderKey
    {
        return app(FinalTranscriptCoordinator::class)->plan($record)['provider'];
    }

    /** Whether the job would charge [$record] to the month: a billable engine, not the person's own key. */
    private static function charges(CaptureSession $record): bool
    {
        try {
            $engine = self::engineFor($record);
        } catch (Throwable) {
            return false; // it can't start: Transcribe counts it as "could not start"
        }

        return UsageLedger::isBillable($engine) && ! FinalTranscriptCoordinator::needsOwnKey($record, $engine);
    }

    /**
     * The new Library's rows read only a few columns of each final transcript: its status, the start of its text (the
     * snippet) and, while a Show as view is being made or when it failed, its meta (the poll's "still moving", "Couldn't
     * convert"). Never its lines. Since U19 `has_views` says views were stored, so a finished transcript whose view is
     * about to be made ("Converting to Roman Urdu…", TranscriptViews::expected) is told apart from one whose views are in.
     */
    public static function rowTranscriptColumns(mixed $final): mixed
    {
        // error_code: a failure with nothing heard says No audio (V2RecordingRow::status), and has nothing to share (UX-22).
        $final->select(['id', 'capture_session_id', 'kind', 'status', 'error_code', 'language', 'provider', 'attempt_started_at', 'submitted_at', 'completed_at', 'edited_at', 'created_at', 'updated_at'])
            ->selectRaw('SUBSTR(text, 1, '.Transcript::PREVIEW_HEAD_CHARS.') AS text')
            // While it is made its meta is small and has the parts done (OnTheWay::of).
            ->selectRaw("CASE WHEN status IN ('pending', 'submitted', 'processing') OR meta LIKE '%\"making\"%' OR meta LIKE '%\"failed\"%' THEN meta ELSE NULL END AS meta")
            ->selectRaw("CASE WHEN JSON_VALID(meta) THEN (CASE WHEN JSON_EXTRACT(meta, '$.views') IS NOT NULL THEN 1 ELSE 0 END) ELSE 0 END AS has_views")
            // Since U19 the snippet is in the view the recording opens in once made: the views' state and the start of
            // each view (a few hundred characters, never every line), read by TranscriptViews::rowPreview.
            ->selectRaw("CASE WHEN JSON_VALID(meta) THEN JSON_EXTRACT(meta, '$.views.status') END AS views_status_head")
            ->selectRaw("CASE WHEN JSON_VALID(meta) THEN JSON_EXTRACT(meta, '$.views.made_at') END AS views_made_at_head")
            ->selectRaw("CASE WHEN JSON_VALID(meta) THEN SUBSTR(JSON_EXTRACT(meta, '$.views.check'), 1, ".TranscriptViews::ROW_CHECK_CHARS.') END AS views_check_head');
        foreach (array_keys(TranscriptViews::VIEWS) as $view) {
            $final->selectRaw("CASE WHEN JSON_VALID(meta) THEN SUBSTR(JSON_EXTRACT(meta, '$.views.{$view}'), 1, ".TranscriptViews::ROW_HEAD_CHARS.") END AS views_{$view}_head");
        }

        return $final;
    }

    /**
     * Copy for AI for the v2.0 selection (U9, parity plan 3): the apps' text (V2CopyForAi) goes on the clipboard; the
     * recordings without a transcript are left out and counted.
     */
    public static function copyForAiBulkAction(string $name): BulkAction
    {
        return BulkAction::make($name)->label(__('Copy for AI'))->icon(Heroicon::OutlinedSparkles)
            // The table is always a Livewire component (the page), whose js() runs the copy in the browser.
            ->action(function (Collection $records, HasTable&Component $livewire): void {
                $open = self::viewable($records);
                ['text' => $text, 'copied' => $copied, 'skipped' => $skipped] = V2CopyForAi::forMany($open->take(V2CopyForAi::MAX));
                if ($copied === 0) {
                    Notification::make()->title($records->count() === 1 ? __('This recording has no transcript to copy yet') : __('None of these has a transcript to copy yet'))->warning()->send();

                    return;
                }
                $done = $copied === 1 && $skipped === 0 ? __('Copied for AI')
                    : __('Copied :count for AI', ['count' => $copied]).($skipped > 0 ? ' · '.__(':count without a transcript left out', ['count' => $skipped]) : '');
                // Never fewer than were picked without saying so.
                if ($open->count() > V2CopyForAi::MAX) {
                    $done .= ' · '.__('the first :max of :count', ['max' => V2CopyForAi::MAX, 'count' => $open->count()]);
                }
                $livewire->js('window.elV2Selection.copy('.Js::from($text).', '.Js::from($done).', '.Js::from(__('Copy failed')).')');
            });
    }

    /**
     * Delete for the v2.0 selection: the recordings go to Recently deleted at once (each one the person may delete), and the
     * notice offers Undo, which brings them back while Recently deleted still has them.
     */
    public static function trashBulkAction(string $name): BulkAction
    {
        return BulkAction::make($name)->label(__('Delete'))->icon(Heroicon::OutlinedTrash)
            ->authorizeIndividualRecords('delete')
            ->action(function (Collection $records): void {
                // A recording still being made or uploaded stays where it is: Trash and Undo would race its upload.
                $busy = $records->filter(fn (Model $r): bool => $r instanceof CaptureSession && in_array($r->status, [SessionStatus::Recording, SessionStatus::Uploading], true));
                $ids = [];
                foreach ($records->diff($busy) as $record) {
                    $record->delete();
                    $ids[] = (string) $record->getKey();
                }
                $count = count($ids);
                $notice = Notification::make()->title($count === 1 ? __('1 recording moved to Trash') : __(':count recordings moved to Trash', ['count' => $count]));
                if ($busy->isNotEmpty()) {
                    $notice->body($busy->count() === 1 ? __('1 recording is still recording or uploading and was left alone.')
                        : __(':count recordings are still recording or uploading and were left alone.', ['count' => $busy->count()]));
                }
                if ($count > 0) {
                    // Undo brings back this batch only: the ids wait under a one-off token for the person who deleted them.
                    $token = Str::random(32);
                    Cache::put(self::undoKey($token), $ids, now()->addMinutes(30));
                    $notice->actions([Action::make('undo')->label(__('Undo'))->button()->dispatch('el-library-undo-delete', ['token' => $token])->close()]);
                }
                ($count > 0 ? $notice->success() : $notice->warning())->send();
            })
            ->deselectRecordsAfterCompletion();
    }

    /**
     * Bulk actions on the selected recordings (B15): move to a client, add or remove a label, pin, unpin and export
     * the finished transcripts as one zip file.
     *
     * @return list<BulkAction>
     */
    public static function bulkActions(): array
    {
        $run = function (Collection $records, string $action, ?string $client = null, ?string $label = null): void {
            try {
                // The new Library's select all can pick more than the bulk path takes at once: it goes in turns of that
                // many, so none is dropped. Classic stays as it was.
                $changed = 0;
                foreach (ConsoleV2::library() ? array_chunk(self::ids($records), LibraryOrganiser::MAX_BULK) : [self::ids($records)] as $ids) {
                    $changed += app(LibraryOrganiser::class)->bulk((int) CurrentWorkspace::id(), $ids, $action, $client, $label, auth()->user());
                }
                Notification::make()->title($changed === 1 ? __('1 recording updated') : __(':count recordings updated', ['count' => $changed]))->success()->send();
            } catch (ApiError $e) {
                Refusal::notice($e)->send();
            }
        };

        return [
            BulkAction::make('move')->label(__('Move to project'))->icon(Heroicon::OutlinedFolder)->modalHeading(__('Move to project'))
                ->schema([Select::make('client_id')->label(__('Project'))->placeholder(__('No project'))
                    // Never an archived project (UX-09): nothing new goes into one.
                    ->options(fn (): array => ProjectArchive::fileUnderOptions((int) CurrentWorkspace::id(), CurrentWorkspace::userId()))])
                ->action(fn (Collection $records, array $data) => $run($records, 'move', $data['client_id'] ?? null))
                ->deselectRecordsAfterCompletion(),
            BulkAction::make('label')->label(__('Add label'))->icon(Heroicon::OutlinedTag)
                ->schema([TextInput::make('label')->label(__('Label'))->required()->maxLength(LibraryOrganiser::MAX_LABEL_CHARS)
                    ->datalist(fn (): array => array_column(app(LibraryOrganiser::class)->labels((int) CurrentWorkspace::id()), 'label'))])
                ->action(fn (Collection $records, array $data) => $run($records, 'label', null, $data['label']))
                ->deselectRecordsAfterCompletion(),
            BulkAction::make('unlabel')->label(__('Remove label'))->icon(Heroicon::OutlinedXMark)
                ->schema([Select::make('label')->label(__('Label'))->required()
                    ->options(fn (): array => collect(app(LibraryOrganiser::class)->labels((int) CurrentWorkspace::id()))->pluck('label', 'label')->all())])
                ->action(fn (Collection $records, array $data) => $run($records, 'unlabel', null, $data['label']))
                ->deselectRecordsAfterCompletion(),
            // Plan 6, as the apps draw them: Pin the pin, Unpin the pin slashed, Mark important the star, Unmark important the
            // star slashed.
            BulkAction::make('pin')->label(__('Pin'))->icon(V2Glyph::html('pin'))
                ->action(fn (Collection $records) => $run($records, 'pin'))->deselectRecordsAfterCompletion(),
            BulkAction::make('unpin')->label(__('Unpin'))->icon(V2Glyph::html('pin-off'))
                ->action(fn (Collection $records) => $run($records, 'unpin'))->deselectRecordsAfterCompletion(),
            // Since U9 (contract 2.0.0-i): important as the apps show it, through the same bulk path as POST /api/sessions/bulk.
            // Only the person's own recordings change (the bulk path's scope); never from a read-only console.
            BulkAction::make('important')->label(__('Mark important'))->icon(V2Glyph::html('star'))
                ->visible(fn (): bool => ! ConsoleAccess::readOnly())
                ->action(fn (Collection $records) => $run(self::changeable($records), 'important'))->deselectRecordsAfterCompletion(),
            BulkAction::make('unimportant')->label(__('Unmark important'))->icon(V2Glyph::html('star-off'))
                ->visible(fn (): bool => ! ConsoleAccess::readOnly())
                ->action(fn (Collection $records) => $run(self::changeable($records), 'unimportant'))->deselectRecordsAfterCompletion(),
            BulkAction::make('keep')->label(__('Keep forever'))->icon(Heroicon::OutlinedLockClosed)
                ->action(fn (Collection $records) => $run($records, 'keep'))->deselectRecordsAfterCompletion(),
            BulkAction::make('unkeep')->label(__('Stop keeping'))->icon(Heroicon::OutlinedLockOpen)
                ->action(fn (Collection $records) => $run($records, 'unkeep'))->deselectRecordsAfterCompletion(),
            BulkAction::make('export')->label(__('Export transcripts'))->icon(Heroicon::OutlinedArrowDownTray)->modalHeading(__('Export transcripts'))
                ->schema([
                    Select::make('format')->label(__('Format'))->required()->default('docx')->selectablePlaceholder(false)
                        ->options(array_map(fn (string $format): string => __($format), ['docx' => 'Word (.docx)', 'txt' => 'Text (.txt)', 'md' => 'Markdown (.md)', 'srt' => 'Subtitles (.srt)', 'vtt' => 'Web subtitles (.vtt)', 'json' => 'JSON'])),
                    Select::make('view')->label(__('Show as'))->placeholder(__('Original words'))
                        ->options(self::exportViewOptions())
                        ->default(TranscriptViews::SHOWN)
                        ->helperText(__('A recording whose view is not made yet keeps its original words.')),
                ])
                ->action(fn (Collection $records, array $data): ?StreamedResponse => self::exportDownload($records, (string) $data['format'], $data['view'] ?? null)),
        ];
    }

    /**
     * The finished transcripts of [$records] in one zip, in [$format] and the Show as [$view] (null: original words).
     *
     * @param  Collection<int, CaptureSession>  $records
     */
    public static function exportDownload(Collection $records, string $format, mixed $view): ?StreamedResponse
    {
        $view = is_string($view) && ($view === TranscriptViews::SHOWN || array_key_exists($view, TranscriptViews::VIEWS)) ? $view : null;
        try {
            $file = app(LibraryOrganiser::class)->exportZip((int) CurrentWorkspace::id(), self::ids($records), $format, $view);
            // The new Library says when the zip holds fewer than were picked (it takes the first ones only).
            if (ConsoleV2::library() && $records->count() > LibraryOrganiser::MAX_BULK) {
                Notification::make()->title(__('Exported the first :max of :count', ['max' => LibraryOrganiser::MAX_BULK, 'count' => $records->count()]))
                    ->body(__('Pick fewer recordings to export the rest.'))->warning()->send();
            }
        } catch (ApiError $e) {
            Refusal::notice($e)->warning()->send();

            return null;
        }

        return response()->streamDownload(function () use ($file): void {
            echo $file['body'];
        }, $file['filename'], ['Content-Type' => 'application/zip']);
    }

    /**
     * "Rename" in the list and on the recording page: the same `title` devices change with PATCH /api/sessions/{id};
     * empty clears it, so the automatic title shows again.
     */
    public static function renameAction(): Action
    {
        return Action::make('rename')
            ->label(__('Rename'))
            ->icon(Heroicon::OutlinedPencilSquare)
            ->color('gray')
            ->modalHeading(__('Rename recording'))
            ->modalWidth('lg')
            ->fillForm(fn (CaptureSession $record): array => ['title' => $record->title])
            ->schema([
                TextInput::make('title')->label(__('Title'))->maxLength(200)->autofocus()
                    ->placeholder(fn (CaptureSession $record): string => self::automaticTitle($record))
                    ->helperText(__('Leave it empty to use the automatic title.')),
            ])
            ->modalSubmitActionLabel(__('Save'))
            ->action(function (CaptureSession $record, array $data): void {
                app(LibraryOrganiser::class)->update($record, ['title' => $data['title'] ?? null]);
                Notification::make()->title(__('Renamed to “:title”', ['title' => $record->displayTitle()]))->url(CaptureSessionResource::getUrl('view', ['record' => $record]))->success()->send();
            });
    }

    /** A row's Delete, with its question: classic's More, and the new Library's left swipe on a phone. */
    public static function rowDeleteAction(): DeleteAction
    {
        return DeleteAction::make()->label(__('Delete'))->modalDescription(__('Deletes the recording and transcript on every device. You can restore it from Trash for :time.', ['time' => CaptureSession::binWords()]));
    }

    /**
     * UX-22: the new Library row's ⋯, which opens the row's one menu where the button is (filament.v2.context-menu-script):
     * the same items as a right-click on the row.
     */
    public static function rowMenuAction(): Action
    {
        return Action::make('rowMenu')->label(__('More'))->tooltip(__('More'))->icon(Heroicon::OutlinedEllipsisVertical)->iconButton()->color('gray')
            ->alpineClickHandler('window.elV2ContextMenu && window.elV2ContextMenu.openFromButton($el, $event)')
            ->extraAttributes(['data-row-menu' => true, 'aria-haspopup' => 'menu', 'aria-expanded' => 'false']);
    }

    /** The title the recording shows without one of its own ("WhatsApp call", "Call with Omar Khan"). */
    public static function automaticTitle(CaptureSession $record): string
    {
        $untitled = clone $record;
        $untitled->title = null;

        return $untitled->displayTitle();
    }

    /** Uploading, assembling or being transcribed, and touched recently enough to still be moving. */
    public static function isPending(CaptureSession $session): bool
    {
        if ($session->updated_at->lt(now()->subHours(self::LIVE_HOURS))) {
            return false;
        }
        if (in_array($session->status, [SessionStatus::Uploading, SessionStatus::Processing], true)) {
            return true;
        }
        $final = $session->relationLoaded('finalTranscript') ? $session->finalTranscript : $session->finalTranscript()->first();

        return $final !== null && in_array($final->status, [TranscriptStatus::Pending, TranscriptStatus::Submitted, TranscriptStatus::Processing], true);
    }

    /** Pending, or its transcript is done and the view it opens in is being made (since v1.5, Phase 1C). */
    public static function isMoving(CaptureSession $session): bool
    {
        if (self::isPending($session)) {
            return true;
        }
        $final = $session->relationLoaded('finalTranscript') ? $session->finalTranscript : $session->finalTranscript()->first();

        // From what is stored (no lines read); since U19 also a view about to be made ("Converting to Roman Urdu…").
        return $final !== null && $final->status === TranscriptStatus::Completed && (TranscriptViews::rowSummary($final)['status'] ?? null) === 'making';
    }

    /**
     * The newest recordings of [$sessions] as a live check reads them (App\Filament\Support\LiveList::moving): their
     * status and when they changed, with their final transcript's row columns (rowTranscriptColumns), never its lines.
     *
     * @param  Builder<CaptureSession>  $sessions
     * @return Collection<int, CaptureSession>
     */
    public static function forMovingCheck(Builder $sessions, int $limit = 50): Collection
    {
        return (clone $sessions)->reorder()->latest('capture_sessions.started_at')->limit($limit)
            ->select(['capture_sessions.id', 'capture_sessions.status', 'capture_sessions.started_at', 'capture_sessions.updated_at'])
            ->with(['finalTranscript' => fn ($final) => self::rowTranscriptColumns($final)])
            ->get();
    }

    /** @param  iterable<mixed>|null  $records  the rows the list shows now */
    public static function showsPending(?iterable $records): bool
    {
        foreach ($records ?? [] as $record) {
            if ($record instanceof CaptureSession && self::isMoving($record)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  Collection<int, CaptureSession>  $records
     * @return list<string>
     */
    private static function ids(Collection $records): array
    {
        return $records->map(fn (CaptureSession $session): string => $session->id)->values()->all();
    }

    /** mm:ss below an hour, then h:mm:ss with the hours counting on past a day (no wrap at 24 h). */
    public static function duration(?int $ms): string
    {
        if ($ms === null) {
            return '';
        }
        $seconds = intdiv(max(0, $ms), 1000);
        $hours = intdiv($seconds, 3600);
        $minutes = intdiv($seconds % 3600, 60);
        $rest = $seconds % 60;

        return $hours > 0 ? sprintf('%d:%02d:%02d', $hours, $minutes, $rest) : sprintf('%02d:%02d', $minutes, $rest);
    }

    /** The device name, or where the session came from when there is no device (web upload or a revoked device). */
    public static function deviceLabel(CaptureSession $session): string
    {
        if ($session->device !== null) {
            return $session->device->name;
        }

        return $session->source_device === SourceDevice::Web ? 'Web upload' : (string) $session->source_device->getLabel();
    }

    /**
     * The new Library's search (2.0.0-p): every word somewhere among the title shown, the transcripts (and screen
     * moments) and the project path, the words in any of them (LibraryFacets, read once with the person's library and
     * kept with it; docs/API.md "Library filters": the apps search the same way).
     *
     * @param  Builder<CaptureSession>  $query
     * @return Builder<CaptureSession>
     */
    public static function searchTitlesAndTranscripts(Builder $query, string $search): Builder
    {
        $ids = app(LibraryFacets::class)->searchIds((int) CurrentWorkspace::id(), (int) CurrentWorkspace::userId(), $search);

        return $ids === null ? $query : $query->whereIn($query->qualifyColumn('id'), $ids === [] ? ['__none__'] : $ids);
    }

    /**
     * The Library's search: the title as the row shows it, or the client the recording is filed under.
     *
     * @param  Builder<CaptureSession>  $query
     * @return Builder<CaptureSession>
     */
    public static function searchTitleOrClient(Builder $query, string $search): Builder
    {
        $pattern = '%'.strtr(mb_strtolower(trim($search)), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';

        return $query->where(fn (Builder $q): Builder => self::searchDisplayedTitle($q, $search)
            ->orWhereHas('client', fn (Builder $c): Builder => $c->whereRaw("LOWER(name) LIKE ? ESCAPE '!'", [$pattern])));
    }

    /**
     * Search the title as the list shows it: the stored title, or for untitled sessions the generated one
     * ("WhatsApp call", "Voice note", ...). Wildcards in the search are matched literally.
     *
     * @param  Builder<CaptureSession>  $query
     * @return Builder<CaptureSession>
     */
    public static function searchDisplayedTitle(Builder $query, string $search): Builder
    {
        $needle = mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $search)));
        $title = $query->qualifyColumn('title');
        $pattern = '%'.strtr($needle, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
        $apps = array_values(array_map(
            fn (SourceApp $app): string => $app->value,
            array_filter(SourceApp::cases(), fn (SourceApp $app): bool => str_contains(mb_strtolower(CaptureSession::fallbackTitleFor($app)), $needle)),
        ));

        return $query->where(function (Builder $query) use ($title, $pattern, $apps): void {
            // Since 2.0.0-k the title shown: the person's own, else the person called, else the stored one (TitleSql).
            TitleSql::whereShownLike($query, $pattern);
            if ($apps !== []) {
                [$named, $nobody] = TitleSql::named($query);
                $query->orWhere(fn (Builder $q) => $q
                    ->where(fn (Builder $q) => $q->whereNull($title)->orWhere($title, ''))
                    // The app's name is shown only when nobody called is known.
                    ->whereRaw("NOT {$named} AND NOT ".TitleSql::numbered($q), $nobody)
                    ->whereIn($q->qualifyColumn('source_app'), $apps));
            }
        });
    }

    /**
     * Date filter by calendar days in the console's time zone (the zone the list shows times in).
     *
     * @param  Builder<CaptureSession>  $query
     * @return Builder<CaptureSession>
     */
    public static function filterByDisplayDay(Builder $query, mixed $from, mixed $until): Builder
    {
        $zone = app(SettingsRepository::class)->consoleTimezone();
        $column = $query->qualifyColumn('started_at');

        if (is_string($from) && $from !== '') {
            $query->where($column, '>=', Carbon::parse($from, $zone)->startOfDay()->utc());
        }
        if (is_string($until) && $until !== '') {
            $query->where($column, '<', Carbon::parse($until, $zone)->startOfDay()->addDay()->utc());
        }

        return $query;
    }
}

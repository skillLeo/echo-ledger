<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Filament\Resources\CaptureSessions\CaptureSessionResource;
use App\Filament\Resources\Clients\ClientResource;
use App\Filament\Support\ConsoleV2;
use App\Filament\Support\Notice as Notification;
use App\Filament\Support\PersonAvatar;
use App\Filament\Support\V2Tables;
use App\Models\SentItem;
use App\Models\User;
use App\Services\Sharing\Teammates;
use App\Services\Workspaces\ConsoleAccess;
use App\Services\Workspaces\CurrentWorkspace;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;

/**
 * Shared › By me › Sent to people (UX-05): every recording and project the person sent to people in this workspace,
 * newest first, as `GET /api/sent` lists them; Stop sharing takes one back. Reached from Shared's tabs only, which only
 * the new frame has.
 */
class SentByMe extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPaperAirplane;

    protected static string|BackedEnum|null $activeNavigationIcon = Heroicon::PaperAirplane;

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $slug = 'shared-by-me';

    protected static ?string $title = 'Sent to people';

    public function getTitle(): string|Htmlable
    {
        return __('Sent to people');
    }

    /** Anyone who can open the console can have sent something, as with Shared with me; classic has no Shared tabs. */
    public static function canAccess(): bool
    {
        return ConsoleAccess::open() && ConsoleV2::frame();
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    public function table(Table $table): Table
    {
        // Whether the person may open a project or a recording page at all (the small console has no Projects).
        $opens = ['project' => ClientResource::canAccess(), 'session' => CaptureSessionResource::canAccess()];

        return $table
            ->pluralModelLabel(fn (): string => (string) $this->getTitle()) // what a screen reader calls the list
            ->query(fn (): Builder => SentItem::query()->where('from_user_id', $this->person()->id)->where('workspace_id', (int) CurrentWorkspace::id())
                ->with(['recipient', 'captureSession' => fn ($query) => $query->withTrashed(), 'client']))
            ->defaultSort('sent_at', 'desc')
            ->description(__('Recordings and projects you sent to people in this workspace. Stop sharing and they can no longer open it.'))
            ->columns([
                TextColumn::make('title')->label(__('Title'))->limit(60)->searchable()
                    ->description(fn (SentItem $item): string => $item->kind === 'project' ? __('Project') : __('Recording'))
                    ->url(fn (SentItem $item): ?string => self::openUrl($item, $opens)),
                TextColumn::make('recipient.name')->label(__('Sent to'))->formatStateUsing(fn (SentItem $item): HtmlString => PersonAvatar::cell($item->recipient, $item->recipient->email)),
                // As on With me: two lines at most, the whole note as the cell's title, and each line in its own
                // direction, so an English note keeps its full stop at its end in Urdu.
                TextColumn::make('note')->label(__('Note'))->placeholder('—')->wrap()->lineClamp(2)
                    ->extraAttributes(fn (SentItem $item): array => filled($item->note) ? ['title' => $item->note] : []),
                TextColumn::make('sent_at')->label(__('Sent'))->since()->sortable(),
                // A copy they saved stays theirs after Stop sharing.
                TextColumn::make('saved_at')->label(__('Saved'))->since()->placeholder(__('Not yet')),
            ])
            // The row's ⋮ menu, as on My links and Request links; Stop sharing in red, last.
            ->recordActions(V2Tables::actions([
                Action::make('stopSharing')->label(__('Stop sharing'))->icon(Heroicon::OutlinedNoSymbol)->color('danger')
                    ->requiresConfirmation()->modalHeading(__('Stop sharing?'))
                    ->modalDescription(__('It goes off their list and they can no longer open it. A copy they already saved stays theirs.'))
                    ->modalSubmitActionLabel(__('Stop sharing'))
                    ->action(function (SentItem $item): void {
                        app(Teammates::class)->stopSharing($item);
                        Notification::make()->title(__('Stopped sharing'))->success()->send();
                    }),
            ]))
            ->emptyStateIcon(Heroicon::OutlinedPaperAirplane)
            ->emptyStateHeading(__('Nothing sent yet'))
            ->emptyStateDescription(__('When you send a recording or a project to someone in this workspace, it appears here.'))
            // One main button: links and sends are made from the Library.
            ->emptyStateActions([Action::make('library')->label(__('Go to your Library'))->icon(Heroicon::OutlinedRectangleStack)->url(CaptureSessionResource::getUrl('index'))]);
    }

    /**
     * The page of the recording or project it stands for, while it is there and not in Recently deleted, and only when
     * the person may open that page; else null and the title is plain text.
     *
     * @param  array{project: bool, session: bool}  $opens
     */
    private static function openUrl(SentItem $item, array $opens): ?string
    {
        $project = $item->client;
        $session = $item->captureSession;

        return match (true) {
            $item->kind === 'project' && $project !== null && $opens['project'] => ClientResource::getUrl('view', ['record' => $project]),
            $item->kind === 'session' && $session !== null && ! $session->trashed() && $opens['session'] => CaptureSessionResource::getUrl('view', ['record' => $session]),
            default => null,
        };
    }

    private function person(): User
    {
        $user = auth()->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}

<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Exceptions\ApiError;
use App\Filament\Resources\Clients\ClientResource;
use App\Filament\Support\Notice as Notification;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientFile;
use App\Models\SentItem;
use App\Models\ShareLink;
use App\Models\User;
use App\Services\Madad\PageLinks;
use App\Services\Projects\ProjectTree;
use App\Services\SettingsRepository;
use App\Services\ShareLinks;
use App\Services\Sharing\LinkYes;
use App\Services\Sharing\Teammates;
use App\Services\Views\TranscriptViews;
use App\Services\Workspaces\CurrentWorkspace;
use App\Support\Brand;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Pages\Page;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;

/**
 * Console actions shared by the recording page, the project page and the Projects list (v1.5): the share dialog with
 * its audiences, Send to a teammate, and the project's rename, move and delete. Each goes through the same services
 * as the device API.
 */
final class SharingActions
{
    /** The share dialog's expiry choices; `never` and `date` are the v1.5 additions. */
    public const EXPIRIES = ['3600' => '1 hour', '86400' => '1 day', '604800' => '7 days', 'never' => 'Never', 'date' => 'On a date…'];

    /**
     * "Share": a view-only link to a recording or a project, open to anyone, to a password, or to named people.
     *
     * @param  Closure(): (CaptureSession|Client)  $target
     * @param  Closure(): list<string>  $readyViews  the Show as views ready for a recording (none for a project)
     * @param  Closure(): (string|null)|null  $shownView  since U19: the view being read, the link's view to start with
     */
    public static function share(Closure $target, Closure $readyViews, ?Closure $hasAudio = null, ?Closure $shownView = null): Action
    {
        return Action::make('share')
            ->label(__('Share'))->labeledFrom('sm')
            ->icon(Heroicon::OutlinedLink)
            ->color('gray')
            ->button()
            ->modalHeading(fn (): string => $target() instanceof Client ? __('Share this project') : __('Share this recording'))
            ->modalDescription(fn (): string => $target() instanceof Client
                ? __('A view-only page listing the project\'s recordings (its subfolders\' too), each one readable and playable.')
                : __('A view-only page with the transcript and a player.'))
            ->schema([
                Select::make('audience')->label(__('Who can open it'))->required()->default('public')->selectablePlaceholder(false)->live()
                    ->options(['public' => __('Anyone with the link'), 'password' => __('Anyone with the link and a password'), 'people' => __('Only people I name (they sign in)')]),
                TextInput::make('password')->label(__('Password'))->password()->revealable()->minLength(6)->maxLength(100)
                    ->required(fn (Get $get): bool => $get('audience') === 'password')
                    ->visible(fn (Get $get): bool => $get('audience') === 'password'),
                TagsInput::make('people')->label(__('Their emails'))->placeholder('name@example.com')
                    ->helperText(__('They open the link signed in to :app with one of these emails. Up to :max.', ['app' => Brand::name(), 'max' => ShareLinks::MAX_PEOPLE]))
                    ->nestedRecursiveRules(['email', 'max:190'])->rules(['array', 'max:'.ShareLinks::MAX_PEOPLE])
                    ->required(fn (Get $get): bool => $get('audience') === 'people')
                    ->visible(fn (Get $get): bool => $get('audience') === 'people'),
                Select::make('expires')->label(__('Expires'))->required()->default('604800')->selectablePlaceholder(false)->live()
                    ->options(array_map(fn (string $label): string => __($label), self::EXPIRIES)),
                DateTimePicker::make('expires_at')->label(__('Expires on'))->seconds(false)->minDate(now())
                    ->timezone(app(SettingsRepository::class)->consoleTimezone())
                    ->required(fn (Get $get): bool => $get('expires') === 'date')
                    ->visible(fn (Get $get): bool => $get('expires') === 'date'),
                Toggle::make('allow_download')->label(__('Allow downloading the audio and transcript'))
                    ->helperText(__('Off: they can read and listen only.'))
                    ->visible(fn (): bool => $hasAudio === null || $hasAudio()),
                // What comes into a project by itself: asked where there is something to ask, and kept (LinkYes).
                Toggle::make('link_yes')->label(__('Also show recordings that come in by themselves'))
                    ->helperText(fn (): string => trans_choice('{0} Every new one.|{1} Every new one, and also the one that is there now.|[2,*] Every new one, and also the :count that are there now.',
                        $waiting = ($project = $target()) instanceof Client ? app(LinkYes::class)->waiting($project) : 0, ['count' => $waiting]))
                    ->default($said = fn (): bool => ($project = $target()) instanceof Client && $project->link_yes_at !== null)
                    ->visible(fn (): bool => ($project = $target()) instanceof Client && ($project->link_yes_at !== null || app(LinkYes::class)->asks($project))),
                // How the switch stood when the dialog opened: one that nobody pressed says nothing.
                Hidden::make('link_yes_was')->default($said),
                Select::make('view')->label(__('Show the transcript as'))->placeholder(__('Original words'))
                    ->options(fn (): array => array_intersect_key(TranscriptViews::VIEWS, array_flip($readyViews())))
                    // Since U19: the view being read (Roman Urdu once it is made), so the link shows what the person sees.
                    ->default(fn (): ?string => $shownView !== null && in_array($view = $shownView(), $readyViews(), true) ? $view : null)
                    ->visible(fn (): bool => $readyViews() !== []),
            ])
            ->modalSubmitActionLabel(__('Make the link'))
            ->action(function (array $data) use ($target): void {
                $expiresAt = match ((string) ($data['expires'] ?? '')) {
                    'never' => null,
                    'date' => filled($data['expires_at'] ?? null) ? Carbon::parse((string) $data['expires_at'])->utc() : null,
                    default => now()->addSeconds((int) $data['expires']),
                };
                $shared = $target();
                try {
                    ['url' => $url] = app(ShareLinks::class)->make($shared, [
                        'audience' => (string) ($data['audience'] ?? 'public'),
                        'password' => isset($data['password']) ? (string) $data['password'] : null,
                        'people' => array_values((array) ($data['people'] ?? [])),
                        'include_audio' => true,
                        'allow_download' => (bool) ($data['allow_download'] ?? false),
                        'expires_at' => $expiresAt,
                        'view' => is_string($data['view'] ?? null) ? $data['view'] : null,
                    ], self::author());
                } catch (ApiError $e) {
                    Refusal::notice($e)->send();

                    return;
                }
                if ($shared instanceof Client && array_key_exists('link_yes', $data) && (bool) $data['link_yes'] !== (bool) ($data['link_yes_was'] ?? false)) {
                    app(LinkYes::class)->say($shared, (bool) $data['link_yes']);
                }
                Notification::make()->title(__('Share link ready. Copy it now: it is shown only once.'))->body($url)->persistent()->success()->send();
            });
    }

    /**
     * "Send to a teammate": the recording or project shows up in Shared with me for accounts on this server.
     *
     * @param  Closure(): (CaptureSession|Client)  $target
     */
    public static function send(Closure $target): Action
    {
        return Action::make('send')
            ->label(__('Send to a teammate'))
            ->icon(RtlIcons::icon(Heroicon::OutlinedPaperAirplane))
            ->modalDescription(__('They find it in Shared with me, can read and play it, and can save their own copy. People without an account here will not receive it.'))
            ->schema([
                TagsInput::make('to')->label(__('Their emails'))->placeholder('name@example.com')->required()
                    ->nestedRecursiveRules(['email', 'max:190'])->rules(['array', 'max:'.Teammates::MAX_RECIPIENTS]),
                Textarea::make('note')->label(__('Note (optional)'))->rows(2)->maxLength(500),
            ])
            ->modalSubmitActionLabel(__('Send'))
            ->action(function (array $data) use ($target): void {
                $user = auth()->user();
                if (! $user instanceof User) {
                    return;
                }
                try {
                    $sent = app(Teammates::class)->send($user, $target(), array_values((array) $data['to']), $data['note'] ?? null);
                } catch (ApiError $e) {
                    Refusal::notice($e)->send();

                    return;
                }
                Notification::make()->title(trans_choice('Sent to :count address|Sent to :count addresses', $sent, ['count' => $sent]))->body(__('People without an account here will not receive it.'))->success()->send();
            });
    }

    /**
     * "Sent to": whom this recording or project was sent to, with Stop sharing on each (the page's StopsSharing), and
     * Send to a teammate in its footer, which opens the page's own send() in its place. It is also the project menu's
     * Members… (BW-39): the list and a way to add someone.
     *
     * @param  Closure(): (CaptureSession|Client)  $target
     */
    public static function sentTo(Closure $target): Action
    {
        return Action::make('sentTo')
            ->label(__('Sent to'))
            ->icon(Heroicon::OutlinedUsers)
            ->color('gray')
            ->modalWidth('lg')
            ->modalSubmitAction(false)->modalCancelActionLabel(__('Close'))
            ->modalContent(fn (): View => view('filament.pages.sent-to', ['items' => self::sentOf($target())]))
            ->extraModalFooterActions([
                Action::make('sendTeammate')->label(__('Send to a teammate'))
                    ->action(fn (Page $livewire) => $livewire->replaceMountedAction('send')),
            ]);
    }

    /** @return Collection<int, SentItem> */
    private static function sentOf(CaptureSession|Client $target): Collection
    {
        $user = auth()->user();

        return $user instanceof User
            ? app(Teammates::class)->sentOf($user, $target->workspace_id, $target instanceof CaptureSession ? $target->id : null, $target instanceof Client ? $target->id : null)
            : new Collection;
    }

    /** Rename a project; names are unique within a folder. */
    public static function renameProject(): Action
    {
        return Action::make('renameProject')
            ->label(__('Rename'))
            ->icon(Heroicon::OutlinedPencilSquare)
            ->color('gray')
            ->modalWidth('lg')
            ->fillForm(fn (Client $record): array => ['name' => $record->name])
            ->schema([TextInput::make('name')->label(__('Name'))->required()->maxLength(120)->autofocus()])
            ->modalSubmitActionLabel(__('Save'))
            ->action(function (Client $record, array $data, Action $action): void {
                $name = trim((string) $data['name']);
                $tree = app(ProjectTree::class);
                try {
                    // With the other changes of the workspace's projects waiting (ProjectTree::place).
                    $tree->place($record->workspace_id, function () use ($record, $name, $tree): Client {
                        $record->refresh();
                        $tree->assertNameFree($record->workspace_id, $record->parent_id, $name, $record->id);
                        $record->update(['name' => $name]);

                        return $record;
                    });
                } catch (ApiError $e) {
                    Refusal::notice($e)->send();
                    $action->halt();

                    return;
                }
                // Toasts render their title as HTML: a name is text.
                Notification::make()->title(__('Renamed to “:name”', ['name' => e($name)]))->success()->send();
            });
    }

    /** Move a project into another one, or to the top; never into itself or its own subfolders, at most four levels. */
    public static function moveProject(): Action
    {
        return Action::make('moveProject')
            ->label(__('Move'))
            ->icon(Heroicon::OutlinedArrowsRightLeft)
            ->color('gray')
            ->modalWidth('lg')
            ->fillForm(fn (Client $record): array => ['parent_id' => $record->parent_id])
            ->schema([
                Select::make('parent_id')->label(__('Move into'))->placeholder(__('Top level (no folder)'))->searchable()->live()
                    // A link of the new place, or of one above it, opens what is in this project too.
                    ->helperText(fn (Client $record, Get $get): ?string => ($names = app(LinkYes::class)->opensIn($record, filled($get('parent_id')) ? (string) $get('parent_id') : null)) === [] ? null
                        : __('People with the share link of “:name” can then open the recordings of this project too.', ['name' => implode('”, “', $names)]))
                    ->options(fn (Client $record): array => self::folderOptions($record)),
            ])
            ->modalSubmitActionLabel(__('Move'))
            ->action(function (Client $record, array $data, Action $action): void {
                $tree = app(ProjectTree::class);
                try {
                    // With the other changes of the workspace's projects waiting (ProjectTree::place).
                    $tree->place($record->workspace_id, function () use ($record, $data, $tree): Client {
                        $record->refresh();
                        $parent = $tree->parentFor($record->workspace_id, $data['parent_id'] ?? null);
                        $tree->assertCanPlace($record, $parent);
                        $tree->assertNameFree($record->workspace_id, $parent?->id, $record->name, $record->id);
                        $record->update(['parent_id' => $parent?->id]);

                        return $record;
                    });
                } catch (ApiError $e) {
                    Refusal::notice($e)->send();
                    $action->halt();

                    return;
                }
                $parent = $record->parent_id !== null ? $record->parent()->first() : null;
                Notification::make()->title($parent === null ? __('Moved to the top level') : __('Moved into “:name”', ['name' => e($parent->name)]))
                    ->url($parent === null ? ClientResource::getUrl('index') : ClientResource::getUrl('view', ['record' => $parent]))->success()->send();
            });
    }

    /** What a delete dialog of [$project] adds while a file in it came with a request message; else nothing. */
    public static function sentStays(?Client $project): string
    {
        return $project !== null && ClientFile::query()->where('client_id', $project->id)->whereNotNull('request_submission_id')->exists()
            ? ' '.__('What came with request messages stays in Submissions.') : '';
    }

    /** What the question before [$project] is deleted adds while somebody has a link to a page after a call in it; else nothing. */
    private static function pagesEnd(Client $project): string
    {
        return PageLinks::isOut($project->id) ? ' '.__('The people you sent a page to cannot open it any more. A PDF that they saved stays with them.') : '';
    }

    /** Delete a project: its recordings go to the Inbox, its subfolders up a level. Owners only. */
    public static function deleteProject(?Closure $after = null): Action
    {
        return Action::make('deleteProject')
            ->label(__('Delete'))
            ->icon(Heroicon::OutlinedTrash)
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading(fn (Client $record): string => __('Delete “:name”?', ['name' => $record->name]))
            // Since the new Library nothing is called the Inbox (docs/PLAN_NAV_3_LEVELS.md section 0): the recordings keep no project.
            ->modalDescription(fn (Client $record): string => (ConsoleV2::library()
                ? __('Its recordings are not deleted: they stay in All recordings, with no project. Its subfolders move up a level. Its files, brief, notes, memory, rules and share links are deleted.')
                : __('Its recordings are not deleted: they go to the Inbox. Its subfolders move up a level. Its files, brief, notes, memory, rules and share links are deleted.')).self::pagesEnd($record).self::sentStays($record))
            ->modalSubmitActionLabel(__('Delete project'))
            ->visible(fn (Client $record): bool => ($user = auth()->user()) instanceof User && app(ProjectTree::class)->canDelete($user, $record))
            ->action(function (Client $record) use ($after): void {
                $user = auth()->user();
                try {
                    $moved = app(ProjectTree::class)->delete($record, $user instanceof User ? $user : null);
                } catch (ApiError $e) {
                    Refusal::notice($e)->send();

                    return;
                }
                Notification::make()->title(__('Project deleted'))
                    ->body(ConsoleV2::library()
                        ? trans_choice(':count recording now has no project.|:count recordings now have no project.', $moved['moved_sessions'], ['count' => $moved['moved_sessions']])
                        : trans_choice(':count recording moved to the Inbox.|:count recordings moved to the Inbox.', $moved['moved_sessions'], ['count' => $moved['moved_sessions']]))->success()->send();
                if ($after !== null) {
                    $after();
                }
            });
    }

    /**
     * The projects a project can move into, labelled with their path ("Acme › Website"): not itself or its subfolders.
     *
     * @return array<string, string>
     */
    public static function folderOptions(?Client $moving = null): array
    {
        $workspace = (int) CurrentWorkspace::id();
        $tree = app(ProjectTree::class);
        $exclude = $moving !== null ? $tree->withDescendants($moving) : [];
        $clients = Client::query()->where('workspace_id', $workspace)->where('user_id', CurrentWorkspace::userId())->get(['id', 'parent_id', 'name', 'archived_at']);
        $nodes = $clients->mapWithKeys(fn (Client $c): array => [$c->id => ['parent_id' => $c->parent_id, 'name' => $c->name]])->all();
        // Nothing new goes into an archived project (UX-09); the one a project already sits in stays its choice.
        $archived = $clients->filter(fn (Client $c): bool => $c->archived_at !== null && $c->id !== $moving?->parent_id)->pluck('id')->all();
        $options = [];
        foreach ($nodes as $id => $node) {
            if (in_array($id, $exclude, true) || in_array($id, $archived, true)) {
                continue;
            }
            $options[$id] = implode(' › ', [...array_column(ProjectTree::pathOf((string) $id, $nodes), 'name'), $node['name']]);
        }
        asort($options, SORT_NATURAL | SORT_FLAG_CASE);

        return $options;
    }

    /** Who made a link, as the access log shows it. */
    public static function author(): ?string
    {
        $user = auth()->user();

        return $user instanceof User ? $user->name : null;
    }

    /** "Anyone", "Password" or the people of a link, for the Shares list. */
    public static function audienceLabel(ShareLink $link): string
    {
        return match ($link->audience) {
            'password' => __('Password'),
            // None is left when the account of the only one was erased: then it opens for nobody.
            'people' => ($link->people ?? []) !== [] ? implode(', ', $link->people) : __('Only the people chosen'),
            default => __('Anyone with the link'),
        };
    }
}

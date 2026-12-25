<?php

declare(strict_types=1);

namespace App\Livewire;

use App\Exceptions\ApiError;
use App\Filament\Support\Notice as Notification;
use App\Filament\Support\Refusal;
use App\Filament\Support\Shell;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\RequestSubmission;
use App\Models\User;
use App\Services\InterfaceFlags;
use App\Services\SettingsRepository;
use App\Services\Sharing\MessageBudget;
use App\Services\Sharing\RequestMessage;
use App\Services\Sharing\RequestSubmissionChanges;
use App\Services\Sharing\RequestSubmissionFiling;
use App\Services\Sharing\RequestSubmissionView;
use App\Services\Workspaces\ConsoleAccess;
use App\Services\Workspaces\CurrentWorkspace;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Forms\Components\Select;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Renderless;
use Livewire\Component;
use Throwable;

/**
 * What people sent through request links (docs/API.md "Request messages", since 2.0.0-cc; flag request_messages), as
 * the desktop app shows it: one card per submission with who sent it, when and through which link, the message (its
 * stored HTML cleaned again on the way out) and its parts, each where it is now. A project's Submissions tab shows its
 * own; the Library's Submissions those with no project. Only the link's maker sees them. Each card and each part has a
 * ⋮ menu, as the desktop's Submissions: in the whole console it moves a submission or one of its parts to a project
 * (or none), takes a part out to Trash and puts it back, and deletes a submission; everywhere it copies the message.
 * The changes are the apps' own, through the API's service (RequestSubmissionChanges).
 */
class Submissions extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    /** Move's choice for no project: the Library's Submissions. */
    public const NO_PROJECT = 'none';

    /** How many cards show at first, and how many more Show more adds. */
    public const PAGE = 30;

    /** The most cards on the page at once: each action draws them all again. Past them, Next and Previous turn the page. */
    public const MOST = 60;

    /** A project's id, or null: the Library's Submissions (no project). */
    #[Locked]
    public ?string $clientId = null;

    /** How many cards show: only Show more (on the server) adds to it, never the page. */
    #[Locked]
    public int $shown = self::PAGE;

    /** How many newer cards are before the first one here (Next and Previous). */
    #[Locked]
    public int $start = 0;

    /** The submission whose long message shows whole, or null: one at a time (MessageBudget). */
    #[Locked]
    public ?string $opened = null;

    /** Whether [$user] (by default the signed-in person) sees submissions: the flag on for them in this workspace. */
    public static function shownTo(?User $user = null): bool
    {
        $user ??= auth()->user();

        return $user instanceof User && app(InterfaceFlags::class)->active(InterfaceFlags::REQUEST_MESSAGES, $user, (int) CurrentWorkspace::id());
    }

    /**
     * The signed-in person's submissions in this workspace: in [$clientId] (a project's id), or in none (null).
     *
     * @return Builder<RequestSubmission>
     */
    public static function query(?string $clientId): Builder
    {
        $query = RequestSubmission::acrossPeople()->where('workspace_id', (int) CurrentWorkspace::id())->where('user_id', (int) auth()->id());

        return $clientId === null ? $query->whereNull('client_id') : $query->where('client_id', $clientId);
    }

    public function showMore(): void
    {
        $this->shown = min(self::MOST, $this->shown + self::PAGE);
    }

    public function next(): void
    {
        $this->start += $this->shown;
        $this->shown = self::MOST;
    }

    public function previous(): void
    {
        $this->start = max(0, $this->start - self::MOST);
        $this->shown = self::MOST;
    }

    /** Shows a long message whole, in place of the one opened before. */
    public function openMessage(string $submission): void
    {
        $this->opened = $this->submission(['submission' => $submission])->id;
    }

    /** Whether the signed-in person changes submissions here: the flag on and the whole console (the small one reads). */
    public static function changesShown(): bool
    {
        return self::shownTo() && ! ConsoleAccess::readOnly();
    }

    /** The whole submission, or only the part named, to a project of the person's or to none. */
    public function moveAction(): Action
    {
        return Action::make('move')
            ->visible(fn (): bool => self::changesShown())
            ->modalHeading(fn (array $arguments): string => isset($arguments['part']) ? __('Move :name', ['name' => $this->partName($arguments)]) : __('Move this submission'))
            ->modalDescription(fn (array $arguments): string => isset($arguments['part'])
                ? __('Only this part moves. The rest stays where it is.')
                : __('Its message, voice notes, screenshots and files move together.'))
            ->modalSubmitActionLabel(__('Move'))
            ->modalWidth('md')
            ->schema([
                Select::make('project')->label(__('Move to'))->placeholder(__('Choose a project'))->required()->native()->options(fn (): array => $this->projectChoices()),
            ])
            ->action(function (array $arguments, array $data): void {
                $submission = $this->submission($arguments);
                $to = (string) $data['project'] === self::NO_PROJECT ? null : (string) $data['project'];
                $this->change(fn (RequestSubmissionChanges $changes) => $changes->move($submission, $to, isset($arguments['part']) ? [(string) $arguments['part']] : null, $this->maker()),
                    $to === null ? __('Moved, with no project') : __('Moved to :project', ['project' => e($this->projectChoices()[$to] ?? __('A project'))]));
            });
    }

    /** One part out to Trash at once, as the apps take it out: it can be restored, so nothing is asked first. */
    public function removePart(string $submission, string $part): void
    {
        abort_unless(self::changesShown(), 404);
        $found = $this->submission(['submission' => $submission]);
        $this->change(fn (RequestSubmissionChanges $changes) => $changes->removePart($found, $part, $this->maker()),
            __('Moved to Trash. You can restore it for :time.', ['time' => CaptureSession::binWords()]));
    }

    /** A part taken out, back where the submission is. */
    public function restorePart(string $submission, string $part): void
    {
        abort_unless(self::changesShown(), 404);
        $found = $this->submission(['submission' => $submission]);
        $name = $this->partName(['submission' => $submission, 'part' => $part]);
        $this->change(fn (RequestSubmissionChanges $changes) => $changes->restorePart($found, $part), __('Restored :name', ['name' => e($name)]));
    }

    /** The whole submission: its recordings to Trash, its message and other files deleted now. */
    public function deleteSubmissionAction(): Action
    {
        return Action::make('deleteSubmission')
            ->visible(fn (): bool => self::changesShown())
            ->requiresConfirmation()
            ->color('danger')
            ->modalHeading(__('Delete this submission?'))
            ->modalDescription(fn (): string => __('Its recordings go to Trash for :time. Its message, screenshots and files are deleted now. Parts you moved to another project stay there.', ['time' => CaptureSession::binWords()]))
            ->modalSubmitActionLabel(__('Delete'))
            ->action(function (array $arguments): void {
                $submission = $this->submission($arguments);
                $this->change(fn (RequestSubmissionChanges $changes) => $changes->delete($submission, $this->maker()), __('Submission deleted'));
            });
    }

    /** The message as plain text, for Copy message: nothing on the page changes, so nothing is drawn again. */
    #[Renderless]
    public function messageText(string $submission): string
    {
        abort_unless(self::shownTo(), 404);

        return (string) $this->submission(['submission' => $submission])->message_text;
    }

    /**
     * One of this list's submissions, the person's own in this workspace; any other is not found.
     *
     * @param  array<string, mixed>  $arguments
     */
    private function submission(array $arguments): RequestSubmission
    {
        $submission = self::query($this->clientId)->find((string) ($arguments['submission'] ?? ''));
        abort_unless($submission instanceof RequestSubmission, 404);

        return $submission;
    }

    /** @param  array<string, mixed>  $arguments */
    private function partName(array $arguments): string
    {
        $submission = self::query($this->clientId)->find((string) ($arguments['submission'] ?? ''));
        if (! $submission instanceof RequestSubmission) {
            return __('this part');
        }
        /** @var list<array{id: string, name: string}> $parts */
        $parts = app(RequestSubmissionView::class)->one($submission)['parts'];
        foreach ($parts as $part) {
            if ($part['id'] === (string) ($arguments['part'] ?? '')) {
                return $part['name'];
            }
        }

        return __('this part');
    }

    /**
     * The person's own projects in this workspace that take what is moved (not archived), and No project.
     *
     * @return array<string, string>
     */
    private function projectChoices(): array
    {
        $projects = Client::query()->withoutGlobalScopes()->where('workspace_id', (int) CurrentWorkspace::id())->where('user_id', (int) auth()->id())
            ->whereNull('archived_at')->orderBy('name')->pluck('name', 'id')->mapWithKeys(fn ($name, $id): array => [(string) $id => (string) $name])->all();

        return [self::NO_PROJECT => __('No project')] + $projects;
    }

    private function maker(): User
    {
        $user = auth()->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    /**
     * Runs a change; what the server refuses (a project archived, a part in Trash) is told, not thrown. A notice's title
     * is read as HTML, so [$done] comes with any name in it (a sender's file name) escaped.
     */
    private function change(Closure $change, string $done): void
    {
        try {
            $change(app(RequestSubmissionChanges::class));
        } catch (ApiError $e) {
            Notification::make()->title(Refusal::words($e))->warning()->send();

            return;
        }
        Notification::make()->title($done)->success()->send();
    }

    public function render(): View
    {
        abort_unless(self::shownTo(), 404);
        $query = self::query($this->clientId);
        $total = (clone $query)->count();
        // The page's last card moved or deleted: the page before it.
        while ($this->start > 0 && $this->start >= $total) {
            $this->previous();
        }
        $found = $query->orderByDesc('created_at')->orderByDesc('id')->offset($this->start)->limit($this->shown)->get();
        $submissions = app(RequestSubmissionView::class)->many($found, new MessageBudget, $this->opened);
        $places = collect($submissions)->flatMap(fn (array $s): array => array_column($s['parts'], 'client_id'))->filter()->unique()->values()->all();
        $cleaner = app(RequestMessage::class);

        return view('livewire.submissions', [
            'submissions' => $submissions,
            'waiting' => RequestSubmissionFiling::onTheWay($found),
            'more' => $total > $this->start + count($submissions),
            'projects' => Client::query()->withoutGlobalScopes()->whereIn('id', $places)->where('user_id', (int) auth()->id())->pluck('name', 'id')->all(),
            'zone' => app(SettingsRepository::class)->consoleTimezone(),
            'time' => Shell::timeFormat(),
            // Cleaned when it was sent; cleaned again here, so nothing but the allow-list ever reaches the page. One that
            // cannot be cleaned again (larger than a stored message may be) shows its plain-text copy, never nothing.
            'message' => static function (string $html, ?string $text) use ($cleaner): string {
                try {
                    return $cleaner->shown($html);
                } catch (Throwable) {
                    return nl2br(e((string) $text), false);
                }
            },
        ]);
    }
}

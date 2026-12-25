<?php

declare(strict_types=1);

namespace App\Livewire;

use App\Filament\Support\Shell;
use App\Models\Client;
use App\Models\RequestSubmission;
use App\Models\User;
use App\Services\InterfaceFlags;
use App\Services\SettingsRepository;
use App\Services\Sharing\RequestMessage;
use App\Services\Sharing\RequestSubmissionView;
use App\Services\Workspaces\CurrentWorkspace;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Throwable;

/**
 * What people sent through request links (docs/API.md "Request messages", since 2.0.0-cc; flag request_messages), as
 * the desktop app shows it: one card per submission with who sent it, when and through which link, the message (its
 * stored HTML cleaned again on the way out) and its parts, each where it is now. A project's Submissions tab shows its
 * own; the Library's Submissions those with no project. Only the link's maker sees them.
 */
class Submissions extends Component
{
    /** How many cards show at first, and how many more Show more adds. */
    public const PAGE = 30;

    /** A project's id, or null: the Library's Submissions (no project). */
    #[Locked]
    public ?string $clientId = null;

    /** How many cards show: only Show more (on the server) adds to it, never the page. */
    #[Locked]
    public int $shown = self::PAGE;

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
        $this->shown += self::PAGE;
    }

    public function render(): View
    {
        abort_unless(self::shownTo(), 404);
        $query = self::query($this->clientId);
        $total = (clone $query)->count();
        $submissions = app(RequestSubmissionView::class)->many($query->orderByDesc('created_at')->orderByDesc('id')->limit($this->shown)->get());
        $places = collect($submissions)->flatMap(fn (array $s): array => array_column($s['parts'], 'client_id'))->filter()->unique()->values()->all();
        $cleaner = app(RequestMessage::class);

        return view('livewire.submissions', [
            'submissions' => $submissions,
            'more' => $total > count($submissions),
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

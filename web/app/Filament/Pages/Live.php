<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Filament\Pages\LiveAssist\AssistPrepPage;
use App\Filament\Pages\LiveAssist\AssistPreps;
use App\Filament\Pages\LiveAssist\AssistSessions;
use App\Filament\Support\ConsoleDates;
use App\Filament\Support\ConsoleV2;
use App\Filament\Support\Notice as Notification;
use App\Filament\Support\Shell;
use App\Models\AssistPrep;
use App\Services\Assist\AssistRecords;
use App\Services\SettingsRepository;
use App\Services\Workspaces\ConsoleAccess;
use App\Services\Workspaces\CurrentWorkspace;
use App\Support\AssistName;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Assistant (v2.0, docs/v2/IA.md 3, named Live until the launch polish gave it the desktop's name): everything during a call. On the web that is a voice note recorded in the browser and,
 * where it is on, Call Assistant's sessions and preps; recording calls and meetings, Live Translate, Dictation and
 * Captions are in the apps, so they are listed with where to find them, never hidden. Only under ui_v2.shell.
 *
 * Where Call Assistant is on, its part is the apps' Assistant hub (Hub.tsx): how it works on the first visit, three
 * equal choices that each open Get ready, More types, Coming up (Continue, and Delete asked first) and Past sessions.
 * Practice needs the microphone and the call's sound, so on the web it says where it is.
 */
class Live extends Page
{
    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $slug = 'live';

    protected string $view = 'filament.v2.live';

    public static function canAccess(): bool
    {
        return ConsoleV2::shell();
    }

    /**
     * The kinds of call (the apps' prep.ts KIND_WORDS): the three choices, then More types. Each is named as its meeting
     * type is (AssistRecords::MEETING_TYPES); Practice has none here, it is in the apps.
     */
    public const KINDS = [
        'client' => ['type' => 'existing_client', 'line' => 'A meeting about your work. Starts with your update.', 'icon' => 'users'],
        'interview' => ['type' => 'interview', 'line' => 'Applying for a job. Uses the job post and your CV.', 'icon' => 'user'],
        'practice' => ['type' => null, 'line' => 'A mock interview, out loud. No call is recorded.', 'icon' => 'mic'],
        'new_client' => ['type' => 'new_client', 'line' => 'A first talk with someone who may hire you.', 'icon' => 'chat'],
        'general' => ['type' => 'general', 'line' => 'Any other call you want help with.', 'icon' => 'chat'],
    ];

    public const MAIN_KINDS = ['client', 'interview', 'practice'];

    public const MORE_KINDS = ['new_client', 'general'];

    /** As the apps: at most 20 coming up and the last 5 past. */
    public const COMING_UP = 20;

    public const PAST = 5;

    public function getTitle(): string|Htmlable
    {
        return __('Assistant');
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $record = Upload::canAccess() ? Upload::getUrl(['record' => 1]) : null;
        $apps = GetTheApps::getUrl();

        return [
            'sections' => [
                [
                    'title' => __('Record'),
                    'rows' => [
                        ['icon' => 'mic', 'title' => __('Voice note'), 'help' => __('Record yourself now, in this browser'), 'url' => $record,
                            'reason' => __('Your role in this workspace can\'t add recordings.')],
                        ['icon' => 'phone', 'title' => __('Record calls and meetings'), 'help' => __('WhatsApp and phone calls on Android; Meet, Zoom and Teams on a computer'),
                            'url' => null, 'reason' => __('In the phone and computer apps'), 'link' => $apps, 'linkLabel' => __('Get the apps')],
                    ],
                ],
                ...(AssistSessions::canAccess() ? [[
                    'title' => __('During a call'),
                    'hub' => $this->hub(),
                    'rows' => [
                        ['icon' => 'headset', 'title' => AssistName::t('Call Assistant sessions'), 'help' => __('Past sessions, reports and practice'), 'url' => AssistSessions::getUrl(), 'reason' => null],
                        ['icon' => 'file', 'title' => __('Preps'), 'help' => __('Get ready for a meeting or an interview'), 'url' => AssistPreps::canAccess() ? AssistPreps::getUrl() : null, 'reason' => null],
                    ],
                ]] : []),
                [
                    'title' => __('Tools'),
                    'rows' => [
                        ['icon' => 'globe', 'title' => __('Live Translate'), 'help' => __('Games and videos, translated on screen'), 'url' => null, 'reason' => __('In the Android app')],
                        ['icon' => 'mic', 'title' => __('Dictation'), 'help' => __('Speak instead of typing, in any app'), 'url' => null, 'reason' => __('In the phone and computer apps')],
                        ['icon' => 'captions', 'title' => __('Captions'), 'help' => __('Live words of a call on screen'), 'url' => null, 'reason' => __('In the phone and computer apps')],
                    ],
                ],
            ],
        ];
    }

    /** A choice or a More type: its Get ready, on a draft prep of that kind (AssistPreps::draftFor). */
    public function getReady(string $kind): void
    {
        $type = self::KINDS[$kind]['type'] ?? null;
        $prep = is_string($type) ? AssistPreps::draftFor($type) : null;
        abort_unless($prep instanceof AssistPrep, 403);
        $this->redirect(AssistPrepPage::getUrl(['prep' => $prep->id]));
    }

    /** Coming up's Delete, asked first (the apps' words): its notes, files and voice notes go; reports stay. */
    public function deletePrepAction(): Action
    {
        return Action::make('deletePrep')->color('danger')->requiresConfirmation()
            ->visible(fn (): bool => AssistPreps::canAccess() && ! ConsoleAccess::readOnly())
            ->modalHeading(__('Delete this session?'))
            ->modalDescription(__('Its notes, files and voice notes are deleted. Your project files and saved CVs stay. Sessions started from it keep their reports.'))
            ->modalSubmitActionLabel(__('Delete'))
            ->action(function (array $arguments): void {
                abort_if(ConsoleAccess::readOnly(), 403);
                $prep = $this->preps()->whereKey((string) ($arguments['id'] ?? ''))->first();
                if (! $prep instanceof AssistPrep) {
                    return;
                }
                AssistRecords::erasePrep($prep);
                Notification::make()->title(__('Session deleted'))->success()->send();
            });
    }

    /**
     * The hub's part of the page (the apps' Hub.tsx).
     *
     * @return array{line: string, how: string, can: bool, reason: string|null, choices: list<array<string, mixed>>, more: list<array<string, mixed>>, coming: list<array<string, mixed>>, past: list<array<string, mixed>>, apps: string}
     */
    private function hub(): array
    {
        $kind = fn (string $key): array => ['key' => $key, 'name' => __(AssistRecords::MEETING_TYPES[self::KINDS[$key]['type'] ?? ''] ?? 'Practice'),
            'line' => __(self::KINDS[$key]['line']), 'icon' => self::KINDS[$key]['icon'], 'here' => self::KINDS[$key]['type'] !== null];

        $open = $this->preps()->whereIn('status', ['armed', 'scheduled', 'draft'])->withCount(['documents', 'items'])->with('items:id,assist_prep_id,section,position,name,created_at')
            ->latest('updated_at')->limit(200)->get()
            ->filter(fn (AssistPrep $p): bool => $p->currentStatus() !== 'cancelled' && ($p->status !== 'draft' || AssistPreps::hasContent($p)))->values()->all();
        // As the apps' comingUp(): waiting for the meeting, then scheduled, then the drafts; soonest first (no time last),
        // the drafts by their last change, newest first.
        $group = fn (AssistPrep $p): int => match ($p->status) {
            'armed' => 0, 'scheduled' => 1, default => 2
        };
        usort($open, function (AssistPrep $a, AssistPrep $b) use ($group): int {
            if ($group($a) !== $group($b)) {
                return $group($a) <=> $group($b);
            }
            if ($group($a) === 2) {
                return ($b->updated_at?->getTimestamp() ?? 0) <=> ($a->updated_at?->getTimestamp() ?? 0);
            }

            return [$a->scheduled_at === null, $a->scheduled_at?->getTimestamp()] <=> [$b->scheduled_at === null, $b->scheduled_at?->getTimestamp()];
        });
        $past = $this->preps()->where('status', 'done')->latest('updated_at')->limit(self::PAST)->with('items:id,assist_prep_id,section,position,name,created_at')->get()->all();

        return [
            'line' => AssistName::t('Get ready for an interview or a client call. Get help while you talk, on a private card hidden from screen share.'),
            'how' => AssistName::t('How Call Assistant works'),
            'can' => ! ConsoleAccess::readOnly(),
            // A read-only console gets this line instead of the choices it can't use (as Voice note's row says why).
            'reason' => ConsoleAccess::readOnly() ? __('Your role in this workspace can\'t prepare calls.') : null,
            'choices' => array_map($kind, self::MAIN_KINDS),
            'more' => array_map($kind, self::MORE_KINDS),
            'coming' => array_map(fn (AssistPrep $p): array => $this->prepRow($p), array_slice($open, 0, self::COMING_UP)),
            'past' => array_map(fn (AssistPrep $p): array => $this->prepRow($p), $past),
            'apps' => GetTheApps::getUrl(),
        ];
    }

    /** @return Builder<AssistPrep> the person's own preps in this workspace */
    private function preps(): Builder
    {
        return AssistPrep::query()->where('workspace_id', CurrentWorkspace::id())->where('user_id', (int) auth()->id());
    }

    /**
     * A Coming up or Past sessions row, as the apps' comingUpMeta(): titled, its kind with who and when; untitled (named
     * by its kind), who and when, else its first file's name, else when it was saved.
     *
     * @return array{id: string, title: string, meta: string, ready: bool, url: string}
     */
    private function prepRow(AssistPrep $prep): array
    {
        $tz = app(SettingsRepository::class)->consoleTimezone();
        $kind = __(AssistRecords::MEETING_TYPES[$prep->meeting_type] ?? 'Other meeting');
        $title = trim((string) $prep->title);
        $parts = array_values(array_filter([trim((string) $prep->counterpart),
            $prep->scheduled_at === null ? '' : ConsoleDates::dateTime($prep->scheduled_at->copy()->setTimezone($tz), Shell::timeFormat())]));
        $file = $prep->items->map(fn ($item): string => trim((string) $item->name))->first(fn (string $name): bool => $name !== '');
        $meta = match (true) {
            $title !== '' => [$kind, ...$parts],
            $parts !== [] => $parts,
            is_string($file) => [$file],
            $prep->updated_at !== null => [__('Saved :date', ['date' => ConsoleDates::date($prep->updated_at->copy()->setTimezone($tz))])],
            default => [],
        };

        return ['id' => (string) $prep->id, 'title' => $title !== '' ? $title : $kind, 'meta' => implode(' · ', $meta), 'ready' => $prep->currentStatus() === 'armed',
            'url' => AssistPrepPage::getUrl(['prep' => $prep->id])];
    }
}

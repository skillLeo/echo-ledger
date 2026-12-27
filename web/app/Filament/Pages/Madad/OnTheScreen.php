<?php

declare(strict_types=1);

namespace App\Filament\Pages\Madad;

use App\Enums\TranscriptStatus;
use App\Exceptions\ApiError;
use App\Filament\Resources\CaptureSessions\CaptureSessionResource;
use App\Models\CaptureSession;
use App\Models\User;
use App\Services\InterfaceFlags;
use App\Services\Madad\CallLines;
use App\Services\Madad\ComparedAfterCall;
use App\Services\Madad\ScreenBesideBest;
use App\Services\SettingsRepository;
use App\Services\TranscriptEditor;
use App\Services\Workspaces\ConsoleAccess;
use App\Services\Workspaces\CurrentWorkspace;
use App\Services\Workspaces\Workspaces;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Panel;
use Livewire\Attributes\Locked;

/**
 * One captioned call after it ended (MA-12c): each line as it stood on the screen beside the transcript made from the whole
 * recording, and how many of them differ. Only the person whose recording it is, in its own workspace, opens it; for
 * everybody else, and while the door or the switch is off, it is the same 404 as an unknown address. At most five places of a
 * price, a date or a "not" stand first, to say which was right (MA-12). It changes no transcript.
 */
class OnTheScreen extends Page
{
    /** Lines drawn at once; "Show more" adds as many again. */
    public const STEP = 200;

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $slug = 'recordings/{recording}/captions';

    protected string $view = 'filament.madad.on-the-screen';

    /** Private words: the browser keeps no copy of the page. */
    protected static string|array $routeMiddleware = ['cache.headers:no_store;private'];

    #[Locked]
    public string $recordingId = '';

    /** Every line, or only those that differ. */
    #[Locked]
    public bool $all = false;

    #[Locked]
    public int $most = self::STEP;

    /**
     * What was answered while the page is open, so each answer can be taken back: ids and places, no word of the call.
     *
     * @var array<string, array{at_ms: int, side: string, kind: string, right: string}>
     */
    #[Locked]
    public array $answered = [];

    /**
     * The ids of the places in the order they came. An answer stands where its question stood, so the next question does not
     * slide under the pointer that has just pressed.
     *
     * @var list<string>
     */
    #[Locked]
    public array $places = [];

    public static function getRelativeRouteName(Panel $panel): string
    {
        return 'madad.captions';
    }

    public static function canAccess(): bool
    {
        return ConsoleAccess::open();
    }

    /** Whether the person signed in has captions to look at with [$recording]: its menu item and the page ask the same. */
    public static function opensFor(CaptureSession $recording): bool
    {
        $user = auth()->user();

        return config('madad.open') === true && $user instanceof User && $recording->user_id === $user->id && $recording->workspace_id === CurrentWorkspace::id()
            && app(InterfaceFlags::class)->active(InterfaceFlags::MD_WINDOW, $user, $recording->workspace_id) && app(CallLines::class)->has($recording);
    }

    public function mount(string $recording): void
    {
        $this->recordingId = $this->own($recording)->id;
    }

    public function getTitle(): string
    {
        return __('Captions and transcript');
    }

    public function getBreadcrumbs(): array
    {
        return [CaptureSessionResource::getUrl('view', ['record' => $this->recordingId]) => __('Recording'), $this->getTitle()];
    }

    public function show(bool $all): void
    {
        $this->all = $all;
        $this->most = self::STEP;
    }

    public function more(): void
    {
        $this->most += self::STEP;
    }

    /** One tap: what stood on the screen was right, or the transcript, or neither. The transcript itself stays as it is. */
    public function answer(string $point, string $right): void
    {
        abort_unless(in_array($right, ComparedAfterCall::RIGHT, true), 404);
        $recording = $this->own($this->recordingId);
        $asked = array_find(app(ComparedAfterCall::class)->of($recording)['points'], static fn (array $one): bool => $one['id'] === $point);
        if ($this->say($recording, $point, $right) && $asked !== null) {
            $this->answered[$point] = ['at_ms' => $asked['at_ms'], 'side' => $asked['side'], 'kind' => $asked['kind'], 'right' => $right];
        }
    }

    /** The answer is taken back, and the place is asked about again. */
    public function takeBack(string $point): void
    {
        abort_unless(isset($this->answered[$point]), 404);
        if ($this->say($this->own($this->recordingId), $point, null)) {
            unset($this->answered[$point]);
        }
    }

    private function say(CaptureSession $recording, string $point, ?string $right): bool
    {
        try {
            /** @var User $person own() has let nobody else in */
            $person = auth()->user();
            app(Workspaces::class)->assertMay($person, (int) $recording->workspace_id, 'ownContent');
            app(ComparedAfterCall::class)->answer($recording, $point, $right);
        } catch (ApiError $e) {
            // Compared again meanwhile: the list is drawn anew below, so the person only has to look again. Any other refusal
            // leaves the answer where it stands, on the server and here.
            $gone = $e->apiCode() === 'point_not_found';
            if ($gone) {
                unset($this->answered[$point]);
            }
            Notification::make()->warning()->title($gone ? __('This list was made anew meanwhile. Please look again.') : $e->said())->send();

            return false;
        }
        // The button that was pressed is gone: the keyboard goes on at the same place, with "Undo" or with the choices.
        $this->js('document.querySelector('.json_encode('[data-place="'.$point.'"] button', JSON_THROW_ON_ERROR).')?.focus({ preventScroll: true })');

        return true;
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $recording = $this->own($this->recordingId);
        $best = $recording->finalTranscript()->first();
        $ready = $best?->status === TranscriptStatus::Completed;
        $rows = $ready ? ScreenBesideBest::rows(app(CallLines::class)->of($recording), $best->segments ?? []) : [];
        $different = array_values(array_filter($rows ?? [], static fn (array $row): bool => ! $row['same']));
        $chosen = $this->all ? $rows ?? [] : $different;
        $check = app(ComparedAfterCall::class)->of($recording);
        $asked = array_column($check['points'], null, 'id');
        $places = array_values(array_filter($this->places, fn (string $id): bool => isset($asked[$id]) || isset($this->answered[$id])));
        $this->places = [...$places, ...array_values(array_diff(array_column($check['points'], 'id'), $places))];

        return [
            'recording' => $recording,
            'tz' => app(SettingsRepository::class)->consoleTimezone(),
            'ready' => $ready,
            'spoken' => $best?->language,
            'tooLong' => $rows === null,
            'total' => count($rows ?? []),
            'different' => count($different),
            'facts' => count(array_filter($different, static fn (array $row): bool => $row['note'] === 'fact')),
            'rows' => array_slice($chosen, 0, $this->most),
            'left' => max(0, count($chosen) - $this->most),
            'who' => $this->names($recording),
            'check' => $check,
            'asked' => $asked,
            'kinds' => self::kinds(),
        ];
    }

    /** @return array<string, string> what a place is about; a kind that is not here is shown without a name */
    private static function kinds(): array
    {
        return [
            'amount' => __('Amount'), 'per' => __('How often it is paid'), 'percent' => __('Percent'), 'date' => __('Date'), 'weekday' => __('Day'), 'month' => __('Month'),
            'day' => __('Day'), 'event' => __('Day'), 'time' => __('Time'), 'prayer' => __('Prayer time'), 'duration' => __('How long'), 'not' => __('A “not”'),
            'number' => __('Number'), 'code' => __('Code'),
        ];
    }

    /** @return \Closure(array<string, mixed>): string who said a row, by the name the person gave them */
    private function names(CaptureSession $recording): \Closure
    {
        $names = app(TranscriptEditor::class)->speakerNames($recording);

        return static function (array $row) use ($names): string {
            $label = $row['speaker'] ?? ['me' => 'Me', 'both' => ''][$row['side']] ?? 'Client';

            return filled($names[$label] ?? null) ? (string) $names[$label] : match ($label) {
                'Me' => __('You'),
                'Client' => __('Them'),
                default => (string) $label,
            };
        };
    }

    private function own(string $id): CaptureSession
    {
        $recording = CaptureSession::query()->where('workspace_id', CurrentWorkspace::id())->where('user_id', (int) auth()->id())->whereKey($id)->first();
        abort_unless($recording instanceof CaptureSession && self::opensFor($recording), 404);

        return $recording;
    }
}

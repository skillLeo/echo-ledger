<?php

declare(strict_types=1);

namespace App\Filament\Pages\Madad;

use App\Enums\TranscriptStatus;
use App\Filament\Resources\CaptureSessions\CaptureSessionResource;
use App\Models\CaptureSession;
use App\Models\User;
use App\Services\InterfaceFlags;
use App\Services\Madad\CallLines;
use App\Services\Madad\ScreenBesideBest;
use App\Services\SettingsRepository;
use App\Services\TranscriptEditor;
use App\Services\Workspaces\ConsoleAccess;
use App\Services\Workspaces\CurrentWorkspace;
use Filament\Pages\Page;
use Filament\Panel;
use Livewire\Attributes\Locked;

/**
 * One captioned call after it ended (MA-12c): each line as it stood on the screen beside the transcript made from the whole
 * recording, and how many of them differ. Only the person whose recording it is, in its own workspace, opens it; for
 * everybody else, and while the door or the switch is off, it is the same 404 as an unknown address. It changes nothing.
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

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $recording = $this->own($this->recordingId);
        $best = $recording->finalTranscript()->first();
        $ready = $best?->status === TranscriptStatus::Completed;
        $rows = $ready ? ScreenBesideBest::rows(app(CallLines::class)->of($recording), $best->segments ?? []) : [];
        $different = array_values(array_filter($rows ?? [], static fn (array $row): bool => ! $row['same']));
        $chosen = $this->all ? $rows ?? [] : $different;

        return [
            'recording' => $recording,
            'tz' => app(SettingsRepository::class)->consoleTimezone(),
            'ready' => $ready,
            'tooLong' => $rows === null,
            'total' => count($rows ?? []),
            'different' => count($different),
            'facts' => count(array_filter($different, static fn (array $row): bool => $row['note'] === 'fact')),
            'rows' => array_slice($chosen, 0, $this->most),
            'left' => max(0, count($chosen) - $this->most),
            'who' => $this->names($recording),
        ];
    }

    /** @return \Closure(array<string, mixed>): string who said a row, by the name the person gave them */
    private function names(CaptureSession $recording): \Closure
    {
        $names = app(TranscriptEditor::class)->speakerNames($recording);

        return static function (array $row) use ($names): string {
            $label = $row['speaker'] ?? ($row['side'] === 'me' ? 'Me' : 'Client');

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

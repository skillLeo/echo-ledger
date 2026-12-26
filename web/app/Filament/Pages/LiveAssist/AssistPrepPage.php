<?php

declare(strict_types=1);

namespace App\Filament\Pages\LiveAssist;

use App\Exceptions\ApiError;
use App\Filament\Concerns\LiveAssistOnly;
use App\Filament\Support\ConsoleDates;
use App\Filament\Support\Notice as Notification;
use App\Filament\Support\Shell;
use App\Models\AssistLibraryFile;
use App\Models\AssistPrep;
use App\Models\AssistPrepItem;
use App\Models\Scopes\WorkspaceScope;
use App\Models\User;
use App\Services\Assist\AssistPlans;
use App\Services\Assist\AssistPrepBuild;
use App\Services\Assist\AssistPrepWork;
use App\Services\Assist\AssistRecords;
use App\Services\Assist\PrepLimits;
use App\Services\Assist\PrepVoice;
use App\Services\InterfaceFlags;
use App\Services\SettingsRepository;
use App\Services\Usage\AiOff;
use App\Services\Usage\AiPause;
use App\Services\Usage\AiRest;
use App\Services\Workspaces\CurrentWorkspace;
use App\Support\AssistName;
use App\Support\Limits;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;
use Livewire\Attributes\Locked;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * One prep's Get ready page (V23-30, plan CA-B2/B3; docs/API_ASSIST.md "Get ready"): the two boxes of its kind of call,
 * each a column of bubbles (typed or pasted text, files and photos, the saved CV; voice notes come from the apps), the
 * name the person introduces themself with, the tier the plan allows, Get ready, and "Here's what I understood" to read
 * and fix (an answer in the person's own words, "Something wrong? Tell me", the quick questions; while ca_prep_v2 is on,
 * the opening's Edit and Shorter, "Save this CV for next time?", and voice notes and spoken answers recorded in the
 * browser, as the desktop). The same prep, bubbles
 * and preparation the apps read; the limits are PrepLimits', and the server's codes are worded here. Only the person's
 * own prep in this workspace opens; anyone else's id is the same 404 as an unknown one; the small read-only console
 * reads it and changes nothing. While a file is read or Get ready works, the page looks again every 2 seconds.
 */
class AssistPrepPage extends Page
{
    use LiveAssistOnly;
    use WithFileUploads;

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $slug = 'live-assist/preps/{prep}';

    protected string $view = 'filament.pages.assist-prep';

    /** The two boxes of each kind of call (plan CA-B2): their heading and the hint in the empty field. */
    public const BOXES = [
        'interview' => [
            'job' => ['The job (optional)', 'Paste the job post or attach it.'],
            'cv' => ['About you', 'Attach your CV, or tell me about your work and your projects.'],
        ],
        'client' => [
            'client_asked' => ['What did they ask for?', 'Type it, paste the requirements, or attach the brief.'],
            'my_work' => ['What have you done, and what’s left?', 'e.g. Login done. Payments 70%. Waiting for the API keys.'],
        ],
    ];

    /** The box the answers to the quick questions go to; it shows once it holds something. */
    public const NOTES = ['interview' => 'extra', 'client' => 'notes'];

    public const NOTES_HEADING = 'Your notes';

    /** The tiers' names, as the apps say them. */
    public const TIERS = ['light' => 'Light', 'standard' => 'Standard', 'best' => 'Best'];

    /** Each tier's line under Quality, the desktop's own (CA-A10). */
    public const TIER_LINES = ['light' => 'Fastest. Good for most calls.', 'standard' => 'Smarter on “why” and “how” questions.', 'best' => 'Strongest for hard technical rounds.'];

    /** The mode a call from the prep asks for with each tier, as the desktop saves it when the Quality changes. */
    public const TIER_MODES = ['light' => 'fast', 'standard' => 'balanced', 'best' => 'deep'];

    /**
     * Get ready's new result, as the desktop's (V23-22, one of InterfaceFlags::CA_APPS): the opening's Edit and Shorter,
     * and "Save this CV for next time?" after the first CV file.
     */
    public const PREP_V2 = 'ca_prep_v2';

    /** The corrections the opening's Save and Shorter send, the desktop's own words (Understood.tsx). */
    public const OPENING_AS_WRITTEN = "Use this opening, word for word:\n";

    public const OPENING_SHORTER = 'Make the opening shorter.';

    /** The most a recorded voice note or spoken answer may weigh, as `POST …/items/voice` takes (max:51200). */
    public const VOICE_UPLOAD_KB = 51200;

    #[Locked]
    public string $prepId = '';

    /** @var array<string, string> what is typed in each box and not added yet */
    public array $drafts = [];

    /** @var array<string, TemporaryUploadedFile|null> a file chosen or dropped on a box */
    public array $uploads = [];

    public string $myName = '';

    public string $tier = '';

    public string $correction = '';

    /** @var array<int|string, string> the answers to the quick questions, by their place */
    public array $quick = [];

    /** The opening is being edited: its field stands in place of it. */
    public bool $editingOpening = false;

    public string $openingDraft = '';

    /**
     * A voice note recorded in the browser, by its box (ca_prep_v2): heard by the server as the apps' are (AssistPrepWork::
     * addVoice: its type from its bytes, its length decoded here, the prep's and the month's voice notes, the minutes).
     *
     * @var array<string, TemporaryUploadedFile|null>
     */
    public array $voiceNotes = [];

    /**
     * A quick question's spoken answer, by the question's place: only its words come back, into its field, to read
     * first (AssistPrepWork::voiceWords); nothing is added to the prep.
     *
     * @var array<int|string, TemporaryUploadedFile|null>
     */
    public array $spoken = [];

    /** The server said it can't hear spoken words now (503 voice_not_set_up): the quick questions' microphone goes. */
    public bool $speakingOff = false;

    /** The CV file just attached to About you, offered to be kept for next time (the page's own, never the browser's). */
    #[Locked]
    public ?string $cvOffer = null;

    public static function getRelativeRouteName(Panel $panel): string
    {
        return 'live-assist.prep';
    }

    public function mount(string $prep): void
    {
        $own = $this->own($prep);
        $this->prepId = $own->id;
        $person = auth()->user();
        $this->myName = (string) ($own->my_name ?? ($person instanceof User ? $person->name : ''));
        $limits = $this->limits();
        // Quality as the desktop opens it (prep.ts firstTier): the tier the prep's mode stands for, which Quality saves,
        // when the plan has it; else the tier Get ready last ran on; else the plan's.
        $fromMode = array_search($own->mode, self::TIER_MODES, true);
        $this->tier = match (true) {
            is_string($fromMode) && in_array($fromMode, $limits['tiers'], true) => $fromMode,
            in_array($own->prep_tier, $limits['tiers'], true) => (string) $own->prep_tier,
            default => $limits['default_tier'],
        };
    }

    /** Quality: the prep's calls ask for its tier's mode, as on the desktop; Get ready takes it when pressed. */
    public function updatedTier(): void
    {
        if (! self::canChange() || ! in_array($this->tier, $this->limits()['tiers'], true)) {
            return;
        }
        $prep = $this->prep();
        if ($prep->mode !== self::TIER_MODES[$this->tier]) {
            $prep->forceFill(['mode' => self::TIER_MODES[$this->tier]])->save();
        }
    }

    public function getTitle(): string
    {
        $title = $this->prep()->title;

        return $title !== null && trim($title) !== '' ? $title : __('Get ready');
    }

    public function getSubheading(): string
    {
        $prep = $this->prep();
        $parts = [__(AssistRecords::MEETING_TYPES[$prep->meeting_type] ?? 'Other meeting')];
        if ($prep->counterpart !== null && trim($prep->counterpart) !== '') {
            $parts[] = __('with :name', ['name' => $prep->counterpart]);
        }
        if ($prep->scheduled_at !== null) {
            $parts[] = ConsoleDates::dateTime($prep->scheduled_at->copy()->setTimezone(app(SettingsRepository::class)->consoleTimezone()), Shell::timeFormat());
        }

        return implode(' · ', $parts);
    }

    public function getBreadcrumbs(): array
    {
        return [AssistPreps::getUrl() => AssistName::t('Call Assistant preps'), __('Get ready')];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('details')->label(__('Details'))->icon(Heroicon::OutlinedPencilSquare)->color('gray')
                ->visible(fn (): bool => self::canChange())
                ->modalHeading(__('Edit prep'))->modalWidth('3xl')
                ->fillForm(fn (): array => AssistPreps::formData($this->prep()))
                ->schema(fn (): array => AssistPreps::form())
                ->modalSubmitActionLabel(__('Save prep'))
                ->action(function (array $data): void {
                    AssistPreps::save($this->prep(), $data);
                    Notification::make()->title(__('Prep saved'))->success()->send();
                }),
            Action::make('useAgain')->label(__('Use again for the next round'))->icon(Heroicon::OutlinedDocumentDuplicate)->color('gray')
                // After the call it was for (the next interview round, the next weekly call).
                ->visible(fn (): bool => self::canChange() && $this->prep()->currentStatus() === 'done' && $this->prep()->items()->where('status', 'ready')->exists())
                ->action(fn () => $this->useAgain()),
            Action::make('delete')->label(__('Delete'))->icon(Heroicon::OutlinedTrash)->color('danger')->outlined()
                ->visible(fn (): bool => self::canChange())
                ->requiresConfirmation()->modalHeading(__('Delete this prep?'))
                ->modalDescription(__('Its notes and documents go now. Sessions started from it keep their reports.'))
                ->action(function (): void {
                    AssistRecords::erasePrep($this->prep());
                    Notification::make()->title(__('Prep deleted'))->success()->send();
                    $this->redirect(AssistPreps::getUrl());
                }),
        ];
    }

    // ---- The boxes -------------------------------------------------------------------------------------------------

    /** Adds what is typed in [$section]'s box as a bubble. */
    public function send(string $section): void
    {
        if (! self::canChange() || ! $this->isBox($section)) {
            return;
        }
        $text = trim((string) ($this->drafts[$section] ?? ''));
        if ($text === '') {
            return;
        }
        $max = (int) config('assist_prep.item_chars', 20000);
        if (mb_strlen($text) > $max) {
            Notification::make()->title(__('This is too long for one message. Attach it as a file instead.'))->danger()->send();

            return;
        }
        if (! $this->withinMinute('send')) {
            return;
        }
        $cap = (int) config('assist_prep.text_items', 50);
        if ($this->prep()->items()->where('kind', 'text')->count() >= $cap) {
            Notification::make()->title(__('This prep takes :n typed messages. Attach the rest as a file.', ['n' => $cap]))->danger()->send();

            return;
        }
        if ($this->run(fn () => app(AssistPrepWork::class)->addText($this->prep(), $section, $text))) {
            $this->drafts[$section] = '';
        }
    }

    /** A file chosen or dropped on a box: added at once (a PDF or a photo is then read on the prep queue). */
    public function updatedUploads(mixed $value, string $key): void
    {
        $upload = $this->uploads[$key] ?? null;
        $this->uploads[$key] = null;
        if (! $upload instanceof TemporaryUploadedFile) {
            return;
        }
        try {
            if (self::canChange() && $this->isBox($key) && $this->withinMinute('upload')) {
                $item = null;
                $this->run(function () use ($key, $upload, &$item): void {
                    $item = app(AssistPrepWork::class)->addFile($this->prep(), $key, $upload);
                });
                // As the desktop: the first CV file attached while no CV is saved is offered to be kept.
                if ($item instanceof AssistPrepItem && $key === 'cv' && $this->cvOffer === null && $this->prepV2() && ! $this->hasSavedCv()) {
                    $this->cvOffer = $item->id;
                }
            }
        } finally {
            $upload->delete();
        }
    }

    /** A voice note recorded here, sent to its box: heard and added as a bubble, its audio gone when this returns. */
    public function updatedVoiceNotes(mixed $value, string $key): void
    {
        $audio = $this->voiceNotes[$key] ?? null;
        $this->voiceNotes[$key] = null;
        if (! $audio instanceof TemporaryUploadedFile) {
            return;
        }
        try {
            if (! self::canChange() || ! $this->isBox($key)) {
                return;
            }
            if (! $this->voiceOn()) {
                if ($this->prepV2()) {
                    $this->voiceGone(answer: false);
                }

                return;
            }
            if ($this->voiceFits($audio) && $this->withinMinute('upload')) {
                $this->run(fn () => app(AssistPrepWork::class)->addVoice($this->prep(), $key, $audio, null));
            }
        } finally {
            $audio->delete();
        }
    }

    /**
     * A quick question's spoken answer: its words after anything typed in its field, for the person to read and send;
     * refusals said as an answer's, never a voice note's (the desktop's words).
     */
    public function updatedSpoken(mixed $value, string|int $key): void
    {
        $audio = $this->spoken[$key] ?? null;
        $this->spoken[$key] = null;
        if (! $audio instanceof TemporaryUploadedFile) {
            return;
        }
        try {
            $index = (int) $key;
            $question = $this->prep()->prep_result['missing_info'][$index]['question'] ?? null;
            if (! self::canChange() || ! is_string($question)) {
                return;
            }
            if (! $this->voiceOn() || $this->speakingOff) {
                if ($this->prepV2()) {
                    $this->voiceGone(answer: true);
                }

                return;
            }
            if (! $this->voiceFits($audio) || ! $this->withinMinute('upload')) {
                return;
            }
            try {
                $words = trim(app(AssistPrepWork::class)->voiceWords($this->prep(), $audio, null));
            } catch (ApiError $e) {
                $this->spokenRefused($e);

                return;
            }
            if ($words === '') {
                Notification::make()->title(__('I couldn\'t hear your answer. Try again.'))->danger()->send();

                return;
            }
            $typed = rtrim((string) ($this->quick[$index] ?? ''));
            $this->quick[$index] = $typed === '' ? $words : $typed.' '.$words;
        } finally {
            $audio->delete();
        }
    }

    /** What a refused spoken answer says: speaking off now (a note, and the microphones go), unheard, too long, or the code's words. */
    private function spokenRefused(ApiError $e): void
    {
        $code = $e->apiCode();
        if ($code === 'voice_not_set_up') {
            $this->voiceGone(answer: true);

            return;
        }
        $title = match ($code) {
            'voice_unreadable', 'voice_type_not_supported' => __('I couldn\'t hear your answer. Try again.'),
            'voice_too_long' => (int) ($e->extra()['value'] ?? 0) > 0
                ? __('Answers can be up to :time.', ['time' => self::clock((int) $e->extra()['value'])]) : __('This answer is too long.'),
            default => self::problem($code, $e->extra()),
        };
        Notification::make()->title($title)->danger()->send();
    }

    /**
     * The server can't hear spoken words any more (it could when the page drew its microphones): a recording that
     * arrives now is said to be lost, never dropped without a word. A spoken answer says it as the desktop does and its
     * microphones go; a voice note says what the server says for it.
     */
    private function voiceGone(bool $answer): void
    {
        if ($answer) {
            $this->speakingOff = true;
            Notification::make()->title(__('Speaking isn\'t available right now. Type your answer.'))->warning()->send();

            return;
        }
        Notification::make()->title(self::problem('voice_not_set_up'))->warning()->send();
    }

    /**
     * Whether a recorded upload is within what the apps may send (`assist_prep.voice_upload_kb`, the API's own 50 MB); a
     * notice when not. Its type, length and minutes are the server's to find out, from the audio itself.
     */
    private function voiceFits(TemporaryUploadedFile $audio): bool
    {
        if ((int) $audio->getSize() <= self::VOICE_UPLOAD_KB * 1024) {
            return true;
        }
        Notification::make()->title(self::problem('voice_too_long', ['value' => $this->limits()['voice_seconds']]))->danger()->send();

        return false;
    }

    /** Whether voice notes and spoken answers are recorded here: ca_prep_v2, and the server can hear them now. */
    private function voiceOn(): bool
    {
        return $this->prepV2() && app(PrepVoice::class)->available();
    }

    /** m:ss, as the apps write a voice note's length. */
    public static function clock(int $seconds): string
    {
        $seconds = max(0, $seconds);

        return sprintf('%d:%02d', intdiv($seconds, 60), $seconds % 60);
    }

    /**
     * An upload Livewire's own rule refused (larger than the console takes): worded as the prep words a file too large,
     * with the prep's own limit, instead of the rule's message. (Livewire's own signature, untyped.)
     *
     * @param  string  $name
     * @param  string|null  $errorsInJson
     * @param  bool  $isMultiple
     */
    public function _uploadErrored($name, $errorsInJson, $isMultiple): void
    {
        $this->dispatch('upload:errored', name: $name)->self();
        // A recording too large for the console is a voice note too long, never a file.
        $voice = str_starts_with((string) $name, 'voiceNotes.') || str_starts_with((string) $name, 'spoken.');
        Notification::make()->title($voice ? self::problem('voice_too_long', ['value' => $this->limits()['voice_seconds']])
            : self::problem('file_too_large', ['value' => $this->limits()['file_mb']]))->danger()->send();
    }

    /** Whether one more request of [$kind] fits this minute's per-person limit (`assist_prep.per_minute`); a notice when not. */
    private function withinMinute(string $kind): bool
    {
        $key = 'assist-prep-console-'.$kind.':'.self::personId();
        if (! Limits::take($key, (int) config('assist_prep.per_minute.'.$kind, 30), 60)) {
            Notification::make()->title(__('Too many at once. Wait a minute, then try again.'))->danger()->send();

            return false;
        }

        return true;
    }

    /** The saved CV, as a bubble of About you. */
    public function useSavedCv(string $id): void
    {
        $file = $this->savedCvs()->firstWhere('id', $id);
        if (! self::canChange() || ! $file instanceof AssistLibraryFile) {
            return;
        }
        $this->run(fn () => app(AssistPrepWork::class)->addSaved($this->prep(), 'cv', $file));
    }

    /** "Save this CV for next time?": Save. The file attached is kept with its words, never read again. */
    public function saveCv(): void
    {
        $item = $this->item((string) $this->cvOffer);
        if (! self::canChange() || ! $this->prepV2() || ! $item instanceof AssistPrepItem || $item->status !== 'ready') {
            return;
        }
        if ($this->run(fn () => app(AssistPrepWork::class)->saveItemAsCv($item))) {
            $this->cvOffer = null;
            Notification::make()->title(__('Saved for next time'))->success()->send();
        }
    }

    /** "Save this CV for next time?": Not now. */
    public function notNowCv(): void
    {
        $this->cvOffer = null;
    }

    public function editItemAction(): Action
    {
        return Action::make('editItem')->label(__('Edit'))
            ->modalHeading(__('Edit this message'))->modalWidth('2xl')
            ->fillForm(fn (array $arguments): array => ['text' => $this->item((string) ($arguments['item'] ?? ''))?->text])
            ->schema([Textarea::make('text')->hiddenLabel()->required()->rows(8)->maxLength((int) config('assist_prep.item_chars', 20000))])
            ->modalSubmitActionLabel(__('Save'))
            ->action(function (array $data, array $arguments): void {
                $item = $this->item((string) ($arguments['item'] ?? ''));
                if (self::canChange() && $item instanceof AssistPrepItem && in_array($item->kind, ['text', 'voice'], true) && trim((string) $data['text']) !== '') {
                    $this->run(fn () => app(AssistPrepWork::class)->updateItem($item, ['text' => (string) $data['text']]));
                }
            });
    }

    public function deleteItemAction(): Action
    {
        return Action::make('deleteItem')->label(__('Delete'))->color('danger')
            ->requiresConfirmation()->modalHeading(__('Delete this message?'))
            ->modalDescription(__('It goes now, with its file. Press Get ready again to leave it out of the preparation.'))
            ->modalSubmitActionLabel(__('Delete'))
            ->action(function (array $arguments): void {
                $item = $this->item((string) ($arguments['item'] ?? ''));
                if (self::canChange() && $item instanceof AssistPrepItem) {
                    app(AssistPrepWork::class)->deleteItem($item);
                }
            });
    }

    // ---- Get ready -------------------------------------------------------------------------------------------------

    /** Get ready: the name first (it is part of what is prepared), then the tier the plan allows, on the prep queue. */
    public function getReady(): void
    {
        if (! self::canChange()) {
            return;
        }
        $prep = $this->prep();
        $name = trim(mb_substr($this->myName, 0, 100));
        if ($name !== trim((string) $prep->my_name)) {
            $prep->my_name = $name === '' ? null : $name;
            $prep->save();
        }
        $tier = array_key_exists($this->tier, self::TIERS) ? $this->tier : null;
        if (! $this->withinMinute('build')) {
            return;
        }
        $this->run(fn () => app(AssistPrepWork::class)->prepare($prep->refresh(), $tier));
    }

    /** "Something wrong? Tell me". */
    public function correct(): void
    {
        $text = trim(mb_substr($this->correction, 0, 2000));
        if (! self::canChange() || $text === '' || ! $this->withinMinute('build')) {
            return;
        }
        if ($this->run(fn () => app(AssistPrepWork::class)->correct($this->prep(), $text))) {
            $this->correction = '';
        }
    }

    /** The opening's Edit: its words in a field, to change and save. */
    public function editOpening(): void
    {
        $opening = $this->prep()->prep_result['opening'] ?? null;
        if (! self::canChange() || ! $this->prepV2() || ! is_string($opening)) {
            return;
        }
        $this->openingDraft = trim($opening);
        $this->editingOpening = true;
    }

    public function cancelOpening(): void
    {
        $this->editingOpening = false;
        $this->openingDraft = '';
    }

    /** The opening's Save: the words as written, through a correction (one of the prep's), as on the desktop. */
    public function saveOpening(): void
    {
        $draft = trim(mb_substr($this->openingDraft, 0, 2000 - mb_strlen(self::OPENING_AS_WRITTEN)));
        if (! self::canChange() || ! $this->prepV2() || $draft === '' || ! $this->withinMinute('build')) {
            return;
        }
        if ($this->run(fn () => app(AssistPrepWork::class)->correct($this->prep(), self::OPENING_AS_WRITTEN.$draft))) {
            $this->cancelOpening();
        }
    }

    /** The opening's Shorter: a correction asking for a shorter one. */
    public function shorterOpening(): void
    {
        if (! self::canChange() || ! $this->prepV2() || ! $this->withinMinute('build')) {
            return;
        }
        $this->run(fn () => app(AssistPrepWork::class)->correct($this->prep(), self::OPENING_SHORTER));
    }

    /** A quick question's answer, as a bubble of the notes box (Get ready again uses it). */
    public function answerQuick(int $index): void
    {
        $question = $this->prep()->prep_result['missing_info'][$index]['question'] ?? null;
        $answer = trim((string) ($this->quick[$index] ?? ''));
        if (! self::canChange() || ! is_string($question) || $answer === '') {
            return;
        }
        $section = self::NOTES[AssistPrepBuild::meeting($this->prep())];
        if ($this->run(fn () => app(AssistPrepWork::class)->addText($this->prep(), $section, $question."\n".$answer))) {
            unset($this->quick[$index]);
        }
    }

    public function editAnswerAction(): Action
    {
        return Action::make('editAnswer')->label(__('Edit'))
            ->modalHeading(__('Say it your way'))->modalDescription(__('Your words are kept as they are, also when you press Get ready again.'))->modalWidth('2xl')
            ->fillForm(fn (array $arguments): array => ['text' => $this->prep()->prep_result['questions'][(int) ($arguments['index'] ?? -1)]['answer'] ?? ''])
            ->schema([Textarea::make('text')->hiddenLabel()->required()->rows(6)->maxLength(900)])
            ->modalSubmitActionLabel(__('Save'))
            ->action(function (array $data, array $arguments): void {
                if (self::canChange() && trim((string) $data['text']) !== '') {
                    $this->run(fn () => app(AssistPrepWork::class)->editAnswer($this->prep(), (int) ($arguments['index'] ?? -1), (string) $data['text']));
                }
            });
    }

    /** "Use again for the next round": a new prep with these messages' words, opened at once. */
    public function useAgain(): void
    {
        if (! self::canChange()) {
            return;
        }
        $copy = app(AssistPrepWork::class)->copy($this->prep());
        Notification::make()->title(__('A copy for the next round is ready'))->body(__('Add what changed, then press Get ready.'))->success()->send();
        $this->redirect(self::getUrl(['prep' => $copy->id]));
    }

    // ---- What the page shows ---------------------------------------------------------------------------------------

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $prep = $this->prep()->load('items');
        $meeting = AssistPrepBuild::meeting($prep);
        /** @var Collection<string, Collection<int, AssistPrepItem>> $bySection */
        $bySection = $prep->items->groupBy('section');
        $boxes = [];
        foreach (self::BOXES[$meeting] as $section => [$heading, $hint]) {
            $boxes[$section] = ['heading' => __($heading), 'hint' => __($hint), 'items' => $bySection->get($section, collect())];
        }
        // Bubbles the apps put in another section of this kind of call, or the quick answers: shown, never lost.
        foreach (array_diff(AssistPrepItem::SECTIONS, array_keys($boxes)) as $section) {
            if ($bySection->has($section)) {
                $boxes[$section] = ['heading' => __(self::NOTES_HEADING), 'hint' => __('Anything else that helps.'), 'items' => $bySection->get($section)];
            }
        }
        $limits = $this->limits();
        $state = $prep->prepState();
        $result = is_array($prep->prep_result) && $state !== 'building' && $state !== 'none' ? $prep->prep_result : null;

        return [
            'prep' => $prep,
            'meeting' => $meeting,
            'boxes' => $boxes,
            'limits' => $limits,
            'files' => $prep->items->where('kind', 'file')->count(),
            'reading' => $prep->items->contains('status', 'reading'),
            'hasWords' => $prep->items->contains('status', 'ready'),
            'state' => $state,
            'result' => $result,
            'failure' => $state === 'failed' ? self::problem((string) $prep->prep_error) : null,
            'tiers' => array_intersect_key(array_map(fn (string $t): string => __($t), self::TIERS), array_flip($limits['tiers'])),
            'correctionsLeft' => max(0, $limits['corrections'] - $prep->corrections_used),
            // A saved CV that is a file already in About you (just kept from here) is not offered again.
            'savedCvs' => $meeting === 'interview' && ! $prep->items->contains('kind', 'saved_cv')
                ? $this->savedCvs()->reject(fn (AssistLibraryFile $cv): bool => $prep->items->contains(
                    fn (AssistPrepItem $i): bool => $i->kind === 'file' && $i->section === 'cv' && $i->name === $cv->name && $i->size_bytes === $cv->size_bytes))->values()
                : collect(),
            'canChange' => self::canChange(),
            'prepV2' => $this->prepV2(),
            // Voice notes and spoken answers (ca_prep_v2, and the server can hear them now): the prep's used of its limit.
            'voice' => $this->voiceOn() ? ['used' => $prep->voice_notes_added, 'limit' => $limits['voice_notes'], 'seconds' => $limits['voice_seconds'],
                'full' => $prep->voice_notes_added >= $limits['voice_notes'] && ! app(AssistPlans::class)->hasNoLimit(self::personId()),
                'spoken' => ! $this->speakingOff] : null,
            'offeredCv' => $this->offeredCv($prep),
        ];
    }

    /**
     * What a code of the server says, in the console's language (the server sends codes, never sentences).
     *
     * @param  array<string, mixed>  $extra  the error's `limit` and `value`
     */
    public static function problem(string $code, array $extra = []): string
    {
        $value = (int) ($extra['value'] ?? 0);

        return match ($code) {
            'limit_reached' => match ($extra['limit'] ?? null) {
                'files' => __('Your plan takes :n files in one prep.', ['n' => $value]),
                'files_per_box' => __('One box takes :n files.', ['n' => $value]),
                'pages' => __('This PDF is longer than your plan reads: :n pages.', ['n' => $value]),
                'saved_cvs' => __('Your plan keeps :n saved CVs.', ['n' => $value]),
                'voice_notes' => trans_choice('This prep takes :count voice note.|This prep takes :count voice notes.', $value, ['count' => $value]),
                'voice_notes_month' => trans_choice('You\'ve used this month\'s :count voice note.|You\'ve used this month\'s :count voice notes.', $value, ['count' => $value]),
                default => __('You have reached a limit of your plan.'),
            },
            'file_too_large' => $value > 0 ? __('This file is too large. The most is :size.', ['size' => $value.' MB']) : __('This file is too large.'),
            'file_type_not_supported' => __('Add a PDF, Word, text file or a photo.'),
            'file_unreadable' => __('This file could not be read.'),
            'pdf_pages_unknown' => __('This PDF could not be read. It may be locked.'),
            'pdf_not_set_up' => __('PDFs can’t be read here yet. Try a Word or text file.'),
            'photo_too_large' => __('This picture is too large.'),
            'voice_too_long' => $value > 0 ? __('Voice notes can be up to :time.', ['time' => self::clock($value)]) : __('This voice note is too long.'),
            'voice_unreadable', 'voice_type_not_supported' => __('I couldn\'t hear this voice note. Try again.'),
            'budget_exceeded' => __('This month\'s minutes are used.'),
            'budget_exhausted' => ($extra['reason'] ?? null) === AiPause::REASON ? __(AiPause::GET_READY) : __('This month’s preparing is used up. It starts again next month.'),
            AiOff::CODE => __(AiRest::GET_READY),
            'prep_busy' => __('Wait a moment: your other prep or files are still being read.'),
            'prep_building' => __('Get ready is still working on this prep.'),
            'prep_not_ready' => __('Press Get ready first.'),
            'corrections_used' => __('Press Get ready again.'),
            'feature_not_in_plan' => __('This choice is not in your plan.'),
            'storage_full' => __('Your storage is full. Delete something to make room.'),
            'prep_not_set_up' => __('Get ready isn’t set up on the server yet.'),
            'voice_not_set_up' => __('Voice notes are not set up on the server yet.'),
            default => __('Get ready could not finish. Try again.'),
        };
    }

    /** Runs a change; a refusal (a code) becomes a notice in the console's language. Whether it went through. */
    private function run(Closure $change): bool
    {
        try {
            $change();

            return true;
        } catch (ApiError $e) {
            Notification::make()->title(self::problem($e->apiCode(), $e->extra()))->danger()->send();

            return false;
        }
    }

    /** Whether [$section] is a box of this prep's kind of call, or its notes. */
    private function isBox(string $section): bool
    {
        $meeting = AssistPrepBuild::meeting($this->prep());

        return array_key_exists($section, self::BOXES[$meeting]) || $section === self::NOTES[$meeting];
    }

    /** @return array{files: int, pages: int, voice_notes: int, saved_cvs: int, voice_notes_month: int, corrections: int, file_mb: int, photo_mb: int, voice_seconds: int, item_chars: int, tiers: list<string>, default_tier: string} */
    private function limits(): array
    {
        return app(PrepLimits::class)->for((int) CurrentWorkspace::id(), self::personId());
    }

    /** Whether Get ready's new result is on for the person here (ca_prep_v2, as the desktop reads it). */
    private function prepV2(): bool
    {
        $person = auth()->user();

        return $person instanceof User && app(InterfaceFlags::class)->active(self::PREP_V2, $person, (int) CurrentWorkspace::id());
    }

    /** Whether the person keeps a saved CV (read or not): then no CV is offered to be kept. */
    private function hasSavedCv(): bool
    {
        return AssistLibraryFile::query()->withoutGlobalScope(WorkspaceScope::class)->where('user_id', self::personId())->exists();
    }

    /**
     * The CV file offered to be kept, once it is read: while it is read the offer waits; a file that could not be read,
     * or was deleted, or a CV saved meanwhile (in an app) ends it.
     */
    private function offeredCv(AssistPrep $prep): ?AssistPrepItem
    {
        if ($this->cvOffer === null || ! self::canChange() || ! $this->prepV2()) {
            return null;
        }
        $item = $prep->items->firstWhere('id', $this->cvOffer);
        if (! $item instanceof AssistPrepItem || $item->status === 'failed' || $this->hasSavedCv()) {
            $this->cvOffer = null;

            return null;
        }

        return $item->status === 'ready' ? $item : null;
    }

    /** @return Collection<int, AssistLibraryFile> the person's saved CVs that were read */
    private function savedCvs(): Collection
    {
        return AssistLibraryFile::query()->withoutGlobalScope(WorkspaceScope::class)->where('user_id', self::personId())->where('status', 'ready')->orderByDesc('created_at')->get();
    }

    private function item(string $id): ?AssistPrepItem
    {
        $item = AssistPrepItem::query()->withoutGlobalScope(WorkspaceScope::class)->where('assist_prep_id', $this->prepId)->find($id);

        return $item instanceof AssistPrepItem ? $item : null;
    }

    public function prep(): AssistPrep
    {
        return $this->own($this->prepId);
    }

    private function own(string $id): AssistPrep
    {
        $prep = AssistPrep::query()->where('workspace_id', CurrentWorkspace::id())->where('user_id', self::personId())->find($id);
        if (! $prep instanceof AssistPrep) {
            throw new NotFoundHttpException;
        }

        return $prep;
    }
}

<?php

declare(strict_types=1);

namespace App\Filament\Resources\CaptureSessions\Pages;

use App\Enums\SessionStatus;
use App\Enums\SttProviderKey;
use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Exceptions\ApiError;
use App\Filament\Admin\Pages\ApiCredentials;
use App\Filament\Admin\Pages\Settings;
use App\Filament\Concerns\ImprovesTranscript;
use App\Filament\Infolists\TranscriptPlayerEntry;
use App\Filament\Pages\Madad\OnTheScreen;
use App\Filament\Resources\CaptureSessions\CaptureSessionResource;
use App\Filament\Resources\CaptureSessions\Tables\CaptureSessionsTable;
use App\Filament\Resources\Clients\ClientResource;
use App\Filament\Support\ConfirmItsYou;
use App\Filament\Support\ConsoleDates;
use App\Filament\Support\ConsoleV2;
use App\Filament\Support\Notice as Notification;
use App\Filament\Support\OnTheWay;
use App\Filament\Support\PlanLock;
use App\Filament\Support\ProjectArchive;
use App\Filament\Support\RecordingProgress;
use App\Filament\Support\RecordingRow;
use App\Filament\Support\Refusal;
use App\Filament\Support\SendsToWhatsApp;
use App\Filament\Support\SharingActions;
use App\Filament\Support\Shell;
use App\Filament\Support\StopsSharing;
use App\Filament\Support\V2CopyForAi;
use App\Filament\Support\V2Glyph;
use App\Filament\Support\V2RecordingRow;
use App\Filament\Support\WhatsAppActions;
use App\Http\Controllers\AdminMediaController;
use App\Http\Controllers\Api\VocabularyController;
use App\Jobs\MakeCallNotesJob;
use App\Models\CallNote;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\Screen;
use App\Models\SessionOpen;
use App\Models\Transcript;
use App\Models\User;
use App\Services\Accuracy\AccuracyLab;
use App\Services\Accuracy\EnginePick;
use App\Services\Accuracy\ReferenceText;
use App\Services\ClientAi\ClientWorkspace;
use App\Services\EngineComparison;
use App\Services\EngineWait;
use App\Services\FinalTranscriptCoordinator;
use App\Services\Library\ReadyNotices;
use App\Services\LibraryOrganiser;
use App\Services\Madad\Checking\CheckPage;
use App\Services\Madad\Checking\CheckWords;
use App\Services\Madad\PageSwitch;
use App\Services\Madad\RememberedNames;
use App\Services\RetentionPolicy;
use App\Services\Retranscriber;
use App\Services\Screens\ScreenStore;
use App\Services\SettingsRepository;
use App\Services\Sharing\WhatsAppMessage;
use App\Services\TextReplacements;
use App\Services\TranscribeLater;
use App\Services\TranscriptDiff;
use App\Services\TranscriptEditor;
use App\Services\Views\TranscriptViews;
use App\Services\VoiceNames;
use App\Services\Workspaces\ChangeSwitch;
use App\Services\Workspaces\ConsoleAccess;
use App\Services\Workspaces\CurrentWorkspace;
use App\Services\Workspaces\PlanLimits;
use App\Stt\ChannelLanguage;
use App\Stt\KeytermPolicy;
use App\Stt\LanguageChoice;
use App\Stt\LanguageRouter;
use App\Stt\ScriptCheck;
use App\Support\Limits;
use App\Support\NumberWords;
use App\Support\PlaceNames;
use App\Support\Translation\IsolatingTranslator;
use App\Support\UnsureMarkers;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View as ViewComponent;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Js;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use RuntimeException;

class ViewCaptureSession extends ViewRecord
{
    use ImprovesTranscript;
    use SendsToWhatsApp;
    use StopsSharing;

    protected static string $resource = CaptureSessionResource::class;

    /** Transcript files offered under Download, in this order; PDF is the print page the browser saves as PDF. */
    public const DOWNLOAD_FORMATS = [
        'txt' => 'Text (.txt)',
        'docx' => 'Word (.docx)',
        'html' => 'PDF (print)',
        'srt' => 'Subtitles (.srt)',
        'json' => 'JSON (.json)',
        'md' => 'Markdown (.md)',
        'vtt' => 'Web subtitles (.vtt)',
    ];

    /** The Show as views are being made on the queue: the page polls until they are, then hands them to the player. */
    public bool $viewsMaking = false;

    /**
     * Since v1.5 (Phase 1C): the slim bar while the view the page opens in is made ("Converting to Roman Urdu… 60%"
     * since U19, from the moment the transcript is there); it stays (as "Roman Urdu is ready") once the view is in, so
     * the transcript below never moves. Since U19 also "Couldn't convert to Roman Urdu" with Try again (`failed`).
     *
     * @var array{label: string, percent: int, failed?: bool}|null
     */
    public ?array $viewsBar = null;

    /**
     * Since U9b part 2: Previous / Next recording, worked out once when the page opens (and again when Pin moves this
     * one), not on every poll of the page.
     *
     * @var array{previous: string|null, next: string|null}
     */
    #[Locked]
    public array $v2Neighbours = ['previous' => null, 'next' => null];

    /** The version of the text that the player on this page shows ([playerState]); null while there is none, and on a page that was open before 2.4.1. */
    #[Locked]
    public ?string $shownVersion = null;

    /** Opening the page counts as opening the recording (the apps stop showing it as new for this user). */
    public function mount(int|string $record): void
    {
        parent::mount($record);
        $user = auth()->user();
        if ($user !== null) {
            SessionOpen::mark((string) $this->getRecord()->getKey(), (int) $user->getAuthIdentifier());
        }
        $final = $this->session()->finalTranscript;
        $this->shownVersion = ($final?->segments ? $final : $this->session()->liveTranscript ?? $final)?->id; // as the player chooses it
        $transcript = $this->editableTranscript();
        $this->viewsMaking = $transcript !== null && app(TranscriptViews::class)->state($transcript)['status'] === 'making';
        $this->viewsBar = RecordingProgress::pageBar($this->session());
        // Send to WhatsApp sends the view being read: the one the player opens in, until it says otherwise.
        $this->readingView = WhatsAppMessage::defaultView($this->session()) ?? 'original';
        if (ConsoleV2::library()) {
            $this->v2Neighbours = $this->v2NeighbourUrls();
        }
    }

    public function getTitle(): string
    {
        return $this->session()->displayTitle();
    }

    /** The title with its Rename button; the browser tab keeps the plain title. */
    public function getHeading(): Htmlable
    {
        return new HtmlString(view('filament.library.editable-title', ['title' => $this->session()->displayTitle()])->render());
    }

    /** Under the title, as on the phone: the app and device, then the day, time, length and client. */
    public function getSubheading(): Htmlable
    {
        $session = $this->session();
        // Since v2.0 (ui_v2.library): the source, who it was with, when, and one status, as the apps' header.
        if (ConsoleV2::library()) {
            return new HtmlString(view('filament.v2.recording-meta', ['row' => V2RecordingRow::for($session), 'session' => $session])->render());
        }
        $at = $session->started_at->copy()->setTimezone(app(SettingsRepository::class)->consoleTimezone());

        return new HtmlString(view('filament.recording.subheading', [
            'row' => RecordingRow::for($session),
            'when' => implode(' · ', array_filter([ConsoleDates::day($at, 'en'), $at->format(Shell::timeFormat()), CaptureSessionsTable::duration($session->duration_ms), $session->client?->name])),
        ])->render());
    }

    /**
     * Live status above the transcript, only while the recording is uploading or being transcribed; a quiet poll
     * while call notes are written or Show as views made.
     */
    public function content(Schema $schema): Schema
    {
        if ($this->hasCombinedRelationManagerTabsWithContent()) {
            return parent::content($schema);
        }

        return $schema->components([
            // Since the new Library its steps in the computer app's language, one place for all of them.
            ConsoleV2::library() ? ViewComponent::make('filament.v2.recording-steps')->visible(fn (): bool => $this->showsSteps())->viewData(fn (): array => $this->steps())
                : ViewComponent::make('filament.library.live-status')
                    ->visible(fn (): bool => CaptureSessionsTable::isPending($this->session()))
                    ->viewData(fn (): array => ['interval' => CaptureSessionsTable::LIVE_POLL, 'message' => $this->liveMessage(), 'progress' => RecordingProgress::for($this->session()),
                        'notify' => ['asked' => $this->notifyAsked()]]),
            ViewComponent::make('filament.recording.work-poll')
                // The steps of the new page ask by themselves.
                ->visible(fn (): bool => ! $this->showsSteps() && ! CaptureSessionsTable::isPending($this->session()) && ($this->hasWorkInProgress() || $this->viewsBar !== null))
                ->viewData(fn (): array => ['interval' => CaptureSessionsTable::LIVE_POLL, 'bar' => $this->viewsBar]),
            $this->getInfolistContentComponent(),
            $this->getRelationManagersContentComponent(),
        ]);
    }

    /**
     * The live-status poll. Livewire re-renders the page with the new status; the player is not re-rendered, so it is
     * sent the transcript once nothing is pending any more (the poll then stops with the status line).
     */
    public function refreshLiveStatus(): void
    {
        $session = $this->session()->refresh();
        if (CaptureSessionsTable::isPending($session)) {
            return;
        }
        // The transcript is readable at once; the view it opens in may still be being made (then the bar shows).
        $transcript = $this->editableTranscript();
        $this->viewsMaking = $transcript !== null && app(TranscriptViews::class)->state($transcript)['status'] === 'making';
        $this->viewsBar = RecordingProgress::pageBar($session);
        $this->pushPlayer();
        match ($session->finalTranscript?->status) {
            TranscriptStatus::Completed => Notification::make()->title(__('The transcript is ready'))->success()->send(),
            TranscriptStatus::Failed => Notification::make()->title(__('The transcript could not be made'))->body(__('See the error on this page, then try again.'))->danger()->send(),
            default => null,
        };
    }

    /**
     * "Notify me when ready" (since v1.6, P5.4): one email when this recording's transcript is ready, or could not be
     * made, whatever the email settings say. The recording is this person's (the page only opens their own).
     */
    public function notifyWhenReady(): void
    {
        $user = auth()->user();
        if (! $user instanceof User) {
            return;
        }
        $key = 'notify-ready:'.$user->getAuthIdentifier();
        if (! Limits::take($key, 20, 60)) {
            Notification::make()->title(__('Too many requests. Try again in a minute.'))->warning()->send();

            return;
        }
        if (! CaptureSessionsTable::isPending($this->session())) {
            Notification::make()->title(__('It is ready already'))->success()->send();

            return;
        }
        if (app(ReadyNotices::class)->ask($user, $this->session())) {
            Notification::make()->title(__('You will get an email when it is ready'))->success()->send();
        }
    }

    private function showsSteps(): bool
    {
        return ConsoleV2::library() && (CaptureSessionsTable::isPending($this->session()) || $this->viewsBar !== null || $this->unfinishedUpload() !== null);
    }

    /**
     * What the steps of the new recording page say (filament.v2.recording-steps).
     *
     * @return array<string, mixed>
     */
    private function steps(): array
    {
        $session = $this->session();
        $pending = CaptureSessionsTable::isPending($session);
        $way = OnTheWay::of($session);
        $running = RecordingProgress::for($session);
        $bar = $this->viewsBar;
        // Nothing runs any more: the view the page opens in is there, or could not be made.
        $last = $bar !== null && $bar['failed'] ? 'failed' : 'done';
        $steps = array_map(function (string $key) use ($running, $way, $last, $bar): array {
            $at = collect($running['steps'] ?? [])->firstWhere('key', $key);
            $state = $at['state'] ?? ($key === RecordingProgress::IMPROVE ? $last : 'done');
            // The running one says all there is to say of it; the others only their names.
            $label = match (true) {
                $state === 'active' && $way !== null => $way['line'],
                $state === 'failed' => (string) ($bar['label'] ?? ''),
                default => RecordingProgress::stageLabel(RecordingProgress::word($key, $state)),
            };

            return ['key' => $key, 'state' => $state, 'label' => $label, 'percent' => $state === 'active' ? ($way['percent'] ?? null) : null];
        }, array_keys(RecordingProgress::WORDS));

        return ['id' => (string) $session->id, 'interval' => CaptureSessionsTable::LIVE_POLL, 'poll' => $pending ? 'refreshLiveStatus' : ($this->hasWorkInProgress() ? 'refreshWork' : null), 'way' => $way, 'steps' => $steps,
            'again' => $last === 'failed' && ! ConsoleAccess::readOnly(), 'upload' => $this->unfinishedUpload(), 'waits' => $pending ? $this->engineWaits() : null,
            'took' => $way === null ? [] : OnTheWay::took((int) $session->workspace_id, (int) $session->user_id), 'notify' => $pending ? ['asked' => $this->notifyAsked()] : null];
    }

    /**
     * An upload from a browser that is not finished: how far it is, how long nothing new came, and whether that is long
     * enough to say it stopped (the page itself finds out sooner, where this browser sent it).
     *
     * @return array{percent: int, quiet: int, stopped: bool}|null
     */
    private function unfinishedUpload(): ?array
    {
        return OnTheWay::uploadInABrowser($this->session());
    }

    private function notifyAsked(): bool
    {
        $user = auth()->user();

        return $user instanceof User && app(ReadyNotices::class)->asked($user, $this->session());
    }

    private function liveMessage(): string
    {
        $session = $this->session();
        if ($session->status === SessionStatus::Uploading) {
            return __('Uploading. This page updates by itself.');
        }

        return $this->engineWaits() ?? __('Transcribing. This page updates by itself when the transcript is ready.');
    }

    /**
     * Since v1.5 an Urdu or Auto recording waits for its engine when that one is busy or down (EngineWait): until when.
     * Since v1.8.1 (D-129) the line never says which engine, as on the desktop. Null when it waits for none.
     */
    private function engineWaits(): ?string
    {
        $session = $this->session();
        $final = $session->finalTranscript()->first();
        $retryAt = $final !== null ? EngineWait::fields($final)['retry_at'] : null;
        if ($final !== null && $retryAt !== null) {
            $zone = app(SettingsRepository::class)->consoleTimezone();
            $at = Carbon::parse($retryAt)->setTimezone($zone);

            return __('Waiting to transcribe — retrying at :time. This page updates by itself.', [
                'time' => $at->format($at->isSameDay(now()->setTimezone($zone)) ? 'g:i A' : 'M j, g:i A')]);
        }

        return null;
    }

    /**
     * Saves one edited line from the transcript player (inline editing). [$was]: the words that stood there in front of the
     * person, in the version [$shown] on their screen. Returns the player's new state, or the reason the edit was refused; with
     * `clash` nothing was saved, for other words or another version stand there by now, and they are the state that comes back.
     *
     * @return array<string, mixed>
     */
    public function saveSegment(int $index, string $text, ?string $was = null, ?string $shown = null): array
    {
        $this->assertCanChange();
        $final = $this->editableTranscript();
        if ($final === null) {
            return ['error' => __('Only a finished transcript can be edited.')];
        }
        $clash = fn (): array => $this->playerState() + ['clash' => true];
        if ($was !== null && $shown !== null && $shown !== $final->id) {
            return $clash();
        }
        $before = [$index => (string) (($final->segments ?? [])[$index]['text'] ?? '')];
        try {
            app(TranscriptEditor::class)->edit($final, [$index => $text], $this->author(), was: $was === null ? [] : [$index => $was]);
        } catch (ApiError $e) {
            // A page that sends no words was open before it knew what a clash is: it gets the reason.
            return $was !== null && in_array($e->apiCode(), ['line_changed', 'transcript_replaced'], true) ? $clash() : ['error' => $e->said()];
        }
        // For a client's recording, the words changed are offered as a rule for that client (as the apps do).
        $client = $this->session()->client;
        $learn = $client === null ? [] : TranscriptEditor::learnable($before, [$index => TranscriptEditor::cleanText($text)], TextReplacements::rules($client->replacements));
        if ($client !== null && PlaceNames::isNew()) {
            $learn = app(RememberedNames::class)->offered($client, $learn);
        }
        $learn = array_map(fn (array $rule): array => $rule + ['client_name' => $client?->name], $learn);

        // Otherwise, as the apps: the new names and numbers the edit brought in, offered for the vocabulary it can go to.
        $vocab = ConsoleV2::library() && $learn === [] && $this->vocabularyTarget() !== false
            ? TranscriptEditor::newTerms($before[$index], TranscriptEditor::cleanText($text), PlaceNames::isNew(),
                ChangeSwitch::on(ChangeSwitch::RIYALS, $this->session()->workspace_id)) : [];

        return $this->playerState() + ['learn' => $learn, 'vocab' => $vocab,
            'vocab_project' => $vocab !== [] && $this->vocabularyTarget() instanceof Client ? $this->vocabularyTarget()->name : null];
    }

    /**
     * Where the vocabulary offer after an edit adds its words: the recording's project when it is the person's own, else
     * the server's shared vocabulary for the server admin (who alone may change it), else nowhere (false).
     */
    private function vocabularyTarget(): Client|null|false
    {
        $client = $this->session()->client;
        if ($client !== null) {
            return $client->user_id === CurrentWorkspace::userId() ? $client : false;
        }

        return auth()->user()?->is_super_admin === true ? null : false;
    }

    /**
     * "Add to the vocabulary" after an edit (VocabularyOfferV2): the word goes into the project's keyterms, or the server's
     * shared ones, as POST /api/vocabulary/keyterms adds it (checked the same way, each list at most 200). A shared word
     * counts for everyone's recordings, so the page asks "Confirm it's you" first (confirmItsYouAction()).
     *
     * @return array{ok?: bool, error?: string}
     */
    public function addToVocabulary(string $term): array
    {
        $this->assertCanChange();
        $target = $this->vocabularyTarget();
        $problem = $target === false ? __('File this recording under a project first.') : KeytermPolicy::validate($term);
        if ($problem !== null) {
            return ['error' => __($problem)];
        }
        $term = KeytermPolicy::sanitize([$term])[0];
        $known = $target instanceof Client ? $target->keytermList() : app(SettingsRepository::class)->globalKeyterms();
        if (! in_array(mb_strtolower($term), array_map('mb_strtolower', $known), true)) {
            if (count($known) >= ($target instanceof Client ? VocabularyController::MAX_CLIENT_KEYTERMS : VocabularyController::MAX_GLOBAL_KEYTERMS)) {
                return ['error' => $target instanceof Client ? __('This project already has 200 keyterms. Remove one first.') : __('The vocabulary already has 200 keyterms. Remove one first.')];
            }
            if ($target === null && ! ConfirmItsYou::done()) {
                $this->mountAction('confirmItsYou', ['word' => $term]);

                return [];
            }
            $target instanceof Client ? $target->keyterms()->create(['term' => $term])
                : app(SettingsRepository::class)->set('vocabulary.keyterms', [...$known, $term]);
        }
        Notification::make()->title(match (true) {
            ! PlaceNames::isNew() => __('Added “:term” to the vocabulary', ['term' => $term]),
            $target instanceof Client => __('“:term” is remembered for :project', ['term' => $term, 'project' => $target->name]),
            default => __('“:term” is remembered', ['term' => $term]),
        })->success()->send();

        return ['ok' => true];
    }

    /**
     * "Always write X as Y for {client}?" → Yes: the rule goes first in the client's corrections, like
     * POST /api/vocabulary/replacements with a client.
     *
     * @return array{ok?: bool, error?: string}
     */
    public function learnRule(string $from, string $to): array
    {
        $this->assertCanChange();
        $client = $this->session()->client;
        if ($client === null) {
            return ['error' => __('File this recording under a project first.')];
        }
        $rule = TextReplacements::rules([['from' => $from, 'to' => $to, 'match_case' => false, 'whole_word' => true]]);
        if ($rule === []) {
            return ['error' => __('Type the words to replace and what to write instead.')];
        }
        if (NumberWords::changedBy($rule[0]['from'], $rule[0]['to'])) {
            return ['error' => __('A number, a date or a time is right in that line only, so it cannot be a rule.')];
        }
        // Madad: the name also goes to the person's own words, so the next call hears it right.
        $isFull = app(RememberedNames::class)->learn($client, $rule[0], PlaceNames::isNew() && $this->vocabularyTarget() instanceof Client) === RememberedNames::FULL;
        if (PlaceNames::isNew()) {
            $said = Notification::make()->url(ClientResource::getUrl('edit', ['record' => $client]));
            ($isFull ? $said->title(__('“:to” is written from now on. The word list of :project is full, so a live call may still get it wrong.', ['to' => $rule[0]['to'], 'project' => $client->name]))->warning()
                : $said->title(__('“:term” is remembered for :project', ['term' => $rule[0]['to'], 'project' => $client->name]))->success())->send();

            return ['ok' => true];
        }
        // The project's corrections are in its settings.
        Notification::make()->title(__('“:from” is now written “:to” for :name', ['from' => $rule[0]['from'], 'to' => $rule[0]['to'], 'name' => $client->name]))
            ->url(ClientResource::getUrl('edit', ['record' => $client]))->success()->send();

        return ['ok' => true];
    }

    /**
     * Accept (the words change in that line, as an edit) or dismiss a suggested fix of the version [$shown] on the person's
     * screen; returns the player's new state. Each version counts its own fixes: when the recording has another one by now,
     * nothing is decided, and that one comes back with the reason.
     *
     * @return array<string, mixed>
     */
    public function decideFix(int $suggestion, bool $accept, ?string $shown = null): array
    {
        $this->assertCanChange();
        $final = $this->editableTranscript();
        if ($final === null) {
            return ['error' => __('Only a finished transcript can be changed.')];
        }
        if ($shown !== null && $shown !== $final->id) {
            return $this->playerState() + ['error' => __('That suggestion is no longer open.')];
        }
        try {
            app(ClientWorkspace::class)->decideFix($final, $suggestion, $accept, $this->author());
        } catch (ApiError $e) {
            // One that is no longer open goes from the page too, and a version that was replaced meanwhile with all of its own.
            return (in_array($e->apiCode(), ['suggestion_not_found', 'transcript_replaced'], true) ? $this->playerState() : []) + ['error' => $e->said()];
        }

        return $this->playerState();
    }

    /**
     * "Who is who?" (VoiceNames): the voice [$label] of the version [$shown] on the person's screen is [$name]. Without a label they
     * cannot say who the others are, and are not asked about this version again. Returns the player's new state, with the reason when
     * the recording has another version by now.
     *
     * @return array<string, mixed>
     */
    public function nameVoice(?string $label, ?string $name, string $shown): array
    {
        $this->assertCanChange();
        $open = $label === null ? VoiceNames::question($this->session()->refresh(), $this->editableTranscript())['voices'] ?? [] : [['label' => $label]];
        try {
            app(TranscriptEditor::class)->renameSpeakers($this->session(), array_fill_keys(array_column($open, 'label'), $name), version: $shown, isAnswer: true);
        } catch (ApiError $e) {
            return $this->playerState() + ['error' => $e->said()];
        }

        return $this->playerState();
    }

    /**
     * Show as: makes the views (on the queue) when one is chosen that is not made yet; the page then polls until it is.
     *
     * @return array<string, mixed>|null the views' new state for the player
     */
    public function makeViews(): ?array
    {
        $this->assertCanChange();
        $transcript = $this->editableTranscript();
        if ($transcript === null) {
            return null;
        }
        // Since v1.6.2 a view not in the plan opens the upgrade sheet; nothing is made (the server refuses it as well).
        if (! TranscriptViews::entitled($transcript) && app(TranscriptViews::class)->state($transcript)['status'] !== 'ready') {
            $this->mountAction('upgradeViews');

            return TranscriptPlayerEntry::views(app(TranscriptViews::class)->state($transcript));
        }
        try {
            $state = app(TranscriptViews::class)->request($transcript);
        } catch (RuntimeException $e) {
            Refusal::notice($e)->send();
            $state = app(TranscriptViews::class)->state($transcript);
        }
        $this->viewsMaking = $state['status'] === 'making';

        return TranscriptPlayerEntry::views($state);
    }

    /** The poll while views are being made or call notes written: hands the player the views once they are ready. */
    public function refreshWork(): void
    {
        $transcript = $this->editableTranscript()?->refresh();
        if ($this->viewsMaking && ($transcript === null || app(TranscriptViews::class)->state($transcript)['status'] !== 'making')) {
            $this->viewsMaking = false;
            if ($this->viewsBar !== null) {
                $view = $transcript !== null ? app(TranscriptViews::class)->state($transcript) : null;
                // Ready: the bar says so in its place; failed (or went quiet): "Couldn't convert … · Try again".
                $this->viewsBar = $view !== null && $view['status'] === 'ready'
                    ? ['label' => __(':view is ready', ['view' => __(TranscriptViews::VIEWS[$view['default']] ?? 'The view')]), 'percent' => 100, 'failed' => false]
                    : RecordingProgress::pageBar($this->session()->refresh());
            }
            $this->pushPlayer();
        } elseif ($this->viewsMaking) {
            $this->viewsBar = RecordingProgress::pageBar($this->session()->refresh()) ?? $this->viewsBar;
        }
    }

    /** Since U19: Try again beside "Couldn't convert to Roman Urdu": the view the page opens in is made again. */
    public function retryViews(): void
    {
        $this->assertCanChange();
        $transcript = $this->editableTranscript();
        if ($transcript === null) {
            return;
        }
        try {
            app(TranscriptViews::class)->request($transcript);
        } catch (RuntimeException $e) {
            Refusal::notice($e)->send();

            return;
        }
        $this->viewsMaking = app(TranscriptViews::class)->state($transcript->refresh())['status'] === 'making';
        $this->viewsBar = RecordingProgress::pageBar($this->session()->refresh());
        $this->pushPlayer();
    }

    /** The upgrade sheet for the Show as views (since v1.6.2), from the player's Roman Urdu · اردو · English. */
    public function upgradeViewsAction(): Action
    {
        return PlanLock::sheet('upgradeViews', 'views', __('Show as…'));
    }

    /** The upgrade sheet for AI notes (since v1.6.2), from Write notes when the plan leaves them out. */
    public function upgradeAiNotesAction(): Action
    {
        return PlanLock::sheet('upgradeAiNotes', 'ai_notes', __('AI notes'));
    }

    /** "Write notes" in English or Roman Urdu: like POST /api/sessions/{id}/notes, done on the queue. */
    public function writeNotes(string $language = 'en'): void
    {
        $this->assertCanChange();
        $session = $this->session();
        // Since v1.6.2 without AI notes in the plan the button opens the upgrade sheet (the server refuses the notes too).
        if (! app(PlanLimits::class)->allows($session->workspace_id, 'ai_notes', $session->user_id)) {
            $this->mountAction('upgradeAiNotes');

            return;
        }
        $project = app(ClientWorkspace::class)->projectOf($session);
        if ($project === null) {
            Notification::make()->title(__('File this recording under a project first.'))->warning()->send();

            return;
        }
        try {
            app(ClientWorkspace::class)->assertCanWriteNotes($session->workspace_id);
        } catch (ApiError $e) {
            Refusal::notice($e)->warning()->send();

            return;
        }
        CallNote::query()->updateOrCreate(['capture_session_id' => $session->id], [
            'workspace_id' => $session->workspace_id,
            'client_id' => $project->id,
            'status' => 'pending',
            'error' => null,
            'language' => in_array($language, ['en', 'roman_urdu'], true) ? $language : 'en',
        ]);
        MakeCallNotesJob::dispatch($session->id);
    }

    protected function callNote(): ?CallNote
    {
        $note = CallNote::query()->where('capture_session_id', $this->session()->id)->first();

        return $note instanceof CallNote ? $note : null;
    }

    /** Something on the page is still being made: the call notes, or the Show as views. */
    public function hasWorkInProgress(): bool
    {
        return $this->viewsMaking || $this->callNote()?->status === 'pending';
    }

    public function togglePin(): void
    {
        $this->assertCanChange();
        $session = app(LibraryOrganiser::class)->update($this->session(), ['pinned' => ! $this->session()->pinned]);
        Notification::make()->title($session->pinned ? __('Pinned to the top of the Library') : __('Unpinned'))
            ->url($session->pinned ? CaptureSessionResource::getUrl('index', ['tab' => 'pinned']) : null)->success()->send();
        // Pinned or not, it has other neighbours in the Library's order.
        if (ConsoleV2::library()) {
            $this->v2Neighbours = $this->v2NeighbourUrls();
        }
    }

    /**
     * Mark as important (U9, parity plan 4): the star the Library row and the apps show, set through the same update as
     * PATCH /api/sessions/{id}; Not important, with the star slashed, when it is already important (PIN-01: the words
     * and the glyph of what a press does, as the apps').
     */
    private function importantAction(): Action
    {
        return Action::make('important')
            ->label(fn (): string => $this->session()->important ? __('Not important') : __('Mark as important'))
            ->icon(fn (): HtmlString => V2Glyph::html($this->session()->important ? 'star-off' : 'star'))
            ->action(function (): void {
                $this->assertCanChange();
                $session = app(LibraryOrganiser::class)->update($this->session(), ['important' => ! $this->session()->important]);
                Notification::make()->title($session->important ? __('Marked important') : __('No longer important'))->success()->send();
            });
    }

    /** Mark as unread, or Mark as read once it is, as the apps' ⇧⌘U on an open recording: only the person's own open changes. */
    private function unreadAction(): Action
    {
        $opened = fn (): bool => SessionOpen::query()->where('capture_session_id', (string) $this->session()->getKey())->where('user_id', (int) auth()->id())->exists();

        return Action::make('unread')
            ->label(fn (): string => $opened() ? __('Mark as unread') : __('Mark as read'))
            ->icon(fn (): Heroicon => $opened() ? Heroicon::OutlinedEnvelope : Heroicon::OutlinedEnvelopeOpen)
            ->action(function () use ($opened): void {
                $id = (string) $this->session()->getKey();
                $unread = $opened();
                $unread ? SessionOpen::unmark($id, (int) auth()->id()) : SessionOpen::mark($id, (int) auth()->id());
                Notification::make()->title($unread ? __('Marked as unread') : __('Marked as read'))->success()->send();
            });
    }

    /**
     * Delete, as the apps: the recording goes to Recently deleted, where it can be restored, and the new Library (where
     * Delete lands) offers Undo in its notice, as its own Delete does.
     */
    private function deleteAction(): DeleteAction
    {
        return DeleteAction::make()
            ->modalDescription(fn (): string => __('Deletes the recording and transcript on every device. You can restore it from Trash for :time.', ['time' => CaptureSession::binWords()]))
            ->successNotification(function (CaptureSession $record): Notification {
                $notice = Notification::make()->title(__('1 recording moved to Trash'))->success();
                // A recording still being made or uploaded gets no Undo: it would race its upload (the Library's rule).
                if (ConsoleV2::library() && ! in_array($record->status, [SessionStatus::Recording, SessionStatus::Uploading], true)) {
                    $token = Str::random(32);
                    Cache::put(CaptureSessionsTable::undoKey($token), [(string) $record->getKey()], now()->addMinutes(30));
                    $notice->actions([Action::make('undo')->label(__('Undo'))->button()->dispatch('el-library-undo-delete', ['token' => $token])->close()]);
                }

                return $notice;
            });
    }

    /** Restore audio on the line that stands in for the player while the audio is in the Trash; the page opens again with it. */
    public function restoreAudio(): void
    {
        $this->assertCanChange();
        $session = $this->session();
        abort_unless(Gate::allows('restore', $session), 403);
        try {
            app(RetentionPolicy::class)->restore($session);
        } catch (ApiError $e) {
            Refusal::notice($e)->warning()->send();

            return;
        }
        Notification::make()->title(__('Audio restored'))->success()->send();
        $this->redirect(static::getResource()::getUrl('view', ['record' => $session]));
    }

    public function toggleKeep(): void
    {
        $this->assertCanChange();
        $session = app(LibraryOrganiser::class)->update($this->session(), ['keep' => ! $this->session()->keep_forever]);
        Notification::make()->title($session->keep_forever ? __('Kept: never deleted automatically') : __('Will be deleted with your plan'))->success()->send();
    }

    /** The Project chip: file the recording under a project (or none), as the apps' Organise does. */
    public function fileUnderAction(): Action
    {
        return Action::make('fileUnder')
            ->label(__('Project'))
            ->modalHeading(__('File under a project'))
            ->modalWidth('md')
            ->fillForm(fn (): array => ['client_id' => $this->session()->client_id])
            ->schema([
                Select::make('client_id')->label(__('Project'))->placeholder(__('No project'))
                    // No archived project (UX-09) but the one it is in now, last and marked Archived.
                    ->options(fn (): array => ProjectArchive::fileUnderOptions((int) $this->session()->workspace_id, $this->session()->user_id,
                        $this->session()->client_id !== null ? (string) $this->session()->client_id : null)),
            ])
            ->modalSubmitActionLabel(__('Save'))
            ->action(function (array $data): void {
                $session = app(LibraryOrganiser::class)->update($this->session(), ['client_id' => $data['client_id'] ?? null]);
                Notification::make()->title($session->client !== null ? __('Filed under :name', ['name' => $session->client->name]) : __('No project'))
                    ->url($session->client !== null ? ClientResource::getUrl('view', ['record' => $session->client]) : CaptureSessionResource::getUrl('index', ['folder' => 'inbox']))->success()->send();
            });
    }

    /** The Labels chip: the recording's labels, like the apps' Organise. */
    public function labelsAction(): Action
    {
        return Action::make('labels')
            ->label(__('Labels'))
            ->modalHeading(__('Labels'))
            ->modalWidth('md')
            ->fillForm(fn (): array => ['labels' => $this->session()->labelList()])
            ->schema([
                TagsInput::make('labels')->label(__('Labels'))->placeholder(__('Add a label'))
                    ->suggestions(fn (): array => array_column(app(LibraryOrganiser::class)->labels($this->session()->workspace_id), 'label'))
                    ->helperText(__('Press Enter after each label.')),
            ])
            ->modalSubmitActionLabel(__('Save'))
            ->action(function (array $data): void {
                try {
                    app(LibraryOrganiser::class)->update($this->session(), ['labels' => array_values((array) ($data['labels'] ?? []))]);
                } catch (ApiError $e) {
                    Refusal::notice($e)->send();

                    return;
                }
                Notification::make()->title(__('Labels saved'))->success()->send();
            });
    }

    /**
     * Since v1.5 members and viewers have a read-only console: they open and play their recordings here, every change
     * is made in the apps. No action mounts for them, and the page's own changes refuse.
     */
    public function mountAction(string $name, array $arguments = [], array $context = []): mixed
    {
        if (ConsoleAccess::readOnly()) {
            return null;
        }

        return parent::mountAction($name, $arguments, $context);
    }

    private function assertCanChange(): void
    {
        abort_if(ConsoleAccess::readOnly(), 403);
    }

    /**
     * "Send a summary" (AG-05): Madad prepares a page of the call and its owner goes to "What now?". Nothing is sent from here. A page
     * belongs to a person's file, so a recording without one is asked for it first.
     */
    public function sendSummaryAction(): Action
    {
        return Action::make('sendSummary')
            ->label(CheckWords::say(CheckWords::language(app()->getLocale()), 'button'))
            ->color('primary')
            ->visible(fn (): bool => config('madad.open') === true && (int) $this->session()->user_id === (int) auth()->id() && $this->session()->status === SessionStatus::Completed
                && app(PageSwitch::class)->isOn(auth()->user(), (int) $this->session()->workspace_id))
            ->modalHeading(__('File under a project'))
            ->modalWidth('md')
            ->modalHidden(fn (): bool => $this->session()->client_id !== null)
            ->schema(fn (): array => $this->session()->client_id !== null ? [] : [
                Select::make('client_id')->label(__('Project'))->required()->options(fn (): array => ProjectArchive::fileUnderOptions((int) $this->session()->workspace_id, $this->session()->user_id, null)),
            ])
            ->action(function (array $data): void {
                $session = $this->session();
                if ($session->client_id === null) {
                    $session = app(LibraryOrganiser::class)->update($session, ['client_id' => $data['client_id']])->refresh();
                }
                if (CheckPage::of($session->id, auth()->user(), (int) $session->workspace_id)?->want(app()->getLocale()) !== true) {
                    Notification::make()->title(CheckWords::say(CheckWords::language(app()->getLocale()), 'cannot_make'))->warning()->send();

                    return;
                }
                $this->redirect(route('madad.calls.page', ['session' => $session->id], false));
            });
    }

    protected function getHeaderActions(): array
    {
        if (ConsoleAccess::readOnly()) {
            return [];
        }
        // Since v2.0 (ui_v2.library): Share, Move and Delete, as the apps; everything else in More.
        if (ConsoleV2::library()) {
            return [
                $this->sendSummaryAction(),
                $this->shareAction()->label(__('Share'))->icon(null)->labeledFrom(null)->outlined(),
                // Since the parity plan (4): Copy ▾ beside Share.
                $this->copyMenu(),
                $this->fileUnderAction()->label(__('Move'))->color('gray')->outlined(),
                // As quiet as the others: what it does is asked before it is done, in red.
                $this->deleteAction()->label(__('Delete'))->icon(null)->color('gray')->outlined(),
                ActionGroup::make([
                    ActionGroup::make([
                        $this->editTextAction(),
                        $this->speakersAction(),
                        $this->mergeSpeakersAction(),
                        $this->replaceAction(),
                        $this->historyAction(),
                    ])->dropdown(false)->visible(fn (): bool => $this->editableTranscript() !== null),
                    ActionGroup::make([
                        // W-237: a menu item like the others; the classic header's Download stays a button.
                        $this->downloadAction()->grouped(),
                        $this->wrongScriptAction(),
                        $this->showAsAction(),
                        WhatsAppActions::send(fn (): CaptureSession => $this->session(), fn (): string => $this->readingView, copyForAi: true)->label(__('WhatsApp')),
                    ])->dropdown(false),
                    ActionGroup::make([
                        CaptureSessionsTable::renameAction(),
                        $this->importantAction(),
                        $this->unreadAction(),
                        SharingActions::send(fn (): CaptureSession => $this->session()),
                        SharingActions::sentTo(fn (): CaptureSession => $this->session()),
                        $this->retryAction(),
                        // RTX-01: the apps' Improve (More › Re-transcribe…), through the same TranscriptImprover as their API.
                        $this->improveAction(),
                        $this->versionsAction(),
                        $this->secondEngineAction(),
                        $this->compareAction(),
                        $this->captionsAction(),
                        $this->compareEnginesAction(),
                        $this->engineResultsAction(),
                        $this->referenceAction(),
                        $this->clearReferenceAction(),
                    ])->dropdown(false),
                ])->label(__('More'))->icon(Heroicon::OutlinedEllipsisHorizontal)->color('gray'),
            ];
        }

        return [
            $this->sendSummaryAction(),
            ActionGroup::make([
                $this->speakersAction(),
                $this->replaceAction(),
                $this->historyAction(),
            ])->label(__('Edit'))->icon(Heroicon::OutlinedPencilSquare)->button()->labeledFrom('sm')->color('gray')
                ->visible(fn (): bool => $this->editableTranscript() !== null),
            $this->downloadAction(),
            $this->wrongScriptAction(),
            $this->showAsAction(),
            $this->shareAction(),
            // Since v1.6 (P5.5): next to Share, as on the desktop.
            WhatsAppActions::send(fn (): CaptureSession => $this->session(), fn (): string => $this->readingView, copyForAi: true)
                ->label(__('WhatsApp'))->labeledFrom('sm')->button(),
            ActionGroup::make([
                CaptureSessionsTable::renameAction(),
                SharingActions::send(fn (): CaptureSession => $this->session()),
                SharingActions::sentTo(fn (): CaptureSession => $this->session()),
                $this->retryAction(),
                $this->retranscribeAsAction(),
                $this->secondEngineAction(),
                $this->compareAction(),
                $this->captionsAction(),
                $this->compareEnginesAction(),
                $this->engineResultsAction(),
                $this->referenceAction(),
                $this->clearReferenceAction(),
                $this->deleteAction(),
            ])->icon(Heroicon::OutlinedEllipsisVertical)->color('gray'),
        ];
    }

    /**
     * Edit text in the new page's More (U9b part 2, WEB-REC-015): it turns on the player's own line editing (the same as
     * its Edit text button, classic's), saved line by line through saveSegment; the player's Done editing ends it.
     */
    private function editTextAction(): Action
    {
        return Action::make('editText')->label(__('Edit text'))->icon(Heroicon::OutlinedPencil)
            ->alpineClickHandler('window.elV2EditText()');
    }

    /**
     * Previous / Next recording on the new page (U9b part 2, WEB-REC-007), at the end of the "‹ Library" line above the
     * title (filament.v2.back-link): the recordings above and below this one in the Library's default order (pinned
     * first, then newest first), among the person's own; a read-only console has them too, as they only open pages.
     * The Library keeps its filters and order in the page itself, so the recording page can't know them: it always
     * walks the default order.
     *
     * @return array{previous: string|null, next: string|null}
     */
    private function v2NeighbourUrls(): array
    {
        [$previous, $next] = $this->v2Neighbours();
        $url = fn (?string $id): ?string => $id !== null ? CaptureSessionResource::getUrl('view', ['record' => $id]) : null;

        return ['previous' => $url($previous), 'next' => $url($next)];
    }

    /** @return array{0: string|null, 1: string|null} the ids of the recordings before and after this one */
    private function v2Neighbours(): array
    {
        $session = $this->session();
        $pinned = $session->pinned ? 1 : 0;
        $at = $session->started_at;
        $id = (string) $session->getKey();
        $query = fn () => CaptureSessionResource::getEloquentQuery()->withoutEagerLoads();
        // Before it in the list: pinned while it is not, or the same and newer (the id breaks a tie, as the list's order).
        $previous = $query()->where(fn ($q) => $q->where('pinned', '>', $pinned)->orWhere(fn ($q) => $q->where('pinned', $pinned)
            ->where(fn ($q) => $q->where('started_at', '>', $at)->orWhere(fn ($q) => $q->where('started_at', $at)->where('id', '>', $id)))))
            ->orderBy('pinned')->orderBy('started_at')->orderBy('id')->value('id');
        $next = $query()->where(fn ($q) => $q->where('pinned', '<', $pinned)->orWhere(fn ($q) => $q->where('pinned', $pinned)
            ->where(fn ($q) => $q->where('started_at', '<', $at)->orWhere(fn ($q) => $q->where('started_at', $at)->where('id', '<', $id)))))
            ->orderByDesc('pinned')->orderByDesc('started_at')->orderByDesc('id')->value('id');

        return [$previous !== null ? (string) $previous : null, $next !== null ? (string) $next : null];
    }

    /**
     * Copy ▾ of the new recording page (parity plan 4): the words, who said what, with timestamps, and Copy for AI with a
     * short header (title, date, people, language). The player on the page writes the text (filament.v2.copy).
     */
    private function copyMenu(): ActionGroup
    {
        $copy = fn (string $name, string $label, string $mode): Action => Action::make($name)->label(__($label))
            ->alpineClickHandler(fn (): string => 'window.elV2Copy('.Js::from($mode).', '.Js::from($mode === 'ai' ? $this->copyHeader() : '').')');

        return ActionGroup::make([
            $copy('copyText', 'Copy text', 'text'),
            $copy('copyWithTimes', 'Copy with timestamps', 'times'),
            $copy('copyForAi', 'Copy for AI', 'ai'),
        ])->label(__('Copy'))->icon(Heroicon::OutlinedClipboardDocument)->button()->color('gray')->outlined()
            ->visible(fn (): bool => $this->session()->finalTranscript?->status === TranscriptStatus::Completed);
    }

    /**
     * Copy for AI's first lines: what the transcript is, so an AI reads it in context. The same header as the desktop
     * and phone apps and the Library's Copy for AI (V2CopyForAi): title; date, time, source, length; people; language.
     */
    private function copyHeader(): string
    {
        $session = $this->session();

        // Copy for AI is read by a machine: no isolate marks around the values, even in Urdu (B8).
        return IsolatingTranslator::strip(V2CopyForAi::header($session, V2CopyForAi::people(V2CopyForAi::lines($session, UnsureMarkers::settings()['threshold']))));
    }

    /** Download: the audio, and the transcript as a file in the chosen Show as view (unsure words keep their marks). */
    private function downloadAction(): Action
    {
        return Action::make('download')
            ->label(__('Download'))->labeledFrom('sm')
            ->icon(Heroicon::OutlinedArrowDownTray)
            ->button()
            ->color('gray')
            ->visible(fn (): bool => $this->editableTranscript() !== null || $this->session()->primaryRecording?->isReady() === true)
            ->modalHeading(__('Download'))
            ->modalWidth('lg')
            ->modalContent(fn (): View => view('filament.library.download-panel', $this->downloadOptions()))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('Close'));
    }

    /** @return array{audio: array{url: string, label: string}|null, links: array<string, list<array{label: string, url: string, print: bool}>>, pack: array<string, list<array{label: string, url: string, print: bool}>>, ai: list<array{label: string, url: string}>, screens: int, views: array<string, string>, default: string, unsure: bool} */
    private function downloadOptions(): array
    {
        $recording = $this->session()->primaryRecording;
        $transcript = $this->editableTranscript();
        $views = ['original' => __('Original')] + array_map(fn (string $label): string => __($label), array_intersect_key(TranscriptViews::VIEWS, array_flip($this->readyViews())));
        $links = [];
        $pack = [];
        foreach ($transcript !== null ? array_keys($views) : [] as $view) {
            foreach (self::DOWNLOAD_FORMATS as $format => $label) {
                $query = array_filter(['view' => $view === 'original' ? null : $view, 'print' => $format === 'html' ? 1 : null]);
                $links[$view][] = ['label' => __($label), 'print' => $format === 'html',
                    'url' => route('admin.transcripts.export', ['transcript' => $transcript->id, 'format' => $format, ...$query])];
            }
            // Meeting pack (v1.5): the transcript with its screens, a page to print or a ZIP (with the audio or without).
            $at = ['session' => $this->session()->id, 'view' => $view === 'original' ? null : $view];
            $pack[$view] = [
                ['label' => __('Meeting pack (print)'), 'print' => true, 'url' => route('admin.sessions.pack', [...$at, 'format' => 'html'])],
                ['label' => __('Meeting pack (.zip)'), 'print' => false, 'url' => route('admin.sessions.pack', [...$at, 'format' => 'zip'])],
                // Since v1.8 P4.4: the transcript with the screens' markers, to paste into an AI.
                ['label' => __('For AI (.txt)'), 'print' => false, 'url' => route('admin.sessions.pack', [...$at, 'format' => 'text'])],
            ];
            if ($recording?->isReady() === true) {
                $pack[$view][] = ['label' => __('Meeting pack with audio (.zip)'), 'print' => false, 'url' => route('admin.sessions.pack', [...$at, 'format' => 'zip', 'include_audio' => 1])];
            }
        }
        // Since 2.1 (AIX-01): For AI, with screens, the same package the apps export (the original words, always).
        $finished = $transcript !== null && $this->session()->transcripts()->where('kind', TranscriptKind::Final->value)->where('status', TranscriptStatus::Completed->value)->exists();
        $ai = $finished ? [
            ['label' => __('ZIP (.zip)'), 'url' => route('admin.sessions.ai-export', ['session' => $this->session()->id, 'format' => 'zip'])],
            ['label' => __('PDF (.pdf)'), 'url' => route('admin.sessions.ai-export', ['session' => $this->session()->id, 'format' => 'pdf'])],
        ] : [];
        // Since U19 the view being read (the player tells the page; it opens in the default view once that is made).
        $default = $this->readingView;

        return [
            'audio' => $recording?->isReady() === true ? [
                'url' => route('admin.recordings.stream', ['recording' => $recording->id, 'download' => 1]),
                'label' => __('Audio (.:extension)', ['extension' => AdminMediaController::extensionFor($recording->mime)]),
            ] : null,
            'links' => $links,
            'pack' => $pack,
            'ai' => $ai,
            'screens' => $this->session()->screens()->count(),
            'views' => $views,
            'default' => array_key_exists($default, $views) ? $default : 'original',
            'unsure' => UnsureMarkers::settings()['style'] !== 'off',
        ];
    }

    /**
     * The Show as views that are made and fresh for the transcript on this page.
     *
     * @return list<string>
     */
    private function readyViews(): array
    {
        $transcript = $this->editableTranscript();
        if ($transcript === null) {
            return [];
        }
        $state = app(TranscriptViews::class)->state($transcript);

        return $state['status'] === 'ready' ? array_values(array_filter($state['available'], fn (string $v): bool => $state[$v] !== null)) : [];
    }

    /** "Show as…": makes the Roman Urdu and English views with Claude (on the queue); the player then offers them. */
    private function showAsAction(): Action
    {
        $visible = function (): bool {
            $transcript = $this->editableTranscript();

            return $transcript !== null && TranscriptViews::available($transcript) !== []
                && ! in_array(app(TranscriptViews::class)->state($transcript)['status'], ['ready'], true);
        };
        // Since v1.6 the views are a paid feature: without it the button carries the plan's badge and opens the sheet.
        // Always with its words: the badge makes the label HTML, which Filament would write into the narrow icon
        // button's title attribute, breaking the tag (and this button has no icon to show there anyway).
        if (! PlanLock::allows('views')) {
            return PlanLock::sheet('show_as', 'views', __('Show as…'))->visible($visible);
        }

        return Action::make('show_as')->label(__('Show as…'))->labeledFrom('sm')->icon(Heroicon::OutlinedLanguage)->color('gray')
            ->visible($visible)
            ->action(function (): void {
                $transcript = $this->editableTranscript();
                if ($transcript === null) {
                    return;
                }
                try {
                    $state = app(TranscriptViews::class)->request($transcript);
                } catch (RuntimeException $e) {
                    Refusal::notice($e)->send();

                    return;
                }
                Notification::make()->title($state['status'] === 'ready' ? __('The views are ready') : __('Making the Show as views (Roman Urdu, English or Urdu). Reload the page in a minute or two.'))->success()->send();
            });
    }

    private function speakersAction(): Action
    {
        return Action::make('speakers')
            ->label(__('Rename speakers'))
            ->icon(Heroicon::OutlinedUserGroup)
            ->fillForm(function (): array {
                $names = app(TranscriptEditor::class)->speakerNames($this->session());

                return ['names' => array_map(fn (string $label): string => $names[$label] ?? '', $this->speakerLabels())];
            })
            ->schema(fn (): array => [
                ...array_map(fn (string $label, int $i): TextInput => TextInput::make("names.{$i}")
                    ->label(__('Name for “:label”', ['label' => $label]))->placeholder($label)->maxLength(TranscriptEditor::MAX_SPEAKER_CHARS),
                    $this->speakerLabels(), array_keys($this->speakerLabels())),
                Toggle::make('remember')->label(__('Remember these names for this project'))
                    ->visible(fn (): bool => $this->session()->client !== null),
            ])
            ->action(function (array $data): void {
                try {
                    $shown = $this->transcriptOnScreen();
                    $names = [];
                    foreach ($this->speakerLabels() as $i => $label) {
                        $names[$label] = $data['names'][$i] ?? null;
                    }
                    app(TranscriptEditor::class)->renameSpeakers($this->session(), $names, (bool) ($data['remember'] ?? false), $shown?->id, isAnswer: true);
                } catch (ApiError $e) {
                    $this->sayUnchanged($e);

                    return;
                }
                $this->pushPlayer();
                Notification::make()->title(__('Speaker names saved'))->success()->send();
            });
    }

    /**
     * Speaker › Merge with (the apps' speaker.mergeWith): one speaker takes the other's name, so their lines read as one
     * speaker's. The new Library's; the labels the transcript has stay as they are.
     */
    private function mergeSpeakersAction(): Action
    {
        $named = function (): array {
            $names = app(TranscriptEditor::class)->speakerNames($this->session());

            return collect($this->speakerLabels())->mapWithKeys(fn (string $label): array => [$label => $names[$label] ?? $label])->all();
        };

        return Action::make('mergeSpeakers')
            ->label(__('Merge speakers…'))
            ->modalHeading(__('Merge speakers'))
            ->icon(Heroicon::OutlinedUsers)
            ->visible(fn (): bool => $this->editableTranscript() !== null && count($this->speakerLabels()) > 1)
            ->schema(fn (): array => [
                Select::make('from')->label(__('Merge'))->options($named())->required()->live(),
                Select::make('into')->label(__('Into'))->required()
                    ->options(fn (Get $get): array => array_diff_key($named(), [(string) $get('from') => true])),
            ])
            ->modalSubmitActionLabel(__('Merge'))
            ->action(function (array $data) use ($named): void {
                $this->assertCanChange();
                try {
                    $shown = $this->transcriptOnScreen();
                    $names = $named();
                    $from = (string) ($data['from'] ?? '');
                    $into = (string) ($data['into'] ?? '');
                    if ($from === $into || ! isset($names[$from], $names[$into])) {
                        return;
                    }
                    app(TranscriptEditor::class)->renameSpeakers($this->session(), [$from => $names[$into]], version: $shown?->id);
                } catch (ApiError $e) {
                    $this->sayUnchanged($e);

                    return;
                }
                $this->pushPlayer();
                Notification::make()->title(__('Merged into :name', ['name' => $names[$into]]))->success()->send();
            });
    }

    /** A moment's Delete screen (the apps' screens.tsx), asked first: the recording and its transcript stay. */
    public function deleteScreenAction(): Action
    {
        $screen = fn (array $arguments): ?Screen => ScreenStore::ordered((string) $this->session()->getKey())
            ->whereKey((string) ($arguments['id'] ?? ''))->first();

        return Action::make('deleteScreen')->color('danger')->requiresConfirmation()
            ->visible(fn (): bool => ConsoleV2::library() && ! ConsoleAccess::readOnly())
            ->modalHeading(function (array $arguments) use ($screen): string {
                $found = $screen($arguments);

                return $found === null ? __('Delete screen') : __('Delete screen :index?', ['index' => ScreenStore::indexOf($found)]);
            })
            ->modalDescription(__('The recording and its transcript stay.'))
            ->modalSubmitActionLabel(__('Delete'))
            ->action(function (array $arguments) use ($screen): void {
                $this->assertCanChange();
                $found = $screen($arguments);
                if ($found === null) {
                    return;
                }
                $index = ScreenStore::indexOf($found);
                app(ScreenStore::class)->delete($found);
                $this->session()->touch();
                Notification::make()->title(__('Screen :index deleted', ['index' => $index]))->success()->send();
            });
    }

    private function replaceAction(): Action
    {
        return Action::make('replace')
            ->label(__('Find and replace'))
            ->icon(Heroicon::OutlinedMagnifyingGlass)
            ->schema([
                TextInput::make('find')->label(__('Find'))->required()->maxLength(200),
                TextInput::make('replace')->label(__('Replace with'))->maxLength(200),
                Checkbox::make('match_case')->label(__('Match case')),
                Checkbox::make('whole_word')->label(__('Whole words only'))->default(true),
            ])
            ->action(function (array $data, Action $action): void {
                try {
                    $final = $this->transcriptOnScreen();
                    if ($final === null) {
                        return;
                    }
                    [, $count, $left] = app(TranscriptEditor::class)->replace($final, (string) $data['find'], (string) ($data['replace'] ?? ''),
                        (bool) ($data['match_case'] ?? false), (bool) ($data['whole_word'] ?? true), $this->author());
                } catch (ApiError $e) {
                    if ($this->sayUnchanged($e)) {
                        $action->halt(); // what was typed stays there, for the version of now
                    }

                    return;
                }
                $this->pushPlayer();
                Notification::make()->title($count === 0 ? __('Nothing matched') : trans_choice('Replaced 1 time|Replaced :count times', $count, ['count' => $count]))
                    ->body($left === 0 ? null : __(TranscriptEditor::STAYS))->{$count === 0 ? 'warning' : 'success'}()->send();
            });
    }

    private function historyAction(): Action
    {
        return Action::make('history')
            ->label(__('History'))
            ->icon(Heroicon::OutlinedClock)
            ->modalHeading(__('Transcript history'))
            ->modalContent(fn (): View => view('filament.pages.transcript-history', [
                'revisions' => ($t = $this->editableTranscript()) ? app(TranscriptEditor::class)->revisions($t) : collect(),
            ]))
            ->modalSubmitActionLabel(__('Restore original'))
            ->modalSubmitAction(fn (Action $action) => $action->color('danger')
                ->visible(fn (): bool => $this->editableTranscript()?->edited_at !== null))
            ->modalCancelActionLabel(__('Close'))
            ->action(function (): void {
                try {
                    $final = $this->transcriptOnScreen();
                    if ($final !== null) {
                        app(TranscriptEditor::class)->restoreOriginal($final, $this->author());
                        $this->pushPlayer();
                        Notification::make()->title(__('The original transcript is back'))->success()->send();
                    }
                } catch (ApiError $e) {
                    $this->sayUnchanged($e);
                }
            });
    }

    /** Share (v1.5 dialog): anyone with the link, a password, or named people; downloads on or off; an expiry or none. */
    private function shareAction(): Action
    {
        return SharingActions::share(fn (): CaptureSession => $this->session(), fn (): array => $this->readyViews(),
            fn (): bool => $this->session()->primaryRecording?->isReady() === true, fn (): string => $this->readingView)
            ->visible(fn (): bool => ! $this->session()->hasNoAudio());
    }

    /**
     * Shown when the final transcript came back in the wrong script for its language (Urdu as Devanagari, for
     * example): one click sends it to the next engine for that language as a second version to compare. The server
     * picks that engine, so its name is not said (since v1.8.1, D-129).
     */
    private function wrongScriptAction(): Action
    {
        return Action::make('wrong_script')
            ->label(fn (CaptureSession $record): string => __('Wrong script detected').($this->nextEngine($record) !== null ? ' · '.__('Transcribe with the next engine') : ''))
            ->icon(Heroicon::OutlinedExclamationTriangle)
            ->color('warning')
            ->visible(fn (CaptureSession $record): bool => is_string($record->finalTranscript?->meta['script_warning'] ?? null))
            ->requiresConfirmation()
            ->modalHeading(__('Wrong script detected'))
            ->modalDescription(fn (CaptureSession $record): string => __('The transcript is mostly in :script, not in the script of :language. Send the recording to the next engine for this language and compare the two versions.', [
                'script' => __(ScriptCheck::label((string) ($record->finalTranscript?->meta['script_warning'] ?? ''))), 'language' => __(LanguageChoice::label($record->finalTranscript?->language))]))
            ->modalSubmitActionLabel(__('Transcribe again'))
            ->action(function (CaptureSession $record): void {
                $next = $this->nextEngine($record);
                if ($next === null) {
                    Notification::make()->title(__('No other engine for this language has a key. Add one on API Credentials.'))
                        ->url(ApiCredentials::canAccess() ? ApiCredentials::getUrl(panel: 'admin') : null)->warning()->send();

                    return;
                }
                try {
                    app(Retranscriber::class)->start($record, $next, $record->finalTranscript?->language);
                } catch (RuntimeException $e) {
                    Refusal::notice($e)->send();

                    return;
                }
                Notification::make()->title(__('Second version queued'))->body(__('Open “Compare versions” when it is done.'))->success()->send();
            });
    }

    /** The first engine for the transcript's language that is not the one that produced it. */
    private function nextEngine(CaptureSession $record): ?SttProviderKey
    {
        $final = $record->finalTranscript;
        foreach (app(LanguageRouter::class)->candidates($final?->language, $record) as $engine) {
            if ($engine->value !== $final?->provider) {
                return $engine;
            }
        }

        return null;
    }

    /**
     * Compare engines: the same audio through up to three engines for one language (the bake-off). It picks engines by
     * name, so it is the server's operator's alone (since v1.8.1, W-002). Each engine with models to
     * choose from is listed once as set on Settings and once per model (EnginePick), and Microsoft may be tried on Arabic
     * and Urdu (EngineComparison::options).
     */
    private function compareEnginesAction(): Action
    {
        return Action::make('compare_engines')
            ->label(__('Compare engines'))
            ->icon(Heroicon::OutlinedScale)
            ->visible(fn (CaptureSession $record): bool => self::isOwner() && $record->primaryRecording?->isReady() === true)
            ->modalHeading(__('Compare engines'))
            ->modalDescription(__('The recording is transcribed again by each engine you pick, in the language you choose. Each run is billed by its engine. Two versions of one engine run one after the other, and both results stay. A new run of the same version replaces its earlier run on this recording, with its text and score. Nothing replaces the transcript until you choose.'))
            ->fillForm(fn (CaptureSession $record): array => [
                'language' => app(LanguageRouter::class)->languageFor($record) ?? 'en+ur',
                'engines' => array_map(fn (SttProviderKey $k): string => $k->value, array_slice(app(EngineComparison::class)->choices(app(LanguageRouter::class)->languageFor($record) ?? 'en+ur', $record), 0, EngineComparison::MAX_ENGINES)),
            ])
            ->schema([
                Select::make('language')->label(__('Language'))->options(array_filter(LanguageChoice::offered(), fn (string $k): bool => $k !== '', ARRAY_FILTER_USE_KEY))->required()->live(),
                CheckboxList::make('engines')->label(__('Engines (up to 3)'))
                    ->options(fn (CaptureSession $record, $get): array => app(EngineComparison::class)->options((string) $get('language'), $record))
                    ->maxItems(EngineComparison::MAX_ENGINES)->minItems(1)->required()
                    ->helperText(__('Only engines with a key on API Credentials that support the language are listed.')),
            ])
            ->action(function (array $data, CaptureSession $record): void {
                try {
                    $runs = app(EngineComparison::class)->start($record, array_map(fn (string $v): ?EnginePick => EnginePick::parse($v), (array) $data['engines']), (string) $data['language'], $running);
                } catch (RuntimeException $e) {
                    Refusal::notice($e)->send();

                    return;
                }
                Notification::make()->title($runs !== [] ? __(':count engine run(s) queued', ['count' => count($runs)]) : __('Nothing new was started'))
                    ->body(($running !== [] ? __('Still running, so not started again: :runs.', ['runs' => implode(', ', $running)]).' ' : '').__('Open “Engine results” when they are done.'))
                    ->status($runs !== [] ? 'success' : 'info')->send();
            });
    }

    /** The runs side by side, with cost; pick the winner for the language or use a run as the transcript. */
    /**
     * Accuracy Lab: the corrected transcript the engines are scored against (owner only). Since v1.5 it can be uploaded
     * (a TurboScribe or subtitle file), a Roman Urdu reference scores the Roman Urdu view on its own, and the recording
     * is put in a category (Urdu, English or mixed).
     */
    private function referenceAction(): Action
    {
        $file = fn (string $name): FileUpload => FileUpload::make($name)->label(__('…or upload it (.txt, .srt, .vtt or .docx)'))->storeFiles(false)
            ->maxSize((int) (ReferenceText::MAX_BYTES / 1024));

        return Action::make('accuracy_reference')
            ->label(fn (): string => $this->session()->hasReference() ? __('Edit the Accuracy Lab reference') : __('Use as Accuracy Lab reference'))
            ->icon(Heroicon::OutlinedBeaker)
            ->visible(fn (): bool => self::isOwner() && $this->editableTranscript() !== null)
            ->modalDescription(__('The spoken words exactly as said, one line per turn, without speaker names: correct the transcript below, or paste or upload a corrected text (TurboScribe\'s .txt, .srt, .vtt or .docx; time codes and speaker labels are removed). Add the Roman Urdu text too to score the Roman Urdu view on its own. Every "Compare engines" run of this recording is scored against it in the Accuracy Lab.'))
            ->schema([
                // An Arabic (or other language) recording also offers its own language, and starts in it.
                Select::make('category')->label(__('Counts in'))->options(fn (): array => app(AccuracyLab::class)->categoryOptions($this->session()))
                    ->required()->selectablePlaceholder(false)->default(fn (): string => app(AccuracyLab::class)->category($this->session())),
                Textarea::make('reference')->label(__('Reference transcript (as spoken)'))->rows(12)
                    ->default(fn (): string => $this->session()->hasReference() ? (string) $this->session()->reference_text : AccuracyLab::spokenText($this->editableTranscript())),
                $file('reference_file'),
                Textarea::make('reference_roman')->label(__('Roman Urdu reference (optional)'))->rows(6)
                    ->default(fn (): ?string => $this->session()->reference_roman),
                $file('reference_roman_file'),
            ])
            ->action(function (array $data): void {
                try {
                    app(AccuracyLab::class)->setReference(
                        $this->session(),
                        self::uploadedReference($data['reference_file'] ?? null) ?? (string) ($data['reference'] ?? ''),
                        self::uploadedReference($data['reference_roman_file'] ?? null) ?? ($data['reference_roman'] ?? null),
                        is_string($data['category'] ?? null) ? $data['category'] : null,
                    );
                } catch (RuntimeException $e) {
                    Refusal::notice($e)->send();

                    return;
                }
                Notification::make()->title(__('Reference saved. Run "Compare engines" to score the engines on this recording.'))->success()->send();
            });
    }

    /** The text of an uploaded reference file, or null when none was uploaded. Throws with a message safe to show. */
    private static function uploadedReference(mixed $file): ?string
    {
        $file = is_array($file) ? (array_values($file)[0] ?? null) : $file;
        if (! $file instanceof TemporaryUploadedFile) {
            return null;
        }
        $path = $file->getRealPath();
        if ($path === '' || ! is_file($path)) {
            throw new RuntimeException('The file could not be read.');
        }

        return ReferenceText::fromFile($path, $file->getClientOriginalName());
    }

    private function clearReferenceAction(): Action
    {
        return Action::make('accuracy_reference_clear')->label(__('Remove the Accuracy Lab reference'))->icon(Heroicon::OutlinedXMark)
            ->visible(fn (): bool => self::isOwner() && $this->session()->hasReference())
            ->requiresConfirmation()
            ->action(function (): void {
                app(AccuracyLab::class)->clearReference($this->session());
                Notification::make()->title(__('The recording no longer counts in the Accuracy Lab.'))->success()->send();
            });
    }

    /**
     * The server's operator (the super admin): the Accuracy Lab and the engine tools that pick an engine by name are
     * theirs alone (since v1.8.1, W-002); everyone else re-transcribes by language and the server picks the engine.
     */
    private static function isOwner(): bool
    {
        return ConsoleAccess::operator();
    }

    private function engineResultsAction(): Action
    {
        return Action::make('engine_results')
            ->label(__('Engine results'))
            ->icon(Heroicon::OutlinedTableCells)
            ->visible(fn (CaptureSession $record): bool => self::isOwner() && app(EngineComparison::class)->hasRuns($record))
            ->slideOver()
            ->modalWidth('7xl')
            ->modalHeading(__('Engine results'))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('Close'))
            ->modalContent(fn (CaptureSession $record): View => view('filament.pages.engine-results', ['runs' => app(EngineComparison::class)->results($record), 'canSetDefault' => self::isOwner()]))
            // "Make default for <language>" opens it on top of this window.
            ->registerModalActions([$this->confirmItsYouAction()]);
    }

    /**
     * "Confirm it's you" before something on this page changes everyone's recordings (ConfirmItsYou): the server's engine
     * order (pickEngine()) or its shared vocabulary (addToVocabulary()). After the proof, what was asked for is done.
     */
    public function confirmItsYouAction(): Action
    {
        return Action::make('confirmItsYou')->modalHeading(__('Confirm it’s you'))
            ->modalDescription(fn (): string => ConfirmItsYou::line())
            ->modalSubmitActionLabel(__('Continue'))->modalWidth('md')
            ->visible(fn (): bool => self::isOwner())
            ->beforeFormFilled(fn () => ConfirmItsYou::sendCode())
            ->schema([ConfirmItsYou::field()])
            ->action(function (array $data, Schema $schema, array $arguments): void {
                ConfirmItsYou::confirm($data, $schema);
                if (! is_string($arguments['word'] ?? null)) {
                    $this->pickEngine((string) ($arguments['run'] ?? ''));

                    return;
                }
                $error = $this->addToVocabulary($arguments['word'])['error'] ?? null;
                if ($error !== null) {
                    // The vocabulary for every recording is in Settings.
                    Notification::make()->title($error)->url(Settings::canAccess() ? Settings::getUrl(panel: 'admin') : null)->danger()->send();
                }
            });
    }

    /**
     * "Make default for <language>" on a run in Engine results: the whole server's routing, so the operator's alone, and
     * asked for with "Confirm it's you" first, as in Settings and the Accuracy Lab.
     */
    public function pickEngine(string $runId): void
    {
        abort_unless(self::isOwner(), 403);
        $this->assertCanChange();
        $run = app(EngineComparison::class)->find($this->session(), $runId);
        if (! $run instanceof Transcript) {
            return;
        }
        if (! ConfirmItsYou::done()) {
            $this->mountAction('confirmItsYou', ['run' => $run->id]);

            return;
        }
        try {
            app(EngineComparison::class)->pick($run);
        } catch (RuntimeException $e) {
            Refusal::notice($e)->send();

            return;
        }
        // The order is Settings → Engine per language.
        Notification::make()->title(__(':engine is now the first engine for :language', ['engine' => (string) $run->providerKey()?->getLabel(), 'language' => __(LanguageChoice::label($run->language))]))
            ->url(Settings::canAccess() ? Settings::getUrl(panel: 'admin') : null)->success()->send();
    }

    /** "Use this version" on a run in Engine results (the operator's, as the runs are). */
    public function useEngineRun(string $runId): void
    {
        abort_unless(self::isOwner(), 403);
        $this->assertCanChange();
        $run = app(EngineComparison::class)->find($this->session(), $runId);
        if (! $run instanceof Transcript) {
            return;
        }
        try {
            app(EngineComparison::class)->useAsTranscript($run);
        } catch (RuntimeException $e) {
            Refusal::notice($e)->send();

            return;
        }
        $this->pushPlayer();
        Notification::make()->title(__('That version is now the transcript'))->body(__('The previous one is kept as the second version.'))->success()->send();
    }

    private function retryAction(): Action
    {
        return Action::make('retry')
            ->label(__('Transcribe again'))
            ->icon(Heroicon::OutlinedArrowPath)
            ->visible(fn (CaptureSession $record): bool => $record->primaryRecording?->isReady()
                && in_array($record->finalTranscript?->status, [null, TranscriptStatus::Failed], true))
            ->fillForm(fn (CaptureSession $record): array => ['language' => LanguageChoice::normalize($record->language) ?? ''])
            ->schema([
                Select::make('language')->label(__('Language'))->options(LanguageChoice::offered())->selectablePlaceholder(false),
            ])
            ->action(function (array $data, CaptureSession $record, FinalTranscriptCoordinator $coordinator): void {
                $before = $record->language;
                $record->update(['language' => LanguageChoice::normalize($data['language'] ?? null)]);
                // Since v1.8 (contract 1.8.0-e): an audio-only recording starts as the apps' "Transcribe" does, the
                // person's own only, with its budget and key; the language is kept only when it starts.
                if ($record->status === SessionStatus::AudioOnly) {
                    $person = auth()->user();
                    try {
                        app(TranscribeLater::class)->startFor($person instanceof User ? $person : throw new ApiError(403, 'not_allowed', 'Sign in again.'), (int) $record->workspace_id, $record->id);
                    } catch (ApiError $e) {
                        $record->update(['language' => $before]);
                        // The glossary's words (docs/PLAN_V2_1_POLISH.md section 1): the recording stays Audio only.
                        Notification::make()->title(__('Still audio only'))->body($e->said())->danger()->send();

                        return;
                    }
                } else {
                    $coordinator->start($record, $record->finalTranscript);
                }
                Notification::make()->title(__('Transcription queued'))->success()->send();
            });
    }

    /** "Re-transcribe as …": the engine for the new language runs; its version becomes the transcript when done. */
    private function retranscribeAsAction(): Action
    {
        return Action::make('retranscribe_as')
            ->label(__('Re-transcribe as…'))
            ->icon(Heroicon::OutlinedLanguage)
            ->visible(fn (CaptureSession $record): bool => $record->primaryRecording?->isReady() === true && ! $record->hasNoAudio())
            ->modalDescription(__('The current transcript stays until the new one is ready, then the new one is shown and the old one is kept as the other version.'))
            ->fillForm(fn (CaptureSession $record): array => ['language' => LanguageChoice::normalize($record->language) ?? ''])
            ->schema([
                Select::make('language')->label(__('Language'))->options(LanguageChoice::selectOptions())->selectablePlaceholder(false)->live()
                    // English only on a recording with Urdu in it: the engine would translate the Urdu (said before it runs).
                    ->helperText(fn (?string $state, CaptureSession $record): ?string => $state === 'en' && ChannelLanguage::hasUrdu(
                        $record->finalTranscript?->language,
                        (string) ($record->finalTranscript?->text ?: implode(' ', array_column($record->finalTranscript->segments ?? [], 'text')))
                    )
                        ? __('This recording has Urdu in it. English only makes the engine translate the Urdu into English. Choose Urdu (with English words) to keep every word.')
                        : null),
            ])
            ->action(function (array $data, CaptureSession $record): void {
                try {
                    // An audio-only recording starts as the person's own "Transcribe" (startFor: role, budget, key).
                    $person = auth()->user();
                    $run = app(Retranscriber::class)->startAs($record, $data['language'] ?? null, $person instanceof User ? $person : null);
                } catch (RuntimeException $e) {
                    Refusal::notice($e)->send();

                    return;
                }
                // The server picks the engine for the language, so it is not named (since v1.8.1, D-129).
                Notification::make()->title(__('Re-transcribing in :language', ['language' => __(LanguageChoice::label($run->language))]))->success()->send();
            });
    }

    /**
     * "Backup engine — Re-transcribe?" (since v1.5, the banner under the chips): a lower engine wrote the transcript of
     * an Urdu or Auto recording, so the first engine of its list tries again in the same language (Re-transcribe as).
     */
    public function retranscribeBackupAction(): Action
    {
        return Action::make('retranscribeBackup')
            ->label(__('Re-transcribe'))
            ->requiresConfirmation()
            ->modalHeading(__('Re-transcribe with the first engine?'))
            ->modalDescription(__('The first engine for this language transcribes the recording again, in the same language. The current transcript stays until the new one is ready.'))
            ->modalSubmitActionLabel(__('Re-transcribe'))
            ->visible(fn (): bool => $this->session()->primaryRecording?->isReady() === true && ! $this->session()->hasNoAudio())
            ->action(function (): void {
                $session = $this->session();
                try {
                    $run = app(Retranscriber::class)->startAs($session, LanguageChoice::normalize($session->language));
                } catch (RuntimeException $e) {
                    Refusal::notice($e)->send();

                    return;
                }
                Notification::make()->title(__('Re-transcribing with the first engine'))->success()->send();
            });
    }

    /** A second version by an engine chosen by name: the operator's alone (since v1.8.1, W-002). */
    private function secondEngineAction(): Action
    {
        return Action::make('second_engine')
            ->label(__('Transcribe with another engine'))
            ->icon(Heroicon::OutlinedBeaker)
            ->visible(fn (CaptureSession $record): bool => self::isOwner() && $record->finalTranscript?->status === TranscriptStatus::Completed
                && $record->primaryRecording?->isReady() === true)
            ->modalDescription(__('Both versions are kept so you can compare them and choose the one to use. The engine bills its usual price.'))
            ->fillForm(fn (CaptureSession $record): array => ['language' => LanguageChoice::normalize($record->language) ?? ''])
            ->schema(fn (CaptureSession $record): array => [
                Select::make('provider')->label(__('Engine'))->required()->options(collect(SttProviderKey::cases())
                    ->reject(fn (SttProviderKey $k): bool => $k->value === $record->finalTranscript?->provider || ! app(SettingsRepository::class)->mayHear($k))
                    ->mapWithKeys(fn (SttProviderKey $k): array => [$k->value => $k->getLabel()])->all()),
                Select::make('language')->label(__('Language'))->options(LanguageChoice::offered())->selectablePlaceholder(false),
            ])
            ->action(function (array $data, CaptureSession $record): void {
                try {
                    app(Retranscriber::class)->start($record, SttProviderKey::from((string) $data['provider']), $data['language'] ?? null);
                } catch (RuntimeException $e) {
                    Refusal::notice($e)->send();

                    return;
                }
                Notification::make()->title(__('Second version queued'))->body(__('Open “Compare versions” when it is done.'))->success()->send();
            });
    }

    /** MA-12c: what stood on the screen in the call, beside this transcript. */
    private function captionsAction(): Action
    {
        return Action::make('captions')
            ->label(__('Compare with the captions'))
            ->icon(Heroicon::OutlinedChatBubbleBottomCenterText)
            ->visible(fn (CaptureSession $record): bool => $record->finalTranscript?->status === TranscriptStatus::Completed && OnTheScreen::opensFor($record))
            ->url(fn (CaptureSession $record): string => OnTheScreen::getUrl(['recording' => $record->id]));
    }

    private function compareAction(): Action
    {
        return Action::make('compare')
            ->label(__('Compare versions'))
            ->icon(Heroicon::OutlinedArrowsRightLeft)
            ->visible(fn (CaptureSession $record): bool => $this->alternate() !== null)
            ->slideOver()
            ->modalWidth('7xl')
            ->modalHeading(__('Compare versions'))
            ->modalContent(fn (CaptureSession $record): View => view('filament.pages.transcript-compare', $this->comparison($record)))
            ->modalSubmitActionLabel(__('Use the second version'))
            ->modalSubmitAction(fn (Action $action) => $action->visible(fn (): bool => $this->alternate()?->status === TranscriptStatus::Completed))
            ->extraModalFooterActions([
                Action::make('discard_second')->label(__('Remove the second version'))->color('danger')->requiresConfirmation()
                    ->cancelParentActions()
                    ->action(function (): void {
                        if (($alternate = $this->alternate()) !== null) {
                            app(Retranscriber::class)->discard($alternate);
                            Notification::make()->title(__('Second version removed'))->success()->send();
                        }
                    }),
            ])
            ->action(function (): void {
                $alternate = $this->alternate();
                if ($alternate === null) {
                    return;
                }
                app(Retranscriber::class)->choose($alternate);
                $this->pushPlayer();
                Notification::make()->title(__('The second version is now the transcript'))->success()->send();
            });
    }

    /** @return array<string, mixed> */
    private function comparison(CaptureSession $record): array
    {
        $final = $record->finalTranscript;
        $alternate = $this->alternate();

        return [
            'final' => $final,
            'alternate' => $alternate,
            'diff' => $final !== null && $alternate !== null && $alternate->status === TranscriptStatus::Completed
                ? TranscriptDiff::compare($final->segments ?? [], $alternate->segments ?? []) : null,
        ];
    }

    private function alternate(): ?Transcript
    {
        $alternate = $this->session()->transcripts()->where('kind', TranscriptKind::Alternate->value)->first();

        return $alternate instanceof Transcript ? $alternate : null;
    }

    private function editableTranscript(): ?Transcript
    {
        $final = $this->session()->finalTranscript;

        return $final instanceof Transcript && $final->status === TranscriptStatus::Completed ? $final : null;
    }

    /** @return list<string> the speaker labels used in the transcript, in order of first appearance */
    private function speakerLabels(): array
    {
        $labels = [];
        foreach ($this->editableTranscript()->segments ?? [] as $segment) {
            $label = (string) ($segment['speaker'] ?? '');
            if ($label !== '' && ! in_array($label, $labels, true)) {
                $labels[] = $label;
            }
        }

        return $labels;
    }

    /** Sends the player its new state (it is not re-rendered by Livewire). */
    private function pushPlayer(): void
    {
        $this->dispatch('el-transcript-updated', ...$this->playerState());
    }

    /**
     * Everything the player shows, as it is now. Whoever presses something on this page from here on has seen that version.
     *
     * @return array<string, mixed>
     */
    private function playerState(): array
    {
        $state = TranscriptPlayerEntry::payload($this->session()->refresh());
        $this->shownVersion = $state['id'];

        return $state;
    }

    /**
     * The recording's transcript for a press that changes its words as a whole; null while there is none. Refused when this page
     * still shows the version before: nobody has seen the words of now, perhaps corrected on another device.
     */
    private function transcriptOnScreen(): ?Transcript
    {
        $final = $this->editableTranscript();
        if ($final?->segments && $this->shownVersion !== null && $this->shownVersion !== $final->id) { // without words the player stays with the captions
            throw new ApiError(409, 'transcript_replaced', 'This recording has a newer version of its text now. Nothing was changed.');
        }

        return $final;
    }

    /** Why a press changed nothing; when the recording has another version by now, the page shows that one. Returns whether it has. */
    private function sayUnchanged(ApiError $e): bool
    {
        Refusal::notice($e)->warning()->send();
        $isReplaced = $e->apiCode() === 'transcript_replaced';
        if ($isReplaced) {
            $this->pushPlayer();
        }

        return $isReplaced;
    }

    private function session(): CaptureSession
    {
        /** @var CaptureSession $record */
        $record = $this->getRecord();

        return $record;
    }

    private function author(): ?string
    {
        $user = auth()->user();

        return $user !== null ? mb_substr((string) $user->getAttribute('name'), 0, 120) : null;
    }

    /**
     * Since v2.0 (ui_v2.library): back to the Library, above the title, as the apps; since U9b part 2 with Previous /
     * Next recording at the end of the same line.
     *
     * @return array{label: string, url: string, neighbours: array{previous: string|null, next: string|null}}|null
     */
    public function v2BackLink(): ?array
    {
        // UX-25: the recording it is (filament.v2.keep-place notes it was opened, and takes the link back to the list as
        // it was left).
        return ConsoleV2::library() ? ['label' => __('Library'), 'url' => CaptureSessionResource::getUrl('index'), 'neighbours' => $this->v2Neighbours,
            'recording' => (string) $this->getRecord()->getKey()] : null;
    }

    /** "Sessions > Title", without a trailing "View" (C3). */
    public function getBreadcrumbs(): array
    {
        if (ConsoleV2::library()) {
            return [];
        }

        return $this->getResourceBreadcrumbs();
    }
}

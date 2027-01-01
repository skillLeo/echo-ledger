<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Enums\SessionStatus;
use App\Enums\SourceApp;
use App\Enums\SourceDevice;
use App\Enums\TranscriptErrorCode;
use App\Enums\TranscriptStatus;
use App\Filament\Resources\CaptureSessions\Tables\CaptureSessionsTable;
use App\Http\Resources\LibraryItemResource;
use App\Models\CaptureSession;
use App\Models\SessionLabel;
use App\Services\Library\LibraryFilters;
use App\Services\RetentionPolicy;
use App\Services\SettingsRepository;
use App\Services\TranscriptEditor;
use App\Services\Views\TranscriptViews;
use Illuminate\Support\Carbon;

/**
 * One recording as the v2.0 Library draws it (the apps' RecordingRow): the source's glyph, the title, at most one
 * state (only the glossary's: Audio only, Transcribing…, Waiting to upload, Transcription failed, and Waiting), a second line (the source and the
 * project or caller), and on the end the time above the length. Since U9 (contract 2.0.0-i, parity plan 3) also the
 * row's indicators: the unread dot, the important star, its labels' colour dots, "Audio · N days left" and a snippet
 * of what was said.
 */
final class V2RecordingRow
{
    /**
     * The eight label colours as the server stores them (#rrggbb, docs/v2/DESIGN_SYSTEM.md "Label colours",
     * tokens/global/label.json); a row draws one with its role token var(--el-role-label-<name>-dot), never this value.
     */
    public const LABEL_COLOURS = [
        'grey' => '#8e8a80', 'red' => '#e15f56', 'orange' => '#dc6718', 'amber' => '#b3820f',
        'green' => '#2d9a63', 'teal' => '#26978f', 'blue' => '#458cde', 'pink' => '#d7609c',
    ];

    /** At most this many label dots on a row (the rest are in its labels). */
    public const MAX_LABEL_DOTS = 3;

    /**
     * @return array{id: string, title: string, file_title: bool, icon: string, source: string, line: string, device: string|null, pinned: bool, kept: bool,
     *     time: string, full_time: string, iso: string, app: string, device_kind: string|null, source_words: string, quick_source: string, quick_source_words: string, length: string, status: array{label: string, tone: string, icon: string}|null,
     *     important: bool, unread: bool, snippet: string|null, labels: list<array{name: string, class: string, own: string|null}>, more_labels: list<string>, left: array{text: string, days: int, soon: bool}|null,
     *     from: array{0: string, 1: string, 2: string}|null, way: array{step: string, percent: int|null, line: string, short: string|null, done: float, left: int|null, ran: int, sound: float|null, plain: bool}|null, again: bool,
     *     converting: array{state: string, view: string, label: string, percent: int|null}|null, state: string, project: string|null, label_keys: list<string>, audio: bool, ai: bool}
     */
    public static function for(CaptureSession $session): array
    {
        $zone = app(SettingsRepository::class)->consoleTimezone();
        $at = $session->started_at->copy()->setTimezone($zone);
        $labels = $session->relationLoaded('labels') ? $session->labels->map(fn (SessionLabel $l): string => $l->label)->all() : [];
        $with = $session->client->name ?? (filled($session->caller_name) ? $session->caller_name : null);
        // A file that came in as a file reads Imported (a film Video), with its own sign and no app's mark, as the desktop's row.
        $quick = LibraryFilters::source($session->source_app->value, $session->origin);
        $imported = $quick === 'imported';
        // The server keeps a film as its sound; its name says what it was.
        $film = $imported && OnTheWay::isFilm($session->file_name);
        $source = $imported ? __($film ? 'Video' : 'Imported') : self::source($session->source_app);
        // The device it came from, as the classic row says it ("WhatsApp · Galaxy S25"); a web upload says so.
        $device = $session->device !== null ? $session->device->name : ($session->source_device === SourceDevice::Web ? __('Web upload') : null);
        $status = self::status($session);
        $unread = $session->relationLoaded('opens') && $session->opens->isEmpty();

        return [
            'id' => (string) $session->id,
            'title' => $session->displayTitle(),
            // A file's name is shortened in its middle (filament.v2.name), any other title at its end.
            'file_title' => OnTheWay::isFileName($session),
            // An imported file's sign says what it is, as in the group Importing: a film or a sound (never the voice note's mark).
            'icon' => $imported ? ($film ? 'film' : 'wave') : self::glyph($session->source_app),
            // Since U9b (WEB-LIB-020): the app's own mark with the device it came from, named as the desktop names it.
            'app' => $imported ? null : $session->source_app->value,
            'device_kind' => self::deviceKind($session->source_device),
            'source_words' => self::sourceWords($session->source_app, $session->source_device, $imported ? $source : null),
            // Since 2.0.0-p: the Source a click on the mark filters by (LibraryFilters::source), and its name.
            'quick_source' => $quick,
            'quick_source_words' => LibraryFilterBar::optionLabel('source', $quick),
            'source' => $source,
            'line' => implode(' · ', array_filter([$source, $device, $with, $labels[0] ?? null])),
            // Until it is opened an imported file with a title of its own says which file it was, in place of its line.
            'from' => OnTheWay::from($session, $unread),
            'device' => $device,
            'pinned' => (bool) $session->pinned,
            // PIN-01: kept forever, so the selection's ⋮ offers Delete with plan (data-kept).
            'kept' => (bool) $session->keep_forever,
            'time' => self::time($at, $zone),
            'full_time' => ConsoleDates::format($at, 'j F Y, '.Shell::timeFormat(), 'j F Y, '.Shell::timeFormat()),
            'iso' => $session->started_at->toIso8601ZuluString(),
            'length' => CaptureSessionsTable::duration($session->duration_ms),
            'status' => $status,
            // Since U19: "Converting to Roman Urdu… 60%" with a small spinner while the view it opens in is made (from the
            // moment the transcript is there), or "Couldn't convert to Roman Urdu"; only when no other status shows.
            'converting' => $status === null ? RecordingProgress::conversion($session) : null,
            'important' => (bool) $session->important,
            // The unread dot: this person has not opened it yet (only known when the list loaded their opens).
            'unread' => $unread,
            // On its way (uploading, transcribed, improved): the ring round its mark, its line and the time left.
            'way' => OnTheWay::of($session),
            // Its one Try again, only where a second try can help.
            'again' => ($status['state'] ?? null) === 'failed' && OnTheWay::canTryAgain($session),
            'snippet' => self::snippet($session),
            'labels' => self::labelDots($session, $labels),
            // Since 2.0.0-cf (row_menu_v2): the labels past the dots, counted after them ("+2") and named.
            'more_labels' => array_values(array_slice($labels, self::MAX_LABEL_DOTS)),
            'left' => self::daysLeft($session),
            // What the row's right-click menu needs (UX-22, filament.v2.context-menu): its one state, its project and
            // its labels in lower case.
            'state' => $status['state'] ?? 'ready',
            'project' => $session->client_id !== null ? (string) $session->client_id : null,
            'label_keys' => array_values(array_unique(array_map(fn (string $l): string => mb_strtolower($l), $labels))),
            // Nothing was heard: no link or WhatsApp to share (the recording page's rule).
            'audio' => ! $session->hasNoAudio(),
            // Since 2.0.0-cf (row_menu_v2): For AI, with screens › is in its menu only with a finished transcript, as on
            // the recording page (AdminAiExportController refuses it without one).
            'ai' => ($session->relationLoaded('finalTranscript') ? $session->finalTranscript : $session->finalTranscript()->first())?->status === TranscriptStatus::Completed,
        ];
    }

    /** The first words of the finished transcript, as the apps' row shows them; null without one. */
    public static function snippet(CaptureSession $session): ?string
    {
        $final = $session->relationLoaded('finalTranscript') ? $session->finalTranscript : null;

        // Since U19 in the view it opens in once made, where the row has the views (the API's preview_view).
        // LIST-07: no speaker when one spoke, else the speakers' names where known.
        if ($final?->status !== TranscriptStatus::Completed || blank($final->text)) {
            return null;
        }
        $names = app(TranscriptEditor::class)->speakerNames($session);

        return TranscriptViews::rowPreview($final, 140, $names)['text'] ?? $final->preview(140, $names);
    }

    /** "Audio · N days left" shows from this many days left (the design: not a badge on every row). */
    public const DAYS_LEFT_FROM = 7;

    /** …and in the warning colour from this many days left down. */
    public const DAYS_LEFT_WARNING = 3;

    /**
     * "Audio · N days left" when retention moves the recording to Trash within a week: N is the hours left divided by
     * 24, rounded up, never below 0 (contract 2.0.0-i expires_at), in the warning colour from 3 days down; null when it
     * has longer, is kept forever or still recording. The full date stays in the recording's details.
     *
     * @return array{text: string, days: int, soon: bool}|null
     */
    public static function daysLeft(CaptureSession $session): ?array
    {
        $at = app(RetentionPolicy::class)->expiresAt($session);
        if ($at === null) {
            return null;
        }
        $days = max(0, (int) ceil(Carbon::now()->diffInSeconds($at, false) / 3600 / 24));
        if ($days > self::DAYS_LEFT_FROM) {
            return null;
        }

        return ['text' => trans_choice('Audio · :count day left|Audio · :count days left', $days, ['count' => $days]), 'days' => $days, 'soon' => $days <= self::DAYS_LEFT_WARNING];
    }

    /**
     * Each label's dot (at most three), by the design's label colour rules (the design's .v2-label-dot classes): one of
     * the eight takes its class; any other stored #rrggbb draws only as the dot, through --label-own, with a hairline
     * ring; no colour, or a value that isn't #rrggbb, the neutral ringed dot. The stored value is never text or fill.
     *
     * @param  list<string>  $labels
     * @return list<array{name: string, class: string, own: string|null}>
     */
    public static function labelDots(CaptureSession $session, array $labels): array
    {
        if ($labels === []) {
            return [];
        }
        $colours = array_change_key_case(LibraryItemResource::labelColors($session), CASE_LOWER);
        $dots = [];
        foreach (array_slice($labels, 0, self::MAX_LABEL_DOTS) as $label) {
            $dots[] = ['name' => $label, ...self::dotLook($colours[mb_strtolower($label)] ?? null)];
        }

        return $dots;
    }

    /** A stored colour's name when it is one of the eight (matched ignoring case), else null. */
    public static function colourName(?string $stored): ?string
    {
        $name = array_search(strtolower(trim((string) $stored)), self::LABEL_COLOURS, true);

        return is_string($name) ? $name : null;
    }

    /**
     * A stored colour's dot: "v2-label-dot--<name>" for one of the eight (matched ignoring case), else
     * "v2-label-dot--other" with the colour as --label-own when it is a valid #rrggbb, or none.
     *
     * @return array{class: string, own: string|null}
     */
    public static function dotLook(?string $stored): array
    {
        $name = self::colourName($stored);
        if ($name !== null) {
            return ['class' => 'v2-label-dot--'.$name, 'own' => null];
        }
        $value = strtolower(trim((string) $stored));

        return ['class' => 'v2-label-dot--other', 'own' => preg_match('/^#[0-9a-f]{6}$/', $value) === 1 ? $value : null];
    }

    /** Today's recordings show the time, older ones the day; in the console's language. */
    public static function time(Carbon $at, string $zone): string
    {
        $now = Carbon::now($zone);
        if ($at->isSameDay($now)) {
            return ConsoleDates::time($at, Shell::timeFormat());
        }

        return $at->copy()->locale(app()->getLocale())->translatedFormat($at->year === $now->year ? 'j M' : 'j M Y');
    }

    /**
     * The one state a row may carry, never "Completed": the glossary's (docs/PLAN_V2_1_POLISH.md section 1), from the
     * recording's one Status (LibraryFilters::status and ::state, as its facets and the Library's places count it).
     * A failure is the only red, and says which: the upload's or the transcription's; the plan's limit is none. Audio only
     * is plain grey text; a transcribed row shows its words instead.
     *
     * @return array{label: string, tone: string, icon: string, state: string}|null
     */
    public static function status(CaptureSession $session): ?array
    {
        $final = $session->relationLoaded('finalTranscript') ? $session->finalTranscript : $session->finalTranscript()->first();
        $state = LibraryFilters::state(LibraryFilters::status($session->status->value, LibraryItemResource::uploadFailed($session), $final?->status->value),
            $session->status->value, LibraryFilters::isWaiting($session->status->value, $session->ended_at?->getTimestamp(),
                $session->started_at->getTimestamp(), now()->getTimestamp()));

        return match ($state) {
            // A failure with no audio in it says so: trying again would not help. Nor for an upload abandoned for a week,
            // whose parts and recording were removed (Recording::pruning): only that it isn't uploaded.
            'failed' => match (true) {
                $session->hasNoAudio() => ['label' => __('No audio'), 'tone' => 'danger', 'icon' => 'warning', 'state' => $state],
                self::uploadGone($session) => ['label' => __('Not uploaded'), 'tone' => 'danger', 'icon' => 'warning', 'state' => $state],
                LibraryItemResource::uploadFailed($session) => ['label' => __('Upload interrupted'), 'tone' => 'danger', 'icon' => 'warning', 'state' => $state],
                // The plan's limit is no fault; once its month is over the recording only waits for another try.
                $final?->error_code === TranscriptErrorCode::BudgetExceeded->value => ['label' => OnTheWay::monthUsedUp($final) ? __('This month\'s transcription limit was reached.') : __('No transcript yet'),
                    'tone' => 'quiet', 'icon' => 'warning', 'state' => $state],
                default => ['label' => __('Transcription failed'), 'tone' => 'danger', 'icon' => 'warning', 'state' => $state],
            },
            'waiting' => ['label' => __('Waiting'), 'tone' => 'neutral', 'icon' => 'clock', 'state' => $state],
            'waiting_to_upload' => ['label' => __('Waiting to upload'), 'tone' => 'quiet', 'icon' => 'upload', 'state' => $state],
            'transcribing' => ['label' => __('Transcribing…'), 'tone' => 'neutral', 'icon' => 'clock', 'state' => $state],
            'audio_only' => ['label' => __('Audio only'), 'tone' => 'quiet', 'icon' => 'mic', 'state' => $state],
            default => null,
        };
    }

    /** A failed session with no recording left: its upload was abandoned and removed (asked only for failed rows). */
    private static function uploadGone(CaptureSession $session): bool
    {
        if ($session->status !== SessionStatus::Failed) {
            return false;
        }

        // The list asks it with its rows (CaptureSessionsTable::withRowData).
        if (array_key_exists('recordings_exists', $session->getAttributes())) {
            return ! $session->getAttribute('recordings_exists');
        }

        return $session->relationLoaded('recordings') ? $session->recordings->isEmpty() : ! $session->recordings()->exists();
    }

    /** The device badge of a source mark (filament.v2.components.source-logo): phone, computer or web. */
    public static function deviceKind(?SourceDevice $device): ?string
    {
        return match ($device) {
            SourceDevice::Phone => 'phone',
            SourceDevice::Desktop => 'computer',
            SourceDevice::Web => 'web',
            default => null,
        };
    }

    /** "WhatsApp, on a phone": what the mark stands for, in the console's language (desktop sourceWords); [$name] in place of the app's. */
    public static function sourceWords(SourceApp $app, ?SourceDevice $device, ?string $name = null): string
    {
        $name ??= self::source($app);

        return match ($device) {
            SourceDevice::Phone => __(':app, on a phone', ['app' => $name]),
            SourceDevice::Desktop => __(':app, on a computer', ['app' => $name]),
            SourceDevice::Web => __(':app, on the web', ['app' => $name]),
            default => $name,
        };
    }

    /** The source's glyph: the same metaphors as the desktop and phone apps. */
    public static function glyph(SourceApp $app): string
    {
        return match ($app) {
            SourceApp::WhatsApp, SourceApp::Telegram, SourceApp::Signal, SourceApp::Messenger, SourceApp::Instagram, SourceApp::Slack, SourceApp::Discord => 'chat',
            SourceApp::WhatsAppBusiness => 'store',
            SourceApp::WhatsAppWeb => 'globe',
            SourceApp::GoogleMeet, SourceApp::Zoom, SourceApp::Skype, SourceApp::MicrosoftTeams => 'video',
            SourceApp::PhoneCall => 'phone',
            SourceApp::VoiceNote => 'mic',
            SourceApp::Other => 'dots',
        };
    }

    /** The source's name in the console's language (the apps' words). */
    public static function source(SourceApp $app): string
    {
        return __((string) $app->getLabel());
    }
}

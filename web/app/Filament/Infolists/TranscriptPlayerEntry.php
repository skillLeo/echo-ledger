<?php

declare(strict_types=1);

namespace App\Filament\Infolists;

use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Filament\Support\ConsoleV2;
use App\Models\CaptureSession;
use App\Models\Screen;
use App\Models\SessionMarker;
use App\Models\Transcript;
use App\Services\RiyalWords;
use App\Services\Screens\ScreenStore;
use App\Services\TranscriptEditor;
use App\Services\Views\CheckMarks;
use App\Services\Views\TranscriptViews;
use App\Services\VoiceNames;
use App\Services\Workspaces\ConsoleAccess;
use App\Stt\LanguageChoice;
use App\Support\UnsureMarkers;
use Filament\Infolists\Components\Entry;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * The console's transcript player (v1.1): audio with speeds 0.5-2x, skip silence, auto-follow, the keys
 * Space / J / K / L / ← / →, speaker blocks with renamed speakers, the word being spoken highlighted, an activity
 * timeline per speaker with bookmarks and pauses, and inline editing of a finished transcript. Audio streams from the
 * admin media route (signed-in owner only) with HTTP Range support.
 */
class TranscriptPlayerEntry extends Entry
{
    protected string $view = 'filament.infolists.transcript-player';

    /**
     * Audio in the Trash, for the line that stands in for the player (as the apps' AudioTrash line): `trash` while the
     * Trash still has it (Restore audio), `gone` once it was erased; null when the audio is not in the Trash.
     *
     * @return 'trash'|'gone'|null
     */
    public function audioTrash(): ?string
    {
        $record = $this->getRecord();
        if (! $record instanceof CaptureSession || $record->audio_deleted_at === null) {
            return null;
        }

        return $record->primaryRecording?->stored_path !== null && $record->audio_deleted_at->gt(now()->subHours(CaptureSession::binHours())) ? 'trash' : 'gone';
    }

    /** A copy of what a teammate sent that was saved without its audio (Teammates::save()): nothing of it is on its way or was deleted. */
    public function savedWithoutAudio(): bool
    {
        $record = $this->getRecord();

        return $record instanceof CaptureSession && $record->origin === CaptureSession::ORIGIN_SAVED && $record->primaryRecording === null;
    }

    /** Restore audio shows for someone who may bring the recording back (its owner), never in read-only access. */
    public function canRestoreAudio(): bool
    {
        $record = $this->getRecord();

        return $record instanceof CaptureSession && ! ConsoleAccess::readOnly() && Gate::allows('restore', $record);
    }

    /** @return array<string, mixed> */
    public function getPlayerData(): array
    {
        $record = $this->getRecord();

        $data = $record instanceof CaptureSession ? self::payload($record) : self::payload(null);

        // Since v1.6 (P5.5): the page wants the view being read (Send to WhatsApp → Text only).
        return [...$data, 'tells_view' => property_exists($this->getLivewire(), 'readingView')];
    }

    /**
     * Everything the player shows; also sent to it after an edit (`el-transcript-updated`).
     *
     * @return array{id: string|null, audio_url: string|null, segments: list<array<string, mixed>>, speaker_names: array<string, string>, kind: string|null,
     *     status: string|null, status_label: string|null, editable: bool, edited: bool, language: string, language_code: string|null, markers: list<array{at_ms: int, tag: string|null, note: string|null}>,
     *     pauses: list<array{at_ms: int, paused_ms: int}>, views: array<string, mixed>|null, views_locked: bool, duration_ms: int, audio_bytes: int|null,
     *     suggestions: list<array{id: int, line: int, from: string, to: string, reason: string}>, client: string|null,
     *     screens: list<array{id: string, index: int, at_ms: int, thumb: string, image: string, description: string|null}>,
     *     who?: array{voices: list<array{label: string, text: string, at_ms: int}>, names: list<string>}}
     */
    public static function payload(?CaptureSession $record): array
    {
        if ($record === null) {
            return ['id' => null, 'audio_url' => null, 'segments' => [], 'speaker_names' => [], 'kind' => null, 'status' => null, 'status_label' => null, 'editable' => false,
                'edited' => false, 'language' => LanguageChoice::label(null), 'language_code' => null, 'markers' => [], 'pauses' => [], 'views' => null, 'views_locked' => false, 'duration_ms' => 1,
                'audio_bytes' => null, 'suggestions' => [], 'client' => null, 'screens' => []];
        }
        $record->loadMissing(['primaryRecording', 'client']);
        $primary = $record->primaryRecording;
        $final = $record->transcripts()->where('kind', TranscriptKind::Final->value)->first();
        $live = $record->transcripts()->where('kind', TranscriptKind::Live->value)->first();
        /** @var Transcript|null $shown */
        $shown = ($final !== null && $final->segments) ? $final : ($live ?? $final);
        // How unsure words are marked: the console's threshold for the underline, its style and note for copies (plan A4).
        $unsure = UnsureMarkers::settings();
        $segments = [];
        foreach ($shown->segments ?? [] as $s) {
            $words = [];
            foreach (is_array($s['words'] ?? null) ? $s['words'] : [] as $w) {
                if (is_array($w) && isset($w['start_ms'], $w['text'])) {
                    // `u`: the engine was not sure of the word (underlined; a click plays it).
                    $words[] = ['s' => (int) $w['start_ms'], 'e' => (int) ($w['end_ms'] ?? $w['start_ms']), 't' => (string) $w['text'],
                        ...(is_numeric($w['confidence'] ?? null) && (float) $w['confidence'] < $unsure['threshold'] ? ['u' => true] : [])];
                }
            }
            $segments[] = [
                'speaker' => (string) ($s['speaker'] ?? 'Speaker'),
                'channel' => (int) ($s['channel'] ?? 1) === 2 ? 2 : 1,
                'start_ms' => (int) ($s['start_ms'] ?? 0),
                'end_ms' => (int) ($s['end_ms'] ?? 0),
                'text' => (string) ($s['text'] ?? ''),
                'words' => $words,
                'uncertain' => (bool) ($s['uncertain'] ?? false),
                // Double-check: what a second engine heard on this line when it disagreed (shown under it, never merged).
                // "Second engine heard:", never which engine it was (since v1.8.1, D-129).
                'check' => is_array($s['check'] ?? null) && isset($s['check']['text'])
                    ? ['label' => 'Second engine', 'text' => (string) $s['check']['text']] : null,
                // What the engine wrote where a price was mended ("7,500 reals" for riyals, RiyalWords), shown under the line.
                'mended' => implode(' · ', array_column(RiyalWords::mendedIn($s), 'heard')) ?: null,
            ];
        }

        return [
            // The version on screen: what a person types or decides in it is never taken for another one (ViewCaptureSession::saveSegment, decideFix).
            'id' => $shown?->id,
            // Audio in the Trash (Free up space or retention, STO-B) plays nowhere: audioTrash() says so instead.
            'audio_url' => $primary?->isReady() && $record->audio_deleted_at === null ? route('admin.recordings.stream', ['recording' => $primary->id]) : null,
            'segments' => $segments,
            'speaker_names' => app(TranscriptEditor::class)->speakerNames($record),
            'kind' => $shown?->kind->value,
            'status' => $final?->status->value,
            // The meta line's word for a transcript still being made, in the console's language and in lower case like
            // the line's other words ("· processing", "· تیار ہو رہا ہے"); none once it is done.
            'status_label' => $final !== null && $final->status !== TranscriptStatus::Completed ? Str::lower(__($final->status->getLabel())) : null,
            'editable' => $shown !== null && $shown === $final && $final->status === TranscriptStatus::Completed,
            'edited' => $final?->edited_at !== null,
            'language' => __(LanguageChoice::label($final->language ?? $record->language)),
            // The code too (ur, ar…): Urdu lines are set in Nastaliq, Arabic in Naskh.
            'language_code' => LanguageChoice::normalize($final->language ?? $record->language),
            'unsure' => $unsure + ['note_text' => UnsureMarkers::note($unsure['style'])],
            'markers' => $record->markers()->get(['at_ms', 'tag', 'note'])
                ->map(fn (SessionMarker $m): array => ['at_ms' => $m->at_ms, 'tag' => $m->tag, 'note' => $m->note])->values()->all(),
            'pauses' => $record->pauses ?? [],
            // Show as: the Roman Urdu and English views of the final transcript, when they are made (labelled as views).
            'views' => $final !== null && $shown === $final && $final->status === TranscriptStatus::Completed
                ? self::views(app(TranscriptViews::class)->state($final)) : null,
            // Since v1.6.2: views the plan leaves out keep their buttons, with the plan's badge beside them, and open the upgrade sheet.
            'views_locked' => $final !== null && ! TranscriptViews::entitled($final),
            'duration_ms' => max(1, (int) ($record->duration_ms ?? 0), ...array_map(fn (array $s): int => $s['end_ms'], $segments ?: [['end_ms' => 0]])),
            // The waveform is drawn from the audio itself only when the file is small enough to fetch twice.
            'audio_bytes' => $primary?->isReady() ? (int) ($primary->stored_size_bytes ?: $primary->declared_size_bytes) : null,
            // Suggested fixes (P5) still open on the shown final transcript: marked on their words, never applied alone.
            'suggestions' => $shown !== null && $shown === $final ? self::openSuggestions($final) : [],
            'client' => $record->client?->name,
            // Screen moments (v1.5): shown between the lines at their moments and in the Screens tab.
            'screens' => self::screens($record),
            ...self::whoIsWho($record, $final),
        ];
    }

    /**
     * "Who is who?" for somebody who may answer it, on the new page: the voices that lost their names with an earlier version of
     * the text (VoiceNames). Nothing when there is nothing to ask.
     *
     * @return array{who?: array{voices: list<array{label: string, text: string, at_ms: int}>, names: list<string>}}
     */
    private static function whoIsWho(CaptureSession $record, ?Transcript $final): array
    {
        $question = ConsoleV2::library() && ! ConsoleAccess::readOnly() ? VoiceNames::question($record, $final) : null;

        return $question === null ? [] : ['who' => $question];
    }

    /**
     * The views' state as the player gets it: without the model that wrote them, as the page never names a model or
     * its maker (since v1.8.1, D-129). Since Madad `check` comes ready to show (CheckMarks): view => line =>
     * {`notes`: the mark's words in the console's language with the original's words, `text`: the mark behind the line in a
     * copy, `at`: the places in the line to underline}. It comes only with something to check: the page is otherwise the
     * same as without it.
     *
     * @param  array<string, mixed>  $state  TranscriptViews::state()
     * @return array<string, mixed>
     */
    public static function views(array $state): array
    {
        unset($state['model']);
        if (($state['arabic'] ?? null) === null) {
            unset($state['arabic']); // not offered or not made: the page is as it was before there was an Arabic view
        }
        $marks = [];
        foreach (array_keys(TranscriptViews::VIEWS) as $view) {
            foreach (CheckMarks::of($state, $view) as $i => $checks) {
                $marks[$view][$i] = [
                    'notes' => array_map(fn (array $n): array => ['say' => __($n['label']), 'heard' => $n['heard']], CheckMarks::notes($checks)),
                    'text' => CheckMarks::text($checks),
                    'at' => array_values(array_filter(array_column($checks, 'at'))),
                ];
            }
        }
        unset($state['check']);
        if ($marks !== []) {
            // Objects also for line 0 alone: the page reads them by line number.
            $state['check'] = array_map(fn (array $lines): object => (object) $lines, $marks);
        }

        return $state;
    }

    /**
     * The recording's screens in time order, with the console's links to their thumbnail and picture.
     *
     * @return list<array{id: string, index: int, at_ms: int, thumb: string, image: string, description: string|null}>
     */
    public static function screens(CaptureSession $record): array
    {
        return array_values(ScreenStore::ordered($record->id)->get(['id', 'capture_session_id', 'at_ms', 'description'])->values()
            ->map(fn (Screen $s, int $i): array => [
                'id' => $s->id,
                'index' => $i + 1,
                'at_ms' => $s->at_ms,
                'thumb' => route('admin.screens.media', [$s->id, 'thumb']),
                'image' => route('admin.screens.media', [$s->id, 'image']),
                'description' => $s->description,
            ])->all());
    }

    /**
     * The suggestions a person can still accept or dismiss, with their index in the transcript's list (the id
     * `ClientWorkspace::decideFix` takes).
     *
     * @return list<array{id: int, line: int, from: string, to: string, reason: string}>
     */
    public static function openSuggestions(Transcript $transcript): array
    {
        $out = [];
        foreach (is_array($transcript->meta['suggestions'] ?? null) ? $transcript->meta['suggestions'] : [] as $id => $fix) {
            if (is_array($fix) && ($fix['status'] ?? 'open') === 'open' && isset($fix['line'], $fix['from'], $fix['to'])) {
                $out[] = ['id' => (int) $id, 'line' => (int) $fix['line'], 'from' => (string) $fix['from'], 'to' => (string) $fix['to'], 'reason' => (string) ($fix['reason'] ?? '')];
            }
        }

        return $out;
    }
}

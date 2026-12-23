<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Enums\SessionStatus;
use App\Enums\SourceApp;
use App\Enums\SourceDevice;
use App\Enums\TranscriptStatus;
use App\Filament\Resources\CaptureSessions\Tables\CaptureSessionsTable;
use App\Models\CaptureSession;
use App\Models\SessionLabel;
use App\Services\Library\LibraryFilters;
use App\Services\SettingsRepository;
use Illuminate\Support\Carbon;

/**
 * What one recording row shows, the same in the Library, a client's Recordings and the detail beside the list: the
 * app tile, the title, the time, a second line (length · client · label) and a status only when it needs the person.
 */
final class RecordingRow
{
    /**
     * @return array{id: string, title: string, app: string, device: string, tile: string, icon: string, device_icon: string,
     *     time: string, full_time: string, iso: string, meta: string, status: array{label: string, tone: string, icon: string, spin: bool}|null,
     *     progress: array{active: string, steps: list<array{key: string, label: string, state: string, detail: string|null, percent: int|null}>, summary: string}|null,
     *     convert_failed: string|null}
     */
    public static function for(CaptureSession $session): array
    {
        $zone = app(SettingsRepository::class)->consoleTimezone();
        $at = $session->started_at->copy()->setTimezone($zone);
        $labels = $session->relationLoaded('labels') ? $session->labels->map(fn (SessionLabel $l): string => $l->label)->all() : [];
        $with = $session->client->name ?? ($session->caller_name !== null && $session->caller_name !== '' ? $session->caller_name : null);
        $progress = RecordingProgress::for($session);
        $conversion = $progress === null ? RecordingProgress::conversion($session) : null;

        return [
            'id' => (string) $session->id,
            'title' => $session->displayTitle(),
            // In the console's language ("WhatsApp · Galaxy S25"); a device's own name stays as it is. A file that came in
            // as a file reads Imported, as in the new Library.
            'app' => LibraryFilters::source($session->source_app->value, $session->origin) === 'imported' ? __('Imported') : __($session->source_app->getLabel()),
            'device' => $session->device !== null ? CaptureSessionsTable::deviceLabel($session) : __(CaptureSessionsTable::deviceLabel($session)),
            'tile' => self::tile($session->source_app),
            'icon' => self::appIcon($session->source_app),
            'device_icon' => self::deviceIcon($session->source_device),
            'time' => self::shortTime($at, $zone),
            'full_time' => ConsoleDates::dateTime($at, Shell::timeFormat()),
            'iso' => $session->started_at->toIso8601ZuluString(),
            'meta' => implode(' · ', array_filter([CaptureSessionsTable::duration($session->duration_ms), $with, $labels[0] ?? null])),
            'status' => self::status($session),
            // Since v1.5 (Phase 1C): Upload · Transcribing · Improving while one of them is moving.
            'progress' => $progress,
            // Since U19: "Couldn't convert to Roman Urdu" when the view it opens in could not be made.
            'convert_failed' => $conversion !== null && $conversion['state'] === 'failed' ? $conversion['label'] : null,
        ];
    }

    /** Today's recordings show the time; older ones the day, with the year when it is not this year (ConsoleDates). */
    public static function shortTime(Carbon $at, string $zone): string
    {
        $now = Carbon::now($zone);
        if ($at->isSameDay($now)) {
            return ConsoleDates::time($at, Shell::timeFormat());
        }

        return $at->year === $now->year ? ConsoleDates::day($at) : ConsoleDates::date($at);
    }

    /**
     * The one status a row may carry: never "Completed", only what needs the person or is still moving.
     *
     * @return array{label: string, tone: string, icon: string, spin: bool}|null
     */
    public static function status(CaptureSession $session): ?array
    {
        if ($session->hasNoAudio()) {
            return ['label' => 'No audio', 'tone' => 'neutral', 'icon' => 'heroicon-o-speaker-x-mark', 'spin' => false];
        }
        $final = $session->relationLoaded('finalTranscript') ? $session->finalTranscript : $session->finalTranscript()->first();

        return match (true) {
            // Since 2.0.0-z: waiting only once the call is over (LibraryFilters::isWaiting); a call still being recorded is
            // not uploaded yet, as the v2 rows and every app say.
            $session->status === SessionStatus::Recording && LibraryFilters::isWaiting($session->status->value, $session->ended_at?->getTimestamp(),
                $session->started_at->getTimestamp(), now()->getTimestamp()) => ['label' => 'Waiting', 'tone' => 'brand', 'icon' => 'heroicon-o-clock', 'spin' => false],
            $session->status === SessionStatus::Recording => ['label' => 'Waiting to upload', 'tone' => 'neutral', 'icon' => 'heroicon-o-arrow-up-tray', 'spin' => false],
            // Since v1.8 (contract 1.8.0-e): kept as audio, transcribed when the person asks.
            $session->status === SessionStatus::AudioOnly => ['label' => 'Audio only', 'tone' => 'neutral', 'icon' => 'heroicon-o-speaker-wave', 'spin' => false],
            $session->status === SessionStatus::Uploading => ['label' => 'Uploading', 'tone' => 'brand', 'icon' => 'heroicon-o-arrow-path', 'spin' => CaptureSessionsTable::isPending($session)],
            $session->status === SessionStatus::Failed, $final?->status === TranscriptStatus::Failed => ['label' => 'Failed', 'tone' => 'danger', 'icon' => 'heroicon-o-exclamation-circle', 'spin' => false],
            $session->status === SessionStatus::Processing,
            in_array($final?->status, [TranscriptStatus::Pending, TranscriptStatus::Submitted, TranscriptStatus::Processing], true) => ['label' => 'Transcribing', 'tone' => 'brand', 'icon' => 'heroicon-o-arrow-path', 'spin' => CaptureSessionsTable::isPending($session)],
            default => null,
        };
    }

    /** The app's colour family for its tile (the phone draws the installed app's icon on a 12 % tint). */
    public static function tile(SourceApp $app): string
    {
        return match ($app) {
            SourceApp::WhatsApp, SourceApp::WhatsAppBusiness, SourceApp::WhatsAppWeb, SourceApp::Signal => 'green',
            SourceApp::GoogleMeet, SourceApp::Zoom => 'teal',
            SourceApp::MicrosoftTeams, SourceApp::Slack, SourceApp::Discord, SourceApp::Messenger, SourceApp::Instagram => 'violet',
            SourceApp::Telegram, SourceApp::Skype, SourceApp::VoiceNote, SourceApp::PhoneCall => 'indigo',
            SourceApp::Other => 'slate',
        };
    }

    /** Filled icons on the tile, as the phone's rows. */
    public static function appIcon(SourceApp $app): string
    {
        return match ($app) {
            SourceApp::WhatsApp, SourceApp::Telegram, SourceApp::Signal, SourceApp::Messenger, SourceApp::Instagram, SourceApp::Slack, SourceApp::Discord => 'heroicon-s-chat-bubble-left-right',
            SourceApp::WhatsAppBusiness => 'heroicon-s-building-storefront',
            SourceApp::WhatsAppWeb => 'heroicon-s-globe-alt',
            SourceApp::GoogleMeet, SourceApp::Zoom, SourceApp::Skype, SourceApp::MicrosoftTeams => 'heroicon-s-video-camera',
            SourceApp::PhoneCall => 'heroicon-s-phone',
            SourceApp::VoiceNote => 'heroicon-s-microphone',
            SourceApp::Other => 'heroicon-s-musical-note',
        };
    }

    public static function deviceIcon(SourceDevice $device): string
    {
        return match ($device) {
            SourceDevice::Phone => 'heroicon-s-device-phone-mobile',
            SourceDevice::Desktop => 'heroicon-s-computer-desktop',
            SourceDevice::Web => 'heroicon-s-globe-alt',
        };
    }
}

<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Enums\RecordingRole;
use App\Enums\SessionStatus;
use App\Enums\SourceDevice;
use App\Enums\TranscriptErrorCode;
use App\Enums\TranscriptStatus;
use App\Enums\UploadStatus;
use App\Filament\Resources\CaptureSessions\Tables\CaptureSessionsTable;
use App\Models\CaptureSession;
use App\Models\Recording;
use App\Services\ChunkedUploadService;
use App\Support\Brand;
use Illuminate\Database\Eloquent\Collection;

/**
 * "Failed uploads (N)" in plain words (since v1.6, P5.3): for each recording of that smart view, what went wrong, what
 * happens next, and which button helps: Retry (transcribe it again, or pick the file again for an upload from this
 * browser) or only Delete when nothing here can fix it. Never the provider's raw error.
 */
final class FailedUpload
{
    /** Retry transcribes the recording again (its audio is on the server). */
    public const RETRY_TRANSCRIBE = 'transcribe';

    /** Retry opens the file picker: an upload from this browser carries on where it stopped. */
    public const RETRY_UPLOAD = 'upload';

    /**
     * Why [$session] is in Failed uploads, or null when it is not.
     *
     * @return array{title: string, detail: string, retry: string|null}|null
     */
    public static function for(CaptureSession $session): ?array
    {
        $recordings = self::recordings($session);
        $primary = $recordings->first(fn (Recording $r): bool => $r->role === RecordingRole::Primary);
        $uploadFailed = $recordings->contains(fn (Recording $r): bool => $r->upload_status === UploadStatus::Failed);
        if ($uploadFailed && $primary?->isReady() !== true) {
            return self::upload($session, $recordings->first(fn (Recording $r): bool => $r->upload_status === UploadStatus::Failed));
        }
        if ($session->status !== SessionStatus::Failed) {
            return null;
        }
        $final = $session->relationLoaded('finalTranscript') ? $session->finalTranscript : $session->finalTranscript()->first();
        if ($primary?->isReady() !== true) {
            return self::upload($session, $primary);
        }
        $code = $final?->status === TranscriptStatus::Failed ? TranscriptErrorCode::tryFrom((string) $final->error_code) : null;

        return match ($code) {
            TranscriptErrorCode::NoAudio => ['title' => 'No sound was recorded',
                'detail' => 'Nothing could be heard in it, so there is nothing to transcribe. Check the microphone or call capture on the device that recorded it.', 'retry' => null],
            TranscriptErrorCode::NeedsTranscriptionKey => ['title' => 'Your plan transcribes with your own key',
                'detail' => 'Add your free Groq key in Settings › Transcription key, then press Retry.', 'retry' => self::RETRY_TRANSCRIBE],
            TranscriptErrorCode::OwnKeyRejected => ['title' => 'Groq did not accept your key',
                'detail' => 'Check it in Settings › Transcription key, then press Retry.', 'retry' => self::RETRY_TRANSCRIBE],
            TranscriptErrorCode::BudgetExceeded => ['title' => 'The monthly transcription limit was reached',
                'detail' => 'Press Retry once the limit is raised or the new month starts.', 'retry' => self::RETRY_TRANSCRIBE],
            TranscriptErrorCode::TurnedOff => ['title' => 'Transcription is turned off for now',
                'detail' => 'The person who runs this server turned it off. Your audio is safe: press Retry once it is back on.', 'retry' => self::RETRY_TRANSCRIBE],
            TranscriptErrorCode::RecordingMissing => ['title' => 'The audio is missing',
                'detail' => 'The recording did not fully reach the server, or it is no longer stored. The device that recorded it sends it again if it still has it; otherwise delete it.', 'retry' => null],
            TranscriptErrorCode::ProviderNotConfigured => ['title' => 'Transcription is not set up',
                'detail' => 'No speech engine is set up for this language yet. Press Retry once one is.', 'retry' => self::RETRY_TRANSCRIBE],
            default => ['title' => 'The transcript could not be made',
                'detail' => 'The speech engines could not transcribe it this time (they may have been busy or down). Your audio is safe: press Retry.', 'retry' => self::RETRY_TRANSCRIBE],
        };
    }

    /**
     * Its recordings. A row of a list has what is asked here already, its sound itself and whether an upload of it failed
     * (LibraryItemResource::withUploadFailed), and asks only when another of its recordings is the one that failed.
     *
     * @return Collection<int, Recording>
     */
    private static function recordings(CaptureSession $session): Collection
    {
        if ($session->relationLoaded('recordings')) {
            return $session->recordings;
        }
        if ($session->relationLoaded('primaryRecording') && array_key_exists('upload_failed', $session->getAttributes())) {
            $primary = $session->primaryRecording;
            if (! $session->getAttribute('upload_failed') || $primary?->upload_status === UploadStatus::Failed || $primary?->isReady() === true) {
                return new Collection($primary === null ? [] : [$primary]);
            }
        }

        return $session->recordings()->get();
    }

    /** @return array{title: string, detail: string, retry: string|null} */
    private static function upload(CaptureSession $session, ?Recording $recording): array
    {
        // An upload abandoned for a week loses its parts and its recording (Recording::pruning): nothing here can carry
        // it on, so no Retry.
        if ($recording === null) {
            return ['title' => 'The upload did not finish',
                'detail' => 'Nothing more arrived for a week, so the part that did was removed. '
                    .($session->source_device === SourceDevice::Web ? 'Upload the file again if you still have it, and delete this one.' : 'Delete this one.'),
                'retry' => null];
        }
        $damaged = $recording->error === ChunkedUploadService::VERIFICATION_FAILED;
        if ($session->source_device === SourceDevice::Web) {
            return ['title' => $damaged ? 'The file arrived damaged' : 'The upload did not finish',
                'detail' => 'Press Retry and choose the same file again: the upload carries on where it stopped.', 'retry' => self::RETRY_UPLOAD];
        }
        $device = CaptureSessionsTable::deviceLabel($session);

        return ['title' => $damaged ? 'The file arrived damaged' : 'The upload did not finish',
            'detail' => "{$device} sends it again by itself the next time ".Brand::name().' is open there and online. Nothing to do here unless you want to delete it.',
            'retry' => null];
    }
}

<?php

declare(strict_types=1);

namespace App\Mail;

use App\Filament\Auth\EditProfile;
use App\Filament\Resources\CaptureSessions\CaptureSessionResource;
use App\Models\CaptureSession;
use App\Models\User;
use App\Support\MailDates;
use Illuminate\Support\Carbon;

/**
 * Recordings move to Trash in 3 days (STO-A, Keep recordings for): how many lose their audio or go whole, on which day
 * and at about what time, how long Trash keeps them, and two buttons (Open recordings · Keep recordings for). In English
 * or Urdu, the language the person chose for the apps; the day and time in their zone, on their clock (MailDates). Counts only, never a recording's name or words. It is a data-safety notice: it comes
 * even when Usage & limits emails are off, at most once a day (RetentionPolicy::warn).
 */
final class RetentionWarningMail extends AccountMail
{
    public function __construct(
        public readonly string $language,
        public readonly int $deleted,
        public readonly int $audio,
        public readonly string $day,
        public readonly string $time,
        public readonly string $trash,
        public readonly string $recordingsUrl,
        public readonly string $settingsUrl,
    ) {
        $this->locale($language);
    }

    /** The email to [$for] for [$deleted] recordings going whole and [$audio] losing their audio, moving at [$at]. */
    public static function make(User $for, int $deleted, int $audio, Carbon $at): self
    {
        $language = $for->preferredLocale();

        return new self($language, $deleted, $audio, MailDates::weekday($at, $for), MailDates::time($at, $for), CaptureSession::binWords($language),
            CaptureSessionResource::getUrl('index', panel: 'app'), EditProfile::settingsUrl('storage'));
    }

    protected function subjectLine(): string
    {
        return $this->deleted > 0
            ? trans_choice(':count recording will be deleted in 3 days|:count recordings will be deleted in 3 days', $this->deleted, ['count' => $this->deleted], $this->language)
            : trans_choice(':count recording will lose its audio in 3 days|:count recordings will lose their audio in 3 days', $this->audio, ['count' => $this->audio], $this->language);
    }

    protected function template(): string
    {
        return 'mail.retention-warning';
    }

    protected function data(): array
    {
        $l = $this->language;
        $lines = [];
        if ($this->deleted > 0) {
            $lines[] = trans_choice('On :day, around :time, :count recording moves to Trash with its transcript and notes.|On :day, around :time, :count recordings move to Trash with their transcripts and notes.', $this->deleted, ['count' => $this->deleted, 'day' => $this->day, 'time' => $this->time], $l);
        }
        if ($this->audio > 0) {
            $lines[] = $this->deleted > 0
                ? trans_choice(':count recording you sent to a teammate loses only its audio; its transcript stays.|:count recordings you sent to teammates lose only their audio; their transcripts stay.', $this->audio, ['count' => $this->audio], $l)
                : trans_choice('On :day, around :time, the audio of :count recording moves to Trash. Its transcript and notes stay.|On :day, around :time, the audio of :count recordings moves to Trash. Their transcripts and notes stay.', $this->audio, ['count' => $this->audio, 'day' => $this->day, 'time' => $this->time], $l);
        }

        return [
            'rtl' => $l === 'ur',
            'heading' => $this->subjectLine(),
            'lines' => $lines,
            'trashLine' => __('Trash keeps them for :trash, so you can still bring them back. After that they are erased for good.', ['trash' => $this->trash], $l),
            'keep' => __('Mark the ones you need as Keep forever, or keep a whole project in its settings.', [], $l),
            'recordingsUrl' => $this->recordingsUrl,
            'recordingsLabel' => __('Open recordings', [], $l),
            'settingsUrl' => $this->settingsUrl,
            'settingsLabel' => __('Choose how long to keep recordings', [], $l),
            'why' => __('You get this email because recordings of yours are about to be deleted. It comes even when usage emails are off, so nothing is lost without a warning.', [], $l),
        ];
    }
}

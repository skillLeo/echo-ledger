<?php

declare(strict_types=1);

namespace App\Filament\Concerns;

use App\Enums\RetranscribeStatus;
use App\Enums\TranscriptErrorCode;
use App\Enums\TranscriptStatus;
use App\Exceptions\ApiError;
use App\Exceptions\RetranscribeRefused;
use App\Filament\Auth\EditProfile;
use App\Filament\Support\ConsoleDates;
use App\Models\RetranscribeJob;
use App\Models\User;
use App\Services\EngineWait;
use App\Services\SettingsRepository;
use App\Services\TranscriptImprover;
use App\Services\Workspaces\ConsoleAccess;
use App\Stt\ChannelLanguage;
use App\Stt\LanguageChoice;
use App\Support\Limits;
use Filament\Actions\Action;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Text;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Locked;
use RuntimeException;

/**
 * Improve a transcript on the new recording page (RTX-01), as the apps' (improve.tsx, lib/improve.ts): the one line over
 * the transcript, and the sheet that starts one (More › Re-transcribe…). It goes through TranscriptImprover, as the
 * apps' POST /api/sessions/{id}/improve does, so a run started here or in an app is the same job everywhere.
 *
 * The line: a quick transcript (one a backup engine wrote) offers Improve; while a run waits or runs, how far it is,
 * with Cancel unless the run is the recording's only transcript; then "Better transcript ready" over the better
 * transcript, or that it failed and why, with Try again where trying again can help (or the Groq key's settings).
 * More › Versions lists the transcript and the versions an Improve replaced (kept 30 days), each with Use this
 * version. Only for the person's own recording, and never read-only.
 */
trait ImprovesTranscript
{
    /** How long "Better transcript ready" stays after the run ended, when this page did not see it run. */
    private const DONE_SHOWN_SECONDS = 600;

    /** How long a failure stays, when this page did not see it run. */
    private const FAILED_SHOWN_SECONDS = 86_400;

    /** Starts a minute per person, as the API's `transcribe` limit. */
    private const STARTS_PER_MINUTE = 30;

    /** Failures another try cannot fix (the apps' NOT_FIXED_BY_TRYING_AGAIN). */
    private const NOT_FIXED_BY_TRYING_AGAIN = ['no_audio', 'needs_transcription_key', 'own_key_rejected', 'budget_exceeded', 'provider_not_configured', 'recording_missing'];

    /** This page started the Improve or saw it run: its end shows however long ago it was. */
    #[Locked]
    public bool $improveWatched = false;

    /** Why this page's last start or Try again was refused (busy, cannot_retranscribe, rate_limited, improved_often, needs_transcription_key, budget_exceeded, later), or null. */
    #[Locked]
    public ?string $improveRefusal = null;

    /** This page's last Cancel did not stop it. */
    #[Locked]
    public bool $improveCancelFailed = false;

    /** This page's Cancel stopped it: a screen reader hears that the transcript is unchanged. */
    #[Locked]
    public bool $improveStopped = false;

    /** This page started it: a screen reader hears the start too, not only the end. */
    #[Locked]
    public bool $improveActed = false;

    /** Why this page's last Use this version did not switch (busy, gone, later), or null. */
    #[Locked]
    public ?string $versionProblem = null;

    /** @var list<array<string, mixed>>|null this request's versions, read once */
    private ?array $versionsRead = null;

    /** Improve transcript (More › Re-transcribe…, and the line's Improve): Language, Speakers where used, the plan minutes. */
    public function improveAction(): Action
    {
        return Action::make('improve')
            ->label(__('Re-transcribe…'))
            ->icon(Heroicon::OutlinedLanguage)
            ->modalHeading(__('Improve transcript'))
            ->modalWidth('md')
            ->visible(fn (): bool => $this->improveOffered())
            ->fillForm(fn (): array => ['language' => LanguageChoice::normalize($this->session()->language) ?? '', 'speakers' => 'auto'])
            ->schema(function (): array {
                $offer = app(TranscriptImprover::class)->overview($this->session());
                $minutes = $offer['estimate_minutes'];

                return array_values(array_filter([
                    Select::make('language')->label(__('Language'))->options(self::improveLanguages())->selectablePlaceholder(false)->live()
                        ->helperText(fn (?string $state): ?string => match (true) {
                            ($state ?? '') === '' => __('Urdu, English, Roman Urdu, Arabic or mixed'),
                            // English only on a recording with Urdu in it would translate the Urdu (said before it runs).
                            $state === 'en' && $this->hasUrdu() => __('English only would translate the Urdu in this recording into English. Choose Urdu (with English words) to keep what was said.'),
                            default => null,
                        }),
                    $offer['speakers_supported']
                        ? Radio::make('speakers')->label(__('Speakers'))->inline()->required()
                            ->options(['auto' => __('Auto'), '2' => '2', '3' => __('3 or more')])
                        : null,
                    $minutes !== null ? Text::make(trans_choice('Uses about :count min of your plan.', $minutes, ['count' => $minutes])) : null,
                ]));
            })
            ->modalSubmitActionLabel(__('Improve'))
            ->action(function (array $data): void {
                $speakers = is_numeric($data['speakers'] ?? null) ? (int) $data['speakers'] : null;
                $this->startImprove(['language' => ($data['language'] ?? '') === '' ? 'auto' : (string) $data['language'], 'speakers' => $speakers]);
            });
    }

    /** Try again after a failure: the failed run's own language and speakers. */
    public function retryImprove(): void
    {
        if (! $this->canImprove()) {
            return;
        }
        $job = app(TranscriptImprover::class)->latest($this->session());
        $this->startImprove($job instanceof RetranscribeJob ? ['language' => $job->language ?? 'auto', 'speakers' => $job->speakers] : []);
    }

    /** Cancel: the run stops and the transcript stays as it was; when it cannot, the line says so under it. */
    public function cancelImprove(): void
    {
        if (! $this->canImprove()) {
            return;
        }
        $this->improveCancelFailed = false;
        try {
            app(TranscriptImprover::class)->cancel($this->session());
            $this->improveStopped = true;
        } catch (RetranscribeRefused $e) {
            // It ended meanwhile: the line shows how it ended.
            $this->improveCancelFailed = $e->errorCode !== 'not_running';
        } catch (LockTimeoutException) {
            $this->improveCancelFailed = true;
        }
    }

    /**
     * The line's poll while a run waits or runs: this page has seen it run. Once it has ended, the player (which the page
     * does not draw again) gets the transcript on screen now: the better one when it is done.
     */
    public function refreshImprove(): void
    {
        $this->improveWatched = true;
        $job = app(TranscriptImprover::class)->latest($this->session()->refresh());
        if (! $job instanceof RetranscribeJob || ! $job->status->isActive()) {
            $this->pushPlayer();
        }
    }

    /**
     * The line over the transcript, or null for none (the apps' improveLine, case for case).
     *
     * @return array{kind: 'quick'|'running'|'done'|'failed', progress?: int, cancellable?: bool, why?: string|null, key?: string|null, retry?: bool}|null
     */
    public function improveLine(): ?array
    {
        if (! $this->canImprove()) {
            return null;
        }
        $session = $this->session();
        $job = app(TranscriptImprover::class)->latest($session);
        if ($job instanceof RetranscribeJob && $job->status->isActive()) {
            return ['kind' => 'running', 'progress' => max(0, min(99, (int) $job->progress)), 'cancellable' => $job->previous_transcript_id !== null];
        }
        if ($this->improveRefusal !== null) {
            return ['kind' => 'failed', 'why' => __(self::refusalWords($this->improveRefusal), ['count' => TranscriptImprover::STARTS_A_DAY]), 'key' => $this->improveRefusal === 'needs_transcription_key' ? 'add' : null,
                'retry' => in_array($this->improveRefusal, ['busy', 'rate_limited', 'later'], true)];
        }
        $ended = $job?->finished_at;
        $within = fn (int $seconds): bool => $this->improveWatched || ($ended !== null && ! $ended->isFuture() && $ended->diffInSeconds(now()) <= $seconds);
        if ($job?->status === RetranscribeStatus::Failed && $within(self::FAILED_SHOWN_SECONDS)) {
            $code = $job->error_code;

            return ['kind' => 'failed', 'why' => __(TranscriptErrorCode::plainWords(TranscriptErrorCode::tryFrom((string) $code))),
                'key' => match ($code) {
                    'needs_transcription_key' => 'add',
                    'own_key_rejected' => 'check',
                    default => null,
                },
                'retry' => ! in_array($code, self::NOT_FIXED_BY_TRYING_AGAIN, true)];
        }
        if ($job?->status === RetranscribeStatus::Done && $within(self::DONE_SHOWN_SECONDS)) {
            // Only over the better transcript: over the one it replaced (Use this version) there is no line.
            return $job->transcript_id !== null && $job->transcript_id === $session->finalTranscript?->id ? ['kind' => 'done'] : null;
        }
        $final = $session->finalTranscript;

        return $final?->status === TranscriptStatus::Completed && EngineWait::fields($final)['backup_engine'] ? ['kind' => 'quick'] : null;
    }

    /**
     * Improve can be started now (More › Re-transcribe…, and the language chip, as the apps'): not while one waits or
     * runs (one at a time; the line has its Cancel).
     */
    public function improveOffered(): bool
    {
        return $this->canImprove() && ! app(TranscriptImprover::class)->running($this->session()) instanceof RetranscribeJob;
    }

    /** The settings page where the Groq key is added or checked. */
    public function improveKeyUrl(): string
    {
        return EditProfile::settingsUrl('transcription-key');
    }

    /** More › Versions, once an earlier version is kept: each with Use this version (the apps' VersionsDialog). */
    public function versionsAction(): Action
    {
        return Action::make('versions')
            ->label(__('Versions'))
            ->icon(Heroicon::OutlinedRectangleStack)
            ->modalHeading(__('Versions'))
            ->modalWidth('md')
            // While open it stays, as the apps' dialog: a version whose days ran out meanwhile says why, and that none is left.
            ->visible(fn (): bool => $this->canImprove() && (in_array('versions', array_column($this->mountedActions, 'name'), true)
                || collect($this->transcriptVersions())->contains(fn (array $v): bool => ! $v['current'])))
            ->mountUsing(function (): void {
                $this->versionProblem = null;
            })
            ->modalContent(fn (): View => view('filament.v2.recording-versions'))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('Close'));
    }

    /** Use this version: it becomes the transcript, the player shows it, and the dialog closes; or why it could not. */
    public function useTranscriptVersion(string $transcriptId): void
    {
        if (! $this->canImprove()) {
            return;
        }
        $this->versionProblem = null;
        try {
            app(TranscriptImprover::class)->useVersion($this->session(), $transcriptId);
        } catch (RetranscribeRefused $e) {
            $this->versionProblem = match ($e->errorCode) {
                'busy' => 'busy',
                'not_found' => 'gone',
                default => 'later',
            };
            $this->versionsRead = null;

            return;
        } catch (LockTimeoutException) {
            $this->versionProblem = 'busy';

            return;
        }
        $this->versionsRead = null;
        $this->unmountAction();
        $this->pushPlayer();
    }

    /**
     * The transcript and its earlier versions, newest first, each with its line under the language: the day it was made,
     * and Current or the day it is kept until.
     *
     * @return list<array{transcript_id: string, current: bool, language: string|null, about: string}>
     */
    public function transcriptVersions(): array
    {
        if ($this->versionsRead !== null) {
            return $this->versionsRead;
        }
        if (! $this->canImprove()) {
            return [];
        }
        $zone = app(SettingsRepository::class)->consoleTimezone();
        $day = fn (?string $at): ?string => $at !== null ? ConsoleDates::day(Carbon::parse($at)->setTimezone($zone)) : null;

        return $this->versionsRead = array_map(fn (array $v): array => [
            'transcript_id' => (string) $v['transcript_id'],
            'current' => (bool) $v['current'],
            'language' => $v['language'],
            'about' => implode(' · ', array_filter([
                $day($v['completed_at']),
                $v['current'] ? __('Current') : (($kept = $day($v['kept_until'])) !== null ? __('Kept until :date', ['date' => $kept]) : null),
            ])),
        ], app(TranscriptImprover::class)->versions($this->session()));
    }

    /** Why a switch failed, in the apps' words. */
    public function versionProblemWords(): string
    {
        return match ($this->versionProblem) {
            'busy' => 'Another change to this recording is still being made. Try again in a moment.',
            'gone' => 'That version is no longer kept.',
            default => 'Try again in a moment.',
        };
    }

    /** @param  array{language?: string|null, speakers?: int|null}  $choice */
    private function startImprove(array $choice): void
    {
        if (! $this->canImprove()) {
            return;
        }
        $this->improveRefusal = null;
        $this->improveCancelFailed = false;
        $this->improveStopped = false;
        $person = auth()->user();
        // As many starts a minute as the apps' API allows (throttle:transcribe): Cancel and start again is no way round it.
        $key = 'improve:'.auth()->id();
        if (! Limits::take($key, self::STARTS_PER_MINUTE, 60)) {
            $this->improveRefusal = 'rate_limited';

            return;
        }
        try {
            app(TranscriptImprover::class)->start($this->session(), $choice, $person instanceof User ? $person : null);
            $this->improveWatched = true;
            $this->improveActed = true;
        } catch (LockTimeoutException) {
            $this->improveRefusal = 'busy';
        } catch (RetranscribeRefused $e) {
            $this->improveRefusal = in_array($e->errorCode, ['busy', 'cannot_retranscribe'], true) ? $e->errorCode : 'later';
        } catch (ApiError $e) {
            // An audio-only recording starts as Transcribe does: no key yet on a plan that needs one, or the month's limit.
            // Any recording: as often as one is improved in a day.
            $this->improveRefusal = in_array($e->apiCode(), ['needs_transcription_key', 'budget_exceeded', 'rate_limited', 'improved_often'], true) ? $e->apiCode() : 'later';
        } catch (RuntimeException) {
            $this->improveRefusal = 'later';
        }
    }

    /** Only the person's own recording, with its audio, and never in a read-only console. */
    private function canImprove(): bool
    {
        $session = $this->session();

        return ! ConsoleAccess::readOnly() && $session->user_id === auth()->id() && $session->primaryRecording?->isReady() === true && ! $session->hasNoAudio();
    }

    private function hasUrdu(): bool
    {
        $final = $this->session()->finalTranscript;

        return ChannelLanguage::hasUrdu($final?->language, (string) ($final?->text ?: implode(' ', array_column($final->segments ?? [], 'text'))));
    }

    /**
     * Auto (recommended) first, then the recording languages, as the apps' sheet.
     *
     * @return array<string, mixed>
     */
    private static function improveLanguages(): array
    {
        $options = LanguageChoice::selectOptions();
        $options[''] = __('Auto (recommended)');

        return ['' => $options[''], ...array_diff_key($options, ['' => true])];
    }

    /** Why a start was refused, in the apps' words (improve.tsx refusalWords). */
    private static function refusalWords(string $code): string
    {
        return match ($code) {
            'busy' => 'Another change to this recording is still being made. Try again in a moment.',
            'cannot_retranscribe' => "This recording can't be improved yet.",
            'rate_limited' => 'Too many tries. Wait a minute, then try again.',
            'improved_often' => TranscriptImprover::TOO_OFTEN,
            'needs_transcription_key' => TranscriptErrorCode::plainWords(TranscriptErrorCode::NeedsTranscriptionKey),
            'budget_exceeded' => TranscriptErrorCode::plainWords(TranscriptErrorCode::BudgetExceeded),
            default => 'Try again in a moment.',
        };
    }
}

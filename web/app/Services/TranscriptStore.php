<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\SessionStatus;
use App\Enums\SttProviderKey;
use App\Enums\TranscriptErrorCode;
use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Jobs\DoubleCheckJob;
use App\Jobs\EngineFallbackJob;
use App\Jobs\ScoreAccuracyJob;
use App\Jobs\ShortNoteCheckJob;
use App\Jobs\TranscribeFinalJob;
use App\Models\Transcript;
use App\Models\TranscriptRevision;
use App\Services\ClientAi\ClientWorkspace;
use App\Services\Health\AlarmKind;
use App\Services\Health\ErrorAlerts;
use App\Services\Titles\AutoTitles;
use App\Services\Usage\UsageLedger;
use App\Services\Views\TranscriptViews;
use App\Services\Workspaces\PlanLimits;
use App\Stt\Data\NormalizedTranscript;
use App\Stt\Data\Segment;
use App\Stt\HindiLines;
use App\Stt\LanguageChoice;
use App\Stt\LanguageRouter;
use App\Stt\ScriptCheck;
use App\Stt\Support\PartCache;
use App\Stt\TranscriptNormalizer;
use App\Support\HindiLetters;
use Closure;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;

/** Persists normalized transcripts and keeps the parent session status in step. */
final class TranscriptStore
{
    public function __construct(private readonly UsageLedger $ledger, private readonly TranscriptEditor $editor, private readonly SettingsRepository $settings) {}

    public function complete(Transcript $transcript, NormalizedTranscript $result): Transcript
    {
        // The engine answered for the whole recording: the parts kept for a run that had to wait are not needed.
        app(PartCache::class)->forget($transcript->id);
        // The right language every time: a result in a language the recording may not use, or in Hindi letters, is
        // run once more with the language forced (the billed first run stays in the usage ledger).
        if (($forced = $this->forcedLanguage($transcript, $result)) !== null) {
            return $this->rerunForced($transcript, $result, $forced[0], $forced[1]);
        }
        if ($this->bringsNothing($transcript, $result) && $this->keepsFirst($transcript, $result)) {
            return $transcript->refresh();
        }
        // Since v1.5 (Phase 1C): Auto heard a language whose own engine is another one (Arabic → ElevenLabs Scribe):
        // run it there; this first run stays as the second opinion of the short-note check.
        if (($engine = $this->rerouteEngine($transcript, $result)) !== null) {
            // This run is billed first: the second one has to fit in what is left after it. When it may not start (the
            // server's limit, the admin's switch), this finished result is the transcript (since GT-01). The question is
            // asked as the second run's own job will ask it: with this run as an earlier one, which took the person's
            // minutes (UsageLedger::minutesTaken), so the plan's limit does not stop it here either.
            // With the transcript's row held, so a run that was stopped, or that somebody else went on with, takes no minutes.
            $asked = DB::transaction(function () use ($transcript, $result, $engine): ?array {
                $now = Transcript::query()->whereKey($transcript->id)->lockForUpdate()->first();
                if ($now === null || $transcript->wentOn($now)) {
                    return null;
                }
                $this->ledger->recordFinal($transcript, $result);
                $meta = ($transcript->isDirty('meta') ? $transcript->meta : $now->meta) ?? [];
                $next = (clone $transcript)->fill(['meta' => array_merge($meta, $transcript->earlierRuns())]);

                return ['meta' => $meta, 'refused' => app(PlanLimits::class)->refusesFinal($next, $transcript->captureSession, $engine)];
            });
            if ($asked === null) {
                return $this->tooLate($transcript, $result);
            }
            if ($asked['refused'] === null) {
                return $this->rerouteDetected($transcript, $result, $engine);
            }
            $transcript->fill(['meta' => self::keptFirst($asked['meta'], $transcript->provider, $engine->value, $asked['refused'])]);
        }
        $detected = LanguageChoice::fromDetected($result->language);
        $segments = $result->segmentsArray();
        $text = $result->text;
        $asked = $transcript->submitted_at ?? $transcript->attempt_started_at;
        if ($asked !== null && ($engine = self::ourEngine($transcript)) !== null) {
            ErrorAlerts::companyWorks($engine->value, $asked->getTimestamp());
        }
        $meta = array_merge($result->meta, array_filter(['detected_language' => $result->language]));

        return $this->store($transcript, $detected, $text, $segments, $meta, $result);
    }

    /**
     * Stores a finished result as the transcript, and starts what follows one (vocabulary, checks, views, title, notes).
     * [$bill]: the run to bill, or null for one billed before (restoreFirst). [$before]: what is saved with it, only when
     * nobody else went on with the transcript. [$quietInTrash]: nothing follows when the recording is in Trash by now.
     *
     * @param  list<array<string, mixed>>  $segments
     * @param  array<string, mixed>  $resultMeta
     */
    private function store(Transcript $transcript, ?string $detected, string $text, array $segments, array $resultMeta, ?NormalizedTranscript $bill, ?Closure $before = null, bool $quietInTrash = false): Transcript
    {
        // Hindi letters that are still there are written in Urdu letters and marked, however the result came here, also a line
        // or two in a long call, and in captions: nobody reads them from here on. An answer without lines gets one, for its mark.
        if ($segments === [] && HindiLetters::has($text)) {
            $segments = [(new Segment(1, TranscriptNormalizer::speakerFor(1, 1), 0, (int) $transcript->captureSession->duration_ms, $text))->toArray()];
        }
        [$marked, $flagged] = self::flagDevanagari($segments);
        if ($flagged > 0) {
            $resultMeta['wrong_script_segments'] = $flagged;
        }
        if ($flagged > 0 || HindiLetters::has($text)) {
            [$segments, $text] = [$marked, TranscriptEditor::plainText($marked)];
        }
        $late = DB::transaction(function () use ($transcript, $detected, $text, $segments, $flagged, $resultMeta, $bill, $before): bool {
            // Since 2.1 (RTX-01): a run that was stopped (DELETE /improve) while its engine finished is gone: nothing of
            // it is stored, and the recording keeps the transcript it had. One somebody else went on with since it was read
            // (the engine's message and the hourly check at once) is stored and billed once. Words are never lost: those
            // that arrive after the run was only marked failed are saved.
            $now = Transcript::query()->whereKey($transcript->id)->lockForUpdate()->first();
            if ($now === null || ($transcript->kind !== TranscriptKind::Live && $transcript->wentOn($now))) {
                return true;
            }
            $meta = array_merge(($transcript->isDirty('meta') ? $transcript->meta : $now->meta) ?? [], $resultMeta);
            unset($meta['first_result']); // the second run answered (rerouteDetected): the first one is not needed whole
            if ($flagged === 0) {
                unset($meta['wrong_script_segments']); // of a result before this one
            }
            if ($before !== null) {
                $before();
            }
            // Since v1.5: no longer waiting for an engine (EngineWait); whether a backup engine wrote it stays.
            if (is_array($meta['route'] ?? null)) {
                $meta['route'] = EngineWait::cleared($meta['route']);
            }
            $transcript->update([
                'status' => TranscriptStatus::Completed,
                'text' => $text,
                'segments' => $segments,
                // The language the user chose (or the one forced) stays; what the engine detected is kept beside it, read
                // as one of ours (Hindi is Urdu).
                'language' => $transcript->language ?? $detected,
                'meta' => self::withScriptCheck($meta, $transcript, $text, $segments, $transcript->language ?? $detected),
                'error' => null,
                'error_code' => null,
                'completed_at' => now(),
            ]);
            if ($transcript->kind === TranscriptKind::Final) {
                $transcript->captureSession->update(['status' => SessionStatus::Completed]);
            }
            if ($transcript->kind !== TranscriptKind::Live && $bill !== null) {
                // The provider bills a finished job: one ledger row per job (failed jobs are free and write nothing).
                $this->ledger->recordFinal($transcript, $bill);
            }

            return false;
        });
        if ($late) {
            // A first result given back was booked when it finished: nothing is booked for it now.
            return $bill !== null ? $this->tooLate($transcript, $bill) : $transcript;
        }

        $this->applyVocabulary($transcript->refresh());
        // A short recording's checks and views may ask an engine at once: never while the caller holds the transcript's row
        // (a second run that stopped, TranscribeFinalJob), and never before the words are saved.
        DB::afterCommit(function () use ($transcript, $quietInTrash): void {
            // A first text given back to a recording in Trash is only kept: no title, notes or second engine for what was deleted.
            if ($quietInTrash && $transcript->captureSession()->first()?->trashed() !== false) {
                app(TranscriptImprover::class)->settle($transcript);

                return;
            }
            $this->follow($transcript);
        });

        return $transcript->refresh();
    }

    /** What follows a finished transcript: its new version chosen, Improve, the score, the checks, views, title and notes. */
    private function follow(Transcript $transcript): void
    {
        // "Re-transcribe as …": the new version becomes the transcript as soon as it is ready (the old one is kept).
        // Since 2.1 (RTX-01) the transcript it replaced is kept as an earlier version for 30 days; a run stopped while it
        // was finishing is gone, and the recording keeps the transcript it had.
        if ($transcript->kind === TranscriptKind::Alternate && ($transcript->meta['promote_when_done'] ?? false) === true
            && app(Retranscriber::class)->choose($transcript)) {
            app(TranscriptImprover::class)->keepReplaced($transcript->captureSession);
        }
        // Since 2.1: an Improve waiting for this run says it is done.
        app(TranscriptImprover::class)->settle($transcript);
        // Accuracy Lab: a comparison run of a recording with a reference is scored against it, on the queue.
        if ($transcript->kind === TranscriptKind::Trial && $transcript->captureSession->hasReference()) {
            ScoreAccuracyJob::dispatch($transcript->capture_session_id);
        }
        // Since v1.5 (Phase 1C): a short note is heard by a second engine first, then gets its views (the job makes
        // them), so a disputed word reaches them marked unsure; a minute or less runs on the fast path.
        $shortCheck = app(ShortNoteCheck::class)->wanted($transcript->refresh());
        if ($shortCheck) {
            rescue(fn () => app(ShortNoteCheck::class)->begin($transcript)); // the check itself marks the lines too: nothing here may stop what follows
            FastPath::dispatch(new ShortNoteCheckJob($transcript->id), FastPath::isShortTranscript($transcript));
        } elseif (app(DoubleCheck::class)->wanted($transcript)) {
            // Double-check (when it is on): a second engine hears the unsure lines again, on the queue.
            DoubleCheckJob::dispatch($transcript->id);
        }
        // Roman Urdu (or the view its language opens in) is made at once, so the transcript opens in it (plan A3).
        if (! $shortCheck && in_array($transcript->kind, [TranscriptKind::Final, TranscriptKind::Alternate], true)) {
            app(TranscriptViews::class)->autoMake($transcript);
        }
        // An untitled recording gets a short title from what was said (since v1.5, Phase 1C), on the queue.
        app(AutoTitles::class)->afterTranscript($transcript);
        // A client's recording gets its call notes and memory lines (v1.4), on the queue.
        app(ClientWorkspace::class)->afterTranscript($transcript);
    }

    /**
     * The language to run again in, and why, or null when the result may stay. Only once per transcript (a forced
     * run is kept whatever it returns; its Hindi lines are flagged). Live captions are never re-run.
     *
     * - Auto, and the engine heard a language Auto may not pick (French for an Urdu call): the console's fallback.
     * - Any recording whose text is Hindi (Devanagari) letters: Urdu.
     *
     * @return array{0: string, 1: string}|null
     */
    private function forcedLanguage(Transcript $transcript, NormalizedTranscript $result): ?array
    {
        if ($transcript->kind === TranscriptKind::Live || isset(($transcript->meta ?? [])['forced_language'])) {
            return null;
        }
        $choice = LanguageChoice::normalize($transcript->language);
        $detected = LanguageChoice::fromDetected($result->language);
        if (ScriptCheck::wrongScript($choice ?? $detected, $result->text) === 'devanagari') {
            return ['ur', 'devanagari'];
        }
        // Only a language the engine named counts (an engine that reports none is not second-guessed).
        if ($choice === null && $result->language !== null && trim($result->text) !== '' && ! LanguageChoice::allows(null, $detected, $this->settings)) {
            return [LanguageChoice::fallback($this->settings), 'not_allowed:'.($result->language ?? 'unknown')];
        }

        return null;
    }

    /**
     * The engine a recording on Auto should go to once its language is known, or null to keep this result: only a
     * final transcript, once, when the detected language's own list starts with another engine that has its key. Never
     * one made with the person's own key: the other engine would run on the server's key, unbilled. Never an engine this
     * run already gave up (EngineFallbackJob): what the backup engine heard would be dropped to wait for it once more.
     */
    private function rerouteEngine(Transcript $transcript, NormalizedTranscript $result): ?SttProviderKey
    {
        $meta = $transcript->meta ?? [];
        if ($transcript->kind !== TranscriptKind::Final || $transcript->language !== null || isset($meta['rerouted_from']) || isset($meta['forced_language'])
            || (bool) ($meta['own_key'] ?? false)) {
            return null;
        }
        $detected = LanguageChoice::fromDetected($result->language);
        if ($detected === null || trim($result->text) === '') {
            return null;
        }
        // Soniox writes a few words of Urdu or Arabic in an English call as they were said; the engine of English loses them.
        if (! in_array($detected, ['ur', 'ar'], true) && $transcript->providerKey() === SttProviderKey::Soniox) {
            $c = ScriptCheck::counts($result->text);
            if ($c['arabic'] + $c['devanagari'] > 0) {
                return null;
            }
        }
        $session = $transcript->captureSession;
        $route = app(LanguageRouter::class)->final($detected, FinalTranscriptCoordinator::useCaseFor($session), $session);

        $tried = array_column(is_array($meta['route']['tried'] ?? null) ? $meta['route']['tried'] : [], 'engine');

        return $route->provider !== $transcript->providerKey() && ! $route->fallback && ! in_array($route->provider->value, $tried, true) ? $route->provider : null;
    }

    /**
     * Queues [$engine] in the detected language after a run that is billed already: its text per side stays as the first
     * opinion, and since GT-01 the whole result until the second run has answered (restoreFirst).
     */
    private function rerouteDetected(Transcript $transcript, NormalizedTranscript $result, SttProviderKey $engine): Transcript
    {
        $provider = $transcript->providerKey();
        $channels = [];
        foreach ($result->segmentsArray() as $segment) {
            $channel = (int) ($segment['channel'] ?? 1) === 2 ? 2 : 1;
            $channels[(string) $channel] = trim(($channels[(string) $channel] ?? '').' '.trim((string) ($segment['text'] ?? '')));
        }
        $language = LanguageChoice::fromDetected($result->language);
        $again = $this->startAgain($transcript, $result, ['provider' => $engine->value, 'language' => $language], [
            'rerouted_from' => $provider?->value,
            'first_detected_language' => $result->language,
            'first_run' => ['provider' => $provider?->value, 'channels' => $channels],
            'first_result' => ['provider' => $provider?->value, 'sent_to' => $engine->value, 'language' => $language, 'text' => $result->text,
                'segments' => $result->segmentsArray(), 'meta' => array_merge($result->meta, ['detected_language' => $result->language])],
        ]);
        if (! $again) {
            return $this->tooLate($transcript, $result);
        }
        FastPath::dispatch(new TranscribeFinalJob($transcript->id), FastPath::isShortTranscript($transcript));

        return $transcript->refresh();
    }

    /**
     * Since GT-01: a recording on Auto whose first engine finished never ends as a failure. When the second run (its
     * language's own engine, rerouteDetected) stops for [$code], whatever it is, the first result is the transcript again,
     * whole and with its times: it was billed when it finished, and nothing is billed now. False when there is none. When
     * somebody else went on with it since it was read (the second run answered after all), theirs stays as it is.
     * The same for a recording that was heard again in a forced language (rerunForced), also with a picked language or on
     * the person's own key: once no other engine is left to write it ([asksOthersFirst], EngineFallbackJob).
     */
    public function restoreFirst(Transcript $transcript, ?TranscriptErrorCode $code): bool
    {
        $meta = $transcript->meta ?? [];
        $first = $meta['first_result'] ?? null;
        if ($transcript->kind !== TranscriptKind::Final || ! is_array($first) || ! is_array($first['segments'] ?? null)
            || SttProviderKey::tryFrom((string) ($first['provider'] ?? '')) === null) {
            return false;
        }
        $second = $transcript->providerKey();
        [$job, $copy, $erased] = [(string) $transcript->provider_job_id, $transcript->provider_transcript_id, $transcript->provider_deleted_at !== null];
        // What describes the second run goes: this is the first one, made with the key it had in the language it heard.
        unset($meta['first_run'], $meta['rerouted_from'], $meta['first_detected_language'], $meta['forced_language'], $meta['forced_reason'], $meta['own_key']);
        if (($first['own_key'] ?? false) === true) {
            $meta['own_key'] = true;
        }
        $kept = self::keptFirst($meta, $first['provider'], (string) ($first['sent_to'] ?? $second?->value), $code);
        $heardAgain = ($first['heard_again'] ?? false) === true;
        if ($heardAgain) {
            // The same engine was asked again: how the recording came to it is as it was before that.
            $kept = [...$meta, 'kept_first' => ['engine' => $first['provider'], 'reason' => $code?->value], 'route' => $first['route'] ?? null];
        }
        $earlier = ($first['earlier'] ?? false) === true;
        if ($earlier) {
            $kept['kept_first']['earlier'] = true;
        }
        $transcript->fill([
            'provider' => $first['provider'],
            'provider_job_id' => null,
            'provider_transcript_id' => null,
            'provider_deleted_at' => null,
            'language' => $first['picked'] ?? null,
            'meta' => $kept,
        ]);
        $this->store($transcript, $first['language'] ?? null, (string) ($first['text'] ?? ''), array_values($first['segments']),
            is_array($first['meta'] ?? null) ? $first['meta'] : [], null, function () use ($transcript, $first, $second, $job, $copy, $erased): void {
                app(PartCache::class)->forget($transcript->id); // what the second engine answered so far
                if ($second !== null && $job !== '' && ! $erased) {
                    app(ProviderCopyEraser::class)->schedule($second, $job, $copy);
                }
                $transcript->captureSession->update(['final_provider' => $first['provider']]);
            }, $heardAgain || $earlier);

        return true;
    }

    /**
     * Whether [$transcript] was heard again in a forced language, or started over by a person (`earlier`: the kept text is from
     * before that, FinalTranscriptCoordinator::start), and another engine may still write that, which is better than the first text: EngineFallbackJob asks them, and gives the first text back when there is none.
     */
    public static function asksOthersFirst(Transcript $transcript): bool
    {
        $meta = $transcript->meta ?? [];

        return (($meta['first_result']['heard_again'] ?? false) === true || ($meta['first_result']['earlier'] ?? false) === true) && ! (bool) ($meta['own_key'] ?? false);
    }

    /**
     * A second run that brought no line a person can read does not take the place of a first one that has words: its cost is
     * booked, without minutes, and the first result is the transcript. False when there is none, or somebody else went on.
     */
    private function keepsFirst(Transcript $transcript, NormalizedTranscript $result): bool
    {
        return DB::transaction(function () use ($transcript, $result): bool {
            $now = Transcript::query()->whereKey($transcript->id)->lockForUpdate()->first();
            if ($now === null || $transcript->wentOn($now) || trim((string) ($transcript->meta['first_result']['text'] ?? '')) === '') {
                return false;
            }
            $this->ledger->recordFinal($transcript, $result, kept: false);

            // Not "no audio": the first run heard words. The engine did not write them this time.
            return $this->restoreFirst($transcript, TranscriptErrorCode::ProviderRejected);
        });
    }

    /**
     * Whether [$result] has nothing to show beside a first text that is kept: no words at all, or, of a second run (which goes
     * to no other engine after this, rerouteEngine), no line but those in Hindi letters, which are unsure from end to end.
     */
    private function bringsNothing(Transcript $transcript, NormalizedTranscript $result): bool
    {
        $meta = $transcript->meta ?? [];
        if (! isset($meta['first_result']) || trim($result->text) === '') {
            return isset($meta['first_result']);
        }

        return (isset($meta['forced_language']) || isset($meta['rerouted_from'])) && ! self::readable($result);
    }

    /** Whether [$result] has a line with words that is not one in Hindi letters (flagDevanagari). */
    private static function readable(NormalizedTranscript $result): bool
    {
        foreach (self::flagDevanagari($result->segmentsArray() ?: [['text' => $result->text]])[0] as $line) {
            if (! isset($line['flag']) && preg_match('/[\p{L}\p{N}]/u', (string) ($line['text'] ?? '')) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * [$meta] of a transcript that keeps its first engine's result: `kept_first` names the engine its language wanted and
     * why that one did not write it, and `route` says the same (wanted, used).
     *
     * @param  array<string, mixed>  $meta
     * @return array<string, mixed>
     */
    private static function keptFirst(array $meta, string $used, string $wanted, ?TranscriptErrorCode $code): array
    {
        return [...$meta, 'kept_first' => ['engine' => $wanted, 'reason' => $code?->value],
            'route' => [...(is_array($meta['route'] ?? null) ? $meta['route'] : []), 'used' => $used, 'wanted' => $wanted, 'fallback' => true]];
    }

    /** Bills the finished run, erases the provider's copy and queues the same engine again in [$language]. */
    private function rerunForced(Transcript $transcript, NormalizedTranscript $result, string $language, string $reason): Transcript
    {
        $meta = $transcript->meta ?? [];
        // The first text is kept until the second one is there (restoreFirst), as rerouteDetected does; one that is kept already stays.
        // One without a line that can be read is no text to give back: the recording fails with its reason, and has a Retry.
        $kept = $transcript->kind !== TranscriptKind::Final || isset($meta['first_result']) || ! self::readable($result) ? [] : ['first_result' => [
            'heard_again' => true, 'provider' => $transcript->provider, 'picked' => $transcript->language, 'own_key' => (bool) ($meta['own_key'] ?? false),
            'route' => is_array($meta['route'] ?? null) ? EngineWait::cleared($meta['route']) : null,
            'language' => LanguageChoice::fromDetected($result->language), 'text' => $result->text,
            'segments' => $result->segmentsArray(), 'meta' => array_merge($result->meta, ['detected_language' => $result->language]),
        ]];
        $again = $this->startAgain($transcript, $result, ['language' => $language], [
            'forced_language' => $language,
            'forced_reason' => $reason,
            'first_detected_language' => $result->language,
            ...$kept,
        ]);
        if (! $again) {
            return $this->tooLate($transcript, $result);
        }
        TranscribeFinalJob::dispatch($transcript->id);

        return $transcript->refresh();
    }

    /**
     * Bills the finished run, queues the delete of the copy it left and makes the transcript wait for another run with
     * [$changes], keeping [$notes] in its meta. False, with nothing changed, when somebody else went on with it since it
     * was read: the engine's message and the hourly check at once start one second run, not two.
     *
     * @param  array<string, mixed>  $changes
     * @param  array<string, mixed>  $notes
     */
    private function startAgain(Transcript $transcript, NormalizedTranscript $result, array $changes, array $notes): bool
    {
        return DB::transaction(function () use ($transcript, $result, $changes, $notes): bool {
            $now = Transcript::query()->whereKey($transcript->id)->lockForUpdate()->first();
            if ($now === null || $transcript->wentOn($now)) {
                return false;
            }
            $this->ledger->recordFinal($transcript, $result);
            $provider = $transcript->providerKey();
            if ($provider !== null && $transcript->provider_job_id !== null && $transcript->provider_job_id !== '') {
                app(ProviderCopyEraser::class)->schedule($provider, $transcript->provider_job_id, $transcript->provider_transcript_id);
            }
            $meta = ($transcript->isDirty('meta') ? $transcript->meta : $now->meta) ?? [];
            if (is_array($meta['route'] ?? null)) {
                $meta['route'] = EngineWait::cleared($meta['route']); // the engine answered: a wait before this run is over
            }
            $transcript->update([
                'status' => TranscriptStatus::Pending,
                'provider_job_id' => null,
                'provider_transcript_id' => null,
                'provider_deleted_at' => null,
                'attempts' => 0,
                ...$changes,
                'meta' => array_merge($meta, $transcript->earlierRuns(), $notes),
            ]);
            if (isset($changes['provider'])) {
                $transcript->captureSession->update(['final_provider' => $changes['provider']]);
            }

            return true;
        });
    }

    /**
     * A result nobody waits for any more: the run was stopped, or somebody else went on with it. Its words are not kept,
     * but the company did the work and may keep a copy: the run's cost is booked (no minutes of the person's plan, who got
     * no transcript from it), and a copy whose number came with this answer, so that no row names it, is queued for
     * deletion. Any other copy is deleted by whoever asked for the result, or was queued by the run that took over.
     */
    private function tooLate(Transcript $transcript, NormalizedTranscript $result): Transcript
    {
        if ($transcript->kind === TranscriptKind::Live) {
            return $transcript;
        }
        $this->ledger->recordFinal($transcript, $result, kept: false);
        $provider = $transcript->providerKey();
        $job = (string) $transcript->provider_job_id;
        if ($provider !== null && $job !== '' && $transcript->isDirty('provider_job_id')
            && ! Transcript::query()->whereKey($transcript->id)->where('provider', $provider->value)->where('provider_job_id', $job)->exists()) {
            app(ProviderCopyEraser::class)->schedule($provider, $job, $transcript->provider_transcript_id);
        }

        return $transcript;
    }

    /**
     * Lines with Hindi letters, after the forced Urdu run or because they are too few in a long call for one: in Urdu letters
     * and marked unsure, never shown as Hindi (HindiLines; what the engine wrote is kept in `raw_text` for the record). One
     * that was mostly Hindi letters is flagged too, and only says that it is unclear when no word of it is left.
     *
     * @param  list<array<string, mixed>>  $segments
     * @return array{0: list<array<string, mixed>>, 1: int}
     */
    public static function flagDevanagari(array $segments): array
    {
        $flagged = 0;
        foreach ($segments as $i => $segment) {
            if (! HindiLines::has($segment)) {
                continue;
            }
            $flagged++;
            $c = ScriptCheck::counts((string) ($segment['text'] ?? ''));
            $mostly = $c['devanagari'] / max(1, $c['arabic'] + $c['devanagari'] + $c['latin']) >= 0.5;
            $written = HindiLines::inUrdu($segment, $mostly);
            if (preg_match('/[\p{L}\p{N}]/u', $written['text']) !== 1) {
                $mostly = true;
                $written = [...$segment, 'raw_text' => $written['raw_text'], 'text' => self::WRONG_SCRIPT_TEXT, 'words' => []];
            }
            $segments[$i] = $mostly ? [...$written, 'flag' => 'wrong_script'] : $written;
        }

        return [$segments, $flagged];
    }

    /** What a flagged line shows when nothing of it can be read. */
    public const WRONG_SCRIPT_TEXT = '[unclear: wrong script, re-transcribe]';

    /**
     * Marks a transcript whose text came back in the wrong script for its language (Urdu as Devanagari, for example):
     * script_warning names the script found; the console offers "Transcribe with <next engine>". On Auto a call with an Urdu
     * line in its own letters has no Urdu in English letters: its Latin lines are the English of it.
     *
     * @param  array<string, mixed>  $meta
     * @param  list<array<string, mixed>>  $segments
     * @return array<string, mixed>
     */
    private static function withScriptCheck(array $meta, Transcript $transcript, string $text, array $segments, ?string $language): array
    {
        unset($meta['script_warning']);
        if ($transcript->kind === TranscriptKind::Live) {
            return $meta;
        }
        $found = ($meta['wrong_script_segments'] ?? 0) > 0 ? 'devanagari' : ScriptCheck::wrongScript($language, $text);
        $auto = $transcript->language === null || isset($meta['forced_language']) || isset($meta['rerouted_from']);
        if ($found !== null && ! ($found === 'latin' && $auto && self::hasLineInOwnLetters($segments))) {
            $meta['script_warning'] = $found;
        }

        return $meta;
    }

    /**
     * A line of three words or more that is mostly in Arabic letters, which Urdu writes too.
     *
     * @param  list<array<string, mixed>>  $segments
     */
    private static function hasLineInOwnLetters(array $segments): bool
    {
        foreach ($segments as $segment) {
            $text = trim((string) ($segment['text'] ?? ''));
            $c = ScriptCheck::counts($text);
            if ($c['arabic'] > $c['latin'] && preg_match_all('/\s+/u', $text) >= 2) {
                return true;
            }
        }

        return false;
    }

    /**
     * Text replacements of the vocabulary on a new final transcript: the client's first, then the global ones. The
     * provider's text stays restorable (the editor keeps it as the original revision). A comparison run keeps the words its
     * engine wrote, which are shown and scored; it gets the rules when it becomes the transcript (EngineComparison).
     */
    public function applyVocabulary(Transcript $transcript): void
    {
        if (in_array($transcript->kind, [TranscriptKind::Live, TranscriptKind::Trial], true)) {
            return;
        }
        $rules = [...TextReplacements::rules($transcript->captureSession->client?->replacements), ...$this->settings->globalReplacements()];
        if ($rules === []) {
            return;
        }
        $before = $transcript->segments ?? [];
        [$segments, $count] = TextReplacements::apply($before, $rules, $transcript->meta ?? []);
        if ($count > 0) {
            foreach ($segments as $i => $line) {
                // In a line that was in Hindi letters the word of a rule has a mark too: what it stands for was read from them.
                if (isset($line['raw_text']) && $line !== $before[$i] && ($before[$i]['words'] ?? []) !== []) {
                    $segments[$i] = HindiLines::afterRules($line, $before[$i]['words']);
                }
            }
            $this->editor->saveSegments($transcript, $segments, TranscriptRevision::REPLACE, 'Vocabulary');
        }
    }

    /**
     * Marks the transcript (and, for a final one, its session) failed with a readable reason and its error code.
     * Since v1.5 the final transcript of an Urdu or Auto recording whose engine failed for a reason that passes by
     * itself waits for that engine instead (EngineWait); [$response] is the provider's refusal, when there was one.
     * [$mayWait] false: the engine hung until its time limit (EngineLimits), so the next one takes the recording at once.
     * [$reached] false: that limit ran out before there was a connection, so the engine may be asked again (EngineWait).
     */
    public function fail(Transcript $transcript, string $error, ?TranscriptErrorCode $code = null, ?Response $response = null, bool $mayWait = true, bool $reached = true): void
    {
        // A provider that found no speech at all: the recording is silent (every engine would say the same).
        if ($code === TranscriptErrorCode::ProviderRejected && TranscriptErrorCode::saysNoSpeech($error)) {
            $code = TranscriptErrorCode::NoAudio;
            $error = $code->message();
        }
        $final = $transcript->kind === TranscriptKind::Final;
        $transient = $final && $code?->retryable() === true
            ? ($response !== null ? EngineWait::fromResponse($response, $error) : EngineWait::transient($code, $error))
            : null;
        $this->tellOfTheCompany($transcript, $code, $error, $transient, $response);
        if ($transient !== null && $mayWait && app(EngineWait::class)->hold($transcript, $transient, EngineWait::retryAfter($response))) {
            return;
        }
        // Since GT-01: the second run of a recording on Auto stopped; its finished first result is the transcript.
        if (! ($code?->retryable() === true && self::asksOthersFirst($transcript)) && $this->restoreFirst($transcript, $code)) {
            return;
        }
        $hung = ! $mayWait && $reached && $code !== TranscriptErrorCode::ProviderRejected; // and not an engine without room, which answered
        $failed = DB::transaction(function () use ($transcript, $error, $code, $final, $transient, $hung): bool {
            $now = Transcript::query()->whereKey($transcript->id)->lockForUpdate()->first();
            if ($now === null || ($transcript->kind !== TranscriptKind::Live && $transcript->wentOn($now))) {
                return false; // Finished, or running again: a late error does not take its words away.
            }
            $attributes = [
                'status' => TranscriptStatus::Failed,
                'error' => mb_substr($error, 0, 2000),
                'error_code' => $code?->value,
            ];
            $meta = ($transcript->isDirty('meta') ? $transcript->meta : $now->meta) ?? [];
            $stored = is_array($meta['route'] ?? null) ? $meta['route'] : null;
            if ($final && ($stored !== null || $transient !== null)) {
                // Not waiting any more. EngineFallbackJob reads whether the engine stayed unavailable or refused it.
                $route = EngineWait::cleared($stored ?? [], keepSince: true);
                $attributes['meta'] = [...$meta, 'route' => $transient !== null ? [...$route, 'transient' => $transient, ...($hung ? ['hung' => true] : [])] : $route];
            }
            $transcript->update($attributes);
            if ($final) {
                $transcript->captureSession->update(['status' => SessionStatus::Failed]);
            }

            return true;
        });
        if (! $failed) {
            return;
        }
        // Since v1.3 a provider failure hands the final transcript to the next engine of the routing table. Queued, so
        // whatever the caller still does with the failed engine's job (erasing its copy) happens first.
        if ($code?->retryable() === true && $transcript->kind === TranscriptKind::Final) {
            EngineFallbackJob::dispatch($transcript->id)->afterCommit();
        }
        // Since 2.1 (RTX-01): an Improve waiting for this run says it failed; the recording's transcript is unchanged. A
        // final transcript going to the next engine is not settled yet (TranscriptImprover::settle).
        app(TranscriptImprover::class)->settle($transcript);
    }

    /** Fails with the documented message of $code. */
    public function failWith(Transcript $transcript, TranscriptErrorCode $code): void
    {
        $this->fail($transcript, $code->message(), $code);
    }

    /**
     * An engine that has no credit, takes no key or has no room for our account is the owner's to know (ErrorAlerts). Not when
     * the run used the person's own key: that is between them and the engine.
     */
    private function tellOfTheCompany(Transcript $transcript, ?TranscriptErrorCode $code, string $error, ?string $transient, ?Response $response): void
    {
        $engine = self::ourEngine($transcript);
        if ($engine === null || $code !== TranscriptErrorCode::ProviderRejected) {
            return;
        }
        $kind = $transient === EngineWait::RATE_LIMITED ? AlarmKind::NoRoom : ($response !== null ? AlarmKind::ofStatus($response->status()) : null);
        if ($kind !== null) {
            ErrorAlerts::company($engine->value, $kind, $error);
        }
    }

    /** The engine of [$transcript] when it ran on our own account. */
    private static function ourEngine(Transcript $transcript): ?SttProviderKey
    {
        return (bool) (($transcript->meta ?? [])['own_key'] ?? false) ? null : $transcript->providerKey();
    }
}

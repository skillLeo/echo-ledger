<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\RetranscribeStatus;
use App\Enums\SessionStatus;
use App\Enums\SttProviderKey;
use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Exceptions\RetranscribeRefused;
use App\Jobs\TranscribeFinalJob;
use App\Models\CaptureSession;
use App\Models\RetranscribeJob;
use App\Models\Transcript;
use App\Models\User;
use App\Services\Storage\AudioBin;
use App\Services\Usage\UsageLedger;
use App\Stt\LanguageChoice;
use App\Stt\LanguageRouter;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Re-transcribe and compare (since v1.1, console): a second engine transcribes a finished recording, both versions
 * are kept (the second as `alternate`), they are compared side by side, and either can become the final one. A new
 * second version replaces the previous one; the provider's copy of the replaced job is deleted as usual.
 */
final class Retranscriber
{
    /** @param  array<string, mixed>  $meta  kept on the new run before its job starts */
    public function start(CaptureSession $session, SttProviderKey $provider, ?string $language = null, array $meta = []): Transcript
    {
        $final = $session->finalTranscript;
        if (! $final instanceof Transcript || $final->status !== TranscriptStatus::Completed) {
            throw new RetranscribeRefused('cannot_retranscribe', 'Re-transcribe needs a finished transcript to compare with.');
        }
        if ($session->recordings()->where('role', 'primary')->first()?->isReady() !== true) {
            throw new RetranscribeRefused('cannot_retranscribe', 'The recording is not on the server any more, so it cannot be transcribed again.');
        }
        if (! app(SettingsRepository::class)->mayHear($provider)) {
            throw new RetranscribeRefused('cannot_retranscribe', 'This engine may not hear recordings here.');
        }
        $previous = $session->transcripts()->where('kind', TranscriptKind::Alternate->value)->first();
        if ($previous instanceof Transcript) {
            $this->discard($previous);
        }
        $alternate = $session->transcripts()->create([
            'kind' => TranscriptKind::Alternate,
            'provider' => $provider->value,
            'status' => TranscriptStatus::Pending,
            'language' => LanguageChoice::normalize($language),
            ...($meta !== [] ? ['meta' => $meta] : []),
        ]);
        TranscribeFinalJob::dispatch($alternate->id);

        return $alternate;
    }

    /**
     * "Re-transcribe as <language>" (since v1.2, apps and console): the recording's language becomes [$language] and
     * the engine for it runs again. The current transcript stays until the new one is ready; then the new one becomes
     * the transcript (newest is the default) and the old one stays as the other version. Without a finished
     * transcript (failed or never made) the final one simply runs again in the new language. [$meta] is kept on the run
     * (since 2.1: `speakers`, the Improve sheet's choice). [$beforeNewVersion] runs once every check has passed, just
     * before a run as the second version starts (an Improve keeps the second version there was as an earlier one).
     *
     * @param  array<string, mixed>  $meta
     * @param  (callable(): void)|null  $beforeNewVersion
     */
    public function startAs(CaptureSession $session, ?string $language, ?User $actor = null, array $meta = [], ?callable $beforeNewVersion = null): Transcript
    {
        $language = LanguageChoice::normalize($language);
        // Since STO-B: audio in Trash is restored before it is transcribed again.
        AudioBin::assertNotBinned($session);
        if ($session->recordings()->where('role', 'primary')->first()?->isReady() !== true) {
            throw new RetranscribeRefused('cannot_retranscribe', 'The recording is not on the server any more, so it cannot be transcribed again.');
        }
        // Since v1.8 (contract 1.8.0-e): an audio-only recording starts like "Transcribe" does, with its budget, key and
        // claim, in the language just chosen; the console's [$actor] is checked as Transcribe checks them. The language is
        // kept only when it starts.
        if ($session->status === SessionStatus::AudioOnly) {
            $before = $session->language;
            $session->update(['language' => $language]);
            try {
                $later = app(TranscribeLater::class);

                $run = $actor !== null ? $later->startFor($actor, (int) $session->workspace_id, $session->id) : $later->start($session->refresh());

                return self::withMeta($run, $meta);
            } catch (Throwable $e) {
                CaptureSession::query()->whereKey($session->id)->update(['language' => $before]);

                throw $e;
            }
        }
        $session->update(['language' => $language]);
        $final = $session->finalTranscript;
        if (! $final instanceof Transcript || $final->status !== TranscriptStatus::Completed) {
            return self::withMeta(app(FinalTranscriptCoordinator::class)->start($session->refresh(), $final), $meta);
        }
        $route = app(LanguageRouter::class)->final($language ?? LanguageChoice::normalize($session->client?->language), FinalTranscriptCoordinator::useCaseFor($session), $session);
        // The run's choices are kept before its job starts (a job that runs at once would otherwise lose them; since
        // v1.6 it adds whether the person's own key made it).
        if ($beforeNewVersion !== null) {
            $beforeNewVersion();
        }
        $alternate = $this->start($session, $route->provider, $language, [...$meta, 'promote_when_done' => true, 'route' => $route->toArray()]);

        return $alternate->refresh();
    }

    /**
     * [$meta] added to a run that has not started yet (one that already started keeps what it had).
     *
     * @param  array<string, mixed>  $meta
     */
    private static function withMeta(Transcript $run, array $meta): Transcript
    {
        if ($meta !== [] && $run->status === TranscriptStatus::Pending && $run->provider_job_id === null) {
            $run->forceFill(['meta' => [...($run->meta ?? []), ...$meta]])->save();
        }

        return $run->refresh();
    }

    /**
     * Makes the second version the final one (the old final becomes the second version). False, with nothing changed,
     * when the second version is not there any more: an Improve stopped (DELETE /improve) while its run was finishing
     * removed it, and the recording keeps the transcript it had (RTX-01 review).
     */
    public function choose(Transcript $alternate): bool
    {
        if ($alternate->kind !== TranscriptKind::Alternate || $alternate->status !== TranscriptStatus::Completed) {
            throw new RuntimeException('Only a finished second version can become the final transcript.');
        }
        $session = $alternate->captureSession;

        return DB::transaction(function () use ($alternate, $session): bool {
            $still = Transcript::query()->whereKey($alternate->id)->lockForUpdate()->first();
            if (! $still instanceof Transcript || $still->kind !== TranscriptKind::Alternate || $still->status !== TranscriptStatus::Completed) {
                return false;
            }
            // Locked too: a switch of versions (TranscriptImprover::useVersion) takes the same rows, one after the other.
            $final = $session->transcripts()->where('kind', TranscriptKind::Final->value)->lockForUpdate()->first();
            // Before they change places: with that the database holds the recording's row for reading, and whoever waits for it to
            // write would block us when we write in it ourselves.
            VoiceNames::follow($session, $final, $still);
            // (session, kind) is unique: park the final under a temporary kind while the two change places.
            if ($final instanceof Transcript) {
                DB::table('transcripts')->where('id', $final->id)->update(['kind' => 'swap']);
            }
            DB::table('transcripts')->where('id', $alternate->id)->update(['kind' => TranscriptKind::Final->value, 'updated_at' => now()]);
            if ($final instanceof Transcript) {
                DB::table('transcripts')->where('id', $final->id)->update(['kind' => TranscriptKind::Alternate->value, 'updated_at' => now()]);
            }
            $session->update(['status' => SessionStatus::Completed, 'final_provider' => $alternate->provider]);
            $session->touch();

            return true;
        });
    }

    /** Removes a second version or an earlier version (and asks the provider to delete its copy). */
    public function discard(Transcript $alternate): void
    {
        if ($alternate->kind !== TranscriptKind::Alternate && $alternate->kind !== TranscriptKind::Previous) {
            return;
        }
        // An Improve whose run is taken away was stopped, it did not fail: so it counts among the day's three.
        RetranscribeJob::query()->where('transcript_id', $alternate->id)->whereIn('status', [RetranscribeStatus::Waiting->value, RetranscribeStatus::Running->value])
            ->update(['status' => RetranscribeStatus::Cancelled->value, 'finished_at' => now()]);
        $provider = $alternate->providerKey();
        if ($alternate->provider_job_id !== null && $alternate->provider_job_id !== '' && $provider !== null && $alternate->provider_deleted_at === null) {
            app(ProviderCopyEraser::class)->schedule($provider, $alternate->provider_job_id, $alternate->provider_transcript_id);
        }
        if ($alternate->status === TranscriptStatus::Submitted) {
            // Stopped while the engine has it: its answer finds no row any more, so the cost is counted here.
            app(UsageLedger::class)->recordStopped($alternate);
        }
        $alternate->delete();
    }
}

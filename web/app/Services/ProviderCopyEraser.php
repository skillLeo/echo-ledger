<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\SttProviderKey;
use App\Enums\TranscriptStatus;
use App\Models\CaptureSession;
use App\Models\ProviderDeletion;
use App\Models\Transcript;
use App\Services\Deletions\Silence;
use App\Stt\Exceptions\SttException;
use App\Stt\SttManager;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Deletes the provider-side copy (uploaded audio and transcript) once its result is stored, when a job failed, and when
 * its session is deleted or pruned, also while a provider job is still running (docs/API.md DELETE /api/sessions/{id}).
 * The delete runs inline (drivers cap it at 10 s); a failure is queued in `provider_deletions` and tried again by
 * stt:reconcile until the company confirms it. Which companies keep a copy is each engine's own answer
 * (SttProvider::keepsCopy). Logs and stored errors name the company and the kind of failure, never what it answered.
 */
final class ProviderCopyEraser
{
    public const FIRST_RETRY_MINUTES = 5;

    public const MAX_BACKOFF_MINUTES = 360;

    /** A copy that resisted this long is tried once a day from then on. */
    public const DAILY_AFTER_DAYS = 7;

    /** Failed deletes of one copy before the admin's Overview counts it (stuck()). */
    public const TELL_AFTER_FAILURES = 3;

    public function __construct(private readonly SttManager $stt) {}

    /** Every transcript of $session that still has a copy at the provider. */
    public function eraseFor(CaptureSession $session): void
    {
        // Every one of them, also after one that failed: each() would stop there, and the rows that name the other copies
        // may be deleted right after this.
        foreach ($session->allTranscripts()->whereNotNull('provider_job_id')->whereNull('provider_deleted_at')->get() as $transcript) {
            $this->erase($transcript);
        }
    }

    /** Deletes one provider copy now; on failure queues a retry. Returns whether the provider confirmed. */
    public function erase(Transcript $transcript): bool
    {
        $provider = $transcript->providerKey();
        $jobId = $transcript->provider_job_id;
        if ($provider === null || $jobId === null || $jobId === '') {
            return true;
        }
        if (Silence::on()) {
            // A restored copy is being brought up to date: the provider is asked once the site is open again.
            $this->schedule($provider, $jobId, $transcript->provider_transcript_id);

            return false;
        }

        try {
            $this->stt->driver($provider)->deleteRemote($transcript);

            return true;
        } catch (Throwable $e) {
            $this->keepForLater($provider, $jobId, $transcript->provider_transcript_id, $e);

            return false;
        }
    }

    /**
     * erase() for a transcript that stays: the time its copy went is written on it, unless another engine has taken it
     * over meanwhile (EngineFallbackJob) and it names that one's job now.
     */
    public function eraseAndMark(Transcript $transcript): bool
    {
        if (! $this->erase($transcript)) {
            return false;
        }
        $this->mark($transcript);

        return true;
    }

    /** The company said that the job failed and named no copy: there is none to ask for. */
    public function nothingKept(Transcript $transcript): void
    {
        $this->mark($transcript);
    }

    private function mark(Transcript $transcript): void
    {
        Transcript::query()->whereKey($transcript->getKey())->where('provider', $transcript->provider)->where('provider_job_id', $transcript->provider_job_id)
            ->update(['provider_deleted_at' => now()]);
    }

    /**
     * stt:reconcile: finished transcripts (failed ones too) of every engine whose company keeps a copy, when the copy is
     * neither deleted nor queued. Returns the number of copies deleted.
     */
    public function eraseForgotten(int $limit = 50): int
    {
        return Transcript::query()
            ->whereIn('status', [TranscriptStatus::Completed->value, TranscriptStatus::Failed->value])
            ->whereIn('provider', array_map(fn (SttProviderKey $key): string => $key->value, $this->keepers()))
            ->whereNotNull('provider_job_id')->where('provider_job_id', '!=', '')
            ->whereNull('provider_deleted_at')
            ->whereNotExists(fn (QueryBuilder $queued) => $queued->from('provider_deletions')
                ->whereColumn('provider_deletions.provider', 'transcripts.provider')
                ->whereColumn('provider_deletions.provider_job_id', 'transcripts.provider_job_id'))
            ->orderBy('id')->limit($limit)->get()
            ->filter(fn (Transcript $transcript): bool => $this->eraseAndMark($transcript))
            ->count();
    }

    /** @return list<SttProviderKey> the engines whose company keeps a copy that can be deleted, by their own answer */
    public function keepers(): array
    {
        return array_values(array_filter(SttProviderKey::cases(), fn (SttProviderKey $key): bool => $this->stt->driver($key)->keepsCopy()));
    }

    /** A delete that failed with $e: noted, and queued for stt:reconcile. */
    public function keepForLater(SttProviderKey $provider, string $jobId, ?string $providerTranscriptId, Throwable $e): void
    {
        self::noteFailure($e, $provider->value);
        $this->schedule($provider, $jobId, $providerTranscriptId, self::reason($e));
    }

    /**
     * A failed delete of a provider copy: one that is still being processed cannot be deleted yet (AssemblyAI answers
     * 400, others 409), which is not an error, the retry deletes it once the provider lets go; anything else is reported.
     */
    private static function noteFailure(Throwable $e, string $provider): void
    {
        if ($e instanceof RequestException && in_array($e->response->status(), [400, 409], true)) {
            Log::info('Provider copy not deletable yet; it is retried later.', ['provider' => $provider, 'status' => $e->response->status()]);

            return;
        }
        // Not $e itself: a refused request's message repeats what the company answered.
        report(new RuntimeException("A copy at {$provider} was not deleted; it is tried again: ".self::reason($e)));
    }

    /** Queues the copy $transcript's job left, if any, before another job takes the transcript over. */
    public function scheduleFor(Transcript $transcript): void
    {
        $provider = $transcript->providerKey();
        if ($provider !== null && $transcript->provider_job_id !== null && $transcript->provider_job_id !== '' && $transcript->provider_deleted_at === null) {
            $this->schedule($provider, $transcript->provider_job_id, $transcript->provider_transcript_id);
        }
    }

    /** Queues (or re-queues) a provider copy for deletion by stt:reconcile. */
    public function schedule(SttProviderKey $provider, string $jobId, ?string $providerTranscriptId, ?string $error = null): void
    {
        $deletion = ProviderDeletion::query()->firstOrNew(['provider' => $provider->value, 'provider_job_id' => mb_substr($jobId, 0, 128)]);
        $deletion->fill([
            'provider_transcript_id' => $providerTranscriptId !== null ? mb_substr($providerTranscriptId, 0, 128) : $deletion->provider_transcript_id,
            'last_error' => $error ?? $deletion->last_error,
            'next_attempt_at' => now()->addMinutes(self::FIRST_RETRY_MINUTES),
        ])->save();
    }

    /**
     * stt:reconcile: retries the deletions that are due, doubling the wait after each failure (5 min up to 6 h), then
     * once a day after DAILY_AFTER_DAYS. Returns the number of copies deleted.
     */
    public function retryDue(int $limit = 50): int
    {
        $deleted = 0;
        ProviderDeletion::query()
            ->where('next_attempt_at', '<=', now())
            ->orderBy('next_attempt_at')
            ->limit($limit)
            ->get()
            ->each(function (ProviderDeletion $deletion) use (&$deleted): void {
                $provider = SttProviderKey::tryFrom($deletion->provider);
                if ($provider === null) {
                    $deletion->delete();

                    return;
                }
                // The transcript row may be gone; the driver needs only the provider ids and how old the copy is.
                $transient = (new Transcript)->forceFill([
                    'provider' => $provider->value,
                    'provider_job_id' => $deletion->provider_job_id,
                    'provider_transcript_id' => $deletion->provider_transcript_id,
                    'created_at' => $deletion->created_at,
                ]);
                try {
                    $this->stt->driver($provider)->deleteRemote($transient);
                } catch (Throwable $e) {
                    $this->backOff($deletion, $e);

                    return;
                }
                Transcript::query()->where('provider', $deletion->provider)->where('provider_job_id', $deletion->provider_job_id)
                    ->whereNull('provider_deleted_at')->update(['provider_deleted_at' => now()]);
                $deletion->delete();
                $deleted++;
            });

        return $deleted;
    }

    /**
     * Copies still at a company after TELL_AFTER_FAILURES failed deletes, for the admin's Overview.
     *
     * @return list<array{company: string, copies: int, since: Carbon}>
     */
    public function stuck(): array
    {
        // The delete that queued a copy failed too: `attempts` counts the ones after it.
        return ProviderDeletion::query()->where('attempts', '>=', self::TELL_AFTER_FAILURES - 1)
            ->orderBy('created_at')->get(['provider', 'created_at'])->groupBy('provider')
            ->map(fn (Collection $copies, string $provider): array => [
                'company' => SttProviderKey::tryFrom($provider)?->getLabel() ?? $provider,
                'copies' => $copies->count(),
                'since' => $copies->firstOrFail()->created_at,
            ])->values()->all();
    }

    private function backOff(ProviderDeletion $deletion, Throwable $e): void
    {
        $attempts = $deletion->attempts + 1;
        $daily = $deletion->created_at->lte(now()->subDays(self::DAILY_AFTER_DAYS));
        $deletion->update([
            'attempts' => $attempts,
            'last_error' => self::reason($e),
            'next_attempt_at' => $daily ? now()->addDay() : now()->addMinutes((int) min(self::MAX_BACKOFF_MINUTES, self::FIRST_RETRY_MINUTES * (2 ** $attempts))),
        ]);
        if ($daily) {
            logger()->warning('A copy at a speech company still can\'t be deleted', [
                'provider' => $deletion->provider, 'job' => $deletion->provider_job_id, 'attempts' => $attempts, 'error' => self::reason($e),
            ]);
        }
    }

    /**
     * What went wrong at a speech company, for a log line without a word of a call: the status of a refused request, never
     * its answer; the text of a failed connection or a missing key, without links or key-like strings; else the place in
     * our code.
     */
    public static function reason(Throwable $e): string
    {
        if ($e instanceof RequestException) {
            return 'HTTP '.$e->response->status();
        }
        if (! $e instanceof ConnectionException && ! $e instanceof SttException) {
            return class_basename($e).' at '.basename($e->getFile()).':'.$e->getLine();
        }
        $clean = (string) preg_replace('#\b[a-z][a-z0-9+.-]*://\S+#i', '[link]', $e->getMessage());

        return mb_substr(class_basename($e).': '.preg_replace('/[A-Za-z0-9_\-]{32,}/', '[hidden]', $clean), 0, 500);
    }
}
